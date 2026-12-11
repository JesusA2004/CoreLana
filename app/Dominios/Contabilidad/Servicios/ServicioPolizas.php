<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Enums\EstadoPoliza;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\PeriodoNoDisponible;
use App\Dominios\Contabilidad\Excepciones\PolizaDescuadrada;
use App\Dominios\Contabilidad\Modelos\CentroCosto;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ciclo de vida de las pólizas: borrador -> contabilizada (inmutable) -> reverso.
 *
 * Toda validación de negocio aquí se repite en PostgreSQL (triggers): el servicio da
 * mensajes claros; la base de datos es la garantía final.
 */
final class ServicioPolizas
{
    /** @var array<int, Empresa> */
    private array $empresas = [];

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioPeriodos $periodos,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * Crea una póliza en borrador (opcionalmente con sus partidas).
     *
     * @param  list<DatosPartida>  $partidas
     */
    public function crearBorrador(DatosPoliza $datos, array $partidas = [], bool $auditar = true): Poliza
    {
        if ($datos->tipo === TipoPoliza::Reverso) {
            throw new ErrorContable('Las pólizas de reverso solo se generan con ServicioPolizas::reversar().');
        }

        return DB::transaction(function () use ($datos, $partidas, $auditar) {
            $poliza = $this->crearEncabezado($datos, []);
            if ($partidas !== []) {
                $this->insertarPartidas($poliza, $partidas);
            }

            if ($auditar) {
                $this->auditoria->registrar('contabilidad.poliza.crear', $poliza, null, [
                    'tipo' => $poliza->tipo->value,
                    'fecha_contable' => $poliza->fecha_contable->toDateString(),
                    'partidas' => count($partidas),
                ]);
            }

            return $poliza;
        });
    }

    /**
     * @param  list<DatosPartida>  $partidas
     */
    public function agregarPartidas(Poliza $poliza, array $partidas): Poliza
    {
        if ($partidas === []) {
            return $poliza;
        }

        return DB::transaction(function () use ($poliza, $partidas) {
            $bloqueada = Poliza::query()->whereKey($poliza->id)->lockForUpdate()->firstOrFail();
            if ($bloqueada->estado !== EstadoPoliza::Borrador) {
                throw new ErrorContable("La póliza {$bloqueada->folio} ya está contabilizada: no admite partidas.");
            }
            $this->insertarPartidas($bloqueada, $partidas);

            return $bloqueada;
        });
    }

    /**
     * Valida y contabiliza una póliza borrador: cuadre por moneda y en moneda base,
     * mínimo dos partidas, periodo que admita el tipo de póliza. Asigna folio consecutivo.
     */
    public function contabilizar(Poliza $poliza, ?int $usuarioId = null, bool $auditar = true): Poliza
    {
        return DB::transaction(function () use ($poliza, $usuarioId, $auditar) {
            // Orden de bloqueo consistente: póliza (FOR UPDATE) y luego periodo (FOR SHARE).
            $bloqueada = Poliza::query()->whereKey($poliza->id)->lockForUpdate()->firstOrFail();
            if ($bloqueada->estado !== EstadoPoliza::Borrador) {
                throw new ErrorContable("La póliza {$bloqueada->folio} ya está contabilizada.");
            }

            $periodo = PeriodoContable::query()->whereKey($bloqueada->periodo_id)->sharedLock()->firstOrFail();
            if (! $periodo->estado->admitePolizas($bloqueada->tipo)) {
                throw new PeriodoNoDisponible("El periodo {$periodo->etiqueta()} está {$periodo->estado->value}: no admite pólizas de tipo {$bloqueada->tipo->value}.");
            }

            $this->validarCuadre($bloqueada);

            $anio = $bloqueada->fecha_contable->year;
            $bloqueada->folio = $this->folios->siguiente(
                'poliza',
                $bloqueada->tipo->value.'-'.$anio,
                $bloqueada->tipo->letra().'-'.$anio.'-',
                6,
            );
            $bloqueada->estado = EstadoPoliza::Contabilizada;
            $bloqueada->contabilizada_por = $usuarioId;
            $bloqueada->contabilizada_en = CarbonImmutable::now();
            $bloqueada->save();

            if ($auditar) {
                $this->auditoria->registrar('contabilidad.poliza.contabilizar', $bloqueada, ['estado' => EstadoPoliza::Borrador->value], [
                    'estado' => EstadoPoliza::Contabilizada->value,
                    'folio' => $bloqueada->folio,
                ]);
            }

            return $bloqueada;
        });
    }

