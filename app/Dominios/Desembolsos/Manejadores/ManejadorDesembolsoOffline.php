<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Manejadores;

use App\Dominios\Desembolsos\Datos\DatosDesembolsoCampo;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsoCampo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use InvalidArgumentException;

/**
 * Tipo "desembolso_efectivo": entrega en efectivo de un desembolso capturada en campo (offline). Contrato en
 * docs/sincronizacion.md (§ Tipos pago y desembolso_efectivo) y docs/desembolsos.md.
 *
 *  - Llave de idempotencia: $operacion->uuid como uuid_operacion de recepciones_desembolso_campo (ADR 0006).
 *  - Gestor = usuario del dispositivo; caja = la suya (sesión normal o de continuidad, vía ServicioDesembolsos).
 *  - fecha_entrega = fecha de captura (hora del dispositivo corregida) en la zona de la empresa.
 *  - ServicioDesembolsoCampo persiste primero y valida después: solicitud inexistente / no autorizada / ya
 *    ejecutada, monto distinto del neto, persona bloqueada o sin permiso ⇒ en_revision (control del proceso de
 *    crédito: nunca se ejecuta un crédito no autorizado), con la recepción registrada y alerta. Nunca se descarta.
 */
final class ManejadorDesembolsoOffline implements ManejadorOperacionOffline
{
    public function __construct(private readonly ServicioDesembolsoCampo $campo) {}

    public function tipo(): string
    {
        return 'desembolso_efectivo';
    }

    public function reglas(): array
    {
        return [
            'solicitud_desembolso_uuid' => ['required', 'uuid'],
            // Cadena decimal (máx. 2 decimales). Un número JSON (float) no cumple ⇒ en_revision carga_invalida.
            'monto' => ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'],
            'caja_uuid' => ['nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'cobertura_uuid' => ['nullable', 'uuid'],
            'folio_ticket' => ['nullable', 'string', 'max:80'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180'],
            'precision_metros' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $c = $operacion->carga;
        $zona = (string) (Empresa::query()->whereKey($operacion->empresa_id)->value('zona_horaria') ?: config('app.timezone'));
        $rutaId = ! empty($c['ruta_uuid']) ? Ruta::query()->where('uuid', $c['ruta_uuid'])->value('id') : null;
        $coberturaId = ! empty($c['cobertura_uuid']) ? CoberturaRuta::query()->where('uuid', $c['cobertura_uuid'])->value('id') : null;

        try {
            $datos = new DatosDesembolsoCampo(
                uuidOperacion: $operacion->uuid,
                solicitudUuid: (string) $c['solicitud_desembolso_uuid'],
                gestor: $operacion->usuario,
                fechaEntrega: $operacion->capturadoEnCorregido()->setTimezone($zona)->format('Y-m-d'),
                monto: (string) $c['monto'],
                cajaUuid: isset($c['caja_uuid']) ? (string) $c['caja_uuid'] : null,
                rutaId: is_numeric($rutaId) ? (int) $rutaId : null,
                coberturaId: is_numeric($coberturaId) ? (int) $coberturaId : null,
                metadatos: array_filter([
                    'origen' => 'sincronizacion',
                    'operacion_uuid_cliente' => $operacion->uuid_cliente,
                    'dispositivo_id' => $operacion->dispositivo_id,
                    'capturado_en' => $operacion->capturado_en->toIso8601String(),
                    'folio_ticket' => $c['folio_ticket'] ?? null,
                    'latitud' => $c['latitud'] ?? null,
                    'longitud' => $c['longitud'] ?? null,
                    'precision_metros' => $c['precision_metros'] ?? null,
                ], fn ($v) => $v !== null),
            );
        } catch (InvalidArgumentException $e) {
            return ResultadoAplicacionOffline::enRevision('carga_invalida', $e->getMessage());
        }

        $r = $this->campo->registrarDesembolsoCampo($datos);

        $referencias = array_filter([
            'recepcion_uuid' => $r->recepcionUuid,
            'desembolso_uuid' => $r->desembolsoUuid,
            'credito_uuid' => $r->creditoUuid,
            'folio_ticket' => isset($c['folio_ticket']) ? (string) $c['folio_ticket'] : null,
        ], fn ($v) => $v !== null && $v !== '');

        $observaciones = $r->observaciones;
        $faltantes = [];
        if (! empty($c['ruta_uuid']) && $rutaId === null) {
            $faltantes[] = ['codigo' => 'ruta_desconocida', 'mensaje' => 'La ruta indicada por el dispositivo no existe; la entrega se registró sin ruta.'];
        }
        if (! empty($c['cobertura_uuid']) && $coberturaId === null) {
            $faltantes[] = ['codigo' => 'cobertura_desconocida', 'mensaje' => 'La cobertura indicada por el dispositivo no existe; la entrega se registró sin cobertura.'];
        }
        $observaciones = [...$observaciones, ...$faltantes];

        $estado = match ($r->estado) {
            'aplicada' => $observaciones === [] ? EstadoOperacionOffline::Aplicada : EstadoOperacionOffline::AplicadaConObservacion,
            'aplicada_con_observacion' => EstadoOperacionOffline::AplicadaConObservacion,
            default => EstadoOperacionOffline::EnRevision,
        };
        if ($estado !== EstadoOperacionOffline::Aplicada && $observaciones === []) {
            $observaciones[] = ['codigo' => 'entrega_'.$r->estado, 'mensaje' => 'La entrega quedó en estado '.$r->estado.'.'];
        }

        return new ResultadoAplicacionOffline($estado, $observaciones, $referencias);
    }
}
