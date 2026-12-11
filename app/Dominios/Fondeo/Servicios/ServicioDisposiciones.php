<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Servicios;

use App\Dominios\Fondeo\Enums\EstadoCuotaPasivo;
use App\Dominios\Fondeo\Enums\EstadoDisposicion;
use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\CuotaPasivoFondeo;
use App\Dominios\Fondeo\Modelos\DevengoInteresPasivo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Modelos\PagoPasivo;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraTasa;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pasivo de fondeo: disposiciones (drawdowns), calendario de amortización, devengo de intereses y pagos
 * al fondeador. Cada operación: transacción única + lockForUpdate + folio + póliza (MotorContabilizacion)
 * + auditoría + outbox. La idempotencia por Idempotency-Key la aplica la API (Idempotencia::ejecutar).
 *
 * Orden de bloqueo consistente (evita deadlocks): línea → disposición.
 */
final class ServicioDisposiciones
{
    /** Convenciones admitidas para el pasivo (devengo diario exacto). */
    public const CONVENCIONES = [ConvencionDias::Real360, ConvencionDias::Real365, ConvencionDias::Treinta360, ConvencionDias::RealReal];

    public function __construct(
        private readonly GeneradorTablaAmortizacion $generador,
        private readonly ContabilizadorFondeo $contabilizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
    ) {}

    /**
     * Calendario del pasivo calculado por el Motor (sin IVA: los intereses de fondeo se pactan netos).
     */
    public function calendario(string $monto, string $tasaAnual, MetodoAmortizacion $metodo, Frecuencia $frecuencia, int $plazo, string $fechaDisposicion, ConvencionDias $convencion, ?string $fechaPrimerPago = null): TablaAmortizacion
    {
        try {
            return $this->generador->generar(new ParametrosTabla(
                monto: $monto,
                tasaAnual: $tasaAnual,
                metodo: $metodo,
                calendario: new ConfiguracionCalendario($frecuencia, $plazo, $fechaDisposicion, $fechaPrimerPago),
                convencion: $convencion,
                tasaIva: 0,
                ivaSobreInteres: false,
            ));
        } catch (ExcepcionMotorFinanciero $e) {
            throw new ErrorFondeo('calendario_invalido', $e->getMessage());
        }
    }

