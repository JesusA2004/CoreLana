<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Revisiones;

use App\Dominios\Desembolsos\Enums\EstadoRecepcionCampo;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Permisos as PermisosSincronizacion;
use App\Dominios\Sincronizacion\Servicios\ServicioRevisiones;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — entregas de desembolso en campo EN REVISIÓN (solicitud inexistente, monto distinto
 * del neto, ya ejecutada por otro canal, persona bloqueada…). Lo entregado en campo ya ocurrió (ADR 0006).
 *
 * Desembolsos hoy NO expone un método para reintentar o cerrar una recepción en revisión
 * (ServicioDesembolsoCampo devuelve la recepción tal cual si no está `recibida`). Por eso la única acción
 * delegable es `cerrar_operacion`: resuelve con motivo la operación offline de la entrega en Sincronización
 * (ServicioRevisiones::resolver, permiso sincronizacion.revision.resolver con segregación). El caso queda
 * atendido cuando esa operación ya no está en revisión. Pendiente en Desembolsos: resolverRecepcionCampo().
 */
final class FuenteCasosEntregaCampo implements FuenteCasosRevision
{
    public const TIPO = 'desembolsos.entrega_campo_en_revision';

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
        return 'Entregas de desembolso en campo que quedaron en revisión';
    }

    public function slaHorasPorOmision(): int
    {
        return 4;
    }

    public function eventos(): array
    {
        return ['desembolsos.entrega_campo_en_revision', ServicioRevisiones::EVENTO_RESUELTA];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['recepcion_uuid'] ?? null;
        if (is_string($uuid)) {
            return $uuid;
        }
        $operacion = $evento->carga['operacion_uuid'] ?? null;

        return is_string($operacion) && ($evento->carga['tipo'] ?? null) === 'desembolso_efectivo'
            ? RecepcionDesembolsoCampo::query()->where('uuid_operacion', $operacion)->value('uuid')
            : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = RecepcionDesembolsoCampo::query()->where('estado', EstadoRecepcionCampo::EnRevision->value)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('operaciones_offline as o')
                ->whereColumn('o.empresa_id', 'recepciones_desembolso_campo.empresa_id')
                ->whereColumn('o.uuid', 'recepciones_desembolso_campo.uuid_operacion')
                ->where('o.estado', EstadoOperacionOffline::Resuelta->value));
        if ($filtro->sucursales !== null) {
            $consulta->whereIn('solicitud_desembolso_id', SolicitudDesembolso::query()->whereIn('sucursal_id', $filtro->sucursales === [] ? [0] : $filtro->sucursales)->select('id'));
        }
        $filtro->aplicar($consulta, null, 'ruta_id', 'created_at', 'monto_entregado');

        foreach ($consulta->lazyById(200, 'id') as $r) {
            yield $this->foto($r);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $r = RecepcionDesembolsoCampo::query()->where('uuid', $fuenteUuid)->first();

        return $r === null ? null : $this->foto($r);
    }

    public function detalle(string $fuenteUuid): array
    {
        $r = RecepcionDesembolsoCampo::query()->where('uuid', $fuenteUuid)->first();
        if ($r === null) {
            return [];
        }

        return [
            'recepcion_uuid' => $r->uuid,
            'estado' => $r->estado->value,
            'operacion_offline_uuid' => $r->uuid_operacion,
            'solicitud_desembolso_uuid' => $r->solicitud_desembolso_uuid,
            'gestor_uuid' => (string) DB::table('users')->where('id', $r->gestor_usuario_id)->value('uuid'),
            'fecha_entrega' => $r->fecha_entrega->toDateString(),
            'monto_entregado' => (string) $r->monto_entregado,
            'neto_autorizado' => $r->solicitud_desembolso_id === null ? null : (string) SolicitudDesembolso::query()->whereKey($r->solicitud_desembolso_id)->value('neto_a_entregar'),
            'observaciones' => $r->observaciones,
            'enlaces' => ['solicitud' => '/api/v1/desembolsos/solicitudes/'.$r->solicitud_desembolso_uuid, 'operacion' => '/api/v1/sincronizacion/revisiones/'.$r->uuid_operacion],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [new AccionCaso('cerrar_operacion', 'Cerrar la entrega como atendida por otra vía (con motivo)', ['motivo' => ['required', 'string', 'min:5', 'max:1000']], true, PermisosSincronizacion::REVISION_RESOLVER)];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var RecepcionDesembolsoCampo $r */
        $r = RecepcionDesembolsoCampo::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        /** @var OperacionOffline|null $op */
        $op = OperacionOffline::query()->where('uuid', $r->uuid_operacion)->first();
        if ($op === null || $op->estado !== EstadoOperacionOffline::EnRevision) {
            return new ResultadoResolucion($r->estado->value, [['codigo' => 'operacion_no_en_revision', 'mensaje' => 'La operación offline de la entrega no está en revisión.']]);
        }
        $this->autorizador->verificarAprobacion($usuario, $op->usuario_id, PermisosSincronizacion::REVISION_RESOLVER, new AmbitoOperacion($op->empresa_id, sucursalId: $op->sucursal_id));
        $op = $this->revisiones->resolver($op, $usuario, 'resolver', (string) $datos['motivo']);

        return new ResultadoResolucion($r->estado->value, [], ['recepcion_uuid' => $r->uuid, 'operacion_estado' => $op->estado->value]);
    }

    private function foto(RecepcionDesembolsoCampo $r): CasoFuente
    {
        $sucursal = $r->solicitud_desembolso_id === null ? null : SolicitudDesembolso::query()->whereKey($r->solicitud_desembolso_id)->value('sucursal_id');
        $opResuelta = DB::table('operaciones_offline')->where('uuid', $r->uuid_operacion)->where('estado', EstadoOperacionOffline::Resuelta->value)->exists();
        $obs = $r->observaciones;
        $motivo = $obs === [] ? 'en_revision' : (string) ($obs[array_key_last($obs)]['codigo'] ?? 'en_revision');

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $r->uuid,
            pendiente: $r->estado === EstadoRecepcionCampo::EnRevision && ! $opResuelta,
            sucursalId: $sucursal === null ? null : (int) $sucursal,
            rutaId: $r->ruta_id,
            monto: $r->monto_entregado,
            generadoPor: $r->gestor_usuario_id,
            ocurridoEn: $r->created_at ?? $r->fecha_entrega,
            motivo: $motivo,
            resumen: 'Entrega de desembolso en campo por '.$r->monto_entregado.' en revisión: '.$motivo,
            prioridad: 1,
            referencias: ['operacion_offline_uuid' => $r->uuid_operacion, 'solicitud_desembolso_uuid' => $r->solicitud_desembolso_uuid],
        );
    }
}
