<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * BAJA de un usuario en la empresa en contexto (manual en Seguridad o por el evento
 * personas.colaborador_dado_de_baja, que también cubre las bajas del conector People).
 *
 * En UNA transacción:
 *  1. Finaliza sus asignaciones organizacionales en la empresa, retira sus roles spatie de la empresa
 *     y revoca delegaciones vigentes (como delegante o delegado).
 *  2. Revoca sus tokens de la empresa y TODAS sus sesiones web (y rota remember_token).
 *  3. Desactiva sus tokens push (ServicioDispositivosPush de Comunicaciones).
 *  4. Si ya no conserva acceso a ninguna empresa (o es cliente de la app), BAJA TOTAL: queda
 *     bloqueado y dado de baja en la plataforma, se revocan todos sus tokens y se le niega el
 *     inicio de sesión (Fortify, guard Sanctum y EstablecerContextoEmpresa fallan cerrado).
 *  5. Audita y emite seguridad.usuario_dado_de_baja (Caja, Rutas y Créditos reaccionan; ver
 *     docs/seguridad.md para la carga).
 *
 * Idempotente: si el usuario ya no tiene asignaciones activas en la empresa (y, de ser cliente,
 * ya está dado de baja) no hace nada ni emite eventos.
 */
final class DarDeBajaUsuario
{
    public const EVENTO = 'seguridad.usuario_dado_de_baja';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ServicioSesiones $sesiones,
        private readonly ServicioTitulares $titulares,
        private readonly AccesoEmpresas $acceso,
        private readonly ServicioDispositivosPush $push,
    ) {}

    /**
     * @return array{ya_estaba: bool, baja_total: bool, asignaciones_finalizadas: int, tokens_revocados: int, sesiones_web_eliminadas: int, push_desactivados: int}
     */
    public function ejecutar(User $usuario, string $motivo, ?User $actor = null, string $origen = 'manual', ?string $eventoOrigen = null): array
    {
        $empresaId = $this->contexto->idRequerido();
        $motivo = mb_substr(trim($motivo) === '' ? 'Baja' : trim($motivo), 0, 300);

        if ($actor !== null) {
            if ($actor->id === $usuario->id) {
                throw new AutorizacionDenegada('segregacion_funciones', 'Un usuario no puede darse de baja a sí mismo.');
            }

            $this->titulares->verificar($actor, $usuario, 'seguridad.usuario.dar_de_baja', incluirHistoricas: false);
            $this->titulares->protegerUltimoAdministrador($usuario->id, $empresaId);
        }

        return DB::transaction(function () use ($usuario, $motivo, $actor, $origen, $eventoOrigen, $empresaId): array {
            /** @var object{tipo_usuario: string|null, empresa_id: int|null, dado_de_baja_en: string|null} $fila */
            $fila = DB::table('users')->where('id', $usuario->id)->lockForUpdate()->first(['tipo_usuario', 'empresa_id', 'dado_de_baja_en']);
            $esCliente = ($fila->tipo_usuario ?? 'interno') === 'cliente' && (int) $fila->empresa_id === $empresaId;

            $asignaciones = DB::table('asignaciones_organizacionales')->where('empresa_id', $empresaId)->where('usuario_id', $usuario->id)
                ->where('activa', true)->lockForUpdate()->get(['id', 'caja_id', 'sucursal_id', 'nodo_operativo_id']);

            if ($asignaciones->isEmpty() && (! $esCliente || $fila->dado_de_baja_en !== null)) {
                return ['ya_estaba' => true, 'baja_total' => $fila->dado_de_baja_en !== null, 'asignaciones_finalizadas' => 0,
                    'tokens_revocados' => 0, 'sesiones_web_eliminadas' => 0, 'push_desactivados' => 0];
            }

            $actorId = $actor?->id;
            DB::table('asignaciones_organizacionales')->whereIn('id', $asignaciones->pluck('id'))
                ->update(['activa' => false, 'revocada_en' => now(), 'revocada_por' => $actorId, 'updated_at' => now()]);
            DB::table('model_has_roles')->where('model_type', $usuario->getMorphClass())->where('model_id', $usuario->id)->where('empresa_id', $empresaId)->delete();
            DB::table('delegaciones')->where('empresa_id', $empresaId)->whereNull('revocada_en')->where('vigente_hasta', '>', now())
                ->where(fn ($q) => $q->where('delegante_id', $usuario->id)->orWhere('delegado_id', $usuario->id))
                ->update(['revocada_en' => now(), 'revocada_por' => $actorId, 'updated_at' => now()]);

            $bajaTotal = $esCliente || $this->acceso->empresas($usuario)->isEmpty();

            $revocado = $this->sesiones->revocarTodo($usuario, $bajaTotal ? null : $empresaId, 'baja_usuario', $actorId);

            if ($bajaTotal) {
                DB::table('users')->where('id', $usuario->id)->update([
                    'bloqueado_en' => DB::raw('COALESCE(bloqueado_en, now())'),
                    'motivo_bloqueo' => DB::raw("COALESCE(motivo_bloqueo, 'Baja')"),
                    'dado_de_baja_en' => now(),
                    'motivo_baja' => $motivo,
                    'remember_token' => Str::random(60),
                ]);
            }

            $push = $this->desactivarPush($usuario, $bajaTotal ? null : $empresaId);

            $cajas = $asignaciones->pluck('caja_id')->filter()->map(fn ($v) => (int) $v)->values()->all();
            $resumen = [
                'ya_estaba' => false,
                'baja_total' => $bajaTotal,
                'asignaciones_finalizadas' => $asignaciones->count(),
                'tokens_revocados' => $revocado['tokens'],
                'sesiones_web_eliminadas' => $revocado['sesiones_web'],
                'push_desactivados' => $push,
            ];

            $this->auditoria->registrar('seguridad.usuario.dado_de_baja', $usuario, null, ['baja_total' => $bajaTotal], [
                'motivo' => $motivo, 'origen' => $origen, 'evento_origen' => $eventoOrigen, ...$resumen,
            ]);

            $this->outbox->registrar(self::EVENTO, 'usuario', $usuario->id, [
                'usuario_id' => $usuario->id,
                'usuario_uuid' => $usuario->uuid,
                'fecha_baja' => now()->toDateString(),
                'motivo' => $motivo,
                'origen' => $origen,
                'evento_origen_uuid' => $eventoOrigen,
                'baja_total' => $bajaTotal,
                'cajas_ids' => $cajas,
                'sucursales_ids' => $asignaciones->pluck('sucursal_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all(),
                'nodos_ids' => $asignaciones->pluck('nodo_operativo_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all(),
                'asignaciones_finalizadas' => $asignaciones->count(),
                'tokens_revocados' => $revocado['tokens'],
                'sesiones_web_eliminadas' => $revocado['sesiones_web'],
                'push_desactivados' => $push,
            ]);

            return $resumen;
        });
    }

    /** Desactiva los tokens push activos del usuario (de la empresa o de todas) vía Comunicaciones. */
    private function desactivarPush(User $usuario, ?int $empresaId): int
    {
        $empresas = DB::table('dispositivos_push')->where('usuario_id', $usuario->id)->where('activo', true)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->distinct()->pluck('empresa_id');

        $total = 0;

        foreach ($empresas as $empresa) {
            $total += $this->contexto->ejecutarEn((int) $empresa, function () use ($usuario): int {
                $registros = DispositivoPush::query()->where('usuario_id', $usuario->id)->where('activo', true)->get();
                $registros->each(fn (DispositivoPush $r) => $this->push->eliminar($usuario, $r));

                return $registros->count();
            });
        }

        return $total;
    }
}
