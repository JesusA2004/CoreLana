<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\PlantillaContrato;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

/**
 * Registro de plantillas de contrato (vista Blade + versión). Activar una plantilla desactiva
 * la anterior del mismo producto (o la general). Los contratos guardan plantilla y versión.
 */
final class GestionarPlantillasContrato
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos  Validados: codigo, version, vista, es_ejemplo?, producto_crediticio_id?
     */
    public function registrar(array $datos, User $usuario): PlantillaContrato
    {
        if (! View::exists((string) $datos['vista'])) {
            throw ErrorOriginacion::validacion(['vista' => ['La vista de la plantilla no existe.']]);
        }

        return DB::transaction(function () use ($datos, $usuario) {
            $productoId = $datos['producto_crediticio_id'] ?? null;
            PlantillaContrato::query()->where('activa', true)
                ->when($productoId === null, fn ($q) => $q->whereNull('producto_crediticio_id'), fn ($q) => $q->where('producto_crediticio_id', $productoId))
                ->lockForUpdate()->update(['activa' => false]);

            $plantilla = PlantillaContrato::create([
                'producto_crediticio_id' => $productoId,
                'codigo' => $datos['codigo'],
                'version' => $datos['version'],
                'vista' => $datos['vista'],
                'es_ejemplo' => $datos['es_ejemplo'] ?? false,
                'activa' => true,
                'registrada_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.plantilla_contrato.registrada', $plantilla, null, $plantilla->only(['codigo', 'version', 'vista', 'es_ejemplo']));

            return $plantilla;
        });
    }
}
