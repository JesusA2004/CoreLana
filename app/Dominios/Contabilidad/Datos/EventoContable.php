<?php

namespace App\Dominios\Contabilidad\Datos;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Hecho financiero a contabilizar por MotorContabilizacion::contabilizar().
 *
 * Contrato con los demás dominios:
 *  - empresaId:     empresa del hecho (debe coincidir con la del contexto si hay uno).
 *  - tipo:          nombre del evento, p. ej. 'pago.aplicado' (ver docs/reglas-contables.md).
 *  - uuidOrigen:    uuid ESTABLE del hecho (pago, desembolso, devengo...). Llave de idempotencia:
 *                   el mismo (tipo, uuidOrigen) siempre devuelve la misma póliza.
 *  - fechaContable: fecha de negocio (date) en la zona de la empresa.
 *  - importes:      concepto => importe decimal (cadena, >= 0, máx. 2 decimales). Ceros se ignoran.
 *  - moneda / tipoCambio: moneda del hecho y su tipo de cambio a moneda base (1 si es la base).
 *  - dimensiones:   sucursal, nodo, producto (+ versión para elegir la regla), centro de costos.
 *  - terceros:      rol => TerceroContable. 'principal' aplica a toda partida sin rol específico;
 *                   las líneas de regla pueden pedir otro rol (p. ej. credito_anterior) o el rol
 *                   igual al nombre de la variable de cuenta (p. ej. 'medio_pago' => caja/cuenta bancaria).
 *  - cuentas:       variable => código de cuenta, p. ej. ['medio_pago' => '1.1.02.01'].
 */
final readonly class EventoContable
{
    public CarbonImmutable $fechaContable;

    /** @var array<string, BigDecimal> */
    public array $importes;

    public BigDecimal $tipoCambio;

    /** @var array<string, TerceroContable> */
    public array $terceros;

    /** @var array<string, string> */
    public array $cuentas;

    /**
     * Las colecciones se reciben sin tipar y se validan aquí (los llamadores pueden venir de
     * cargas JSON/outbox): concepto => importe, rol => TerceroContable, variable => código.
     *
     * @param  array<array-key, mixed>  $importes
     * @param  array<array-key, mixed>  $terceros
     * @param  array<array-key, mixed>  $cuentas
     */
    public function __construct(
        public int $empresaId,
        public string $tipo,
        public string $uuidOrigen,
        DateTimeInterface|string $fechaContable,
        array $importes,
        public string $moneda = 'MXN',
        BigNumber|string|int $tipoCambio = '1',
        public DimensionesContables $dimensiones = new DimensionesContables,
        array $terceros = [],
        array $cuentas = [],
        public ?string $concepto = null,
        public ?int $usuarioId = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $tipo) || strlen($tipo) > 100) {
            throw new InvalidArgumentException("Tipo de evento contable inválido: [{$tipo}]");
        }
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuidOrigen)) {
            throw new InvalidArgumentException("uuid de origen inválido: [{$uuidOrigen}]");
        }
        if (! preg_match('/^[A-Z]{3}$/', $moneda)) {
            throw new InvalidArgumentException("Moneda inválida: [{$moneda}]");
        }

        $this->fechaContable = is_string($fechaContable)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $fechaContable) ?: throw new InvalidArgumentException("Fecha contable inválida: [{$fechaContable}]")
            : CarbonImmutable::instance($fechaContable)->startOfDay();

        $tc = Decimal::desdeEntrada($tipoCambio);
        if (! $tc->isPositive()) {
            throw new InvalidArgumentException('El tipo de cambio debe ser mayor a cero.');
        }
        $this->tipoCambio = $tc;

        if ($importes === []) {
            throw new InvalidArgumentException('El evento contable no tiene importes.');
        }

        $normalizados = [];
        foreach ($importes as $concepto => $importe) {
            if (! is_string($concepto) || ! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $concepto)) {
                throw new InvalidArgumentException('Concepto inválido: ['.$concepto.']');
            }
            $valor = Decimal::desdeEntrada($importe);
            if ($valor->isNegative()) {
                throw new InvalidArgumentException("El importe del concepto [{$concepto}] no puede ser negativo; use el concepto/evento contrario.");
            }
            try {
                $normalizados[$concepto] = $valor->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
            } catch (RoundingNecessaryException) {
                throw new InvalidArgumentException("El importe del concepto [{$concepto}] tiene más de 2 decimales: redondee en el dominio de origen.");
            }
        }
        $this->importes = $normalizados;

        $listaTerceros = [];
        foreach ($terceros as $rol => $tercero) {
            if (! is_string($rol) || ! $tercero instanceof TerceroContable) {
                throw new InvalidArgumentException('terceros debe ser un mapa rol => TerceroContable.');
            }
            $listaTerceros[$rol] = $tercero;
        }
        $this->terceros = $listaTerceros;

        $listaCuentas = [];
        foreach ($cuentas as $variable => $codigo) {
            if (! is_string($variable) || ! is_string($codigo) || $codigo === '') {
                throw new InvalidArgumentException('cuentas debe ser un mapa variable => código de cuenta.');
            }
            $listaCuentas[$variable] = $codigo;
        }
        $this->cuentas = $listaCuentas;
    }

    /**
     * Contenido canónico (para detectar que un uuid se reutilizó con datos distintos).
     *
     * @return array<string, mixed>
     */
    public function contenidoCanonico(): array
    {
        $importes = array_map(fn (BigDecimal $v) => (string) $v, $this->importes);
        $importes = array_filter($importes, fn (string $v) => $v !== '0.00');
        ksort($importes);

        $terceros = array_map(fn (TerceroContable $t) => $t->aArreglo(), $this->terceros);
        ksort($terceros);
        $cuentas = $this->cuentas;
        ksort($cuentas);

        return [
            'empresa_id' => $this->empresaId,
            'tipo' => $this->tipo,
            'uuid_origen' => strtolower($this->uuidOrigen),
            'fecha_contable' => $this->fechaContable->toDateString(),
            'moneda' => $this->moneda,
            'tipo_cambio' => (string) $this->tipoCambio->strippedOfTrailingZeros(),
            'importes' => $importes,
            'dimensiones' => $this->dimensiones->aArreglo(),
            'terceros' => $terceros,
            'cuentas' => $cuentas,
        ];
    }

    public function hash(): string
    {
        return hash('sha256', json_encode($this->contenidoCanonico(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
