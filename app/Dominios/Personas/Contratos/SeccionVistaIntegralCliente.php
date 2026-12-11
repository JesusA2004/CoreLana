<?php

namespace App\Dominios\Personas\Contratos;

use App\Dominios\Personas\Modelos\Cliente;
use App\Models\User;

/**
 * Punto de extensión de la vista integral del cliente (GET /clientes/{uuid}/vista-integral).
 *
 * Otros dominios (Créditos, Pagos, Cobranza) agregan secciones registrando su
 * implementación con la etiqueta del contenedor:
 *
 *   $this->app->tag([ResumenFinancieroCliente::class], SeccionVistaIntegralCliente::ETIQUETA);
 *
 * Cada sección decide su propia autorización con el usuario recibido y devuelve null
 * si el usuario no debe verla. Montos como cadenas decimales.
 */
interface SeccionVistaIntegralCliente
{
    public const ETIQUETA = 'personas.vista_integral';

    /** Clave de la sección en la respuesta, p. ej. "resumen_financiero". */
    public function clave(): string;

    /**
     * @return array<string, mixed>|null
     */
    public function datos(Cliente $cliente, User $usuario): ?array;
}
