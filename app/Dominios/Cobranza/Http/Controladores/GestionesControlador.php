<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Datos\DatosGestion;
use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Enums\CanalGestion;
use App\Dominios\Cobranza\Enums\EstadoPromesa;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\GestionCobranza;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Dominios\Creditos\Modelos\Credito;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Gestiones y promesas de pago (API en línea; la app offline usa los manejadores de sincronización).
 */
final class GestionesControlador extends ControladorCobranza
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::GESTION_VER);
        $datos = $request->validate([
            'credito_uuid' => ['nullable', 'uuid'],
            'gestor_uuid' => ['nullable', 'uuid'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $q = GestionCobranza::query()->orderByDesc('fecha_gestion')->orderByDesc('id');
        if (isset($datos['credito_uuid'])) {
            $q->where('credito_id', $this->credito($datos['credito_uuid'])->id);
        }
        if (isset($datos['gestor_uuid'])) {
            $q->where('gestor_id', $this->usuarioId($datos['gestor_uuid'], 'gestor_uuid'));
        }
        if (isset($datos['desde'])) {
            $q->where('fecha_gestion', '>=', CarbonImmutable::parse($datos['desde']));
        }
        if (isset($datos['hasta'])) {
            $q->where('fecha_gestion', '<', CarbonImmutable::parse($datos['hasta'])->addDay());
        }
        $this->filtrarPorAlcance($q->getQuery(), $usuario, Permisos::GESTION_VER, 'sucursal_id');
        $pagina = $q->paginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (GestionCobranza $g) => PresentadorCobranza::gestion($g))->all(),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function store(Request $request, ServicioGestiones $servicio): JsonResponse
    {
        $datos = $request->validate([
            'credito_uuid' => ['required', 'uuid'],
            'canal' => ['required', Rule::enum(CanalGestion::class)],
            'resultado' => ['required', 'string', 'max:40'],
            'comentario' => ['nullable', 'string', 'max:2000'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'visita_uuid' => ['nullable', 'uuid'],
            'fecha_gestion' => ['nullable', 'date'],
            'uuid_cliente' => ['nullable', 'uuid'],
            'siguiente_accion' => ['nullable', 'string', 'max:200'],
            'siguiente_accion_fecha' => ['nullable', 'date_format:Y-m-d'],
            'promesa' => ['nullable', 'array'],
            'promesa.monto' => array_merge(['required_with:promesa'], array_slice(self::REGLA_MONTO, 1)),
            'promesa.fecha_compromiso' => ['required_with:promesa', 'date_format:Y-m-d'],
            'promesa.comentario' => ['nullable', 'string', 'max:1000'],
        ]);
        $credito = $this->credito($datos['credito_uuid']);
        $usuario = $this->autorizar($request, Permisos::GESTION_REGISTRAR, $credito->ambito());
        $promesa = null;
        if (isset($datos['promesa'])) {
            $this->autorizador->verificar($usuario, Permisos::PROMESA_REGISTRAR, $credito->ambito());
            $promesa = $this->datosPromesa($datos['promesa']);
        }

        $r = $servicio->registrar($usuario, new DatosGestion(
            creditoId: $credito->id,
            canal: CanalGestion::from($datos['canal']),
            resultado: $datos['resultado'],
            fechaGestion: isset($datos['fecha_gestion']) ? CarbonImmutable::parse($datos['fecha_gestion']) : CarbonImmutable::now(),
            comentario: $datos['comentario'] ?? null,
            latitud: isset($datos['latitud']) ? (float) $datos['latitud'] : null,
            longitud: isset($datos['longitud']) ? (float) $datos['longitud'] : null,
            precisionMetros: isset($datos['precision_metros']) ? (string) $datos['precision_metros'] : null,
            visitaCampoId: $this->idPorUuid('visitas_campo', $datos['visita_uuid'] ?? null, 'visita_uuid'),
            uuidCliente: $datos['uuid_cliente'] ?? null,
            siguienteAccion: $datos['siguiente_accion'] ?? null,
            siguienteAccionFecha: $datos['siguiente_accion_fecha'] ?? null,
            promesa: $promesa,
        ));

        return response()->json(['data' => PresentadorCobranza::gestion($r['gestion']) + [
            'promesa' => $r['promesa'] !== null ? PresentadorCobranza::promesa($r['promesa']) : null,
            'observaciones' => $r['observaciones'],
        ]], $r['repetida'] ? 200 : 201);
    }

    public function show(Request $request, string $gestion): JsonResponse
    {
        /** @var GestionCobranza|null $g */
        $g = GestionCobranza::query()->where('uuid', $gestion)->first();
        if ($g === null) {
            throw ErrorCobranza::noEncontrado('La gestión');
        }
        $this->autorizar($request, Permisos::GESTION_VER, Credito::query()->findOrFail($g->credito_id)->ambito());

        return response()->json(['data' => PresentadorCobranza::gestion($g)]);
    }

    public function promesas(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PROMESA_VER);
        $datos = $request->validate([
            'credito_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoPromesa::class)],
        ]);
        $q = PromesaPago::query()->orderByDesc('fecha_compromiso')->orderByDesc('id');
        if (isset($datos['credito_uuid'])) {
            $q->where('credito_id', $this->credito($datos['credito_uuid'])->id);
        }
        if (isset($datos['estado'])) {
            $q->where('estado', $datos['estado']);
        }
        $this->filtrarPorAlcance($q->getQuery(), $usuario, Permisos::PROMESA_VER, 'sucursal_id');
        $pagina = $q->paginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (PromesaPago $p) => PresentadorCobranza::promesa($p))->all(),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function registrarPromesa(Request $request, ServicioPromesas $servicio): JsonResponse
    {
        $datos = $request->validate([
            'credito_uuid' => ['required', 'uuid'],
            'monto' => self::REGLA_MONTO,
            'fecha_compromiso' => ['required', 'date_format:Y-m-d'],
            'canal' => ['nullable', Rule::in(['visita', 'llamada', 'whatsapp_manual', 'sms', 'correo', 'oficina', 'app'])],
            'comentario' => ['nullable', 'string', 'max:1000'],
            'uuid_cliente' => ['nullable', 'uuid'],
        ]);
        $credito = $this->credito($datos['credito_uuid']);
        $usuario = $this->autorizar($request, Permisos::PROMESA_REGISTRAR, $credito->ambito());
        [$promesa, $repetida, $obs] = $servicio->registrar($usuario, $credito, $this->datosPromesa($datos), $datos['canal'] ?? 'oficina', null, false, $datos['uuid_cliente'] ?? null);

        return response()->json(['data' => PresentadorCobranza::promesa($promesa) + ['observaciones' => $obs]], $repetida ? 200 : 201);
    }

    public function cancelarPromesa(Request $request, string $promesa, ServicioPromesas $servicio): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:500']]);
        /** @var PromesaPago|null $p */
        $p = PromesaPago::query()->where('uuid', $promesa)->first();
        if ($p === null) {
            throw ErrorCobranza::noEncontrado('La promesa');
        }
        $credito = Credito::query()->findOrFail($p->credito_id);
        $usuario = $this->autorizar($request, Permisos::PROMESA_CANCELAR, $credito->ambito());

        return response()->json(['data' => PresentadorCobranza::promesa($servicio->cancelar($p, $usuario, $datos['motivo']))]);
    }

    /** @param  array<string, mixed>  $d */
    private function datosPromesa(array $d): DatosPromesa
    {
        try {
            return new DatosPromesa((string) $d['monto'], (string) $d['fecha_compromiso'], null, isset($d['comentario']) ? (string) $d['comentario'] : null);
        } catch (InvalidArgumentException $e) {
            throw new ErrorCobranza('monto_invalido', $e->getMessage(), ['monto' => [$e->getMessage()]]);
        }
    }
}
