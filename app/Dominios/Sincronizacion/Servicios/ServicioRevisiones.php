<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Excepciones\ErrorSincronizacion;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Panel del supervisor: operaciones en revisión, resolución auditada y estadísticas.
 *
 *  - resolver: en_revision → resuelta (motivo obligatorio; la operación se atendió por otra vía o se descarta su
 *    efecto con justificación; el registro nunca se borra).
 *  - reprocesar: en_revision → recibida y se aplica de nuevo (datos corregidos en el core o manejador ya
 *    disponible). Si vuelve a fallar, regresa a en_revision.
 */
final class ServicioRevisiones
{
    public const EVENTO_RESUELTA = 'sincronizacion.revision_resuelta';

    public function __construct(
        private readonly AplicadorOperaciones $aplicador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * Filtra por el alcance organizacional del usuario (operaciones sin sucursal: solo alcance total).
     *
     * @param  Builder<OperacionOffline>  $consulta
     */
    public static function filtrarAlcance(Builder $consulta, AlcanceUsuario $alcance): void
    {
        if ($alcance->total) {
            return;
        }

        $consulta->where(function (Builder $q) use ($alcance): void {
            $q->whereRaw('1 = 0');
            if ($alcance->sucursales !== []) {
                $q->orWhereIn('sucursal_id', $alcance->sucursales);
            }
            if ($alcance->regiones !== [] || $alcance->zonas !== []) {
                $q->orWhereIn('sucursal_id', function ($s) use ($alcance): void {
                    $s->select('id')->from('sucursales')->where(function ($w) use ($alcance): void {
                        $w->whereIn('region_id', $alcance->regiones === [] ? [0] : $alcance->regiones)
                            ->orWhereIn('zona_id', $alcance->zonas === [] ? [0] : $alcance->zonas);
                    });
                });
            }
            if ($alcance->nodos !== []) {
                $q->orWhereIn('sucursal_id', fn ($s) => $s->select('sucursal_id')->from('nodos_operativos')->whereIn('id', $alcance->nodos));
            }
        });
    }

    public function resolver(OperacionOffline $operacion, User $actor, string $accion, string $motivo): OperacionOffline
    {
        $reprocesar = DB::transaction(function () use ($operacion, $actor, $accion, $motivo): bool {
            $op = OperacionOffline::query()->whereKey($operacion->id)->lockForUpdate()->firstOrFail();

            if ($op->estado !== EstadoOperacionOffline::EnRevision) {
                throw new ErrorSincronizacion('no_en_revision', 'La operación no está en revisión.', 409, ['estado' => $op->estado->value]);
            }

            $ahora = CarbonImmutable::now();

            if ($accion === 'reprocesar') {
                $op->forceFill(['estado' => EstadoOperacionOffline::Recibida])->save();
                $this->aplicador->intento($op, 'reprocesar', EstadoOperacionOffline::EnRevision, EstadoOperacionOffline::Recibida, ['motivo' => $motivo], $actor->id);
                $this->auditoria->registrar('sincronizacion.revision.reprocesada', $op, ['estado' => 'en_revision'], ['estado' => 'recibida'], ['motivo' => $motivo]);

                return true;
            }

            $op->forceFill([
                'estado' => EstadoOperacionOffline::Resuelta,
                'resuelto_por' => $actor->id,
                'resuelto_en' => $ahora,
                'motivo_resolucion' => $motivo,
            ])->save();
            $this->aplicador->intento($op, 'resuelta', EstadoOperacionOffline::EnRevision, EstadoOperacionOffline::Resuelta, ['motivo' => $motivo], $actor->id);
            $this->auditoria->registrar('sincronizacion.revision.resuelta', $op, ['estado' => 'en_revision'], ['estado' => 'resuelta'], ['motivo' => $motivo]);
            $this->outbox->registrar(self::EVENTO_RESUELTA, 'operacion_offline', $op->id, [
                'version' => 1,
                'operacion_uuid' => $op->uuid,
                'uuid_cliente' => $op->uuid_cliente,
                'tipo' => $op->tipo,
                'resuelta_por_uuid' => $actor->uuid,
                'gestor_uuid' => (string) DB::table('users')->where('id', $op->usuario_id)->value('uuid'),
            ]);

            return false;
        });

        if ($reprocesar) {
            $this->aplicador->aplicar($operacion->id);
        }

        return $operacion->refresh();
    }

    /**
     * Conteos por gestor y día de captura (zona horaria de la empresa).
     *
     * @return list<array<string, mixed>>
     */
    public function estadisticas(AlcanceUsuario $alcance, CarbonImmutable $desde, CarbonImmutable $hasta, ?int $usuarioId, string $zona): array
    {
        $consulta = OperacionOffline::query()
            ->where('capturado_en', '>=', $desde)
            ->where('capturado_en', '<', $hasta);
        self::filtrarAlcance($consulta, $alcance);

        if ($usuarioId !== null) {
            $consulta->where('usuario_id', $usuarioId);
        }

        $filas = $consulta->toBase()
            ->join('users as u', 'u.id', '=', 'operaciones_offline.usuario_id')
            ->groupBy('u.uuid', DB::raw('dia'))
            ->orderBy('dia')->orderBy('u.uuid')
            ->selectRaw("u.uuid AS gestor_uuid, (operaciones_offline.capturado_en AT TIME ZONE ?)::date AS dia, count(*) AS total,
                count(*) FILTER (WHERE estado = 'recibida') AS recibidas,
                count(*) FILTER (WHERE estado = 'aplicada') AS aplicadas,
                count(*) FILTER (WHERE estado = 'aplicada_con_observacion') AS con_observacion,
                count(*) FILTER (WHERE estado = 'en_revision') AS en_revision,
                count(*) FILTER (WHERE estado = 'resuelta') AS resueltas,
                COALESCE(round(avg(EXTRACT(EPOCH FROM (recibido_en - capturado_en)))), 0) AS latencia_promedio_segundos", [$zona])
            ->get();

        return array_values($filas->map(fn ($f) => [
            'gestor_uuid' => (string) $f->gestor_uuid,
            'dia' => (string) $f->dia,
            'total' => (int) $f->total,
            'recibidas' => (int) $f->recibidas,
            'aplicadas' => (int) $f->aplicadas,
            'con_observacion' => (int) $f->con_observacion,
            'en_revision' => (int) $f->en_revision,
            'resueltas' => (int) $f->resueltas,
            'latencia_promedio_segundos' => (int) $f->latencia_promedio_segundos,
        ])->all());
    }
}