    /**
     * Registra una disposición de la línea. Bloquea la línea (FOR UPDATE) y valida el disponible DESPUÉS
     * del bloqueo: dos disposiciones simultáneas se serializan y la segunda ve el disponible ya reducido.
     *
     * @param  array<string, mixed>  $datos  monto, fecha_disposicion, plazo, frecuencia, metodo_amortizacion; opcionales: tasa_anual,
     *                                       convencion_dias, fecha_primer_pago, comision, cuenta_bancaria_id, cuenta_contable_banco, referencia
     */
    public function disponer(LineaFondeo $linea, array $datos, ?int $usuarioId = null): DisposicionFondeo
    {
        return DB::transaction(function () use ($linea, $datos, $usuarioId) {
            /** @var LineaFondeo $fila */
            $fila = LineaFondeo::query()->whereKey($linea->id)->lockForUpdate()->firstOrFail();
            /** @var FuenteFondeo $fuente */
            $fuente = FuenteFondeo::query()->whereKey($fila->fuente_fondeo_id)->firstOrFail();

            $monto = Decimal::monto(Decimal::desdeEntrada($datos['monto']));
            $fecha = CarbonImmutable::parse($datos['fecha_disposicion'])->startOfDay();

            if ($fuente->estado !== EstadoFuenteFondeo::Activa) {
                throw new ErrorFondeo('fuente_no_activa', 'La fuente de fondeo no está activa.', null, 409);
            }
            if ($fila->estado !== EstadoLineaFondeo::Activa) {
                throw new ErrorFondeo('linea_no_activa', 'La línea de fondeo no está activa.', null, 409);
            }
            if (! $fila->vigenteEn($fecha)) {
                throw new ErrorFondeo('linea_no_vigente', 'La fecha de disposición está fuera de la vigencia de la línea.');
            }
            if (! $monto->isPositive()) {
                throw new ErrorFondeo('monto_invalido', 'El monto de la disposición debe ser mayor que cero.');
            }
            if ($monto->isGreaterThan($fila->monto_disponible)) {
                throw new ErrorFondeo('disponible_insuficiente', "Disponible insuficiente en la línea {$fila->folio}: disponible {$fila->monto_disponible}, solicitado {$monto}.", [
                    'disponible' => (string) $fila->monto_disponible, 'solicitado' => (string) $monto,
                ], 409);
            }

            $tasa = $datos['tasa_anual'] ?? null;
            $tasa ??= $fila->tasa_anual !== null ? (string) $fila->tasa_anual : ($fuente->tasa_pasiva_anual !== null ? (string) $fuente->tasa_pasiva_anual : null);
            if ($tasa === null) {
                throw new ErrorFondeo('tasa_requerida', 'Indique la tasa: ni la línea ni la fuente tienen tasa pactada.');
            }
            $convencion = ConvencionDias::from($datos['convencion_dias'] ?? $fuente->convencion_dias);
            if (! in_array($convencion, self::CONVENCIONES, true)) {
                throw new ErrorFondeo('convencion_invalida', 'La convención de días del pasivo debe ser real_360, real_365, 30_360 o real_real.');
            }
            $metodo = MetodoAmortizacion::from($datos['metodo_amortizacion']);
            $frecuencia = Frecuencia::from($datos['frecuencia']);
            $comision = isset($datos['comision'])
                ? Decimal::monto(Decimal::desdeEntrada($datos['comision']))
                : Decimal::monto($monto->multipliedBy($fuente->comision_disposicion));

            [$cuentaBancariaId, $cuentaContable] = $this->resolverBanco($datos['cuenta_bancaria_id'] ?? null, $datos['cuenta_contable_banco'] ?? null);

            $tabla = $this->calendario((string) $monto, $tasa, $metodo, $frecuencia, (int) $datos['plazo'], $fecha->toDateString(), $convencion, $datos['fecha_primer_pago'] ?? null);

            $disposicion = DisposicionFondeo::query()->create([
                'linea_fondeo_id' => $fila->id,
                'fuente_fondeo_id' => $fuente->id,
                'folio' => $this->folios->siguiente('disposicion_fondeo', '', 'DF-', 6),
                'fecha_disposicion' => $fecha->toDateString(),
                'monto' => (string) $monto,
                'comision' => (string) $comision,
                'tasa_anual' => Decimal::tasa($tasa),
                'metodo_amortizacion' => $metodo,
                'frecuencia' => $frecuencia,
                'plazo' => (int) $datos['plazo'],
                'convencion_dias' => $convencion,
                'fecha_primer_pago' => $datos['fecha_primer_pago'] ?? null,
                'saldo_capital' => (string) $monto,
                'interes_devengado' => '0.00',
                'interes_pagado' => '0.00',
                'estado' => EstadoDisposicion::Vigente,
                'cuenta_bancaria_id' => $cuentaBancariaId,
                'cuenta_contable_banco' => $cuentaContable,
                'referencia' => $datos['referencia'] ?? null,
                'registrado_por' => $usuarioId,
                'registrado_en' => CarbonImmutable::now(),
            ]);

            foreach ($tabla->cuotas as $cuota) {
                CuotaPasivoFondeo::query()->create([
                    'disposicion_fondeo_id' => $disposicion->id,
                    'numero' => $cuota->numero,
                    'fecha_inicio' => $cuota->fechaInicio->format('Y-m-d'),
                    'fecha_vencimiento' => $cuota->fechaVencimiento->format('Y-m-d'),
                    'dias' => $cuota->dias,
                    'saldo_inicial' => (string) $cuota->saldoInicial,
                    'capital' => (string) $cuota->capital,
                    'interes' => (string) $cuota->interes,
                    'total' => (string) $cuota->capital->plus($cuota->interes),
                    'saldo_final' => (string) $cuota->saldoFinal,
                    'estado' => EstadoCuotaPasivo::Pendiente,
                ]);
            }

            $fila->monto_dispuesto = $fila->monto_dispuesto->plus($monto);
            $fila->save();

            $this->contabilizador->disposicion($disposicion, $fuente, $usuarioId);
            $this->auditoria->registrar('fondeo.disposicion.registrar', $disposicion, null, [
                'folio' => $disposicion->folio, 'linea' => $fila->folio, 'monto' => (string) $monto, 'tasa_anual' => (string) $disposicion->tasa_anual,
            ]);
            $this->outbox->registrar('fondeo.disposicion_registrada', 'disposicion_fondeo', $disposicion->id, [
                'disposicion_uuid' => $disposicion->uuid,
                'linea_uuid' => $fila->uuid,
                'fuente_uuid' => $fuente->uuid,
                'monto' => (string) $monto,
                'fecha_valor' => $fecha->toDateString(),
            ]);

            return $disposicion;
        });
    }

