<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Sesiones de caja: apertura, consulta (saldo esperado por medio), historial, corte, cierre,
 * cancelación, arqueos y cortes parciales.
 */
final class SesionesControlador extends ControladorCaja
{
    public function abrir(Request $request, string $caja, ServicioSesionesCaja $servicio, ServicioCaja $servicioCaja): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $usuario = $this->autorizar($request, Permisos::SESION_ABRIR, $modelo);
        $datos = $request->validate(self::reglasConteo() + [
            'latitud' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);
        $conteo = self::conteo($datos['conteo']);
        $supervisor = $this->supervisor($request);
        $dispositivo = $this->dispositivoDelToken($request);

        return $this->idempotente($request, 'caja.sesion.abrir', ['caja' => $modelo->uuid] + $datos, function () use ($servicio, $servicioCaja, $modelo, $usuario, $conteo, $datos, $supervisor, $dispositivo) {
            $sesion = $servicio->abrir(new DatosAperturaSesion(
                cajaUuid: $modelo->uuid,
                usuario: $usuario,
                conteo: $conteo,
                dispositivoId: $dispositivo,
                latitud: isset($datos['latitud']) ? (string) $datos['latitud'] : null,
                longitud: isset($datos['longitud']) ? (string) $datos['longitud'] : null,
                autorizadoPor: $supervisor,
                observaciones: $datos['observaciones'] ?? null,
            ));
            $sesion->load('caja');

            return [PresentadorCaja::sesion($sesion, $servicioCaja->saldos($sesion)), $sesion];
        });
    }

    public function show(Request $request, string $sesion, ServicioCaja $servicioCaja): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $this->autorizarVerSesion($request, $modelo, Permisos::SESION_VER, Permisos::SESION_VER_OTRAS);

