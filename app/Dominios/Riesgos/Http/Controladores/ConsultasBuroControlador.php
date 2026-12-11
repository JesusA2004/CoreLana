<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Riesgos\Enums\ClaveProveedorBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\AlmacenReporteBuro;
use App\Dominios\Riesgos\Servicios\ServicioConsultasBuro;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Consultas a buró: solicitar (Idempotency-Key, consentimiento obligatorio; el proveedor se llama fuera
 * de transacción, ADR 0006), ver resumen y
 * descargar el reporte completo (permiso aparte y auditado).
 */
final class ConsultasBuroControlador extends ControladorRiesgos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::CONSULTA_VER);
        $f = $request->validate([
            'persona_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::in(EstadoConsultaBuro::valores())],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $personaId = isset($f['persona_uuid']) ? $this->persona($f['persona_uuid'])->id : null;

        $pagina = ConsultaBuro::query()->with(['persona', 'proveedor'])
            ->when($personaId !== null, fn ($q) => $q->where('persona_id', $personaId))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')
            ->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (ConsultaBuro $c) => Presentador::consulta($c))->all(),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode(), 'anterior' => $pagina->previousCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $consulta): JsonResponse
    {
        $this->autorizar($request, Permisos::CONSULTA_VER);

        return response()->json(['data' => Presentador::consulta($this->buscar($consulta), true)]);
    }

    public function store(Request $request, ServicioConsultasBuro $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONSULTA_SOLICITAR);
        $datos = $request->validate([
            'persona_uuid' => ['required', 'uuid'],
            'consentimiento_uuid' => ['required', 'uuid'],
            'tipo' => ['required', Rule::in(TipoConsultaBuro::valores())],
            'solicitud_credito_uuid' => ['nullable', 'uuid'],
            'proveedor' => ['nullable', Rule::in(ClaveProveedorBuro::valores())],
            'forzar' => ['sometimes', 'boolean'],
        ]);
        $forzar = (bool) ($datos['forzar'] ?? false);
        if ($forzar) {
            $this->autorizar($request, Permisos::CONSULTA_FORZAR);
        }
        $persona = $this->persona($datos['persona_uuid']);
        $consentimiento = $this->porUuid(Consentimiento::class, $datos['consentimiento_uuid'], 'consentimiento');
        $solicitudId = $this->idSolicitud($datos['solicitud_credito_uuid'] ?? null);

        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        // Fase 1 (tx corta junto con la clave): consulta pendiente o reutilizada. La respuesta guardada
        // solo identifica la consulta; el estado se lee siempre de la base.
        $registro = $this->idempotencia->ejecutar('riesgos.consulta_buro', $clave, $datos, function () use ($servicio, $persona, $consentimiento, $datos, $usuario, $solicitudId, $forzar) {
            $r = $servicio->preparar($persona, $consentimiento->id, TipoConsultaBuro::from($datos['tipo']), $usuario, $solicitudId, $datos['proveedor'] ?? null, $forzar);

            return new ResultadoOperacion(['consulta_uuid' => $r->consulta->uuid, 'reutilizada' => $r->reutilizada], $r->consulta->getMorphClass(), $r->consulta->id);
        }, $usuario->id);

        $reutilizada = (bool) ($registro->respuesta['reutilizada'] ?? false);
        $consulta = $this->buscar((string) $registro->respuesta['consulta_uuid']);

        // Fases 2 y 3 fuera de transacción. Una repetición con la clave mientras otra llamada sigue en
        // curso responde 202 sin volver a llamar al proveedor; una pendiente vencida se reintenta.
        if ($consulta->estado === EstadoConsultaBuro::Pendiente) {
            if (! $registro->repetida || $servicio->reclamarVencida($consulta)) {
                $consulta = $servicio->ejecutar($consulta);
            } else {
                return response()->json(['data' => Presentador::consulta($consulta, true, $reutilizada)], 202);
            }
        }
        $consulta->loadMissing(['persona', 'proveedor']);

        return response()->json(['data' => Presentador::consulta($consulta, true, $reutilizada)], $registro->repetida || $reutilizada ? 200 : 201);
    }

    public function reporte(Request $request, string $consulta, AlmacenReporteBuro $almacen, Auditoria $auditoria): Response
    {
        $this->autorizar($request, Permisos::CONSULTA_DESCARGAR_REPORTE);
        $modelo = $this->buscar($consulta);
        $contenido = $almacen->leer($modelo);
        $auditoria->registrar('riesgos.consulta.reporte_descargado', $modelo, null, null, ['folio' => $modelo->folio, 'reporte_sha256' => $modelo->reporte_sha256]);

        $extension = str_contains((string) $modelo->reporte_tipo_contenido, 'xml') ? 'xml' : 'json';

        return response($contenido, 200, [
            'Content-Type' => $modelo->reporte_tipo_contenido ?? 'application/json',
            'Content-Disposition' => 'attachment; filename="buro-'.$modelo->folio.'.'.$extension.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Reporte-Sha256' => (string) $modelo->reporte_sha256,
        ]);
    }

    private function buscar(string $uuid): ConsultaBuro
    {
        return $this->porUuid(ConsultaBuro::class, $uuid, 'consulta', fn ($q) => $q->with(['persona', 'proveedor']));
    }
}
