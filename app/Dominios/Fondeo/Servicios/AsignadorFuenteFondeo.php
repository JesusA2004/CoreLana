<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Servicios;

use App\Dominios\Fondeo\Datos\ConcentracionFuente;
use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Datos\ResultadoElegibilidad;
use App\Dominios\Fondeo\Enums\EstadoAsignacionCartera;
use App\Dominios\Fondeo\Enums\EstadoDisposicion;
use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Enums\TipoAsignacionCartera;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\AsignacionCarteraFondeo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CONTRATO PÚBLICO para Originación y Créditos:
 *
 *   $contexto = new ContextoElegibilidad(productoId: $p, sucursalId: $s, monto: '25000.00', plazoDias: 180);
 *   $fuentes  = app(AsignadorFuenteFondeo::class)->fuentesElegibles($contexto);   // ordenadas por prioridad
 *   $todas    = app(AsignadorFuenteFondeo::class)->evaluar($contexto);            // con motivos de rechazo
 *   app(AsignadorFuenteFondeo::class)->asignar($creditoId, $fuente, $contexto);   // dentro de SU transacción
 *
 * Criterios (todos deben cumplirse): fuente activa, misma moneda, producto en la lista de la fuente (lista
 * vacía = todos), sucursal en la lista (vacía = todas), monto dentro de [mínimo, máximo], plazo ≤ máximo,
 * exposición + monto ≤ límite de exposición, participación (exposición + monto) / (cartera asignada total
 * + monto) ≤ porcentaje de cartera elegible, y —si la fuente genera pasivo— al menos una línea activa y
 * vigente a la fecha.
 *
 * Exposición = Σ monto_asignado de asignaciones ACTIVAS de tipo `asignado` (instantánea al asignar; cuando
 * exista Créditos se sustituirá por el saldo vivo del crédito).
 */