    /**
     * Revierte una póliza contabilizada creando su espejo (cargos <-> abonos) como póliza
     * de tipo reverso en un periodo abierto. La original NO se modifica: la relación queda
     * en poliza_reversada_id (único: una póliza se revierte una sola vez).
     */
    public function reversar(Poliza $poliza, string $motivo, ?int $autorizadoPor = null, ?CarbonImmutable $fecha = null, ?int $usuarioId = null): Poliza
    {
        if (trim($motivo) === '') {
            throw new ErrorContable('El reverso requiere motivo.');
        }

        return DB::transaction(function () use ($poliza, $motivo, $autorizadoPor, $fecha, $usuarioId) {
            // FOR SHARE: no modifica la original (es inmutable); serializa reversos concurrentes
            // junto con el índice único sobre poliza_reversada_id.
            $original = Poliza::query()->whereKey($poliza->id)->sharedLock()->firstOrFail();

            if ($original->estado !== EstadoPoliza::Contabilizada) {
                throw new ErrorContable('Solo se revierten pólizas contabilizadas; un borrador se elimina.');
            }
            if ($original->tipo === TipoPoliza::Reverso) {
                throw new ErrorContable("La póliza {$original->folio} es un reverso: no se revierte un reverso.");
            }
            if (Poliza::query()->where('poliza_reversada_id', $original->id)->exists()) {
                throw new ErrorContable("La póliza {$original->folio} ya fue revertida.");
            }

            $fecha ??= $this->hoy();
            $periodo = $this->periodos->obtenerParaFecha($fecha, true, $usuarioId);
            if (! $periodo->estado->admitePolizas(TipoPoliza::Reverso)) {
                throw new PeriodoNoDisponible("El reverso debe registrarse en un periodo abierto; {$periodo->etiqueta()} está {$periodo->estado->value}.");
            }

            $reverso = $this->crearEncabezado(new DatosPoliza(
                tipo: TipoPoliza::Reverso,
                fechaContable: $fecha,
                concepto: mb_substr("Reverso de {$original->folio}: {$motivo}", 0, 2000),
                moneda: $original->moneda,
                tipoCambio: $original->tipo_cambio,
                creadaPor: $usuarioId,
                eventoTipo: 'contabilidad.reverso',
                eventoUuid: $original->uuid,
                reglaId: $original->regla_id,
            ), [
                'poliza_reversada_id' => $original->id,
                'motivo_reverso' => $motivo,
                'autorizado_por' => $autorizadoPor,
            ]);

            // Espejo exacto: mismas cuentas, auxiliares, dimensiones e importes base.
            DB::insert(
                'INSERT INTO partidas_contables
                    (empresa_id, poliza_id, numero_linea, cuenta_id, cargo, abono, moneda, tipo_cambio, importe_moneda_base,
                     tercero_tipo, tercero_id, tercero_uuid, sucursal_id, nodo_id, producto_id, centro_costo_id, descripcion, created_at)
                 SELECT empresa_id, ?, numero_linea, cuenta_id, abono, cargo, moneda, tipo_cambio, importe_moneda_base,
                        tercero_tipo, tercero_id, tercero_uuid, sucursal_id, nodo_id, producto_id, centro_costo_id, descripcion, now()
                   FROM partidas_contables WHERE poliza_id = ? ORDER BY numero_linea',
                [$reverso->id, $original->id]
            );

            $contabilizado = $this->contabilizar($reverso, $usuarioId, false);

            $this->auditoria->registrar('contabilidad.poliza.reversar', $original, null, [
                'reverso_uuid' => $contabilizado->uuid,
                'reverso_folio' => $contabilizado->folio,
            ], ['motivo' => $motivo, 'autorizado_por' => $autorizadoPor]);

            return $contabilizado;
        });
    }

    public function eliminarBorrador(Poliza $poliza): void
    {
        DB::transaction(function () use ($poliza) {
            $bloqueada = Poliza::query()->whereKey($poliza->id)->lockForUpdate()->firstOrFail();
            if ($bloqueada->estado !== EstadoPoliza::Borrador) {
                throw new ErrorContable('Una póliza contabilizada no se elimina: se revierte.');
            }
            $this->auditoria->registrar('contabilidad.poliza.eliminar_borrador', $bloqueada, ['concepto' => $bloqueada->concepto]);
            $bloqueada->delete();
        });
    }

