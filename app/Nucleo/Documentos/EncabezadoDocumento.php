<?php

namespace App\Nucleo\Documentos;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Datos estándar que espera el layout pdf.layouts.documento:
 *
 *   'empresa'   => ['nombre_comercial', 'razon_social', 'rfc']
 *   'documento' => ['titulo', 'folio', 'fecha', 'leyenda' (opcional, p. ej. plantilla de ejemplo)]
 *
 *   $datos = EncabezadoDocumento::datos('Contrato de crédito', $folio) + ['contrato' => [...]];
 */
final class EncabezadoDocumento
{
    /**
     * @return array{empresa: array{nombre_comercial: string, razon_social: string, rfc: string|null}, documento: array{titulo: string, folio: string|null, fecha: string, leyenda: string|null}}
     */
    public static function datos(string $titulo, ?string $folio = null, ?CarbonInterface $fecha = null, ?string $leyenda = null): array
    {
        /** @var Empresa $empresa */
        $empresa = Empresa::query()->findOrFail(app(ContextoEmpresa::class)->idRequerido());
        $zona = $empresa->zona_horaria ?: config('app.timezone');

        return [
            'empresa' => [
                'nombre_comercial' => $empresa->nombre_comercial,
                'razon_social' => $empresa->razon_social,
                'rfc' => $empresa->rfc,
            ],
            'documento' => [
                'titulo' => $titulo,
                'folio' => $folio,
                'fecha' => ($fecha ?? Carbon::now())->setTimezone($zona)->format('d/m/Y'),
                'leyenda' => $leyenda,
            ],
        ];
    }
}
