<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Aplica operaciones offline ya persistidas mediante su ManejadorOperacionOffline (ADR 0006).
 *
 * Garantías:
 *  - Una sola aplicación exitosa: la fila se bloquea (FOR UPDATE) y solo se procesa si sigue `recibida`.
 *  - Nunca se descarta: tipo desconocido, carga inválida o excepción del manejador (incluidas las de negocio que
 *    otros dominios aún lancen, p. ej. 409 caja.sin_sucursal o faltante de efectivo) ⇒ `en_revision` con el código
 *    y alerta outbox sincronizacion.operacion_en_revision a los supervisores. El efecto parcial del manejador se
 *    revierte con un savepoint.
 *  - Fallo técnico fuera del manejador (deadlock, conexión) ⇒ sigue `recibida`, intentos+1 y error registrado;
 *    se reintenta (reenvío del dispositivo o corelana:sincronizacion:reprocesar). Al llegar al máximo de intentos,
 *    pasa a `en_revision`.
 *  - Orden: agrupador, dispositivo, secuencia, hora de captura.
 */
final class AplicadorOperaciones
{
    public const EVENTO_APLICADA = 'sincronizacion.operacion_aplicada';

    public const EVENTO_EN_REVISION = 'sincronizacion.operacion_en_revision';

    public function __construct(
        private readonly RegistroSincronizacion $registro,
        private readonly ConfiguracionSincronizacion $config,
        private readonly DestinatariosRevision $destinatarios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  list<int>  $ids
     */
    public function aplicarVarias(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $ordenados = OperacionOffline::query()->whereIn('id', $ids)
            ->where('estado', EstadoOperacionOffline::Recibida->value)
            ->orderByRaw('agrupador NULLS FIRST, dispositivo_id, secuencia NULLS LAST, capturado_en, id')
            ->pluck('id');

        foreach ($ordenados as $id) {
            $this->aplicar((int) $id);
        }
    }

    public function aplicar(int $id): void
    {
        try {
            DB::transaction(function () use ($id): void {
                $op = OperacionOffline::query()->whereKey($id)->lockForUpdate()->first();
                if ($op === null || $op->estado !== EstadoOperacionOffline::Recibida) {
                    return;
                }

                $this->comoUsuario($op, function () use ($op): void {
                    [$resultado, $error] = $this->resolver($op);
                    $this->registrarResultado($op, $this->conObservacionReloj($op, $resultado), $error);
                });
            });
        } catch (Throwable $e) {
            report($e);
            $this->registrarFalloTecnico($id, $e);
        }
    }

    /**
     * @return array{0: ResultadoAplicacionOffline, 1: string|null}
     */
    private function resolver(OperacionOffline $op): array
    {
        $manejador = $this->registro->manejador($op->tipo);
        if ($manejador === null) {
            return [ResultadoAplicacionOffline::enRevision('tipo_desconocido', "No hay manejador para el tipo «{$op->tipo}»; queda para revisión."), null];
        }

        $validador = Validator::make($op->carga, $manejador->reglas());
        if ($validador->fails()) {
            $campos = implode(', ', array_keys($validador->errors()->toArray()));

            return [ResultadoAplicacionOffline::enRevision('carga_invalida', "La carga no cumple las reglas del tipo (campos: {$campos})."), null];
        }

        try {
            return [DB::transaction(fn () => $manejador->aplicar($op)), null];
        } catch (DeadlockException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $codigo = $e instanceof ExcepcionApi ? $e->codigo : 'error_aplicacion';
            $resumen = mb_substr(class_basename($e).': '.$e->getMessage(), 0, 450);

            return [ResultadoAplicacionOffline::enRevision($codigo, mb_substr($e->getMessage(), 0, 300) ?: 'Error al aplicar la operación.'), $resumen];
        }
    }

    private function conObservacionReloj(OperacionOffline $op, ResultadoAplicacionOffline $r): ResultadoAplicacionOffline
    {
        $tolerancia = $this->config->entero($op->empresa_id, 'sincronizacion.reloj.tolerancia_segundos');
        if ($op->capturadoEnCorregido()->lessThanOrEqualTo($op->recibido_en->addSeconds($tolerancia))) {
            return $r;
        }

        $observaciones = [...$r->observaciones, ['codigo' => 'reloj_desfasado', 'mensaje' => 'La hora de captura es posterior a la recepción; reloj del dispositivo desfasado.']];
        $estado = $r->estado === EstadoOperacionOffline::Aplicada ? EstadoOperacionOffline::AplicadaConObservacion : $r->estado;

        return new ResultadoAplicacionOffline($estado, $observaciones, $r->referencias);
    }

    private function registrarResultado(OperacionOffline $op, ResultadoAplicacionOffline $r, ?string $error, ?int $actorId = null): void
    {
        $anterior = $op->estado;
        $ahora = CarbonImmutable::now();
        $op->forceFill([
            'estado' => $r->estado,
            'observaciones' => $r->observaciones,
            'referencias' => $r->referencias,
            'intentos' => $op->intentos + 1,
            'ultimo_error' => $error,
            'aplicado_en' => $r->estado === EstadoOperacionOffline::EnRevision ? null : $ahora,
        ])->save();

        $this->intento($op, $r->estado->value, $anterior, $r->estado, ['observaciones' => $r->observaciones, 'referencias' => $r->referencias, 'error' => $error], $actorId);
        $this->auditoria->registrar('sincronizacion.operacion.'.$r->estado->value, $op, null, null, [
            'tipo' => $op->tipo, 'uuid_cliente' => $op->uuid_cliente, 'codigos' => array_column($r->observaciones, 'codigo'),
        ]);

        if ($r->estado === EstadoOperacionOffline::EnRevision) {
            $this->alertarRevision($op);
        } else {
            $this->outbox->registrar(self::EVENTO_APLICADA, 'operacion_offline', $op->id, [
                'version' => 1,
                'operacion_uuid' => $op->uuid,
                'uuid_cliente' => $op->uuid_cliente,
                'tipo' => $op->tipo,
                'estado' => $op->estado->value,
                'gestor_uuid' => (string) DB::table('users')->where('id', $op->usuario_id)->value('uuid'),
                'referencias' => (object) $r->referencias,
                'capturado_en' => $op->capturado_en->toIso8601String(),
            ]);
        }
    }

    private function registrarFalloTecnico(int $id, Throwable $e): void
    {
        try {
            DB::transaction(function () use ($id, $e): void {
                $op = OperacionOffline::query()->whereKey($id)->lockForUpdate()->first();
                if ($op === null || $op->estado !== EstadoOperacionOffline::Recibida) {
                    return;
                }

                $intentos = $op->intentos + 1;
                $error = mb_substr(class_basename($e).': '.$e->getMessage(), 0, 450);
                $maximo = $this->config->entero($op->empresa_id, 'sincronizacion.operacion.max_intentos');

                if ($intentos >= $maximo) {
                    $this->registrarResultado($op, ResultadoAplicacionOffline::enRevision('fallo_tecnico_reiterado', "No se pudo aplicar tras {$intentos} intentos técnicos."), $error);

                    return;
                }

                $op->forceFill(['intentos' => $intentos, 'ultimo_error' => $error])->save();
                $this->intento($op, 'error', EstadoOperacionOffline::Recibida, EstadoOperacionOffline::Recibida, ['error' => $error], null);
            });
        } catch (Throwable $otro) {
            // La BD no está disponible: la operación sigue persistida como `recibida` y se reintentará.
            report($otro);
        }
    }

    public function alertarRevision(OperacionOffline $op): void
    {
        $this->outbox->registrar(self::EVENTO_EN_REVISION, 'operacion_offline', $op->id, [
            'version' => 1,
            'operacion_uuid' => $op->uuid,
            'uuid_cliente' => $op->uuid_cliente,
            'tipo' => $op->tipo,
            'estado' => $op->estado->value,
            'gestor_uuid' => (string) DB::table('users')->where('id', $op->usuario_id)->value('uuid'),
            'sucursal_uuid' => $op->sucursal_id === null ? null : (string) DB::table('sucursales')->where('id', $op->sucursal_id)->value('uuid'),
            'observaciones' => $op->observaciones,
            'destinatarios' => ['supervisores' => $this->destinatarios->supervisores($op->empresa_id, $op->sucursal_id, $op->usuario_id)],
            'capturado_en' => $op->capturado_en->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $detalle
     */
    public function intento(OperacionOffline $op, string $resultado, EstadoOperacionOffline $anterior, EstadoOperacionOffline $nuevo, array $detalle, ?int $actorId): void
    {
        DB::table('intentos_operacion_offline')->insert([
            'empresa_id' => $op->empresa_id,
            'operacion_offline_id' => $op->id,
            'numero' => $op->intentos,
            'resultado' => $resultado,
            'estado_anterior' => $anterior->value,
            'estado_nuevo' => $nuevo->value,
            'detalle' => json_encode($detalle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'actor_id' => $actorId,
            'ocurrido_en' => CarbonImmutable::now(),
        ]);
    }

    /**
     * En la cola no hay usuario autenticado: se fija el gestor de la operación (auditoría, Autorizador) y el team
     * de permisos de su empresa.
     *
     * @param  callable(): void  $bloque
     */
    private function comoUsuario(OperacionOffline $op, callable $bloque): void
    {
        setPermissionsTeamId($op->empresa_id);

        if (Auth::check()) {
            $bloque();

            return;
        }

        $usuario = User::query()->find($op->usuario_id);
        if ($usuario !== null) {
            Auth::setUser($usuario);
        }

        try {
            $bloque();
        } finally {
            if ($usuario !== null) {
                Auth::forgetUser();
            }
        }
    }
}