    /**
     * Verifica cuadre en SQL (sin cargar partidas a memoria).
     */
    public function validarCuadre(Poliza $poliza): void
    {
        $filas = DB::select(
            'SELECT moneda, COUNT(*) AS n, SUM(cargo) AS cargos, SUM(abono) AS abonos,
                    SUM(CASE WHEN cargo > 0 THEN importe_moneda_base ELSE 0 END) AS cargos_base,
                    SUM(CASE WHEN abono > 0 THEN importe_moneda_base ELSE 0 END) AS abonos_base
               FROM partidas_contables WHERE poliza_id = ? GROUP BY moneda ORDER BY moneda',
            [$poliza->id]
        );

        $partidas = 0;
        $cargosBase = BigDecimal::zero();
        $abonosBase = BigDecimal::zero();
        foreach ($filas as $fila) {
            $partidas += (int) $fila->n;
            $cargos = BigDecimal::of((string) $fila->cargos);
            $abonos = BigDecimal::of((string) $fila->abonos);
            if (! $cargos->isEqualTo($abonos)) {
                throw new PolizaDescuadrada("Póliza descuadrada en {$fila->moneda}: cargos {$cargos} ≠ abonos {$abonos}.");
            }
            $cargosBase = $cargosBase->plus(BigDecimal::of((string) $fila->cargos_base));
            $abonosBase = $abonosBase->plus(BigDecimal::of((string) $fila->abonos_base));
        }

        if ($partidas < 2) {
            throw new PolizaDescuadrada('Una póliza requiere al menos dos partidas.');
        }
        if (! $cargosBase->isEqualTo($abonosBase)) {
            throw new PolizaDescuadrada("Póliza descuadrada en moneda base: cargos {$cargosBase} ≠ abonos {$abonosBase}. Ajuste los importes en moneda base.");
        }
    }

    public function monedaBase(): string
    {
        return $this->empresa()->moneda_base;
    }

