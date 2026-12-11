<?php

namespace App\Nucleo\Documentos;

use InvalidArgumentException;

/**
 * Opciones de impresión de un PDF. Márgenes en milímetros.
 *
 * El pie por defecto incluye "Página X de Y" (plantilla de pie de Chrome: clases pageNumber
 * y totalPages) y, si se indica, una leyenda fija visible en todas las páginas.
 */
final readonly class OpcionesPdf
{
    public const FORMATOS = ['A4', 'Letter'];

    public function __construct(
        public string $formato = 'Letter',
        public bool $horizontal = false,
        public float $margenSuperior = 18,
        public float $margenDerecho = 15,
        public float $margenInferior = 20,
        public float $margenIzquierdo = 15,
        public ?string $encabezadoHtml = null,
        public ?string $pieHtml = null,
        public bool $imprimirFondo = true,
        public ?int $timeoutSegundos = null,
        public ?string $leyendaPie = null,
        public bool $numerarPaginas = true,
    ) {
        if (! in_array($formato, self::FORMATOS, true)) {
            throw new InvalidArgumentException('Formato de PDF no soportado: use A4 o Letter.');
        }
    }

    public static function carta(?string $leyendaPie = null): self
    {
        return new self(formato: 'Letter', leyendaPie: $leyendaPie);
    }

    public static function a4(?string $leyendaPie = null): self
    {
        return new self(formato: 'A4', leyendaPie: $leyendaPie);
    }

    /**
     * HTML del pie de página (plantilla de Chrome). Estilos en línea: Chrome no aplica CSS
     * del documento al pie.
     */
    public function pieEfectivo(): ?string
    {
        if ($this->pieHtml !== null) {
            return $this->pieHtml;
        }
        if (! $this->numerarPaginas && $this->leyendaPie === null) {
            return null;
        }

        $leyenda = $this->leyendaPie === null ? '' : '<span style="font-weight:700;color:#b91c1c;">'.e($this->leyendaPie).'</span>';
        $paginas = $this->numerarPaginas ? '<span>Página <span class="pageNumber"></span> de <span class="totalPages"></span></span>' : '';

        return '<div style="font-family:Helvetica,Arial,sans-serif;font-size:8px;color:#475569;width:100%;padding:0 15mm;display:flex;justify-content:space-between;">'
            .$leyenda.$paginas.'</div>';
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public static function desdeArreglo(array $datos): self
    {
        // Claves = nombres de los parámetros del constructor (argumentos nombrados).
        return new self(...$datos);
    }
}
