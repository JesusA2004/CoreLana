<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de la API de Rutas: autorización con Autorizador + ámbito, alcance para listados,
 * búsqueda por uuid (bajo AlcanceEmpresa: un uuid de otra empresa responde 404).
 *
 * Privacidad: los datos propios (jornada, recorrido, alertas, visitas del mismo usuario) usan los
 * permisos *_propia; los de otros exigen el permiso de equipo con el ámbito del registro.
 */
abstract class ControladorDominioRutas
{
    public function __construct(
        protected readonly AutorizadorCoreLana $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();

        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito);

        return $usuario;
    }

    /**
     * Propio ⇒ $permisoPropio (sin ámbito); de otro ⇒ $permisoEquipo con el ámbito del registro.
     */
    protected function autorizarPropioOEquipo(Request $request, int $duenoId, string $permisoPropio, string $permisoEquipo, AmbitoOperacion $ambito): User
    {
        $usuario = $this->usuario($request);

        if ($usuario->id === $duenoId && $this->autorizador->puede($usuario, $permisoPropio)) {
            return $usuario;
        }

        $this->autorizador->verificar($usuario, $permisoEquipo, $ambito);

        return $usuario;
    }

    /**
     * Ámbito con el que se autoriza una operación PROPIA sobre una ruta/jornada. Un gestor volante con
     * cobertura vigente (autorizada por un gerente/supervisor del ámbito de la ruta) opera la ruta
     * cubierta aunque su asignación organizacional sea otra sucursal: la cobertura es la delegación
     * de ámbito, así que basta el permiso en la empresa.
     */
    protected function ambitoOperativo(User $usuario, Ruta|JornadaCampo $registro): ?AmbitoOperacion
    {
        if ($registro instanceof JornadaCampo) {
            return $registro->cobertura_id !== null && $registro->usuario_id === $usuario->id ? null : $registro->ambito();
        }

        return app(ResolutorCoberturaRuta::class)->coberturaDeVolante($registro, $usuario->id, CarbonImmutable::now()) !== null
            ? null
            : $registro->ambito();
    }

    protected function alcance(Request $request, string $permiso): AlcanceUsuario
    {
        $usuario = $this->autorizar($request, $permiso);

        return $this->autorizador->alcance($usuario, $permiso, $this->contexto->idRequerido());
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

    protected function idPorUuid(string $tabla, mixed $uuid): ?int
    {
        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        $consulta = DB::table($tabla)->where('uuid', $uuid);

        if ($tabla !== 'users') {
            $consulta->where('empresa_id', $this->contexto->idRequerido());
        }

        $id = $consulta->value('id');

        if ($id === null) {
            throw new ErrorRutas('referencia_invalida', "Referencia inexistente ({$tabla}).");
        }

        return (int) $id;
    }

    protected function dispositivoDelToken(Request $request): ?int
    {
        $token = $this->usuario($request)->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getAttribute('dispositivo_id') : null;

        return $id !== null ? (int) $id : null;
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, $request->integer('por_pagina', 25)));
    }
}