    public function hoy(): CarbonImmutable
    {
        return CarbonImmutable::now($this->empresa()->zona_horaria)->startOfDay();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function crearEncabezado(DatosPoliza $datos, array $extra): Poliza
    {
        $monedaBase = $this->monedaBase();
        $moneda = $datos->moneda ?? $monedaBase;
        $tipoCambio = $datos->tipoCambio ?? BigDecimal::one();

        if (! preg_match('/^[A-Z]{3}$/', $moneda)) {
            throw new ErrorContable("Moneda inválida: {$moneda}.");
        }
        if ($moneda === $monedaBase && ! $tipoCambio->isEqualTo(1)) {
            throw new ErrorContable('Una póliza en moneda base debe tener tipo de cambio 1.');
        }
        if (trim($datos->concepto) === '') {
            throw new ErrorContable('La póliza requiere concepto.');
        }

        $periodo = $this->periodos->obtenerParaFecha($datos->fechaContable, true, $datos->creadaPor);
        $periodo = PeriodoContable::query()->whereKey($periodo->id)->sharedLock()->firstOrFail();
        if ($periodo->estado->value === 'cerrado') {
            throw new PeriodoNoDisponible("El periodo {$periodo->etiqueta()} está cerrado: no admite pólizas.");
        }

        return Poliza::query()->create(array_merge([
            'tipo' => $datos->tipo,
            'fecha_contable' => $datos->fechaContable->toDateString(),
            'periodo_id' => $periodo->id,
            'estado' => EstadoPoliza::Borrador,
            'moneda' => $moneda,
            'tipo_cambio' => $tipoCambio->toScale(10, RoundingMode::Unnecessary),
            'concepto' => $datos->concepto,
            'evento_tipo' => $datos->eventoTipo,
            'evento_uuid' => $datos->eventoUuid,
            'hash_evento' => $datos->hashEvento,
            'regla_id' => $datos->reglaId,
            'creada_por' => $datos->creadaPor,
        ], $extra));
    }

    /**
     * Inserción en bloque (una sentencia) con validaciones previas en lote.
     *
     * @param  list<DatosPartida>  $partidas
     */
    private function insertarPartidas(Poliza $poliza, array $partidas): void
    {
        $cuentas = CuentaContable::query()
            ->whereIn('id', array_values(array_unique(array_map(fn (DatosPartida $p) => $p->cuentaId, $partidas))))
            ->get()
            ->keyBy('id');

        $clavesCentros = array_values(array_unique(array_filter(array_map(fn (DatosPartida $p) => $p->dimensiones?->centroCosto, $partidas))));
        $centros = $clavesCentros === []
            ? collect()
            : CentroCosto::query()->whereIn('clave', $clavesCentros)->get()->keyBy('clave');

        $monedaBase = $this->monedaBase();
        $siguiente = (int) PartidaContable::query()->where('poliza_id', $poliza->id)->max('numero_linea') + 1;
        $ahora = CarbonImmutable::now();
        $filas = [];

        foreach ($partidas as $partida) {
            /** @var CuentaContable|null $cuenta */
            $cuenta = $cuentas->get($partida->cuentaId);
            if ($cuenta === null) {
                throw new ErrorContable("La cuenta contable {$partida->cuentaId} no existe en la empresa.");
            }
            if (! $cuenta->acepta_movimientos) {
                throw new ErrorContable("La cuenta {$cuenta->codigo} es acumulativa: solo las cuentas de detalle aceptan movimientos.");
            }
            if (! $cuenta->activa) {
                throw new ErrorContable("La cuenta {$cuenta->codigo} está inactiva.");
            }
            if ($cuenta->requiere_auxiliar && $partida->tercero === null) {
                throw new ErrorContable("La cuenta {$cuenta->codigo} requiere auxiliar (tercero).");
            }

            $moneda = $partida->moneda ?? $poliza->moneda;
            $tipoCambio = $partida->tipoCambio ?? ($moneda === $poliza->moneda ? $poliza->tipo_cambio : null);
            if ($tipoCambio === null) {
                throw new ErrorContable("La partida en {$moneda} requiere tipo de cambio.");
            }
            if ($moneda === $monedaBase && ! $tipoCambio->isEqualTo(1)) {
                throw new ErrorContable('Una partida en moneda base debe tener tipo de cambio 1.');
            }
            if ($cuenta->moneda !== null && $cuenta->moneda !== $moneda) {
                throw new ErrorContable("La cuenta {$cuenta->codigo} solo acepta moneda {$cuenta->moneda}.");
            }

            $base = $partida->importeMonedaBase
                ?? $partida->importe()->multipliedBy($tipoCambio)->toScale(Decimal::ESCALA_MONTO, RoundingMode::HalfUp);

            $centroId = null;
            if ($partida->dimensiones?->centroCosto !== null) {
                /** @var CentroCosto|null $centro */
                $centro = $centros->get($partida->dimensiones->centroCosto);
                if ($centro === null || ! $centro->activo) {
                    throw new ErrorContable("Centro de costos inexistente o inactivo: {$partida->dimensiones->centroCosto}.");
                }
                $centroId = $centro->id;
            }

            $filas[] = [
                'empresa_id' => $poliza->empresa_id,
                'poliza_id' => $poliza->id,
                'numero_linea' => $siguiente++,
                'cuenta_id' => $cuenta->id,
                'cargo' => (string) $partida->cargo,
                'abono' => (string) $partida->abono,
                'moneda' => $moneda,
                'tipo_cambio' => (string) $tipoCambio->toScale(10, RoundingMode::Unnecessary),
                'importe_moneda_base' => (string) $base->toScale(2, RoundingMode::Unnecessary),
                'tercero_tipo' => $partida->tercero?->tipo,
                'tercero_id' => $partida->tercero?->id,
                'tercero_uuid' => $partida->tercero?->uuid !== null ? Str::lower($partida->tercero->uuid) : null,
                'sucursal_id' => $partida->dimensiones?->sucursalId,
                'nodo_id' => $partida->dimensiones?->nodoId,
                'producto_id' => $partida->dimensiones?->productoId,
                'centro_costo_id' => $centroId,
                'descripcion' => $partida->descripcion !== null ? mb_substr($partida->descripcion, 0, 300) : null,
                'created_at' => $ahora,
            ];
        }

        foreach (array_chunk($filas, 500) as $lote) {
            PartidaContable::query()->insert($lote);
        }
    }

    private function empresa(): Empresa
    {
        $id = $this->contexto->idRequerido();

        return $this->empresas[$id] ??= Empresa::query()->findOrFail($id);
    }
}
