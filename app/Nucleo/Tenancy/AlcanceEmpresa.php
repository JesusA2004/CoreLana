<?php

namespace App\Nucleo\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Scope global: toda consulta de un modelo multiempresa se filtra por la empresa en contexto.
 *
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
final class AlcanceEmpresa implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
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
