<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base de las solicitudes del dominio: autoriza (403) ANTES de validar (422) contra el
 * contrato App\Nucleo\Seguridad\Autorizador con ámbito de empresa.
 */
abstract class SolicitudProductos extends FormRequest
{
    abstract protected function permiso(): string;

    public function authorize(): bool
    {
        /** @var User $usuario */
        $usuario = $this->user();
        app(Autorizador::class)->verificar(
            $usuario,
            $this->permiso(),
            AmbitoOperacion::empresa(app(ContextoEmpresa::class)->idRequerido()),
        );

        return true;
    }

    protected function esCreacion(): bool
    {
        return $this->isMethod('post');
    }

    /**
     * 'required' al crear, 'sometimes' al editar.
     */
    protected function requerido(): string
    {
        return $this->esCreacion() ? 'required' : 'sometimes';
    }
}