    /**
     * Devenga el interés del pasivo desde el último día devengado (o la disposición) hasta $fechaHasta
     * (inclusive) sobre el saldo de capital vigente: saldo × tasa periodo(convención) redondeado HalfUp.
     * Devuelve null si no hay días por devengar o el saldo es cero.
     */
    public function devengar(DisposicionFondeo $disposicion, string $fechaHasta, ?int $usuarioId = null): ?DevengoInteresPasivo
    {
        return DB::transaction(function () use ($disposicion, $fechaHasta, $usuarioId) {
            /** @var DisposicionFondeo $fila */
            $fila = DisposicionFondeo::query()->whereKey($disposicion->id)->lockForUpdate()->firstOrFail();

            return $this->devengarBloqueada($fila, CarbonImmutable::parse($fechaHasta)->startOfDay(), $usuarioId);
        });
    }

    /**
     * Devenga todas las disposiciones vigentes de la empresa hasta la fecha (proceso diario/cierre de mes).
     *
     * @return list<DevengoInteresPasivo>
     */
    public function devengarTodas(string $fechaHasta, ?int $usuarioId = null): array
    {
        $resultado = [];
        $ids = DisposicionFondeo::query()->where('estado', EstadoDisposicion::Vigente->value)->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $devengo = $this->devengar(DisposicionFondeo::query()->whereKey($id)->firstOrFail(), $fechaHasta, $usuarioId);
            if ($devengo !== null) {
                $resultado[] = $devengo;
            }
        }

