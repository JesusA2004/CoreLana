<?php

namespace App\Dominios\MotorFinanciero\Datos;

/**
 * Puntos de redondeo de la tabla de amortización. Cada concepto configurado
 * tiene además su propio redondeo (ver ConceptoConfigurado).
 */
final readonly class ConfiguracionRedondeo
{
    public Redondeo $cuota;

    public Redondeo $capital;

    public Redondeo $interes;

    public Redondeo $iva;

    public function __construct(
        ?Redondeo $cuota = null,
        ?Redondeo $capital = null,
        ?Redondeo $interes = null,
        ?Redondeo $iva = null,
    ) {
        $this->cuota = $cuota ?? Redondeo::comercial();
        $this->capital = $capital ?? Redondeo::comercial();
        $this->interes = $interes ?? Redondeo::comercial();
        $this->iva = $iva ?? Redondeo::comercial();
    }
}
