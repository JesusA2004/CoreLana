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
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — sesiones de caja que quedaron vivas al dar de baja a su operador (ADR 0006).
 * Se atienden con el flujo normal de Caja: el gerente (caja.sesion.operar_otras) cuenta el efectivo, lo
 * entrega a la coordinadora y cierra la sesión; el caso se cierra solo cuando la sesión se cierra.
 */
final class FuenteCasosSesionPorBaja implements FuenteCasosRevision
{
    public const TIPO = 'caja.sesion_por_baja';

    public function __construct(private readonly ServicioCaja $caja) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Sesiones de caja abiertas de personas dadas de baja: contar, entregar a la coordinadora y cerrar';
    }

    public function slaHorasPorOmision(): int
    {
        return 24;
    }

    public function eventos(): array
    {
        return ['caja.sesion_retenida_por_baja', 'caja.sesion_cerrada'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['sesion'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = $this->retenidas();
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
        $s = SesionCaja::query()->where('uuid', $fuenteUuid)->first();

        return $s === null ? null : $this->foto($s);
    }

    public function detalle(string $fuenteUuid): array
    {
        $s = SesionCaja::query()->where('uuid', $fuenteUuid)->first();
        if ($s === null) {
            return [];
        }
        $caja = Caja::query()->find($s->caja_id, ['uuid', 'codigo']);

        return [
            'sesion_uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado' => $s->estado->value,
            'caja_uuid' => $caja?->uuid,
            'caja_codigo' => $caja?->codigo,
            'operador_uuid' => (string) DB::table('users')->where('id', $s->usuario_id)->value('uuid'),
            'efectivo' => (string) $this->caja->saldoEfectivo($s),
            'abierta_en' => $s->abierta_en->toIso8601String(),
            'enlaces' => ['sesion' => '/api/v1/caja/sesiones/'.$s->uuid, 'cerrar' => '/api/v1/caja/sesiones/'.$s->uuid.'/cerrar'],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        throw new ErrorRevision('accion_no_disponible', 'Esta sesión se regulariza en Caja: cuenta el efectivo, entrégalo a la coordinadora y cierra la sesión.');
    }

    /**
     * Sesiones abiertas o en corte cuyo operador ya no tiene asignaciones activas en la empresa.
     *
     * @return Builder<SesionCaja>
     */
    private function retenidas(): Builder
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();

        return SesionCaja::query()->whereIn('estado', [EstadoSesionCaja::Abierta->value, EstadoSesionCaja::EnCorte->value])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'sesiones_caja.usuario_id')->where('a.empresa_id', $empresaId)->where('a.activa', true));
    }

    private function foto(SesionCaja $s): CasoFuente
    {
        $caja = Caja::query()->find($s->caja_id, ['id', 'sucursal_id', 'codigo']);
        $efectivo = $this->caja->saldoEfectivo($s);
        $pendiente = $this->retenidas()->whereKey($s->id)->exists();

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $s->uuid,
            pendiente: $pendiente,
            sucursalId: $caja?->sucursal_id,
            rutaId: null,
            monto: $efectivo->isNegative() ? $efectivo->abs() : $efectivo,
            generadoPor: $s->usuario_id,
            ocurridoEn: $s->abierta_en,
            motivo: 'operador_dado_de_baja',
            resumen: 'Sesión '.$s->folio.' (caja '.($caja->codigo ?? '').') de una persona dada de baja: '.$efectivo.' por contar y entregar',
            prioridad: 1,
            referencias: ['sesion_folio' => $s->folio, 'caja_codigo' => (string) ($caja->codigo ?? '')],
        );
    }
}
