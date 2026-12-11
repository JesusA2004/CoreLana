<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Controladores;

use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Fondeo: autorización por acción (ámbito empresa salvo indicación),
 * Idempotency-Key obligatoria en altas y operaciones de dinero, búsqueda por uuid (otra empresa ⇒ 404).
 */
abstract class ControladorFondeo
{
    /** Monto: cadena decimal positiva, máximo 2 decimales (rechaza números JSON). */
    public const REGLA_MONTO = ['string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

    /** Tasa / porcentaje como fracción: cadena decimal, máximo 12 decimales. */
    public const REGLA_TASA = ['string', 'regex:/^\d{1,8}(\.\d{1,12})?$/'];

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

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()), $monto);

        return $usuario;
    }

    /**
     * Ejecuta un alta/operación con Idempotency-Key: misma clave y contenido ⇒ misma respuesta (200) sin
     * re-ejecutar; contenido distinto ⇒ 409. La operación devuelve [arreglo de respuesta, modelo principal].
     *
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: Model}  $operacion
     */
    protected function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $usuario = $this->usuario($request);
        $resultado = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            [$respuesta, $modelo] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, $request->integer('por_pagina', 25)));
    }

    protected function buscarFuente(string $uuid): FuenteFondeo
    {
        self::uuidValido($uuid);

        return FuenteFondeo::query()->with(['productosElegibles', 'sucursalesElegibles'])->where('uuid', $uuid)->first()
            ?? throw ErrorFondeo::noEncontrado('fuente');
    }

    protected function buscarLinea(string $uuid): LineaFondeo
    {
        self::uuidValido($uuid);

        return LineaFondeo::query()->with('fuente')->where('uuid', $uuid)->first()
            ?? throw ErrorFondeo::noEncontrado('linea');
    }

    protected function buscarDisposicion(string $uuid): DisposicionFondeo
    {
        self::uuidValido($uuid);

        return DisposicionFondeo::query()->with(['linea', 'fuente'])->where('uuid', $uuid)->first()
            ?? throw ErrorFondeo::noEncontrado('disposicion');
    }

    /** uuid válido o 404 (no revela existencia en otra empresa). */
    protected static function uuidValido(string $uuid): void
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            throw new HttpException(404, 'Recurso no encontrado.');
        }
    }
}
