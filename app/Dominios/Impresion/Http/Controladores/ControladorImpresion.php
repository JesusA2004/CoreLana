<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Controladores;

use App\Dominios\Impresion\Excepciones\DisenoInvalido;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Base del dominio: autorización en backend (Autorizador) en cada acción, ámbito de
 * sucursal para las variantes por sucursal, búsqueda por uuid y errores → 422.
 */
abstract class ControladorImpresion
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function autorizar(Request $request, string $permiso, ?int $sucursalId = null): User
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User, 401);
        $empresaId = $this->contexto->idRequerido();
        $this->autorizador->verificar($usuario, $permiso, $sucursalId === null ? null : new AmbitoOperacion($empresaId, sucursalId: $sucursalId));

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
        } catch (DisenoInvalido $e) {
            throw new ExcepcionApi(422, 'diseno_invalido', $e->getMessage(), ['errores' => $e->errores]);
        } catch (ErrorImpresion $e) {
            throw new ExcepcionApi(422, $e->codigo, $e->getMessage());
        }
    }
}
