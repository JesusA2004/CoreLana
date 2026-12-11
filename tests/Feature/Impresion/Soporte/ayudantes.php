<?php

use App\Dominios\Impresion\Acciones\CrearPlantillaTicket;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Permisos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Tenancy\ContextoEmpresa;

/*
| Ayudantes de las pruebas del dominio Impresión (prefijo imp*).
*/

if (! function_exists('impEmpresa')) {
    /** Crea una empresa y la deja en contexto. */
    function impEmpresa(array $atributos = []): Empresa
    {
        $empresa = Empresa::factory()->create($atributos);
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $empresa;
    }

    /** Todos los permisos del dominio. */
    function impPermisos(): array
    {
        return array_keys(Permisos::definiciones());
    }

    /**
     * Diseño mínimo válido (v1).
     *
     * @param  list<array<string, mixed>>  $bloques
     * @return array<string, mixed>
     */
    function impDiseno(int $ancho = 58, array $bloques = []): array
    {
        return [
            'version' => 1,
            'ancho_papel' => $ancho,
            'bloques' => $bloques !== [] ? $bloques : [
                ['id' => 'empresa', 'tipo' => 'texto', 'contenido' => '{{empresa.nombre}}', 'estilo' => ['alineacion' => 'centro', 'negrita' => true]],
                ['id' => 'reimp', 'tipo' => 'texto', 'contenido' => 'REIMPRESIÓN {{reimpresion.numero}}', 'visible_si' => ['op' => 'es_reimpresion']],
                ['id' => 'monto', 'tipo' => 'campo', 'etiqueta' => 'Recibido', 'valor' => '{{pago.monto}}'],
                ['id' => 'despues', 'tipo' => 'campo', 'etiqueta' => 'Saldo después', 'valor' => '{{saldo.despues}}'],
                ['id' => 'sep', 'tipo' => 'separador', 'linea' => 'guiones'],
                ['id' => 'qr', 'tipo' => 'qr', 'contenido' => '{{qr.url_validacion}}'],
            ],
        ];
    }

    /** Crea una plantilla en borrador directamente con la acción. */
    function impPlantilla(TipoComprobante $tipo = TipoComprobante::Pago, ?Sucursal $sucursal = null, ?array $diseno = null, string $nombre = 'Ticket de pago', int $ancho = 58): PlantillaTicket
    {
        return app(CrearPlantillaTicket::class)->ejecutar($tipo, $sucursal, $nombre, $ancho, $diseno ?? impDiseno($ancho), null);
    }

    /** PNG generado con GD: fondo blanco, rectángulo negro y degradado horizontal. */
    function impPng(int $ancho = 200, int $alto = 100, bool $transparente = false): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        if ($transparente) {
            imagesavealpha($img, true);
            imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        } else {
            imagefilledrectangle($img, 0, 0, $ancho - 1, $alto - 1, imagecolorallocate($img, 255, 255, 255));
            for ($x = 0; $x < $ancho; $x++) {
                $g = (int) (255 * $x / max(1, $ancho - 1));
                imageline($img, $x, intdiv($alto, 2), $x, $alto - 1, imagecolorallocate($img, $g, $g, $g));
            }
        }
        imagefilledrectangle($img, 4, 4, intdiv($ancho, 3), intdiv($alto, 3), imagecolorallocate($img, 0, 0, 0));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }
}
