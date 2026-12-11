<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Reestructura del MISMO crédito (API para Reestructuras, docs/creditos.md §11): reprograma el saldo
 * como una nueva versión de condiciones + calendario a partir del inicio del periodo en curso.
 *
 *  - $plazo: número de cuotas del calendario nuevo.
 *  - $frecuencia / $tasaAnual: null = se conservan las de la versión vigente.
 *  - $capitalizarIntereses: el interés ordinario vencido (y su IVA) pasa a capital.
 *  - $capitalizarMoratorios: el moratorio (y su IVA) pasa a capital.
 *  - $origenUuid: uuid estable del hecho (solicitud de reestructura): idempotencia del movimiento.
 */
final readonly class DatosNuevaVersionCondiciones
{
    public CarbonImmutable $fecha;

    public ?BigDecimal $tasaAnual;

    public ?CarbonImmutable $fechaPrimerPago;

    public function __construct(
        public string $creditoUuid,
        CarbonImmutable|string $fecha,
        public int $plazo,
        public ?Frecuencia $frecuencia = null,
        BigDecimal|string|null $tasaAnual = null,
        CarbonImmutable|string|null $fechaPrimerPago = null,
        public bool $capitalizarIntereses = false,
        public bool $capitalizarMoratorios = false,
        public string $origenUuid = '',
        public string $motivo = 'reestructura',
        public ?User $operador = null,
        public ?User $autorizadoPor = null,
    ) {
        if ($plazo < 1 || $plazo > 1000) {
            throw new ErrorCredito('plazo_invalido', 'El plazo de la nueva versión debe estar entre 1 y 1000 cuotas.');
        }
        $this->fecha = self::fecha($fecha);
        $this->fechaPrimerPago = $fechaPrimerPago === null ? null : self::fecha($fechaPrimerPago);
        try {
            $this->tasaAnual = $tasaAnual === null ? null : Decimal::tasa(Decimal::desdeEntrada($tasaAnual));
        } catch (InvalidArgumentException $e) {
            throw new ErrorCredito('tasa_invalida', 'La tasa debe ser una cadena decimal (fracción): '.$e->getMessage());
        }
        if ($this->tasaAnual !== null && $this->tasaAnual->isNegative()) {
            throw new ErrorCredito('tasa_invalida', 'La tasa no puede ser negativa.');
        }
    }

    private static function fecha(CarbonImmutable|string $f): CarbonImmutable
    {
        if ($f instanceof CarbonImmutable) {
            return $f->startOfDay();
        }
        try {
            return FechaNegocio::de($f);
        } catch (\Throwable) {
            throw new ErrorCredito('fecha_invalida', 'Fecha inválida (use AAAA-MM-DD).');
        }
    }
}
