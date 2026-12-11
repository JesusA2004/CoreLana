<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Entrada de ServicioCredito::aplicarPago() (contrato con el dominio Pagos / Desembolsos).
 *
 *  - monto: CADENA decimal > 0 con máximo 2 decimales (float rechazado: error 'creditos.monto_invalido').
 *  - ADR 0006: el estado del crédito NUNCA rechaza el pago (liquidado/cancelado/reestructurado →
 *    saldo a favor con observación y alerta). Solo la entrada inválida o un crédito inexistente en la
 *    empresa en contexto ('creditos.no_encontrado') son error; Pagos/Sincronización los dejan en revisión.
 *  - estrategiaExcedente por defecto: saldo_a_favor.
 *  - origenUuid: uuid estable del pago (o del descuento por refinanciamiento). Llave de idempotencia:
 *    el mismo origen devuelve el resultado original sin volver a aplicar.
 *  - clase: PAGO (dinero real) o DESCUENTO (refinanciamiento). Condonaciones: ServicioCredito::condonar().
 *  - operacion: catálogo «Operación» de Lendus (pago_contrato, comision_apertura, acuerdo_cliente,
 *    unificacion, seguros, reestructura, gastos_cobranza, refinanciamiento).
 *  - operador/caja/sesionCaja/ruta/cobertura: atribución de KPI a la persona que cobró, su caja, la
 *    ruta y la cobertura de gestor volante.
 *  - cuentaMedioPago: código de cuenta contable del medio (caja 1.1.01.., banco 1.1.02..). Si se
 *    informa, Créditos contabiliza 'pago.aplicado' en la misma transacción; si es null, la póliza la
 *    arma Pagos con ResultadoAplicacion::importesContables().
 */
final readonly class DatosAplicacionPago
{
    public BigDecimal $monto;

    public CarbonImmutable $fechaValor;

    public function __construct(
        public string $creditoUuid,
        mixed $monto,
        CarbonImmutable|string $fechaValor,
        public string $origenUuid,
        public ?User $operador = null,
        public ClaseTransaccion $clase = ClaseTransaccion::Pago,
        public EstrategiaExcedente $estrategiaExcedente = EstrategiaExcedente::SaldoAFavor,
        public string $operacion = 'pago_contrato',
        public ?int $cajaId = null,
        public ?int $sesionCajaId = null,
        public ?int $rutaId = null,
        public ?int $coberturaId = null,
        public ?string $cuentaMedioPago = null,
        public string $origenTipo = 'pago',
        public ?string $referencia = null,
    ) {
        try {
            $valor = Decimal::desdeEntrada($monto);
            $this->monto = $valor->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|RoundingNecessaryException $e) {
            throw new ErrorCredito('monto_invalido', 'El monto debe ser una cadena decimal con máximo 2 decimales: '.$e->getMessage());
        }
        if (! $this->monto->isPositive()) {
            throw new ErrorCredito('monto_invalido', 'El monto del pago debe ser mayor a cero.');
        }
        if (! $clase->aplicaComoPago()) {
            throw new ErrorCredito('clase_invalida', 'aplicarPago solo admite las clases PAGO y DESCUENTO.');
        }
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $origenUuid)) {
            throw new ErrorCredito('origen_invalido', 'origenUuid debe ser un uuid.');
        }
        $this->fechaValor = is_string($fechaValor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaValor) !== 1 ? throw new ErrorCredito('fecha_invalida', 'Fecha valor inválida (Y-m-d).') : (is_string($fechaValor) ? CarbonImmutable::createFromFormat('!Y-m-d', $fechaValor) ?: throw new ErrorCredito('fecha_invalida', 'Fecha valor inválida.') : $fechaValor->startOfDay());
    }

    /** Copia con otra fecha valor (p. ej. ajustada al desembolso, ADR 0006). */
    public function conFechaValor(CarbonImmutable $fecha): self
    {
        if ($fecha->equalTo($this->fechaValor)) {
            return $this;
        }

        return new self($this->creditoUuid, (string) $this->monto, $fecha, $this->origenUuid, $this->operador, $this->clase,
            $this->estrategiaExcedente, $this->operacion, $this->cajaId, $this->sesionCajaId, $this->rutaId, $this->coberturaId,
            $this->cuentaMedioPago, $this->origenTipo, $this->referencia);
    }
}