final class AsignadorFuenteFondeo
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * Fuentes que admiten el crédito, ordenadas por prioridad (menor primero) y clave.
     *
     * @return list<ResultadoElegibilidad>
     */
    public function fuentesElegibles(ContextoElegibilidad $contexto): array
    {
        return array_values(array_filter($this->evaluar($contexto), fn (ResultadoElegibilidad $r) => $r->elegible));
    }

    /**
     * Evalúa todas las fuentes no cerradas contra el crédito (con motivos de rechazo).
     *
     * @return list<ResultadoElegibilidad>
     */
    public function evaluar(ContextoElegibilidad $contexto): array
    {
        $fuentes = FuenteFondeo::query()
            ->where('estado', '<>', EstadoFuenteFondeo::Cerrada->value)
            ->with(['productosElegibles', 'sucursalesElegibles'])
            ->orderBy('prioridad')->orderBy('clave')
            ->get();

        $exposiciones = $this->exposiciones();
        $total = $this->carteraAsignadaTotal();

        return array_values($fuentes->map(fn (FuenteFondeo $f) => $this->evaluarFuente($f, $contexto, $exposiciones[$f->id] ?? Decimal::monto(0), $total))->all());
    }

    /**
     * Evalúa una fuente. $exposicion / $carteraTotal se calculan si no se informan.
     */
    public function evaluarFuente(FuenteFondeo $fuente, ContextoElegibilidad $contexto, ?BigDecimal $exposicion = null, ?BigDecimal $carteraTotal = null): ResultadoElegibilidad
    {
        $exposicion ??= $this->exposicion($fuente);
        $carteraTotal ??= $this->carteraAsignadaTotal();
        $fecha = $contexto->fecha !== null ? CarbonImmutable::parse($contexto->fecha)->startOfDay() : CarbonImmutable::today();
        $motivos = [];

        if ($fuente->estado !== EstadoFuenteFondeo::Activa) {
            $motivos[] = 'estado';
        }
        if ($fuente->moneda !== $contexto->moneda) {
            $motivos[] = 'moneda';
        }
        $productos = $fuente->productosElegibles->pluck('producto_crediticio_id')->map(fn ($v) => (int) $v)->all();
        if ($productos !== [] && ($contexto->productoId === null || ! in_array($contexto->productoId, $productos, true))) {
            $motivos[] = 'producto';
        }
        $sucursales = $fuente->sucursalesElegibles->pluck('sucursal_id')->map(fn ($v) => (int) $v)->all();
        if ($sucursales !== [] && ($contexto->sucursalId === null || ! in_array($contexto->sucursalId, $sucursales, true))) {
            $motivos[] = 'sucursal';
        }
        if ($fuente->monto_minimo_credito !== null && $contexto->monto->isLessThan($fuente->monto_minimo_credito)) {
            $motivos[] = 'monto_minimo';
        }
        if ($fuente->monto_maximo_credito !== null && $contexto->monto->isGreaterThan($fuente->monto_maximo_credito)) {
            $motivos[] = 'monto_maximo';
        }
        if ($fuente->plazo_maximo_dias !== null && $contexto->plazoDias !== null && $contexto->plazoDias > $fuente->plazo_maximo_dias) {
            $motivos[] = 'plazo';
        }
        $nuevaExposicion = $exposicion->plus($contexto->monto);
        if ($fuente->limite_exposicion !== null && $nuevaExposicion->isGreaterThan($fuente->limite_exposicion)) {
            $motivos[] = 'limite_exposicion';
        }
        if ($fuente->porcentaje_cartera_elegible !== null) {
            $participacion = $nuevaExposicion->dividedBy($carteraTotal->plus($contexto->monto), Decimal::ESCALA_INTERMEDIA, RoundingMode::HalfEven);
            if ($participacion->isGreaterThan($fuente->porcentaje_cartera_elegible)) {
                $motivos[] = 'porcentaje_cartera';
            }
        }

        $lineas = LineaFondeo::query()
            ->where('fuente_fondeo_id', $fuente->id)
            ->where('estado', EstadoLineaFondeo::Activa->value)
            ->whereDate('vigente_desde', '<=', $fecha->toDateString())
            ->whereDate('vigente_hasta', '>=', $fecha->toDateString())
            ->get();
        $disponible = Decimal::monto(0);
        foreach ($lineas as $linea) {
            $disponible = $disponible->plus($linea->monto_disponible);
        }
        if ($fuente->tipo->generaPasivo() && $lineas->isEmpty()) {
            $motivos[] = 'sin_linea_vigente';
        }

        return new ResultadoElegibilidad($fuente, $motivos === [], $motivos, $disponible, $exposicion);
    }

    /**
     * Asigna (o cede en garantía) un crédito a la fuente. Debe llamarse dentro de la transacción del
     * llamador o crea la suya. Bloquea la fila de la fuente (FOR UPDATE) para que dos asignaciones
     * simultáneas no rebasen juntas sus límites de concentración.
     */
    public function asignar(
        int $creditoId,
        FuenteFondeo $fuente,
        ContextoElegibilidad $contexto,
        TipoAsignacionCartera $tipo = TipoAsignacionCartera::Asignado,
        ?LineaFondeo $linea = null,
        ?int $clienteId = null,
        ?int $usuarioId = null,
    ): AsignacionCarteraFondeo {
        return DB::transaction(function () use ($creditoId, $fuente, $contexto, $tipo, $linea, $clienteId, $usuarioId) {
            /** @var FuenteFondeo $bloqueada */
            $bloqueada = FuenteFondeo::query()->whereKey($fuente->id)->lockForUpdate()->firstOrFail();
            if ($linea !== null && $linea->fuente_fondeo_id !== $bloqueada->id) {
                throw new ErrorFondeo('linea_de_otra_fuente', 'La línea no pertenece a la fuente indicada.');
            }

            if ($tipo === TipoAsignacionCartera::Asignado) {
                $resultado = $this->evaluarFuente($bloqueada->load(['productosElegibles', 'sucursalesElegibles']), $contexto);
                if (! $resultado->elegible) {
                    throw new ErrorFondeo('credito_no_elegible', "El crédito no es elegible para la fuente {$bloqueada->clave}.", ['motivos' => $resultado->motivos]);
                }
            } elseif ($bloqueada->estado !== EstadoFuenteFondeo::Activa) {
                throw new ErrorFondeo('fuente_no_activa', 'La fuente de fondeo no está activa.', null, 409);
            }

            try {
                $asignacion = DB::transaction(fn () => AsignacionCarteraFondeo::query()->create([
                    'fuente_fondeo_id' => $bloqueada->id,
                    'linea_fondeo_id' => $linea?->id,
                    'credito_id' => $creditoId,
                    'tipo' => $tipo,
                    'producto_crediticio_id' => $contexto->productoId,
                    'sucursal_id' => $contexto->sucursalId,
                    'cliente_id' => $clienteId,
                    'monto_asignado' => (string) $contexto->monto,
                    'fecha_asignacion' => $contexto->fecha ?? CarbonImmutable::today()->toDateString(),
                    'estado' => EstadoAsignacionCartera::Activa,
                    'asignado_por' => $usuarioId,
                ]));
            } catch (QueryException $e) {
                if ($e->getCode() === '23505') {
                    throw new ErrorFondeo('credito_ya_asignado', 'El crédito ya tiene una asignación activa a una fuente de fondeo.', null, 409);
                }
                throw $e;
            }

            $this->auditoria->registrar('fondeo.asignacion.asignar', $asignacion, null, [
                'fuente' => $bloqueada->clave, 'credito_id' => $creditoId, 'tipo' => $tipo->value, 'monto' => (string) $contexto->monto,
            ]);
            $this->outbox->registrar('fondeo.cartera_asignada', 'asignacion_cartera_fondeo', $asignacion->id, [
                'asignacion_uuid' => $asignacion->uuid,
                'fuente_uuid' => $bloqueada->uuid,
                'credito_id' => $creditoId,
                'tipo' => $tipo->value,
                'monto' => (string) $contexto->monto,
            ]);

            return $asignacion;
        });
    }

    public function liberar(AsignacionCarteraFondeo $asignacion, string $motivo, ?int $usuarioId = null, ?string $fecha = null): AsignacionCarteraFondeo
    {
        return DB::transaction(function () use ($asignacion, $motivo, $usuarioId, $fecha) {
            /** @var AsignacionCarteraFondeo $fila */
            $fila = AsignacionCarteraFondeo::query()->whereKey($asignacion->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoAsignacionCartera::Activa) {
                throw new ErrorFondeo('asignacion_ya_liberada', 'La asignación ya fue liberada.', null, 409);
            }
            $fecha ??= CarbonImmutable::today()->toDateString();
            if (CarbonImmutable::parse($fecha)->lessThan($fila->fecha_asignacion)) {
                throw new ErrorFondeo('fecha_invalida', 'La liberación no puede ser anterior a la asignación.');
            }

            $fila->fill([
                'estado' => EstadoAsignacionCartera::Liberada,
                'fecha_liberacion' => $fecha,
                'motivo_liberacion' => mb_substr($motivo, 0, 300),
                'liberado_por' => $usuarioId,
            ])->save();

            $this->auditoria->registrar('fondeo.asignacion.liberar', $fila, ['estado' => 'activa'], ['estado' => 'liberada'], ['motivo' => $motivo]);
            $this->outbox->registrar('fondeo.cartera_liberada', 'asignacion_cartera_fondeo', $fila->id, [
                'asignacion_uuid' => $fila->uuid,
                'credito_id' => $fila->credito_id,
                'motivo' => $motivo,
            ]);

            return $fila;
        });
    }

    /** Fuente activa a la que está asignado el crédito (para reportes «Fondo»), o null. */
    public function fuenteDeCredito(int $creditoId): ?FuenteFondeo
    {
        $fuenteId = AsignacionCarteraFondeo::query()
            ->where('credito_id', $creditoId)
            ->where('estado', EstadoAsignacionCartera::Activa->value)
            ->value('fuente_fondeo_id');

        return $fuenteId === null ? null : FuenteFondeo::query()->whereKey($fuenteId)->first();
    }

    public function exposicion(FuenteFondeo $fuente): BigDecimal
    {
        return $this->exposiciones()[$fuente->id] ?? Decimal::monto(0);
    }

    /** Σ de cartera asignada activa (tipo asignado) de todas las fuentes de la empresa. */
    public function carteraAsignadaTotal(): BigDecimal
    {
        return Decimal::monto((string) (AsignacionCarteraFondeo::query()
            ->where('estado', EstadoAsignacionCartera::Activa->value)
            ->where('tipo', TipoAsignacionCartera::Asignado->value)
            ->sum('monto_asignado') ?: '0'));
    }

    /**
     * Exposición y concentración de todas las fuentes (no cerradas) de la empresa.
     *
     * @return list<ConcentracionFuente>
     */
    public function concentracion(): array
    {
        $total = $this->carteraAsignadaTotal();
        $fuentes = FuenteFondeo::query()->where('estado', '<>', EstadoFuenteFondeo::Cerrada->value)->orderBy('prioridad')->orderBy('clave')->get();

        return array_values($fuentes->map(fn (FuenteFondeo $f) => $this->concentracionDe($f, $total))->all());
    }

    public function concentracionDe(FuenteFondeo $fuente, ?BigDecimal $total = null): ConcentracionFuente
    {
        $total ??= $this->carteraAsignadaTotal();
        $activas = AsignacionCarteraFondeo::query()
            ->where('fuente_fondeo_id', $fuente->id)
            ->where('estado', EstadoAsignacionCartera::Activa->value);

        $asignadas = (clone $activas)->where('tipo', TipoAsignacionCartera::Asignado->value);
        $exposicion = Decimal::monto((string) ((clone $asignadas)->sum('monto_asignado') ?: '0'));
        $creditos = (clone $asignadas)->count();
        $garantia = Decimal::monto((string) ((clone $activas)->where('tipo', TipoAsignacionCartera::Garantia->value)->sum('monto_asignado') ?: '0'));

        $pasivo = Decimal::monto((string) (DisposicionFondeo::query()
            ->where('fuente_fondeo_id', $fuente->id)
            ->where('estado', EstadoDisposicion::Vigente->value)
            ->sum('saldo_capital') ?: '0'));

        $participacion = $total->isZero() ? BigDecimal::zero()->toScale(6) : $exposicion->dividedBy($total, 6, RoundingMode::HalfEven);

        $excede = ($fuente->limite_exposicion !== null && $exposicion->isGreaterThan($fuente->limite_exposicion))
            || ($fuente->porcentaje_cartera_elegible !== null && $participacion->isGreaterThan($fuente->porcentaje_cartera_elegible));

        $cobertura = $pasivo->isZero() ? null : $garantia->dividedBy($pasivo, 6, RoundingMode::HalfEven);
        $aforoCumplido = ($fuente->aforo === null || $cobertura === null) ? null : $cobertura->isGreaterThanOrEqualTo($fuente->aforo);

        return new ConcentracionFuente(
            fuenteUuid: $fuente->uuid,
            clave: $fuente->clave,
            exposicion: $exposicion,
            creditos: $creditos,
            participacion: $participacion,
            limiteExposicion: $fuente->limite_exposicion,
            porcentajeCarteraElegible: $fuente->porcentaje_cartera_elegible,
            excedeLimite: $excede,
            pasivoVigente: $pasivo,
            carteraEnGarantia: $garantia,
            coberturaAforo: $cobertura,
            aforoCumplido: $aforoCumplido,
            porSucursal: $this->desglose($asignadas, 'sucursal_id', $exposicion, Sucursal::class),
            porProducto: $this->desglose($asignadas, 'producto_crediticio_id', $exposicion, ProductoCrediticio::class),
        );
    }

    /**
     * @param  Builder<AsignacionCarteraFondeo>  $consulta
     * @param  class-string<Model>  $modelo
     * @return array<string, string>
     */
    private function desglose($consulta, string $columna, BigDecimal $exposicion, string $modelo): array
    {
        if ($exposicion->isZero()) {
            return [];
        }

        $seleccion = match ($columna) {
            'sucursal_id' => 'sucursal_id as llave, sum(monto_asignado) as total',
            default => 'producto_crediticio_id as llave, sum(monto_asignado) as total',
        };
        $filas = (clone $consulta)->whereNotNull($columna)
            ->selectRaw($seleccion)
            ->groupBy($columna)->get();
        $uuids = $modelo::query()->whereIn('id', $filas->pluck('llave')->all())->pluck('uuid', 'id');

        $resultado = [];
        foreach ($filas as $fila) {
            $llave = $uuids[$fila->getAttribute('llave')] ?? null;
            if ($llave === null) {
                continue;
            }
            $resultado[(string) $llave] = (string) BigDecimal::of((string) $fila->getAttribute('total'))->dividedBy($exposicion, 6, RoundingMode::HalfEven);
        }

        return $resultado;
    }

    /**
     * @return array<int, BigDecimal> fuente_fondeo_id => exposición
     */
    private function exposiciones(): array
    {
        $filas = AsignacionCarteraFondeo::query()
            ->where('estado', EstadoAsignacionCartera::Activa->value)
            ->where('tipo', TipoAsignacionCartera::Asignado->value)
            ->selectRaw('fuente_fondeo_id, sum(monto_asignado) as total')
            ->groupBy('fuente_fondeo_id')
            ->get();

        $resultado = [];
        foreach ($filas as $fila) {
            $resultado[(int) $fila->getAttribute('fuente_fondeo_id')] = Decimal::monto((string) $fila->getAttribute('total'));
        }

        return $resultado;
    }
}
