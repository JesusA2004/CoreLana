<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Revisiones;

use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Revisiones\Excepciones\ErrorRevision;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — efectivo cobrado/entregado con la caja cerrada o pendiente de entrega (ADR 0006):
 * sesiones de CONTINUIDAD que siguen vivas. Es un pendiente de seguimiento: se atiende con el flujo normal de
 * Caja (contar, entregar a la coordinadora y cerrar la sesión), por eso no ofrece acciones propias; el caso se
 * cierra solo (resuelto_en_origen) cuando la sesión se cierra o cancela, o se descarta con motivo.
 */
final class FuenteCasosEfectivoContinuidad implements FuenteCasosRevision
{
    public const TIPO = 'caja.efectivo_por_aplicar';

    private const VIVAS = ['abierta', 'en_corte', 'pendiente_entrega'];

    public function __construct(private readonly ServicioCaja $caja) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Efectivo registrado en sesiones de continuidad de caja pendiente de entregar y cerrar';
    }

    public function slaHorasPorOmision(): int
    {
        return 24;
    }

    public function eventos(): array
    {
        return ['caja.sesion_continuidad_abierta', 'caja.cobro_en_continuidad', 'caja.sesion_cerrada'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['sesion'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = SesionCaja::query()->where('es_continuidad', true)->whereIn('estado', self::VIVAS);
        if ($filtro->sucursales !== null) {
            $consulta->whereIn('caja_id', Caja::query()->whereIn('sucursal_id', $filtro->sucursales === [] ? [0] : $filtro->sucursales)->select('id'));
        }
        $filtro->aplicar($consulta, null, null, 'abierta_en', null);

        foreach ($consulta->lazyById(200, 'id') as $s) {
            yield $this->foto($s);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $s = SesionCaja::query()->where('uuid', $fuenteUuid)->where('es_continuidad', true)->first();

        return $s === null ? null : $this->foto($s);
    }

    public function detalle(string $fuenteUuid): array
    {
        $s = SesionCaja::query()->where('uuid', $fuenteUuid)->first();
        if ($s === null) {
            return [];
        }
        $caja = Caja::query()->find($s->caja_id, ['uuid', 'codigo']);
        $origen = $s->sesion_origen_id === null ? null : DB::table('sesiones_caja')->where('id', $s->sesion_origen_id)->value('uuid');

        return [
            'sesion_uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado' => $s->estado->value,
            'caja_uuid' => $caja?->uuid,
            'caja_codigo' => $caja?->codigo,
            'operador_uuid' => (string) DB::table('users')->where('id', $s->usuario_id)->value('uuid'),
            'sesion_origen_uuid' => $origen,
            'efectivo' => (string) $this->caja->saldoEfectivo($s),
            'abierta_en' => $s->abierta_en->toIso8601String(),
            'fecha_operativa' => $s->fecha_operativa->toDateString(),
            'enlaces' => ['sesion' => '/api/v1/caja/sesiones/'.$s->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        throw new ErrorRevision('accion_no_disponible', 'El efectivo de continuidad se regulariza con el flujo de Caja (entrega y cierre de la sesión).');
    }

    private function foto(SesionCaja $s): CasoFuente
    {
        $caja = Caja::query()->find($s->caja_id, ['id', 'sucursal_id', 'codigo']);
        $rutaId = DB::table('rutas')->where('caja_id', $s->caja_id)->value('id');
        $efectivo = $this->caja->saldoEfectivo($s);

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $s->uuid,
            pendiente: in_array($s->estado->value, self::VIVAS, true),
            sucursalId: $caja?->sucursal_id,
            rutaId: $rutaId === null ? null : (int) $rutaId,
            monto: $efectivo->isNegative() ? $efectivo->abs() : $efectivo,
            generadoPor: $s->usuario_id,
            ocurridoEn: $s->abierta_en,
            motivo: 'sesion_continuidad_'.$s->estado->value,
            resumen: 'Efectivo en sesión de continuidad '.$s->folio.' (caja '.($caja->codigo ?? '').'): '.$efectivo.' por entregar',
            prioridad: $s->estado === EstadoSesionCaja::PendienteEntrega ? 1 : 2,
            referencias: ['sesion_folio' => $s->folio, 'caja_codigo' => (string) ($caja->codigo ?? '')],
        );
    }
}
