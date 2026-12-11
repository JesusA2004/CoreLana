<?php

namespace App\Nucleo\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Scope global: toda consulta de un modelo multiempresa se filtra por la empresa en contexto.
 */
final class AlcanceEmpresa implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $contexto = app(ContextoEmpresa::class);

        if ($contexto->esSistema()) {
            return;
        }

        $builder->where($model->qualifyColumn('empresa_id'), $contexto->idRequerido());
    }
}
