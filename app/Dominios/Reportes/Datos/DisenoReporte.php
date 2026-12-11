<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

use App\Dominios\Reportes\Enums\TipoColumna;

/**
 * Diseño resuelto de un reporte: columnas visibles (orden, encabezado y formato), agrupación con
 * subtotales, orden efectivo y opciones de PDF. Se congela en solicitudes_reporte.diseno al solicitar
 * para que el resultado no cambie si la vista se edita mientras el reporte está en cola.
 */
final readonly class DisenoReporte
{
    /**
     * @param  list<Columna>  $columnas
     * @param  list<string>  $agrupar
     * @param  list<array{0: string, 1: string}>  $orden  orden efectivo (grupos primero)
     * @param  array<string, string>  $etiquetasGrupo  clave de grupo => encabezado
     */
    public function __construct(
        public array $columnas,
        public array $agrupar = [],
        public array $orden = [],
        public bool $totales = true,
        public ?string $titulo = null,
        public ?string $subtitulo = null,
        public string $orientacion = 'horizontal',
        public string $papel = 'Letter',
        public array $etiquetasGrupo = [],
        public bool $layoutFijo = false,
    ) {}

    /**
     * @return list<string>
     */
    public function claves(): array
    {
        return array_map(fn (Columna $c) => $c->clave, $this->columnas);
    }

    public function tieneTotalizables(): bool
    {
        foreach ($this->columnas as $c) {
            if ($c->totalizable) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'columnas' => array_map(fn (Columna $c) => $c->aArreglo(), $this->columnas),
            'agrupar' => $this->agrupar,
            'orden' => $this->orden,
            'totales' => $this->totales,
            'titulo' => $this->titulo,
            'subtitulo' => $this->subtitulo,
            'orientacion' => $this->orientacion,
            'papel' => $this->papel,
            'etiquetas_grupo' => $this->etiquetasGrupo,
            'layout_fijo' => $this->layoutFijo,
        ];
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function desdeArreglo(array $d): self
    {
        /** @var list<array{clave: string, encabezado: string, tipo: string, totalizable: bool}> $columnas */
        $columnas = $d['columnas'] ?? [];
        /** @var list<string> $agrupar */
        $agrupar = $d['agrupar'] ?? [];
        /** @var list<array{0: string, 1: string}> $orden */
        $orden = $d['orden'] ?? [];
        /** @var array<string, string> $etiquetas */
        $etiquetas = $d['etiquetas_grupo'] ?? [];

        return new self(
            array_map(fn (array $c) => new Columna($c['clave'], $c['encabezado'], TipoColumna::from($c['tipo']), $c['totalizable']), $columnas),
            $agrupar,
            $orden,
            (bool) ($d['totales'] ?? true),
            isset($d['titulo']) ? (string) $d['titulo'] : null,
            isset($d['subtitulo']) ? (string) $d['subtitulo'] : null,
            (string) ($d['orientacion'] ?? 'horizontal'),
            (string) ($d['papel'] ?? 'Letter'),
            $etiquetas,
            (bool) ($d['layout_fijo'] ?? false),
        );
    }
}
