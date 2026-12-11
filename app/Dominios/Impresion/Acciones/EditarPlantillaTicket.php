<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Edita el borrador de trabajo. Lo publicado no cambia hasta publicar de nuevo
 * (las versiones son inmutables).
 */
final class EditarPlantillaTicket
{
    public function __construct(
        private readonly ValidadorDiseno $validador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  array<string, mixed>|null  $diseno
     */
    public function ejecutar(PlantillaTicket $plantilla, ?string $nombre, ?array $diseno, ?int $usuarioId): PlantillaTicket
    {
        if ($diseno !== null) {
            $diseno = $this->validador->validar($diseno, $plantilla->ancho_papel);
        }

        return DB::transaction(function () use ($plantilla, $nombre, $diseno, $usuarioId): PlantillaTicket {
            /** @var PlantillaTicket $bloqueada */
            $bloqueada = PlantillaTicket::query()->whereKey($plantilla->id)->lockForUpdate()->firstOrFail();
            if (! $bloqueada->estado->editable()) {
                throw new ErrorImpresion('plantilla_archivada', 'Una plantilla archivada no se edita; restaure una versión primero.');
            }

            $antes = ['nombre' => $bloqueada->nombre, 'hash_diseno' => $bloqueada->hash_diseno];
            if ($nombre !== null) {
                $bloqueada->nombre = $nombre;
            }
            if ($diseno !== null) {
                $bloqueada->diseno = $diseno;
                $bloqueada->hash_diseno = ValidadorDiseno::hash($diseno);
            }
            $bloqueada->actualizada_por = $usuarioId;
            $bloqueada->save();

            $this->auditoria->registrar('impresion.plantilla.editada', $bloqueada, $antes, ['nombre' => $bloqueada->nombre, 'hash_diseno' => $bloqueada->hash_diseno]);

            return $bloqueada;
        });
    }
}
