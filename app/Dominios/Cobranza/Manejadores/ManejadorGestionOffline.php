<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Manejadores;

use App\Dominios\Cobranza\Datos\DatosGestion;
use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Enums\CanalGestion;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Tipo "gestion": gestión de cobranza capturada en campo (opcionalmente con promesa de pago).
 * Idempotente por uuid_cliente de la operación. ADR 0006: nunca se descarta lo capturado:
 *   resultado desconocido → se guarda "sin clasificar" con observación; promesa que reemplaza otra →
 *   observación; promesa con datos inválidos → la gestión se guarda y la promesa queda en observación;
 *   crédito inexistente o sin permiso → en_revision.
 */
final class ManejadorGestionOffline implements ManejadorOperacionOffline
{
    public function __construct(
        private readonly ServicioGestiones $gestiones,
        private readonly Autorizador $autorizador,
    ) {}

    public function tipo(): string
    {
        return 'gestion';
    }

    public function reglas(): array
    {
        return [
            'credito_uuid' => ['required', 'uuid'],
            'canal' => ['required', Rule::enum(CanalGestion::class)],
            'resultado' => ['required', 'string', 'max:40'],
            'comentario' => ['nullable', 'string', 'max:2000'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'visita_uuid' => ['nullable', 'uuid'],
            'siguiente_accion' => ['nullable', 'string', 'max:200'],
            'siguiente_accion_fecha' => ['nullable', 'date_format:Y-m-d'],
            'promesa' => ['nullable', 'array'],
            'promesa.monto' => ['required_with:promesa', 'string'],
            'promesa.fecha_compromiso' => ['required_with:promesa', 'date_format:Y-m-d'],
            'promesa.comentario' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $usuario = $operacion->usuario;
        if (! $this->autorizador->puede($usuario, Permisos::GESTION_REGISTRAR)) {
            return ResultadoAplicacionOffline::enRevision('sin_permiso', 'El usuario no tiene permiso para registrar gestiones.');
        }
        $c = $operacion->carga;
        $creditoId = DB::table('creditos')->where('empresa_id', $operacion->empresa_id)->where('uuid', $c['credito_uuid'])->value('id');
        if ($creditoId === null) {
            return ResultadoAplicacionOffline::enRevision('referencia_inexistente', 'Crédito inexistente.');
        }
        $visitaId = null;
        if (is_string($c['visita_uuid'] ?? null)) {
            $visitaId = DB::table('visitas_campo')->where('empresa_id', $operacion->empresa_id)->where('uuid', $c['visita_uuid'])->value('id');
        }

        $observaciones = [];
        $promesa = null;
        if (is_array($c['promesa'] ?? null)) {
            try {
                $promesa = new DatosPromesa((string) $c['promesa']['monto'], (string) $c['promesa']['fecha_compromiso'], null, $c['promesa']['comentario'] ?? null);
            } catch (InvalidArgumentException $e) {
                $observaciones[] = ['codigo' => 'promesa_invalida', 'mensaje' => 'Promesa no registrada: '.$e->getMessage()];
            }
        }

        $datos = fn (?DatosPromesa $p) => new DatosGestion(
            creditoId: (int) $creditoId,
            canal: CanalGestion::from((string) $c['canal']),
            resultado: (string) $c['resultado'],
            fechaGestion: $operacion->capturadoEnCorregido(),
            comentario: $c['comentario'] ?? null,
            latitud: isset($c['latitud']) ? (float) $c['latitud'] : null,
            longitud: isset($c['longitud']) ? (float) $c['longitud'] : null,
            precisionMetros: isset($c['precision_metros']) ? (string) $c['precision_metros'] : null,
            visitaCampoId: $visitaId !== null ? (int) $visitaId : null,
            offline: true,
            uuidCliente: $operacion->uuid_cliente,
            operacionOfflineId: $operacion->id,
            siguienteAccion: $c['siguiente_accion'] ?? null,
            siguienteAccionFecha: $c['siguiente_accion_fecha'] ?? null,
            promesa: $p,
        );

        try {
            $r = $this->gestiones->registrar($usuario, $datos($promesa), false);
        } catch (ErrorCobranza $e) {
            if ($promesa === null) {
                return ResultadoAplicacionOffline::enRevision($e->codigo, $e->getMessage());
            }
            // La promesa no pasó (p. ej. fecha anterior a la captura): se guarda la gestión sin ella.
            $observaciones[] = ['codigo' => 'promesa_invalida', 'mensaje' => 'Promesa no registrada: '.$e->getMessage()];
            $r = $this->gestiones->registrar($usuario, $datos(null), false);
        }

        $referencias = ['gestion_uuid' => $r['gestion']->uuid];
        if ($r['promesa'] !== null) {
            $referencias['promesa_uuid'] = $r['promesa']->uuid;
        }
        if ($r['repetida']) {
            return ResultadoAplicacionOffline::conObservacion('gestion_ya_registrada', 'La gestión ya estaba registrada; se conserva la original.', $referencias);
        }
        $observaciones = [...$observaciones, ...$r['observaciones']];
        if ($observaciones !== []) {
            return ResultadoAplicacionOffline::conObservacion($observaciones[0]['codigo'], implode(' ', array_column($observaciones, 'mensaje')), $referencias);
        }

        return ResultadoAplicacionOffline::aplicada($referencias);
    }
}
