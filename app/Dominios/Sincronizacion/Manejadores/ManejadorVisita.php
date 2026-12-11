<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Manejadores;

use App\Dominios\Rutas\Enums\ResultadoVisita;
use App\Dominios\Rutas\Enums\TipoVisita;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Permisos as PermisosRutas;
use App\Dominios\Rutas\Servicios\ServicioVisitas;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Tipo "visita": delega en Rutas (ServicioVisitas::registrar, idempotente por uuid de visita).
 * El uuid de la visita es carga.visita_uuid (visita PLANEADA que se marca realizada) o, si no viene, el
 * uuid_cliente de la operación. Visita fuera del radio del domicilio ⇒ aplicada_con_observacion.
 * Referencias inexistentes, falta de permiso o errores de Rutas ⇒ en_revision (nunca se descarta).
 */
final class ManejadorVisita implements ManejadorOperacionOffline
{
    public function __construct(
        private readonly ServicioVisitas $visitas,
        private readonly Autorizador $autorizador,
    ) {}

    public function tipo(): string
    {
        return 'visita';
    }

    public function reglas(): array
    {
        return [
            'visita_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::in(['realizada', 'no_realizada'])],
            'tipo' => ['nullable', Rule::enum(TipoVisita::class)],
            'resultado' => ['required', Rule::enum(ResultadoVisita::class)],
            'notas' => ['nullable', 'string', 'max:2000'],
            'jornada_uuid' => ['nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'punto_ruta_uuid' => ['nullable', 'uuid'],
            'cliente_uuid' => ['nullable', 'uuid'],
            'domicilio_uuid' => ['nullable', 'uuid'],
            'referencia_tipo' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/', 'required_with:referencia_id'],
            'referencia_id' => ['nullable', 'integer', 'min:1', 'required_with:referencia_tipo'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'simulada' => ['nullable', 'boolean'],
        ];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $usuario = $operacion->usuario;
        if (! $this->autorizador->puede($usuario, PermisosRutas::VISITA_REGISTRAR)) {
            return ResultadoAplicacionOffline::enRevision('sin_permiso', 'El gestor no tiene permiso para registrar visitas.');
        }

        $c = $operacion->carga;
        $ids = [];
        foreach (['jornada' => 'jornadas_campo', 'ruta' => 'rutas', 'punto_ruta' => 'puntos_ruta', 'cliente' => 'clientes', 'domicilio' => 'domicilios'] as $campo => $tabla) {
            $uuid = $c[$campo.'_uuid'] ?? null;
            if (! is_string($uuid) || $uuid === '') {
                $ids[$campo.'_id'] = null;

                continue;
            }

            $id = DB::table($tabla)->where('empresa_id', $operacion->empresa_id)->where('uuid', $uuid)->value('id');
            if ($id === null) {
                return ResultadoAplicacionOffline::enRevision('referencia_inexistente', "Referencia inexistente ({$campo}).");
            }
            $ids[$campo.'_id'] = (int) $id;
        }

        try {
            [$visita, $repetida] = $this->visitas->registrar($usuario, [
                ...$c,
                ...$ids,
                'uuid' => $c['visita_uuid'] ?? $operacion->uuid_cliente,
                'offline' => true,
                'capturado_en' => $operacion->capturado_en->toIso8601String(),
                'lote_sincronizacion' => $operacion->lote_uuid,
            ]);
        } catch (ErrorRutas $e) {
            return ResultadoAplicacionOffline::enRevision($e->codigo, $e->getMessage());
        }

        $referencias = ['visita_uuid' => $visita->uuid];
        if ($visita->validacion_ubicacion?->value === 'fuera_radio') {
            return ResultadoAplicacionOffline::conObservacion('fuera_radio', 'La visita se registró fuera del radio del domicilio.', $referencias);
        }

        return $repetida
            ? ResultadoAplicacionOffline::conObservacion('visita_ya_registrada', 'La visita ya estaba registrada; se conserva la original.', $referencias)
            : ResultadoAplicacionOffline::aplicada($referencias);
    }
}
