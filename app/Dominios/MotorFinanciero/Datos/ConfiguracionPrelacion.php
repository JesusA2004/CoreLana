<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\EstrategiaPrelacion;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;

/**
 * Orden de prelación de pagos de una versión de producto.
 */
final readonly class ConfiguracionPrelacion
{
    /** @var list<TipoConcepto> */
    public array $orden;

    /**
     * @param  list<TipoConcepto>|null  $orden  null = TipoConcepto::prelacionPorDefecto()
     */
    public function __construct(
        public EstrategiaPrelacion $estrategia = EstrategiaPrelacion::PorCuota,
        ?array $orden = null,
    ) {
        $orden ??= TipoConcepto::prelacionPorDefecto();
        if ($orden === []) {
            throw new ExcepcionMotorFinanciero('El orden de prelación no puede estar vacío.');
        }
        if (count(array_unique(array_map(fn (TipoConcepto $t) => $t->value, $orden))) !== count($orden)) {
            throw new ExcepcionMotorFinanciero('El orden de prelación tiene conceptos repetidos.');
        }
        $this->orden = $orden;
    }
}
