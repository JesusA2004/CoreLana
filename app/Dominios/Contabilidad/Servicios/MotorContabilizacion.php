<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Excepciones\ConflictoEventoContable;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\ReglaContableNoEncontrada;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Contabilización automática de hechos financieros.
 *
 * API pública para los demás dominios (llamar DENTRO de su propia transacción de negocio,
 * para que la póliza y el hecho se confirmen o reviertan juntos):
 *
 *     $poliza = app(MotorContabilizacion::class)->contabilizar(new EventoContable(...));
 *
 * Garantías:
 *  - Idempotente por (empresa, tipo de evento, uuid de origen): repetir devuelve la MISMA
 *    póliza (índice único polizas_origen_unico + candado consultivo por evento). Si el uuid
 *    llega con contenido distinto -> ConflictoEventoContable.
 *  - Sin regla aplicable, o con un concepto sin línea, o con una variable de cuenta no
 *    proporcionada -> ReglaContableNoEncontrada. Nunca se omite un evento en silencio.
 *  - Cada línea de regla carga y abona el mismo importe: la póliza cuadra por construcción
 *    (también en moneda base: la conversión se redondea por concepto, no por renglón).
 */
final class MotorContabilizacion
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioPolizas $polizas,
    ) {}

    public function contabilizar(EventoContable $evento): Poliza
    {
        if ($this->contexto->tiene() && $this->contexto->id() !== $evento->empresaId) {
            throw new SinContextoEmpresa('El evento contable pertenece a una empresa distinta a la del contexto.');
        }

        if (! $this->contexto->tiene()) {
            return $this->contexto->ejecutarEn($evento->empresaId, fn () => $this->contabilizarEnContexto($evento));
        }

        return $this->contabilizarEnContexto($evento);
    }

    /**
     * Revierte la póliza generada por un evento (p. ej. cancelación técnica del hecho de
     * origen). Para reversos de negocio con su propio evento (pago.reversado) use contabilizar().
     */
    public function reversarPorOrigen(string $eventoTipo, string $eventoUuid, string $motivo, ?int $autorizadoPor = null, ?CarbonImmutable $fecha = null, ?int $usuarioId = null): Poliza
    {
        return DB::transaction(function () use ($eventoTipo, $eventoUuid, $motivo, $autorizadoPor, $fecha, $usuarioId) {
            $original = Poliza::query()->where('evento_tipo', $eventoTipo)->where('evento_uuid', strtolower($eventoUuid))->first();
            if ($original === null) {
                throw new ErrorContable("No existe póliza para el evento {$eventoTipo} {$eventoUuid}.");
            }

            $existente = Poliza::query()->where('poliza_reversada_id', $original->id)->first();
            if ($existente !== null) {
                return $existente;
            }

            return $this->polizas->reversar($original, $motivo, $autorizadoPor, $fecha, $usuarioId);
        });
    }

    private function contabilizarEnContexto(EventoContable $evento): Poliza
    {
        return DB::transaction(function () use ($evento) {
            $uuid = strtolower($evento->uuidOrigen);

            // Serializa llamadas concurrentes del mismo evento sin bloquear otros eventos.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["contabilidad|{$evento->empresaId}|{$evento->tipo}|{$uuid}"]);

            $hash = $evento->hash();
            $existente = Poliza::query()->where('evento_tipo', $evento->tipo)->where('evento_uuid', $uuid)->first();
            if ($existente !== null) {
                if ($existente->hash_evento !== $hash) {
                    throw new ConflictoEventoContable("El evento {$evento->tipo} {$uuid} ya se contabilizó (póliza {$existente->folio}) con un contenido distinto.");
                }

                return $existente;
            }

            $regla = $this->resolverRegla($evento);
            $partidas = $this->construirPartidas($evento, $regla);

            $poliza = $this->polizas->crearBorrador(new DatosPoliza(
                tipo: $regla->tipo_poliza,
                fechaContable: $evento->fechaContable,
                concepto: $evento->concepto ?? $regla->descripcion,
                moneda: $evento->moneda,
                tipoCambio: $evento->tipoCambio->toScale(10, RoundingMode::HalfEven),
                creadaPor: $evento->usuarioId,
                eventoTipo: $evento->tipo,
                eventoUuid: $uuid,
                hashEvento: $hash,
                reglaId: $regla->id,
            ), $partidas, auditar: false);

            return $this->polizas->contabilizar($poliza, $evento->usuarioId, auditar: false);
        });
    }

    /**
     * Regla aplicable: activa, vigente en la fecha contable; prefiere la de versión de
     * producto, luego la de producto, luego la genérica; desempata por vigencia más reciente.
     */
    public function resolverRegla(EventoContable $evento): ReglaContabilizacion
    {
        $fecha = $evento->fechaContable->toDateString();
        $productoId = $evento->dimensiones->productoId;
        $versionId = $evento->dimensiones->versionProductoId;

        $regla = ReglaContabilizacion::query()
            ->with(['lineas.cuentaCargo', 'lineas.cuentaAbono'])
            ->where('evento', $evento->tipo)
            ->where('activa', true)
            ->where('vigente_desde', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha))
            ->where(fn ($q) => $q->whereNull('producto_id')->when($productoId !== null, fn ($q) => $q->orWhere('producto_id', $productoId)))
            ->where(fn ($q) => $q->whereNull('version_producto_id')->when($versionId !== null, fn ($q) => $q->orWhere('version_producto_id', $versionId)))
            ->orderByRaw('version_producto_id IS NULL, producto_id IS NULL, vigente_desde DESC, id DESC')
            ->first();

        if ($regla === null) {
            throw new ReglaContableNoEncontrada("No hay regla de contabilización activa para el evento [{$evento->tipo}] al {$fecha}".($productoId !== null ? " (producto {$productoId})" : '').'.');
        }

        return $regla;
    }

    /**
     * @return list<DatosPartida>
     */
    private function construirPartidas(EventoContable $evento, ReglaContabilizacion $regla): array
    {
        /** @var array<string, LineaReglaContabilizacion> $lineas */
        $lineas = $regla->lineas->keyBy('concepto')->all();

        $cuentasPorVariable = $this->cuentasDeVariables($evento);

        /** @var array<string, array{cuenta: CuentaContable, lado: string, tercero: TerceroContable|null, importe: BigDecimal, base: BigDecimal, conceptos: list<string>}> $acumulado */
        $acumulado = [];

        foreach ($evento->importes as $concepto => $importe) {
            if ($importe->isZero()) {
                continue;
            }

            $linea = $lineas[$concepto] ?? throw new ReglaContableNoEncontrada(
                "La regla [{$regla->descripcion}] del evento [{$evento->tipo}] no define cuentas para el concepto [{$concepto}]."
            );

            // Conversión a moneda base por concepto: cargo y abono usan el mismo importe base.
            $base = $importe->multipliedBy($evento->tipoCambio)->toScale(Decimal::ESCALA_MONTO, RoundingMode::HalfUp);

            foreach (['cargo', 'abono'] as $lado) {
                $cuenta = $this->resolverCuenta($linea, $lado, $cuentasPorVariable, $evento);
                $tercero = $this->resolverTercero($linea, $lado, $evento, $cuenta);

                $clave = $lado.'|'.$cuenta->id.'|'.($tercero !== null ? json_encode($tercero->aArreglo()) : '');
                if (! isset($acumulado[$clave])) {
                    $acumulado[$clave] = ['cuenta' => $cuenta, 'lado' => $lado, 'tercero' => $tercero, 'importe' => BigDecimal::zero(), 'base' => BigDecimal::zero(), 'conceptos' => []];
                }
                $acumulado[$clave]['importe'] = $acumulado[$clave]['importe']->plus($importe);
                $acumulado[$clave]['base'] = $acumulado[$clave]['base']->plus($base);
                $acumulado[$clave]['conceptos'][] = $concepto;
            }
        }

        if ($acumulado === []) {
            throw new ErrorContable("El evento [{$evento->tipo}] {$evento->uuidOrigen} no tiene importes distintos de cero.");
        }

        // Cargos primero, luego abonos (orden estable de presentación).
        uasort($acumulado, fn (array $a, array $b) => strcmp($a['lado'], $b['lado']) !== 0 ? ($a['lado'] === 'cargo' ? -1 : 1) : 0);

        $partidas = [];
        foreach ($acumulado as $renglon) {
            $esCargo = $renglon['lado'] === 'cargo';
            $partidas[] = new DatosPartida(
                cuentaId: $renglon['cuenta']->id,
                cargo: $esCargo ? $renglon['importe'] : '0',
                abono: $esCargo ? '0' : $renglon['importe'],
                descripcion: implode(', ', array_unique($renglon['conceptos'])),
                tercero: $renglon['tercero'],
                dimensiones: $evento->dimensiones,
                moneda: $evento->moneda,
                tipoCambio: $evento->tipoCambio->toScale(10, RoundingMode::HalfEven),
                importeMonedaBase: $renglon['base'],
            );
        }

        return $partidas;
    }

    /**
     * @return array<string, CuentaContable>
     */
    private function cuentasDeVariables(EventoContable $evento): array
    {
        if ($evento->cuentas === []) {
            return [];
        }

        $catalogo = CatalogoContable::vigente()
            ?? throw new ReglaContableNoEncontrada('La empresa no tiene catálogo contable vigente.');

        $cuentas = CuentaContable::query()
            ->where('catalogo_id', $catalogo->id)
            ->whereIn('codigo', array_values($evento->cuentas))
            ->get()
            ->keyBy('codigo');

        $resultado = [];
        foreach ($evento->cuentas as $variable => $codigo) {
            /** @var CuentaContable|null $cuenta */
            $cuenta = $cuentas->get($codigo);
            if ($cuenta === null) {
                throw new ErrorContable("La cuenta [{$codigo}] indicada para [{$variable}] no existe en el catálogo vigente.");
            }
            $resultado[$variable] = $cuenta;
        }

        return $resultado;
    }

    /**
     * @param  array<string, CuentaContable>  $cuentasPorVariable
     */
    private function resolverCuenta(LineaReglaContabilizacion $linea, string $lado, array $cuentasPorVariable, EventoContable $evento): CuentaContable
    {
        $variable = $lado === 'cargo' ? $linea->variable_cargo : $linea->variable_abono;
        if ($variable !== null && isset($cuentasPorVariable[$variable])) {
            return $cuentasPorVariable[$variable];
        }

        $fija = $lado === 'cargo' ? $linea->cuentaCargo : $linea->cuentaAbono;
        if ($fija !== null) {
            return $fija;
        }

        throw new ReglaContableNoEncontrada(
            "El evento [{$evento->tipo}] debe indicar la cuenta de la variable [{$variable}] (concepto {$linea->concepto}, {$lado})."
        );
    }

    private function resolverTercero(LineaReglaContabilizacion $linea, string $lado, EventoContable $evento, CuentaContable $cuenta): ?TerceroContable
    {
        $rol = $lado === 'cargo' ? $linea->tercero_cargo : $linea->tercero_abono;
        $variable = $lado === 'cargo' ? $linea->variable_cargo : $linea->variable_abono;

        if ($rol !== null) {
            $tercero = $evento->terceros[$rol] ?? null;
            if ($tercero === null) {
                throw new ErrorContable("El evento [{$evento->tipo}] debe indicar el tercero [{$rol}] (concepto {$linea->concepto}, {$lado}).");
            }
        } elseif ($variable !== null && isset($evento->terceros[$variable])) {
            $tercero = $evento->terceros[$variable];
        } else {
            $tercero = $evento->terceros['principal'] ?? null;
        }

        if ($tercero === null && $cuenta->requiere_auxiliar) {
            throw new ErrorContable("La cuenta {$cuenta->codigo} requiere auxiliar: el evento [{$evento->tipo}] debe indicar el tercero (concepto {$linea->concepto}, {$lado}).");
        }

        return $tercero;
    }
}
