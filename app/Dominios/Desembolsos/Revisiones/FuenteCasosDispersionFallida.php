<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Revisiones;

use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — solicitudes de desembolso con la dispersión FALLIDA (rechazo del banco o confirmación
 * manual negativa). Acciones = las del dueño: `reintentar` (ServicioDispersion::reintentar, permiso
 * desembolsos.desembolso.reintentar) y `cancelar` (ServicioSolicitudesDesembolso::cancelar, permiso
 * desembolsos.solicitud.cancelar; opcionalmente cancela también el crédito). Ambos verifican su permiso.
 */
final class FuenteCasosDispersionFallida implements FuenteCasosRevision
{
    public const TIPO = 'desembolsos.dispersion_fallida';

    public function __construct(
        private readonly ServicioDispersion $dispersion,
        private readonly ServicioSolicitudesDesembolso $solicitudes,
    ) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Desembolsos con dispersión fallida pendientes de reintento o cancelación';
    }

    public function slaHorasPorOmision(): int
    {
        return 8;
    }

    public function eventos(): array
    {
        return ['desembolsos.solicitud_fallida', 'desembolsos.solicitud_reintentada', 'desembolsos.solicitud_cancelada', 'desembolsos.solicitud_pendiente'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['solicitud_desembolso_uuid'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = SolicitudDesembolso::query()->where('estado', EstadoSolicitudDesembolso::Fallida->value);
        $filtro->aplicar($consulta, 'sucursal_id', null, 'updated_at', 'neto_a_entregar');

        foreach ($consulta->lazyById(200, 'id') as $s) {
            yield $this->foto($s);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $s = SolicitudDesembolso::query()->where('uuid', $fuenteUuid)->first();

        return $s === null ? null : $this->foto($s);
    }

    public function detalle(string $fuenteUuid): array
    {
        $s = SolicitudDesembolso::query()->where('uuid', $fuenteUuid)->first();
        if ($s === null) {
            return [];
        }
        $intento = DB::table('intentos_desembolso')->where('solicitud_desembolso_id', $s->id)->orderByDesc('numero')->first(['uuid', 'numero', 'estado', 'canal']);

        return [
            'solicitud_desembolso_uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado' => $s->estado->value,
            'metodo' => $s->metodo->value,
            'neto_a_entregar' => (string) $s->neto_a_entregar,
            'credito_uuid' => (string) DB::table('creditos')->where('id', $s->credito_id)->value('uuid'),
            'clabe_ultimos4' => $s->beneficiario_clabe_ultimos4,
            'ultimo_intento' => $intento === null ? null : ['uuid' => (string) $intento->uuid, 'numero' => (int) $intento->numero, 'estado' => (string) $intento->estado, 'canal' => (string) $intento->canal],
            'observaciones' => $s->observaciones,
            'enlaces' => ['solicitud' => '/api/v1/desembolsos/solicitudes/'.$s->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [
            new AccionCaso('reintentar', 'Habilitar un nuevo envío de la dispersión', ['motivo' => ['nullable', 'string', 'max:500']], true, Permisos::REINTENTAR),
            new AccionCaso('cancelar', 'Cancelar la solicitud de desembolso', ['motivo' => ['required', 'string', 'min:5', 'max:500'], 'cancelar_credito' => ['sometimes', 'boolean']], true, Permisos::SOLICITUD_CANCELAR),
        ];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var SolicitudDesembolso $s */
        $s = SolicitudDesembolso::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        $s = $accion === 'reintentar'
            ? $this->dispersion->reintentar($s, $usuario, isset($datos['motivo']) ? (string) $datos['motivo'] : null)
            : $this->solicitudes->cancelar($s, $usuario, (string) $datos['motivo'], (bool) ($datos['cancelar_credito'] ?? false));

        return new ResultadoResolucion($s->estado->value, [], ['solicitud_desembolso_uuid' => $s->uuid]);
    }

    private function foto(SolicitudDesembolso $s): CasoFuente
    {
        $falla = DB::table('historial_estado_solicitud_desembolso')->where('solicitud_desembolso_id', $s->id)
            ->where('estado_nuevo', EstadoSolicitudDesembolso::Fallida->value)->orderByDesc('id')->first(['usuario_id', 'created_at']);
        $ultimoOperador = $falla?->usuario_id;

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $s->uuid,
            pendiente: $s->estado === EstadoSolicitudDesembolso::Fallida,
            sucursalId: $s->sucursal_id,
            rutaId: null,
            monto: $s->neto_a_entregar,
            generadoPor: null,
            ocurridoEn: $falla !== null ? CarbonImmutable::parse((string) $falla->created_at) : CarbonImmutable::instance($s->updated_at ?? CarbonImmutable::now()),
            motivo: 'dispersion_fallida',
            resumen: 'Desembolso '.$s->folio.' por '.$s->neto_a_entregar.' con dispersión fallida',
            prioridad: 1,
            involucrados: $ultimoOperador === null ? [] : [(int) $ultimoOperador],
            referencias: ['solicitud_folio' => $s->folio],
        );
    }
}