        return response()->json(['data' => PresentadorCaja::sesion($modelo, $servicioCaja->saldos($modelo)) + [
            'cortes' => CorteCaja::query()->where('sesion_id', $modelo->id)->orderBy('numero')->get()->map(fn (CorteCaja $c) => PresentadorCaja::corte($c))->all(),
            'arqueos' => $modelo->arqueos()->get()->map(fn ($a) => PresentadorCaja::arqueo($a))->all(),
            'historial' => $modelo->historial()->get()->map(fn ($h) => [
                'de' => $h->estado_anterior?->value, 'a' => $h->estado_nuevo->value, 'motivo' => $h->motivo, 'ocurrido_en' => $h->ocurrido_en->toIso8601String(),
            ])->all(),
        ]]);
    }

    /** Historial de sesiones (filtros por caja, estado y fecha operativa). Sin ver_otras: solo las propias. */
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'caja_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoSesionCaja::class)],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $caja = isset($filtros['caja_uuid']) ? $this->buscarCaja($filtros['caja_uuid']) : null;
        $usuario = $this->autorizar($request, Permisos::HISTORIAL_VER, $caja);
        $soloPropias = ! $this->autorizador->puede($usuario, Permisos::SESION_VER_OTRAS, $caja?->ambito());

        $pagina = SesionCaja::query()->with('caja')
            ->when($caja !== null, fn ($q) => $q->where('caja_id', $caja?->id))
            ->when($soloPropias, fn ($q) => $q->where('usuario_id', $usuario->id))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['desde'] ?? null, fn ($q, $v) => $q->where('fecha_operativa', '>=', $v))
            ->when($filtros['hasta'] ?? null, fn ($q, $v) => $q->where('fecha_operativa', '<=', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($filtros['por_pagina'] ?? 25));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (SesionCaja $s) => PresentadorCaja::sesion($s))->all(),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    public function movimientos(Request $request, string $sesion): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $this->autorizarVerSesion($request, $modelo, Permisos::MOVIMIENTO_VER, Permisos::SESION_VER_OTRAS);

        $pagina = MovimientoCaja::query()->where('sesion_id', $modelo->id)->orderBy('id')
            ->cursorPaginate(max(1, min(200, $request->integer('por_pagina', 100))));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (MovimientoCaja $m) => PresentadorCaja::movimiento($m))->all(),
            'siguiente' => $pagina->nextCursor()?->encode(),
        ]);
    }

    public function iniciarCorte(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::SESION_INICIAR_CORTE, $modelo->caja);
        $resultado = $servicio->iniciarCorte($modelo->uuid, $usuario)->load('caja');

        return response()->json(['data' => PresentadorCaja::sesion($resultado)]);
    }

    public function reanudar(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::SESION_INICIAR_CORTE, $modelo->caja);
        $resultado = $servicio->reanudar($modelo->uuid, $usuario)->load('caja');

        return response()->json(['data' => PresentadorCaja::sesion($resultado)]);
    }

    public function cerrar(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::SESION_CERRAR, $modelo->caja);
        $datos = $request->validate(self::reglasConteo() + self::reglasConteo('conteo_entrega', false) + [
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'coordinadora_uuid' => ['nullable', 'uuid'],
        ]);
        $conteo = self::conteo($datos['conteo']);
        $conteoEntrega = isset($datos['conteo_entrega']) ? self::conteo($datos['conteo_entrega']) : null;
        $coordinadora = isset($datos['coordinadora_uuid']) ? $this->buscarUsuario($datos['coordinadora_uuid'], 'coordinadora_uuid') : null;
        $supervisor = $this->supervisor($request);

        return $this->idempotente($request, 'caja.sesion.cerrar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $conteo, $supervisor, $datos, $coordinadora, $conteoEntrega) {
            $corte = $servicio->cerrar($modelo->uuid, new DatosCierreSesion($usuario, $conteo, $supervisor, $datos['observaciones'] ?? null, $coordinadora, $conteoEntrega));
            $sesion = SesionCaja::query()->with('caja')->findOrFail($corte->sesion_id);

            $entrega = EntregaEfectivo::query()->where('sesion_id', $sesion->id)->orderByDesc('id')->first();

            return [PresentadorCaja::sesion($sesion) + ['corte' => PresentadorCaja::corte($corte), 'entrega' => $entrega ? PresentadorCaja::entrega($entrega) : null], $corte];
        });
    }

    public function cancelar(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::SESION_CANCELAR, $modelo->caja);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->idempotente($request, 'caja.sesion.cancelar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $sesion = $servicio->cancelar($modelo->uuid, $usuario, $datos['motivo'])->load('caja');

            return [PresentadorCaja::sesion($sesion), $sesion];
        }, 200);
    }

    public function arqueo(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::ARQUEO_REGISTRAR, $modelo->caja);
        $datos = $request->validate(self::reglasConteo() + ['observaciones' => ['nullable', 'string', 'max:1000']]);
        $conteo = self::conteo($datos['conteo']);
        $supervisor = $this->supervisor($request);

        return $this->idempotente($request, 'caja.arqueo.registrar', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $conteo, $supervisor, $datos) {
            $arqueo = $servicio->arquear($modelo->uuid, $usuario, $conteo, $supervisor, $datos['observaciones'] ?? null);

            return [PresentadorCaja::arqueo($arqueo), $arqueo];
        });
    }

    public function cortarParcial(Request $request, string $sesion, ServicioSesionesCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $usuario = $this->autorizar($request, Permisos::CORTE_REGISTRAR, $modelo->caja);
        $datos = $request->validate(self::reglasConteo('conteo', false));
        $conteo = isset($datos['conteo']) ? self::conteo($datos['conteo']) : null;

        return $this->idempotente($request, 'caja.corte.parcial', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $conteo) {
            $corte = $servicio->cortarParcial($modelo->uuid, $usuario, $conteo);

            return [PresentadorCaja::corte($corte), $corte];
        });
    }

    public function comprobantes(Request $request, string $sesion): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $this->autorizarVerSesion($request, $modelo, Permisos::COMPROBANTE_VER, Permisos::SESION_VER_OTRAS);

        $lista = ComprobanteCaja::query()->where('sesion_id', $modelo->id)->orderBy('id')->get();

        return response()->json(['data' => $lista->map(fn (ComprobanteCaja $c) => PresentadorCaja::comprobante($c))->all()]);
    }

    /**
     * @param  array<array-key, mixed>  $entrada
     */
    public static function conteo(array $entrada): ConteoEfectivo
    {
        try {
            return ConteoEfectivo::desdeArreglo($entrada);
        } catch (InvalidArgumentException $e) {
            throw new ErrorCaja('conteo_invalido', $e->getMessage());
        }
    }
}
