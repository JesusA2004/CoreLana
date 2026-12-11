<?php

namespace App\Nucleo\Tenancy;

use App\Dominios\Organizacion\Modelos\Empresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trait obligatorio para todo modelo de datos de negocio con columna empresa_id.
 *
 *  - Aplica AlcanceEmpresa (falla cerrado sin contexto).
 *  - Asigna empresa_id al crear y PROHÍBE asignar una empresa distinta a la del contexto.
 *  - Prohíbe cambiar empresa_id de un registro existente.
 *
 * @mixin Model
 */
trait PerteneceAEmpresa
{
    public static function bootPerteneceAEmpresa(): void
    {
        static::addGlobalScope(new AlcanceEmpresa);

        static::creating(function (Model $modelo): void {
            $contexto = app(ContextoEmpresa::class);

            if ($contexto->esSistema() && $modelo->getAttribute('empresa_id') !== null) {
                return;
            }

            $empresaContexto = $contexto->idRequerido();
            $asignada = $modelo->getAttribute('empresa_id');

            if ($asignada !== null && (int) $asignada !== $empresaContexto) {
                throw new SinContextoEmpresa('Intento de crear un registro en una empresa distinta a la del contexto.');
            }

            $modelo->setAttribute('empresa_id', $empresaContexto);
        });

        static::updating(function (Model $modelo): void {
            if ($modelo->isDirty('empresa_id')) {
                throw new SinContextoEmpresa('No se permite mover registros entre empresas.');
            }
        });
    }

    /**
     * @return BelongsTo<Empresa, $this>
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
