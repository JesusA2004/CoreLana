<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Controladores;

use App\Dominios\Sincronizacion\Excepciones\ErrorSincronizacion;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\ConfiguracionSincronizacion;
use App\Dominios\Sincronizacion\Servicios\ReceptorOperaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Subida de operaciones offline (lote) y consulta de estado por uuid_cliente (acuse perdido).
 * La idempotencia es por (empresa, dispositivo, uuid_cliente) de cada operación; no se usa Idempotency-Key.
 */
final class OperacionesControlador extends ControladorSincronizacion
{
    public function store(Request $request, ReceptorOperaciones $receptor, ConfiguracionSincronizacion $config): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::OPERAR_OFFLINE);
        $maximo = $config->entero($this->contexto->idRequerido(), 'sincronizacion.lote.max_operaciones');
        $request->validate([
            'lote_uuid' => ['nullable', 'uuid'],
            'operaciones' => ['required', 'array', 'list', 'min:1'],
        ]);

        /** @var list<mixed> $operaciones */
        $operaciones = $request->input('operaciones');
        if (count($operaciones) > $maximo) {
            throw new ErrorSincronizacion('lote_excedido', "El lote admite como máximo {$maximo} operaciones; divídalo.", 413, ['maximo' => $maximo]);
        }

        $acuses = $receptor->recibir($usuario, $this->dispositivo($request), $operaciones, $request->input('lote_uuid'));

        return response()->json([
            'data' => $acuses,
            'meta' => [
                'total' => count($acuses),
                'por_estado' => collect($acuses)->countBy('estado')->all(),
                'hora_servidor' => now()->toIso8601String(),
            ],
        ]);
    }

    public function estado(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::OPERACION_VER_PROPIA);
        $request->validate(['uuids' => ['required', 'string', 'max:20000']]);

        $uuids = array_values(array_unique(array_filter(array_map(fn ($u) => strtolower(trim($u)), explode(',', (string) $request->input('uuids'))))));
        if (count($uuids) > 500) {
            throw new ErrorSincronizacion('demasiados_uuids', 'Consulte como máximo 500 operaciones por solicitud.');
        }

        $dispositivo = $this->dispositivo($request);
        $encontradas = OperacionOffline::query()->where('dispositivo_id', $dispositivo->id)->whereIn('uuid_cliente', $uuids)->get()->keyBy('uuid_cliente');

        return response()->json(['data' => array_map(
            fn (string $u) => isset($encontradas[$u]) ? $encontradas[$u]->acuse(true) : ['uuid_cliente' => $u, 'estado' => 'desconocida'],
            $uuids,
        )]);
    }
}
