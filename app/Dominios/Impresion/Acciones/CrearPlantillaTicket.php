<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/** Crea una plantilla en borrador con un diseño validado. */
final class CrearPlantillaTicket
{
    public function __construct(
        private readonly ValidadorDiseno $validador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  array<string, mixed>  $diseno
     */
    public function ejecutar(TipoComprobante $tipo, ?Sucursal $sucursal, string $nombre, int $anchoPapel, array $diseno, ?int $usuarioId): PlantillaTicket
    {
        $diseno = $this->validador->validar($diseno, $anchoPapel);

        return DB::transaction(function () use ($tipo, $sucursal, $nombre, $anchoPapel, $diseno, $usuarioId): PlantillaTicket {
            $plantilla = PlantillaTicket::create([
                'tipo_comprobante' => $tipo,
                'sucursal_id' => $sucursal?->id,
                'nombre' => $nombre,
                'ancho_papel' => $anchoPapel,
                'estado' => EstadoPlantilla::Borrador,
                'version' => 0,
                'diseno' => $diseno,
                'hash_diseno' => ValidadorDiseno::hash($diseno),
                'creada_por' => $usuarioId,
                'actualizada_por' => $usuarioId,
            ]);

            $this->auditoria->registrar('impresion.plantilla.creada', $plantilla, null, [
                'tipo_comprobante' => $tipo->value,
                'sucursal_id' => $sucursal?->id,
                'ancho_papel' => $anchoPapel,
                'hash_diseno' => $plantilla->hash_diseno,
            ]);

            return $plantilla;
        });
    }
}
