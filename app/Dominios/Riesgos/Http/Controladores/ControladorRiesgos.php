<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Riesgos: autorización por acción en el ámbito de la empresa,
 * Idempotency-Key en operaciones con costo/efecto (consulta a buró) y búsqueda por uuid
 * (otra empresa ⇒ 404 por el alcance de PerteneceAEmpresa). Nunca expone ids internos.
 */
abstract class ControladorRiesgos
{
    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
        protected readonly Idempotencia $idempotencia,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $usuario;
    }

    /**
     * Operación con Idempotency-Key obligatoria: misma clave y contenido ⇒ misma respuesta sin
     * re-ejecutar; contenido distinto ⇒ 409. La operación devuelve [respuesta, modelo, estado HTTP].
     *
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: Model, 2: int}  $operacion
     */
    protected function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $usuario = $this->usuario($request);
        $resultado = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            [$respuesta, $modelo, $estado] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta, 'estado_http' => $estado], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $usuario->id);

        $respuesta = $resultado->respuesta;
        $estado = (int) ($respuesta['estado_http'] ?? 201);
        unset($respuesta['estado_http']);

        return response()->json($respuesta, $resultado->repetida ? 200 : $estado);
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, $request->integer('por_pagina', 25)));
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $clase
     * @param  (Closure(Builder<T>): mixed)|null  $ajuste
     * @return T
     */
    protected function porUuid(string $clase, string $uuid, string $recurso, ?Closure $ajuste = null): Model
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            throw ErrorRiesgos::noEncontrado($recurso);
        }
        $q = $clase::query()->where('uuid', $uuid);
        if ($ajuste !== null) {
            $ajuste($q);
        }

        return $q->first() ?? throw ErrorRiesgos::noEncontrado($recurso);
    }

    protected function persona(string $uuid): Persona
    {
        return $this->porUuid(Persona::class, $uuid, 'persona');
    }

    protected function idSolicitud(?string $uuid): ?int
    {
        return $uuid === null ? null : $this->porUuid(SolicitudCredito::class, $uuid, 'solicitud_credito')->id;
    }

    protected function idProducto(?string $uuid): ?int
    {
        return $uuid === null ? null : $this->porUuid(ProductoCrediticio::class, $uuid, 'producto')->id;
    }
}
