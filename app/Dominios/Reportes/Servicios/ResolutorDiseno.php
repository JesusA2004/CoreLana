<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\DisenoReporte;
use App\Dominios\Reportes\Enums\TipoColumna;
use App\Dominios\Reportes\Excepciones\ErrorReportes;

/**
 * Valida una configuración de vista contra el catálogo de columnas de la definición y produce el
 * DisenoReporte efectivo. Configuración (vistas_reporte.configuracion):
 *   columnas: [{clave, titulo?, formato? (moneda|fecha|porcentaje|texto|numero|entero)}]  (orden = orden visual)
 *   agrupar:  [clave, ...]  (hasta 3 niveles, columnas ordenables) → subtotales por nivel
 *   orden:    [{columna, direccion: asc|desc}]
 *   totales:  bool (total general)
 *   filtros:  {parámetro: valor} (valores por omisión; los del usuario al ejecutar ganan)
 *   pdf:      {orientacion: vertical|horizontal, papel: Letter|A4, titulo?, subtitulo?}
 * Los layouts fijos (Lendus) ignoran cualquier personalización.
 */
final class ResolutorDiseno
{
    public const MAX_NIVELES = 3;

    /**
     * @param  array<string, mixed>|null  $configuracion
     */
    public function resolver(DefinicionReporte $definicion, ?array $configuracion = null): DisenoReporte
    {
        $catalogo = [];
        foreach ($definicion->columnas() as $columna) {
            $catalogo[$columna->clave] = $columna;
        }

        if ($definicion->esLayoutFijo()) {
            if ($configuracion !== null && $configuracion !== []) {
                throw new ErrorReportes('layout_fijo', 'El layout compatible Lendus es fijo: no admite diseños personalizados.');
            }

            return new DisenoReporte(array_values($catalogo), [], $this->orden($definicion, [], $definicion->disenoPredeterminado()['orden'] ?? []), false, $definicion->nombre(), layoutFijo: true);
        }

        $config = array_replace($definicion->disenoPredeterminado(), $configuracion ?? []);
        $this->validarForma($config);

        $columnas = [];
        /** @var list<string|array<string, mixed>> $pedidas */
        $pedidas = $config['columnas'] ?? array_keys($catalogo);
        foreach ($pedidas as $pedida) {
            $p = is_string($pedida) ? ['clave' => $pedida] : $pedida;
            $clave = (string) ($p['clave'] ?? '');
            $base = $catalogo[$clave] ?? throw new ErrorReportes('columna_invalida', "La columna «{$clave}» no existe en el reporte.", ['columna' => $clave]);
            if (isset($columnas[$clave])) {
                throw new ErrorReportes('columna_repetida', "La columna «{$clave}» está repetida.", ['columna' => $clave]);
            }
            if (isset($p['titulo']) && trim((string) $p['titulo']) !== '') {
                $base = $base->conEncabezado(mb_substr(trim((string) $p['titulo']), 0, 80));
            }
            if (isset($p['formato'])) {
                $base = $base->conTipo(TipoColumna::desdeFormatoVista((string) $p['formato']));
            }
            $columnas[$clave] = $base;
        }
        if ($columnas === []) {
            throw new ErrorReportes('sin_columnas', 'Seleccione al menos una columna.');
        }

        /** @var list<string> $agrupar */
        $agrupar = array_values($config['agrupar'] ?? []);
        if (count($agrupar) > self::MAX_NIVELES) {
            throw new ErrorReportes('agrupacion_invalida', 'Se permiten hasta '.self::MAX_NIVELES.' niveles de agrupación.');
        }
        $etiquetas = [];
        foreach ($agrupar as $grupo) {
            if (! isset($catalogo[$grupo]) || ! in_array($grupo, $definicion->ordenables(), true)) {
                throw new ErrorReportes('agrupacion_invalida', "No se puede agrupar por «{$grupo}».", ['columna' => $grupo]);
            }
            $etiquetas[$grupo] = ($columnas[$grupo] ?? $catalogo[$grupo])->encabezado;
        }

        $pdf = is_array($config['pdf'] ?? null) ? $config['pdf'] : [];

        return new DisenoReporte(
            array_values($columnas),
            $agrupar,
            $this->orden($definicion, $agrupar, $config['orden'] ?? []),
            (bool) ($config['totales'] ?? true),
            isset($pdf['titulo']) ? mb_substr((string) $pdf['titulo'], 0, 150) : $definicion->nombre(),
            isset($pdf['subtitulo']) ? mb_substr((string) $pdf['subtitulo'], 0, 200) : null,
            ($pdf['orientacion'] ?? 'horizontal') === 'vertical' ? 'vertical' : 'horizontal',
            ($pdf['papel'] ?? 'Letter') === 'A4' ? 'A4' : 'Letter',
            $etiquetas,
        );
    }

    /**
     * Valores por omisión de filtros de la vista (se combinan con los del usuario al ejecutar).
     *
     * @param  array<string, mixed>|null  $configuracion
     * @return array<string, mixed>
     */
    public function filtros(?array $configuracion): array
    {
        $filtros = $configuracion['filtros'] ?? [];

        return is_array($filtros) ? $filtros : [];
    }

    /**
     * Valida la configuración completa (usada al guardar una vista).
     *
     * @param  array<string, mixed>  $configuracion
     */
    public function validar(DefinicionReporte $definicion, array $configuracion): DisenoReporte
    {
        return $this->resolver($definicion, $configuracion);
    }

    /**
     * @param  list<string>  $agrupar
     * @return list<array{0: string, 1: string}>
     */
    private function orden(DefinicionReporte $definicion, array $agrupar, mixed $orden): array
    {
        $resultado = [];
        $vistas = [];
        foreach ($agrupar as $grupo) {
            $resultado[] = [$grupo, 'asc'];
            $vistas[$grupo] = true;
        }
        foreach (is_array($orden) ? $orden : [] as $o) {
            [$columna, $direccion] = is_array($o) && array_is_list($o)
                ? [(string) ($o[0] ?? ''), (string) ($o[1] ?? 'asc')]
                : [(string) (is_array($o) ? ($o['columna'] ?? '') : ''), (string) (is_array($o) ? ($o['direccion'] ?? 'asc') : 'asc')];
            if (! in_array($columna, $definicion->ordenables(), true)) {
                throw new ErrorReportes('orden_invalido', "No se puede ordenar por «{$columna}».", ['columna' => $columna]);
            }
            if (! isset($vistas[$columna])) {
                $resultado[] = [$columna, strtolower($direccion) === 'desc' ? 'desc' : 'asc'];
                $vistas[$columna] = true;
            }
        }

        return $resultado;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function validarForma(array $config): void
    {
        foreach (['columnas', 'agrupar', 'orden', 'filtros', 'pdf'] as $clave) {
            if (isset($config[$clave]) && ! is_array($config[$clave])) {
                throw new ErrorReportes('diseno_invalido', "La sección «{$clave}» del diseño es inválida.");
            }
        }
        foreach ((array) ($config['columnas'] ?? []) as $c) {
            if (is_array($c) && isset($c['formato']) && ! in_array($c['formato'], TipoColumna::FORMATOS_VISTA, true)) {
                throw new ErrorReportes('formato_invalido', 'Formato de columna inválido: use '.implode(', ', TipoColumna::FORMATOS_VISTA).'.');
            }
        }
    }

    /**
     * @return array<string, Columna>
     */
    public static function porClave(DisenoReporte $diseno): array
    {
        $r = [];
        foreach ($diseno->columnas as $c) {
            $r[$c->clave] = $c;
        }

        return $r;
    }
}
