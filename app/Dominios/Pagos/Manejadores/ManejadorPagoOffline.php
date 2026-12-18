<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Manejadores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Datos\DatosPagoCampo;
use App\Dominios\Pagos\Datos\ResultadoPago;
use App\Dominios\Pagos\Http\Controladores\ControladorPagos;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Servicios\ServicioFoliosCampo;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tipo "pago": cobro capturado en campo por el gestor (offline). Contrato en docs/sincronizacion.md (§ Tipos pago y
 * desembolso_efectivo) y docs/pagos.md.
 *
 *  - Llave de idempotencia: $operacion->uuid como origen_offline_uuid del pago (un solo pago por operación aunque el
 *    dispositivo reenvíe N veces o el supervisor la reprocese).
 *  - Operador = usuario del dispositivo; la caja es la de ESE usuario (ServicioCaja::sesionParaOperar: sesión
 *    normal o de continuidad); la atribución KPI (ruta, cobertura, gestor vigente/operativo) la resuelve Pagos.
 *  - fecha_valor = fecha de captura (hora del dispositivo corregida con su desfase) en la zona de la empresa.
 *  - Nunca rechaza por negocio: el pago se persiste primero y su estado se traduce (aplicado → aplicada,
 *    aplicado_con_observacion → aplicada_con_observacion, en_revision → en_revision con el pago_uuid). Sin permiso
 *    ⇒ en_revision sin crear el pago (la operación queda registrada para el supervisor).
 *  - Folio del ticket impreso: se registra como uso del folio del dispositivo (usos_folio_dispositivo, ligado por
 *    operacion_uuid_cliente), se guarda en `pagos.folio_ticket` (junto con `pagos.dispositivo_id`) y en el historial del
 *    pago; viaja en referencias.folio_ticket.
 */
final class ManejadorPagoOffline implements ManejadorOperacionOffline
{
    public function __construct(
        private readonly ServicioPagos $pagos,
        private readonly Autorizador $autorizador,
        private readonly ServicioFoliosCampo $folios,
    ) {}

    public function tipo(): string
    {
        return 'pago';
    }

