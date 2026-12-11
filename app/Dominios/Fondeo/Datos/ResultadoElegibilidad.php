<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Datos;

use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use Brick\Math\BigDecimal;

/**
 * Resultado de evaluar una fuente contra un crédito. `motivos` explica cada criterio incumplido
 * (códigos estables: estado, moneda, producto, sucursal, monto_minimo, monto_maximo, plazo,
 * limite_exposicion, porcentaje_cartera, sin_linea_disponible).
 */
final readonly class ResultadoElegibilidad
{
    /**
     * @param  list<string>  $motivos
     */
    public function __construct(
        public FuenteFondeo $fuente,
        public bool $elegible,
        public array $motivos,
        public BigDecimal $disponibleLineas,
        public BigDecimal $exposicionActual,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'fuente_uuid' => $this->fuente->uuid,
            'clave' => $this->fuente->clave,
            'nombre' => $this->fuente->nombre,
            'tipo' => $this->fuente->tipo->value,
            'prioridad' => $this->fuente->prioridad,
            'elegible' => $this->elegible,
            'motivos' => $this->motivos,
            'disponible_lineas' => (string) $this->disponibleLineas,
            'exposicion_actual' => (string) $this->exposicionActual,
        ];
    }
}
