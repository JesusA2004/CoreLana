<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

use App\Dominios\Reportes\Enums\TipoColumna;

/**
 * Columna del catálogo de una DefinicionReporte. `clave` es la llave del arreglo que entrega el
 * generador de filas; `encabezado` es el texto por omisión (en los layouts Lendus, texto idéntico al
 * de Lendus, erratas incluidas). `totalizable` = participa en subtotales/total general.
 */
final readonly class Columna
{
    public bool $totalizable;

    public function __construct(
        public string $clave,
        public string $encabezado,
        public TipoColumna $tipo = TipoColumna::Texto,
        ?bool $totalizable = null,
        public ?float $ancho = null,
    ) {
        $this->totalizable = $totalizable ?? $tipo === TipoColumna::Monto;
    }

    public function conEncabezado(string $encabezado): self
    {
        return new self($this->clave, $encabezado, $this->tipo, $this->totalizable, $this->ancho);
    }

    public function conTipo(TipoColumna $tipo): self
    {
        return new self($this->clave, $this->encabezado, $tipo, $this->totalizable && $tipo->esNumerico(), $this->ancho);
    }

    /**
     * @return array{clave: string, encabezado: string, tipo: string, totalizable: bool}
     */
    public function aArreglo(): array
    {
        return ['clave' => $this->clave, 'encabezado' => $this->encabezado, 'tipo' => $this->tipo->value, 'totalizable' => $this->totalizable];
    }
}