    public function reglas(): array
    {
        return [
            'credito_uuid' => ['nullable', 'uuid', 'required_without:numero_contrato'],
            'numero_contrato' => ['nullable', 'string', 'max:40'],
            // Cadena decimal (máx. 2 decimales). Un número JSON (float) no cumple ⇒ en_revision carga_invalida.
            'monto' => ControladorPagos::reglaMonto(),
            'medio' => ['nullable', 'string', 'max:40'],
            'referencia_externa' => ['nullable', 'string', 'max:100'],
            'folio_ticket' => ['nullable', 'string', 'max:80'],
            'caja_uuid' => ['nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'cobertura_uuid' => ['nullable', 'uuid'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180'],
            'precision_metros' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $usuario = $operacion->usuario;
        $c = $operacion->carga;
        if (! $this->autorizador->puede($usuario, Permisos::PAGO_REGISTRAR_CAMPO)) {
            return ResultadoAplicacionOffline::enRevision('sin_permiso', 'El usuario no tiene permiso para registrar cobros de campo.');
        }

        $capturado = $operacion->capturadoEnCorregido();
        $zona = (string) (Empresa::query()->whereKey($operacion->empresa_id)->value('zona_horaria') ?: config('app.timezone'));
        $folioTicket = isset($c['folio_ticket']) && $c['folio_ticket'] !== '' ? (string) $c['folio_ticket'] : null;

        $r = $this->pagos->registrarPagoCampo(new DatosPagoCampo(
            monto: (string) $c['monto'],
            fechaValor: $capturado->setTimezone($zona)->format('Y-m-d'),
            operador: $usuario,
            origenOfflineUuid: $operacion->uuid,
            creditoUuid: isset($c['credito_uuid']) ? (string) $c['credito_uuid'] : null,
            numeroContrato: isset($c['numero_contrato']) ? (string) $c['numero_contrato'] : null,
            capturadoEn: $capturado,
            dispositivoId: $operacion->dispositivo_id,
            cajaUuid: isset($c['caja_uuid']) ? (string) $c['caja_uuid'] : null,
            medioCodigo: isset($c['medio']) && $c['medio'] !== '' ? (string) $c['medio'] : 'efectivo',
            referenciaExterna: isset($c['referencia_externa']) ? (string) $c['referencia_externa'] : null,
            folioTicket: $folioTicket,
        ));

        $observaciones = $this->observacionesPago($r);
        $observaciones = [...$observaciones, ...$this->observacionesAtribucion($r, $c)];
        if ($folioTicket !== null) {
            $obs = $this->registrarFolio($operacion, $folioTicket);
            if ($obs !== null) {
                $observaciones[] = $obs;
            }
        }

        $referencias = $r->referencias() + array_filter(['folio_ticket' => $folioTicket], fn ($v) => $v !== null);

        $estado = match ($r->estado) {
            'aplicado' => $observaciones === [] ? EstadoOperacionOffline::Aplicada : EstadoOperacionOffline::AplicadaConObservacion,
            'en_revision' => EstadoOperacionOffline::EnRevision,
            default => EstadoOperacionOffline::AplicadaConObservacion,
        };
        if ($estado !== EstadoOperacionOffline::Aplicada && $observaciones === []) {
            $observaciones[] = ['codigo' => 'pago_'.$r->estado, 'mensaje' => 'El pago está en estado '.$r->estado.'.'];
        }

        return new ResultadoAplicacionOffline($estado, $observaciones, $referencias);
    }

    /**
     * @return list<array{codigo: string, mensaje: string}>
     */
    private function observacionesPago(ResultadoPago $r): array
    {
        $obs = [];
        foreach ($r->observaciones as $o) {
            $obs[] = ['codigo' => (string) $o['codigo'], 'mensaje' => (string) $o['mensaje']];
        }
        if ($r->estado === 'reversado') {
            $obs[] = ['codigo' => 'pago_reversado', 'mensaje' => 'El pago de esta operación fue reversado.'];
        }

        return $obs;
    }

    /**
     * La atribución (ruta/cobertura) la resuelve Pagos con el historial de Rutas al instante de captura; lo que el
     * dispositivo creía (paquete de ruta) solo se compara para avisar al supervisor.
     *
     * @param  array<string, mixed>  $c
     * @return list<array{codigo: string, mensaje: string}>
     */
    private function observacionesAtribucion(ResultadoPago $r, array $c): array
    {
        $obs = [];
        $pago = $r->pago;
        if (! empty($c['cobertura_uuid']) && $pago->credito_id !== null) {
            $cobertura = $pago->cobertura_id !== null ? CoberturaRuta::query()->whereKey($pago->cobertura_id)->value('uuid') : null;
            if ($cobertura === null || strtolower((string) $cobertura) !== strtolower((string) $c['cobertura_uuid'])) {
                $obs[] = ['codigo' => 'cobertura_no_vigente', 'mensaje' => 'La cobertura indicada por el dispositivo no estaba vigente para este operador al cobrar; el KPI se atribuyó al operador sin cobertura.'];
            }
        }
        if (! empty($c['ruta_uuid']) && $pago->credito_id !== null) {
            $ruta = $pago->ruta_id !== null ? Ruta::query()->whereKey($pago->ruta_id)->value('uuid') : null;
            if ($ruta === null || strtolower((string) $ruta) !== strtolower((string) $c['ruta_uuid'])) {
                $obs[] = ['codigo' => 'ruta_distinta', 'mensaje' => 'La ruta indicada por el dispositivo no coincide con la ruta del crédito.'];
            }
        }

        return $obs;
    }

    /**
     * Registra el folio del ticket como usado por esta operación (idempotente; si la impresión ya lo registró queda
     * «repetido»). Un folio que no pertenece a los bloques del dispositivo no detiene el cobro: solo se observa.
     *
     * @return array{codigo: string, mensaje: string}|null
     */
    private function registrarFolio(OperacionOffline $operacion, string $folio): ?array
    {
        try {
            DB::transaction(function () use ($operacion, $folio): void {
                /** @var Dispositivo $dispositivo */
                $dispositivo = Dispositivo::query()->findOrFail($operacion->dispositivo_id);
                $this->folios->registrarUsoDesdeImpresion($dispositivo, $folio, 'pago', $operacion->uuid_cliente, $operacion->capturado_en->toIso8601String());
            });
        } catch (Throwable $e) {
            report($e);

            return ['codigo' => 'folio_ticket_no_registrado', 'mensaje' => 'No se pudo registrar el uso del folio del ticket; el cobro sí quedó registrado.'];
        }

        $usado = DB::table('usos_folio_dispositivo')->where('empresa_id', $operacion->empresa_id)->where('folio', $folio)
            ->where('operacion_uuid_cliente', $operacion->uuid_cliente)->exists();

        return $usado ? null : ['codigo' => 'folio_ticket_desconocido', 'mensaje' => 'El folio del ticket no corresponde a un bloque de este dispositivo o ya lo usó otra operación.'];
    }
}