        return $resultado;
    }

    /**
     * Registra un pago al fondeador. Antes devenga el interés hasta la fecha del pago; la parte del interés
     * pagado que ya estaba devengada cancela el pasivo por intereses y el excedente se reconoce como gasto.
     * El capital se aplica a las cuotas en orden de vencimiento; la línea recupera disponible si es revolvente.
     *
     * @param  array<string, mixed>  $datos  fecha_pago, capital, interes; opcionales: comision, cuenta_bancaria_id, cuenta_contable_banco, referencia
     */
    public function pagar(DisposicionFondeo $disposicion, array $datos, ?int $usuarioId = null): PagoPasivo
    {
        return DB::transaction(function () use ($disposicion, $datos, $usuarioId) {
            /** @var LineaFondeo $linea */
            $linea = LineaFondeo::query()->whereKey($disposicion->linea_fondeo_id)->lockForUpdate()->firstOrFail();
            /** @var DisposicionFondeo $fila */
            $fila = DisposicionFondeo::query()->whereKey($disposicion->id)->lockForUpdate()->firstOrFail();
            /** @var FuenteFondeo $fuente */
            $fuente = FuenteFondeo::query()->whereKey($fila->fuente_fondeo_id)->firstOrFail();

            $fecha = CarbonImmutable::parse($datos['fecha_pago'])->startOfDay();
            $capital = Decimal::monto(Decimal::desdeEntrada($datos['capital']));
            $interes = Decimal::monto(Decimal::desdeEntrada($datos['interes']));
            $comision = Decimal::monto(Decimal::desdeEntrada($datos['comision'] ?? '0'));
            $total = $capital->plus($interes)->plus($comision);

            if ($fila->estado !== EstadoDisposicion::Vigente) {
                throw new ErrorFondeo('disposicion_liquidada', 'La disposición ya está liquidada.', null, 409);
            }
            if ($fecha->lessThan($fila->fecha_disposicion)) {
                throw new ErrorFondeo('fecha_invalida', 'El pago no puede ser anterior a la disposición.');
            }
            if ($capital->isNegative() || $interes->isNegative() || $comision->isNegative() || ! $total->isPositive()) {
                throw new ErrorFondeo('monto_invalido', 'Los importes del pago deben ser no negativos y sumar más de cero.');
            }
            if ($capital->isGreaterThan($fila->saldo_capital)) {
                throw new ErrorFondeo('capital_excede_saldo', "El capital pagado ({$capital}) excede el saldo de la disposición ({$fila->saldo_capital}).", [
                    'saldo_capital' => (string) $fila->saldo_capital,
                ]);
            }

            if ($fila->devengado_hasta === null || $fecha->greaterThan($fila->devengado_hasta)) {
                $this->devengarBloqueada($fila, $fecha, $usuarioId);
            }
            $pendienteDevengado = $fila->interesDevengadoPendiente();
            $aplicadoDevengado = $interes->isGreaterThan($pendienteDevengado) ? $pendienteDevengado : $interes;

            [$cuentaBancariaId, $cuentaContable] = $this->resolverBanco(
                $datos['cuenta_bancaria_id'] ?? $fila->cuenta_bancaria_id,
                $datos['cuenta_contable_banco'] ?? (isset($datos['cuenta_bancaria_id']) ? null : $fila->cuenta_contable_banco),
            );

            $pago = PagoPasivo::query()->create([
                'disposicion_fondeo_id' => $fila->id,
                'linea_fondeo_id' => $linea->id,
                'fuente_fondeo_id' => $fuente->id,
                'folio' => $this->folios->siguiente('pago_pasivo', '', 'PP-', 6),
                'fecha_pago' => $fecha->toDateString(),
                'monto_total' => (string) $total,
                'capital' => (string) $capital,
                'interes' => (string) $interes,
                'interes_devengado_aplicado' => (string) $aplicadoDevengado,
                'comision' => (string) $comision,
                'cuenta_bancaria_id' => $cuentaBancariaId,
                'cuenta_contable_banco' => $cuentaContable,
                'referencia' => $datos['referencia'] ?? null,
                'registrado_por' => $usuarioId,
                'registrado_en' => CarbonImmutable::now(),
            ]);

            $this->aplicarACuotas($fila, $capital, $interes);

            $fila->saldo_capital = $fila->saldo_capital->minus($capital);
            $fila->interes_pagado = $fila->interes_pagado->plus($interes);
            if ($fila->saldo_capital->isZero()) {
                $fila->estado = EstadoDisposicion::Liquidada;
            }
            $fila->save();

            $linea->monto_amortizado = $linea->monto_amortizado->plus($capital);
            $linea->save();

            $this->contabilizador->pago($pago, $fuente, $usuarioId);
            $this->auditoria->registrar('fondeo.pago_pasivo.registrar', $pago, null, [
                'folio' => $pago->folio, 'disposicion' => $fila->folio, 'capital' => (string) $capital, 'interes' => (string) $interes, 'comision' => (string) $comision,
            ]);
            $this->outbox->registrar('fondeo.pago_pasivo_registrado', 'pago_pasivo', $pago->id, [
                'pago_uuid' => $pago->uuid,
                'disposicion_uuid' => $fila->uuid,
                'fuente_uuid' => $fuente->uuid,
                'capital' => (string) $capital,
                'interes' => (string) $interes,
                'comision' => (string) $comision,
                'fecha_valor' => $fecha->toDateString(),
                'disposicion_liquidada' => $fila->estado === EstadoDisposicion::Liquidada,
            ]);

            return $pago;
        });
    }

    private function devengarBloqueada(DisposicionFondeo $fila, CarbonImmutable $hasta, ?int $usuarioId): ?DevengoInteresPasivo
    {
        $desde = $fila->devengado_hasta ?? $fila->fecha_disposicion;
        if ($fila->estado !== EstadoDisposicion::Vigente || ! $hasta->greaterThan($desde) || $fila->saldo_capital->isZero()) {
            return null;
        }

        $tasaPeriodo = CalculadoraTasa::tasaPeriodo($fila->tasa_anual, $fila->convencion_dias, $fila->frecuencia, $desde->toDateTimeImmutable(), $hasta->toDateTimeImmutable());
        $monto = $fila->saldo_capital->multipliedBy($tasaPeriodo)->toScale(Decimal::ESCALA_MONTO, RoundingMode::HalfUp);
        $dias = CalculadoraTasa::dias($fila->convencion_dias, $desde->toDateTimeImmutable(), $hasta->toDateTimeImmutable());

        $devengo = DevengoInteresPasivo::query()->create([
            'disposicion_fondeo_id' => $fila->id,
            'fecha_desde' => $desde->addDay()->toDateString(),
            'fecha_hasta' => $hasta->toDateString(),
            'dias' => max(1, $dias),
            'saldo_base' => (string) $fila->saldo_capital,
            'tasa_anual' => (string) $fila->tasa_anual,
            'monto' => (string) $monto,
            'registrado_por' => $usuarioId,
            'registrado_en' => CarbonImmutable::now(),
        ]);

        $fila->interes_devengado = $fila->interes_devengado->plus($monto);
        $fila->devengado_hasta = $hasta;
        $fila->save();

        /** @var FuenteFondeo $fuente */
        $fuente = FuenteFondeo::query()->whereKey($fila->fuente_fondeo_id)->firstOrFail();
        $this->contabilizador->devengo($devengo, $fila, $fuente, $usuarioId);
        $this->outbox->registrar('fondeo.interes_pasivo_devengado', 'disposicion_fondeo', $fila->id, [
            'devengo_uuid' => $devengo->uuid,
            'disposicion_uuid' => $fila->uuid,
            'monto' => (string) $monto,
            'fecha_valor' => $hasta->toDateString(),
        ]);

        return $devengo;
    }

    /** Aplica capital e interés a las cuotas pendientes en orden de número. */
    private function aplicarACuotas(DisposicionFondeo $disposicion, BigDecimal $capital, BigDecimal $interes): void
    {
        $cuotas = CuotaPasivoFondeo::query()
            ->where('disposicion_fondeo_id', $disposicion->id)
            ->where('estado', '<>', EstadoCuotaPasivo::Pagada->value)
            ->orderBy('numero')
            ->lockForUpdate()
            ->get();

        foreach ($cuotas as $cuota) {
            if (! $capital->isPositive() && ! $interes->isPositive()) {
                break;
            }
            $aInteres = BigDecimal::min($interes, $cuota->interesPendiente());
            $aCapital = BigDecimal::min($capital, $cuota->capitalPendiente());
            $interes = $interes->minus($aInteres);
            $capital = $capital->minus($aCapital);

            $cuota->interes_pagado = $cuota->interes_pagado->plus($aInteres);
            $cuota->capital_pagado = $cuota->capital_pagado->plus($aCapital);
            $cuota->estado = $cuota->capitalPendiente()->isZero() && $cuota->interesPendiente()->isZero()
                ? EstadoCuotaPasivo::Pagada
                : (($cuota->capital_pagado->isPositive() || $cuota->interes_pagado->isPositive()) ? EstadoCuotaPasivo::Parcial : EstadoCuotaPasivo::Pendiente);
            $cuota->save();
        }
    }

    /**
     * Cuenta contable del banco: la de la cuenta bancaria de Tesorería si se indica; si no, el código dado.
     *
     * @return array{0: int|null, 1: string}
     */
    private function resolverBanco(?int $cuentaBancariaId, ?string $cuentaContable): array
    {
        if ($cuentaBancariaId !== null) {
            /** @var CuentaBancaria|null $cuenta */
            $cuenta = CuentaBancaria::query()->with('cuentaContable')->find($cuentaBancariaId);
            if ($cuenta === null) {
                throw ErrorFondeo::noEncontrado('cuenta_bancaria');
            }
            $codigo = $cuenta->cuenta_contable_id !== null ? $cuenta->cuentaContable->codigo : $cuentaContable;
            if ($codigo === null || $codigo === '') {
                throw new ErrorFondeo('cuenta_contable_requerida', 'La cuenta bancaria no tiene cuenta contable asignada; indique cuenta_contable_banco.');
            }

            return [$cuenta->id, $codigo];
        }
        if ($cuentaContable === null || trim($cuentaContable) === '') {
            throw new ErrorFondeo('cuenta_contable_requerida', 'Indique la cuenta bancaria (cuenta_bancaria_uuid) o la cuenta contable del banco (cuenta_contable_banco).');
        }

        return [null, trim($cuentaContable)];
    }
}
