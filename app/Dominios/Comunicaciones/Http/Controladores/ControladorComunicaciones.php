<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Excepciones\PlantillaInvalida;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Base de los controladores del dominio: autorización de backend (Autorizador) en cada
 * acción, búsqueda por uuid bajo el AlcanceEmpresa y errores de negocio → 422.
 */
abstract class ControladorComunicaciones
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User, 401);

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso): User
    {
        $usuario = $this->usuario($request);
        // Sin ámbito explícito: la empresa en contexto. Los usuarios cliente de la app no admiten
        // ámbito organizacional (el Autorizador lo rechazaría); lo propio lo filtra cada acción.
        $this->contexto->idRequerido();
        $this->autorizador->verificar($usuario, $permiso);

        return $usuario;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $clase
     * @return T
     */
    protected function buscar(string $clase, string $uuid): Model
    {
        /** @var T $modelo */
        $modelo = $clase::query()->where('uuid', $uuid)->firstOrFail();

        return $modelo;
    }

    /**
     * @template R
     *
     * @param  Closure(): R  $accion
     * @return R
     */
    protected function ejecutar(Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (PlantillaInvalida $e) {
            throw new ExcepcionApi(422, 'plantilla_invalida', $e->getMessage(), ['errores' => $e->errores]);
        } catch (InvalidArgumentException $e) {
            throw new ExcepcionApi(422, 'regla_comunicaciones', $e->getMessage());
        }
    }
}
