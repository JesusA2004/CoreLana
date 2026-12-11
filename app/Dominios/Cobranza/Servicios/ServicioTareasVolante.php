<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\EstadoTarea;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\AsignacionTareaCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Creditos\Modelos\AsignacionCartera;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas temporales del gestor volante (las asigna el gerente: "el gerente le asigna qué cobrar").
 *
 *  - Autorización: Autorizador::verificarAprobacion(gerente, volante, cobranza.tarea.asignar, sucursal del
 *    crédito): permiso + ámbito + segregación (nadie se asigna cuentas a sí mismo).
 *  - Cada tarea se refleja en asignaciones_cartera (Créditos) con rol volante_temporal (vigente_desde = desde,
 *    cobertura_id), que se cierra al revocar o vencer; la vigencia exacta vive en esta tabla.
 *  - Créditos bloqueados por id ascendente (orden de bloqueo de Créditos).
 */
final class ServicioTareasVolante
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  list<int>  $creditoIds
     * @return list<AsignacionTareaCobranza>
     */
    public function asignar(User $gerente, User $volante, array $creditoIds, CarbonImmutable $desde, CarbonImmutable $hasta, ?CoberturaRuta $cobertura, string $motivo): array
    {
        if (! $hasta->greaterThan($desde)) {
            throw new ErrorCobranza('vigencia_invalida', 'La vigencia debe terminar después de comenzar.', ['hasta' => ['Debe ser posterior a desde.']]);
        }
        if ($cobertura !== null && ($cobertura->gestor_volante_id !== $volante->id || $cobertura->autorizada_por === null
            || ! in_array($cobertura->estado, [EstadoCobertura::Programada, EstadoCobertura::Activa], true))) {
            throw new ErrorCobranza('cobertura_invalida', 'La cobertura no está autorizada y vigente para ese volante.', null, 409);
        }
        sort($creditoIds);
        $creditoIds = array_values(array_unique($creditoIds));

        /** @var list<Credito> $creditos */
        $creditos = Credito::query()->whereIn('id', $creditoIds)->orderBy('id')->get()->all();
        foreach ($creditos as $credito) {
            $this->autorizador->verificarAprobacion($gerente, $volante->id, Permisos::TAREA_ASIGNAR, $credito->ambito());
        }

        return DB::transaction(function () use ($gerente, $volante, $creditos, $desde, $hasta, $cobertura, $motivo): array {
            $tareas = [];
            foreach ($creditos as $c) {
                /** @var Credito $credito */
                $credito = Credito::query()->whereKey($c->id)->lockForUpdate()->firstOrFail();
                if (! in_array($credito->estado, [EstadoCredito::Vigente, EstadoCredito::Vencido], true)) {
                    throw new ErrorCobranza('credito_no_activo', "El crédito {$credito->numero_contrato} no está activo.", null, 409);
                }
                /** @var AsignacionTareaCobranza|null $previa */
                $previa = AsignacionTareaCobranza::query()->where('credito_id', $credito->id)->where('volante_id', $volante->id)
                    ->where('estado', EstadoTarea::Vigente->value)->lockForUpdate()->first();
                if ($previa !== null) {
                    $this->terminar($previa, EstadoTarea::Revocada, $gerente->id, 'Reemplazada por una asignación nueva');
                }

                $reflejo = AsignacionCartera::query()->create([
                    'credito_id' => $credito->id,
                    'usuario_id' => $volante->id,
                    'ruta_id' => $credito->ruta_id,
                    'rol' => RolAsignacionCartera::VolanteTemporal,
                    'vigente_desde' => $desde,
                    'motivo' => mb_substr('Tarea de cobranza: '.$motivo, 0, 500),
                    'cobertura_id' => $cobertura?->id,
                    'asignado_por' => $gerente->id,
                ]);

                $tarea = new AsignacionTareaCobranza;
                $tarea->forceFill([
                    'credito_id' => $credito->id,
                    'volante_id' => $volante->id,
                    'cobertura_id' => $cobertura?->id,
                    'asignacion_cartera_id' => $reflejo->id,
                    'desde' => $desde,
                    'hasta' => $hasta,
                    'estado' => EstadoTarea::Vigente,
                    'motivo' => mb_substr($motivo, 0, 500),
                    'asignada_por' => $gerente->id,
                ])->save();

                $this->auditoria->registrar('cobranza.tarea.asignada', $tarea, null, [
                    'credito_uuid' => $credito->uuid, 'volante_uuid' => $volante->uuid, 'desde' => $desde->toIso8601String(), 'hasta' => $hasta->toIso8601String(),
                ]);
                $this->outbox->registrar('cobranza.tarea_asignada', 'asignacion_tarea_cobranza', $tarea->id, [
                    'version' => 1, 'tarea_uuid' => $tarea->uuid, 'credito_uuid' => $credito->uuid, 'volante_uuid' => $volante->uuid,
                    'asignada_por_uuid' => $gerente->uuid, 'cobertura_uuid' => $cobertura?->uuid,
                    'desde' => $desde->toIso8601String(), 'hasta' => $hasta->toIso8601String(),
                ]);
                $tareas[] = $tarea;
            }

            return $tareas;
        });
    }

    public function revocar(AsignacionTareaCobranza $tarea, User $usuario, string $motivo): AsignacionTareaCobranza
    {
        return DB::transaction(function () use ($tarea, $usuario, $motivo): AsignacionTareaCobranza {
            DB::table('creditos')->where('id', $tarea->credito_id)->lockForUpdate()->value('id');
            /** @var AsignacionTareaCobranza $t */
            $t = AsignacionTareaCobranza::query()->whereKey($tarea->id)->lockForUpdate()->firstOrFail();
            if ($t->estado !== EstadoTarea::Vigente) {
                throw ErrorCobranza::estadoInvalido('La tarea', $t->estado->value, 'revocación');
            }
            $this->terminar($t, EstadoTarea::Revocada, $usuario->id, $motivo);

            return $t;
        });
    }

    /** Vence las tareas cuya vigencia terminó o cuya cobertura ya no está vigente. */
    public function vencer(?CarbonImmutable $instante = null): int
    {
        $instante ??= CarbonImmutable::now();
        $ids = DB::table('asignaciones_tarea_cobranza as t')->leftJoin('coberturas_ruta as cb', 'cb.id', '=', 't.cobertura_id')
            ->where('t.estado', EstadoTarea::Vigente->value)
            ->where(fn ($q) => $q->where('t.hasta', '<=', $instante)
                ->orWhere(fn ($w) => $w->whereNotNull('t.cobertura_id')->where(fn ($x) => $x->whereNotIn('cb.estado', [EstadoCobertura::Programada->value, EstadoCobertura::Activa->value])
                    ->orWhere('cb.hasta', '<=', $instante))))
            ->orderBy('t.id')->pluck('t.id');
        $total = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$total): void {
                /** @var AsignacionTareaCobranza|null $t */
                $t = AsignacionTareaCobranza::query()->whereKey($id)->lockForUpdate()->first();
                if ($t !== null && $t->estado === EstadoTarea::Vigente) {
                    $this->terminar($t, EstadoTarea::Vencida, null, 'Vigencia terminada');
                    $total++;
                }
            });
        }

        return $total;
    }

    private function terminar(AsignacionTareaCobranza $t, EstadoTarea $estado, ?int $usuarioId, string $motivo): void
    {
        $ahora = Carbon::now();
        $t->forceFill($estado === EstadoTarea::Revocada
            ? ['estado' => $estado, 'revocada_por' => $usuarioId, 'revocada_en' => $ahora]
            : ['estado' => $estado])->save();

        if ($t->asignacion_cartera_id !== null) {
            /** @var AsignacionCartera|null $reflejo */
            $reflejo = AsignacionCartera::query()->whereKey($t->asignacion_cartera_id)->whereNull('vigente_hasta')->first();
            if ($reflejo !== null) {
                $fin = $estado === EstadoTarea::Vencida && $t->hasta->lessThan($ahora) ? $t->hasta : $ahora;
                $reflejo->forceFill(['vigente_hasta' => $fin->greaterThan($reflejo->vigente_desde) ? $fin : $reflejo->vigente_desde])->save();
            }
        }
        $this->auditoria->registrar('cobranza.tarea.'.($estado === EstadoTarea::Revocada ? 'revocada' : 'vencida'), $t, ['estado' => 'vigente'], ['estado' => $estado->value], ['motivo' => $motivo]);
        $this->outbox->registrar('cobranza.tarea_terminada', 'asignacion_tarea_cobranza', $t->id, [
            'version' => 1, 'tarea_uuid' => $t->uuid, 'estado' => $estado->value, 'motivo' => $motivo,
        ]);
    }
}
