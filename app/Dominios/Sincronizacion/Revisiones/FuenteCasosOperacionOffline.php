<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Revisiones;

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\AplicadorOperaciones;
use App\Dominios\Sincronizacion\Servicios\ServicioRevisiones;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — operaciones offline en_revision (ADR 0006: nunca se descartan).
 *
 * Acciones = las del panel de Sincronización (ServicioRevisiones::resolver): `reprocesar` (vuelve a aplicar con
 * los datos corregidos en el core) y `resolver` (atendida por otra vía, con motivo). Permiso del dueño:
 * sincronizacion.revision.resolver con segregación (nadie resuelve sus propias operaciones).
 *
 * Para no duplicar casos, se omiten las operaciones cuyo efecto ya es un caso de otra fuente: el pago en_revision
 * (pagos.pago_en_revision) y la entrega de desembolso en_revision (desembolsos.entrega_campo_en_revision).
 */
final class FuenteCasosOperacionOffline implements FuenteCasosRevision
{
    public const TIPO = 'sincronizacion.operacion_en_revision';

    public function __construct(
        private readonly ServicioRevisiones $revisiones,
        private readonly Autorizador $autorizador,
    ) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Operaciones capturadas offline que quedaron en revisión al sincronizar';
    }

    public function slaHorasPorOmision(): int
    {
        return 8;
    }

    public function eventos(): array
    {
        return [AplicadorOperaciones::EVENTO_EN_REVISION, ServicioRevisiones::EVENTO_RESUELTA];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['operacion_uuid'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = OperacionOffline::query()->where('estado', EstadoOperacionOffline::EnRevision->value);
        self::sinCasoEnOtraFuente($consulta);
        $filtro->aplicar($consulta, 'sucursal_id', null, 'recibido_en', null);

        foreach ($consulta->lazyById(500, 'id') as $op) {
            yield $this->foto($op, true);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $op = OperacionOffline::query()->where('uuid', $fuenteUuid)->first();
        if ($op === null) {
            return null;
        }
        $consulta = OperacionOffline::query()->whereKey($op->id);
        self::sinCasoEnOtraFuente($consulta);

        return $this->foto($op, $op->estado === EstadoOperacionOffline::EnRevision && $consulta->exists());
    }

    public function detalle(string $fuenteUuid): array
    {
        $op = OperacionOffline::query()->where('uuid', $fuenteUuid)->first();
        if ($op === null) {
            return [];
        }

        return [
            'operacion_uuid' => $op->uuid,
            'uuid_cliente' => $op->uuid_cliente,
            'tipo_operacion' => $op->tipo,
            'estado' => $op->estado->value,
            'gestor_uuid' => (string) DB::table('users')->where('id', $op->usuario_id)->value('uuid'),
            'dispositivo_uuid' => (string) DB::table('dispositivos')->where('id', $op->dispositivo_id)->value('uuid'),
            'capturado_en' => $op->capturado_en->toIso8601String(),
            'recibido_en' => $op->recibido_en->toIso8601String(),
            'intentos' => $op->intentos,
            'observaciones' => $op->observaciones,
            'referencias' => (object) $op->referencias,
            'enlaces' => ['operacion' => '/api/v1/sincronizacion/revisiones/'.$op->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [
            new AccionCaso('reprocesar', 'Reprocesar la operación (datos corregidos en el core)', ['motivo' => ['required', 'string', 'min:5', 'max:1000']], true, Permisos::REVISION_RESOLVER),
            new AccionCaso('resolver', 'Marcar como atendida por otra vía (sin efecto)', ['motivo' => ['required', 'string', 'min:5', 'max:1000']], true, Permisos::REVISION_RESOLVER),
        ];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var OperacionOffline $op */
        $op = OperacionOffline::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        $this->autorizador->verificarAprobacion($usuario, $op->usuario_id, Permisos::REVISION_RESOLVER, new AmbitoOperacion($op->empresa_id, sucursalId: $op->sucursal_id));

        $op = $this->revisiones->resolver($op, $usuario, $accion, (string) $datos['motivo']);

        return new ResultadoResolucion($op->estado->value, $op->observaciones, $op->referencias);
    }

    /**
     * @param  Builder<OperacionOffline>  $consulta
     */
    private static function sinCasoEnOtraFuente(Builder $consulta): void
    {
        $consulta->whereNot(fn (Builder $q) => $q->whereRaw("referencias->>'pago_uuid' IS NOT NULL")
            ->whereExists(fn ($s) => $s->select(DB::raw(1))->from('pagos')->whereColumn('pagos.empresa_id', 'operaciones_offline.empresa_id')
                ->whereRaw("pagos.uuid::text = operaciones_offline.referencias->>'pago_uuid'")->where('pagos.estado', 'en_revision')));
        $consulta->whereNot(fn (Builder $q) => $q->whereRaw("referencias->>'recepcion_uuid' IS NOT NULL")
            ->whereExists(fn ($s) => $s->select(DB::raw(1))->from('recepciones_desembolso_campo as r')->whereColumn('r.empresa_id', 'operaciones_offline.empresa_id')
                ->whereRaw("r.uuid::text = operaciones_offline.referencias->>'recepcion_uuid'")->where('r.estado', 'en_revision')));
    }

    private function foto(OperacionOffline $op, bool $pendiente): CasoFuente
    {
        $obs = $op->observaciones;
        $motivo = $obs === [] ? 'en_revision' : (string) ($obs[array_key_last($obs)]['codigo'] ?? 'en_revision');
        $monto = $op->carga['monto'] ?? null;
        $monto = is_string($monto) && preg_match('/^\d{1,22}(\.\d{1,2})?$/', $monto) === 1 ? Decimal::monto($monto) : null;

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $op->uuid,
            pendiente: $pendiente,
            sucursalId: $op->sucursal_id,
            rutaId: null,
            monto: $monto,
            generadoPor: $op->usuario_id,
            ocurridoEn: $op->recibido_en,
            motivo: $motivo,
            resumen: 'Operación offline '.$op->tipo.' en revisión: '.$motivo,
            prioridad: in_array($op->tipo, ['pago', 'desembolso_efectivo'], true) ? 1 : 2,
            referencias: array_filter(['tipo_operacion' => $op->tipo, 'uuid_cliente' => $op->uuid_cliente] + array_map('strval', $op->referencias), fn ($v) => $v !== ''),
        );
    }
}
