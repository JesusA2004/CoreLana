<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * Arma lo que el motor TS necesita para la vista previa: el diseño (ya validado), datos de
 * ejemplo del catálogo con los datos reales de la empresa/sucursal encima, el escenario
 * elegido y los recursos rasterizados. El render ocurre en el navegador (mismo motor que la app).
 */
final class ConstructorVistaPrevia
{
    public function __construct(
        private readonly RecursosRaster $recursos,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array<string, mixed>  $diseno  validado
     * @return array<string, mixed>
     */
    public function construir(array $diseno, ?string $escenario, ?Sucursal $sucursal, bool $reimpresion = false): array
    {
        /** @var Empresa $empresa */
        $empresa = Empresa::query()->findOrFail($this->contexto->idRequerido());
        $sobre = ['empresa' => array_filter(['nombre' => $empresa->nombre_comercial, 'rfc' => $empresa->rfc])];
        if ($sucursal !== null) {
            $sobre['sucursal'] = ['nombre' => $sucursal->nombre];
        }
        $datos = CatalogoVariablesTicket::datosEjemplo($escenario, $sobre);
        if ($reimpresion && ! isset($datos['reimpresion']['numero'])) {
            $datos['reimpresion'] = ['numero' => 1];
        }
        $ancho = (int) $diseno['ancho_papel'];

        return [
            'diseno' => $diseno,
            'datos' => $datos,
            'escenario' => $escenario,
            'ancho_px' => ValidadorDiseno::ANCHO_PX[$ancho] ?? 384,
            'recursos' => (object) $this->recursos->cargar(ValidadorDiseno::recursosReferenciados($diseno)),
            'escenarios' => array_map(fn (array $e) => $e['descripcion'], CatalogoVariablesTicket::catalogo()['escenarios']),
        ];
    }
}
