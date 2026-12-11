<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

final class GuardarTipoNodo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(?TipoNodo $tipo, array $datos): TipoNodo
    {
        $campos = array_intersect_key($datos, array_flip(['clave', 'nombre', 'tipo_base', 'es_movil', 'requiere_geocerca', 'activo']));

        return DB::transaction(function () use ($tipo, $campos): TipoNodo {
            $nuevo = $tipo === null;
            $tipo ??= new TipoNodo(['activo' => true]);
            $antes = $nuevo ? null : $tipo->only(array_keys($campos));
            $tipo->fill($campos)->save();

            $this->auditoria->registrar($nuevo ? 'organizacion.tipo_nodo.creado' : 'organizacion.tipo_nodo.editado', $tipo, $antes, $tipo->only(array_keys($campos)));

            return $tipo;
        });
    }
}
