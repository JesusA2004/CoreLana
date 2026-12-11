<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Datos;

use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Datos de negocio de un gasto (alta o edición de borrador). Ids internos ya resueltos por el
 * controlador a partir de los uuid públicos.
 *
 *  - subtotal / iva: cadenas decimales (máx. 2 decimales); un float se rechaza. total = subtotal + iva.
 *  - montoEmpleado: parte que absorbe el empleado (Lendus «Monto pagado empleado»); la empresa paga
 *    (de caja o banco) monto_empresa = total − montoEmpleado, que debe ser > 0.
 *  - alcance (NULL = el de la categoría), colaborador/ruta atribuidos y prorrateo opcional sobre
 *    monto_empresa (porcentajes o montos; el servicio completa el otro valor y verifica la suma).
 */
final readonly class DatosGasto
{
    public BigDecimal $subtotal;

    public BigDecimal $iva;

    public BigDecimal $total;

    public BigDecimal $montoEmpleado;

    public BigDecimal $montoEmpresa;

    public CarbonImmutable $fechaGasto;

    public function __construct(
        public int $sucursalId,
        public int $categoriaId,
        public string $concepto,
        BigNumber|int|string|float $subtotal,
        BigNumber|int|string|float|null $iva,
        DateTimeInterface|string $fechaGasto,
        public MedioPagoGasto $medioPago,
        public ?int $nodoOperativoId = null,
        public ?int $centroCostoId = null,
        public ?int $proveedorId = null,
        public ?int $cuentaBancariaId = null,
        BigNumber|int|string|float|null $montoEmpleado = null,
        public ?string $observacion = null,
        public ?string $justificacion = null,
        public string $moneda = 'MXN',
        public ?int $sucursalDestinoId = null,
        public ?AlcanceAtribucionGasto $alcance = null,
        public ?int $atribuidoUsuarioId = null,
        public ?int $atribuidoRutaId = null,
        /** @var list<DatosProrrateo> */
        public array $prorrateo = [],
    ) {
        $this->subtotal = self::monto($subtotal, 'subtotal');
        $this->iva = self::monto($iva ?? '0', 'iva');
        $this->total = $this->subtotal->plus($this->iva);
        $this->montoEmpleado = self::monto($montoEmpleado ?? '0', 'monto_empleado');
        $this->montoEmpresa = $this->total->minus($this->montoEmpleado);

        if (! $this->total->isPositive()) {
            throw new InvalidArgumentException('El total del gasto debe ser mayor a cero.');
        }
        if (! $this->montoEmpresa->isPositive()) {
            throw new InvalidArgumentException('La parte que paga la empresa debe ser mayor a cero (monto_empleado < total).');
        }
        if (trim($concepto) === '') {
            throw new InvalidArgumentException('El concepto del gasto es obligatorio.');
        }
        if (! preg_match('/^[A-Z]{3}$/', $moneda)) {
            throw new InvalidArgumentException('Moneda inválida.');
        }

        $this->fechaGasto = is_string($fechaGasto)
            ? (CarbonImmutable::createFromFormat('!Y-m-d', $fechaGasto) ?: throw new InvalidArgumentException('fecha_gasto inválida.'))
            : CarbonImmutable::instance($fechaGasto)->startOfDay();
    }

    private static function monto(mixed $valor, string $campo): BigDecimal
    {
        $decimal = Decimal::desdeEntrada($valor);
        if ($decimal->isNegative()) {
            throw new InvalidArgumentException("El campo {$campo} no puede ser negativo.");
        }
        try {
            return $decimal->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException("El campo {$campo} admite máximo 2 decimales.");
        }
    }
}
