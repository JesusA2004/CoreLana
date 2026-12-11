<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Controladores;

use App\Dominios\Sincronizacion\Enums\EstadoBloqueFolio;
use App\Dominios\Sincronizacion\Excepciones\ErrorSincronizacion;
use App\Dominios\Sincronizacion\Modelos\BloqueFolioDispositivo;
use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\ServicioFoliosCampo;
use App\Dominios\Sincronizacion\Servicios\ServicioImpresiones;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Folios de tickets (reserva de bloques, reporte de usados y cierre) y bitácora de impresión del dispositivo.
 */
final class CampoControlador extends ControladorSincronizacion
{
    public function bloques(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::FOLIO_RESERVAR);
        $bloques = BloqueFolioDispositivo::query()->where('dispositivo_id', $this->dispositivo($request)->id)
            ->where('estado', EstadoBloqueFolio::Activo->value)->orderBy('id')->get();

        return response()->json(['data' => $bloques->map(fn (BloqueFolioDispositivo $b) => $b->aArreglo())->all()]);
    }

    public function reservar(Request $request, ServicioFoliosCampo $folios, Idempotencia $idempotencia): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::FOLIO_RESERVAR);
        $clave = $this->claveIdempotencia($request);
        $datos = $request->validate([
            'serie' => ['nullable', 'string', 'max:40'],
            'cantidad' => ['nullable', 'integer', 'min:1'],
            'jornada_uuid' => ['nullable', 'uuid'],
        ]);
        $dispositivo = $this->dispositivo($request);
        $jornadaId = null;
        if (isset($datos['jornada_uuid'])) {
            $jornadaId = DB::table('jornadas_campo')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $datos['jornada_uuid'])
                ->where('usuario_id', $usuario->id)->value('id')
                ?? throw new ErrorSincronizacion('jornada_desconocida', 'La jornada no existe o no es del usuario.', 404);
        }

        $resultado = $idempotencia->ejecutar('sincronizacion.folios.reservar:'.$dispositivo->uuid, $clave, $datos, function () use ($folios, $usuario, $dispositivo, $datos, $jornadaId) {
            $bloque = $folios->reservar($usuario, $dispositivo, $datos['serie'] ?? 'ticket', isset($datos['cantidad']) ? (int) $datos['cantidad'] : null, $jornadaId === null ? null : (int) $jornadaId);

            return new ResultadoOperacion($bloque->aArreglo(), 'bloque_folio_dispositivo', $bloque->id);
        }, $usuario->id);

        return response()->json(['data' => $resultado->respuesta], $resultado->repetida ? 200 : 201);
    }

    public function reportar(Request $request, ServicioFoliosCampo $folios): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::FOLIO_REPORTAR);
        $datos = $request->validate([
            'bloque_uuid' => ['required', 'uuid'],
            'usados' => ['nullable', 'array', 'max:10000'],
            'usados.*.numero' => ['required', 'integer', 'min:1'],
            'usados.*.tipo_comprobante' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'usados.*.operacion_uuid_cliente' => ['nullable', 'uuid'],
            'usados.*.usado_en' => ['nullable', 'date'],
            'cerrar' => ['nullable', 'boolean'],
            'motivo' => ['nullable', 'string', 'max:300'],
        ]);

        /** @var list<array{numero: int, tipo_comprobante?: string|null, operacion_uuid_cliente?: string|null, usado_en?: string|null}> $usados */
        $usados = array_values($datos['usados'] ?? []);
        $r = $folios->reportar($usuario, $this->dispositivo($request), $datos['bloque_uuid'], $usados, (bool) ($datos['cerrar'] ?? false), $datos['motivo'] ?? null);

        return response()->json(['data' => ['bloque' => $r['bloque']->aArreglo(), 'usados' => $r['resultados']]]);
    }

    public function impresiones(Request $request, ServicioImpresiones $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::IMPRESION_REGISTRAR);
        $request->validate(['impresiones' => ['required', 'array', 'list', 'min:1', 'max:500']]);
        $dispositivo = $this->dispositivo($request);

        $resultados = [];
        foreach ((array) $request->input('impresiones') as $item) {
            $item = is_array($item) ? $item : [];
            $validador = Validator::make($item, ServicioImpresiones::REGLAS);
            if ($validador->fails()) {
                $resultados[] = ['uuid_cliente' => is_string($item['uuid_cliente'] ?? null) ? $item['uuid_cliente'] : null, 'estado' => 'rechazada_formato', 'errores' => $validador->errors()->toArray()];

                continue;
            }

            try {
                $resultados[] = $servicio->registrar($usuario, $dispositivo, $validador->validated());
            } catch (Throwable $e) {
                report($e);
                $resultados[] = ['uuid_cliente' => $item['uuid_cliente'], 'estado' => 'error_temporal'];
            }
        }

        return response()->json(['data' => $resultados]);
    }
}
