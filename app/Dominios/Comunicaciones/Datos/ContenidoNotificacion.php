<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;

/**
 * Contenido literal (sin plantilla guardada). Igual se procesa con el renderizador
 * seguro: admite solo los marcadores de la lista blanca.
 */
final readonly class ContenidoNotificacion
{
    public function __construct(
        public string $titulo,
        public string $cuerpo,
        public CategoriaNotificacion $categoria,
        public ?string $asunto = null,
    ) {}
}
