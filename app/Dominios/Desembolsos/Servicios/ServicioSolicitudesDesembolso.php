<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Desembolsos\Datos\DatosDescuentoManual;
use App\Dominios\Desembolsos\Enums\EstadoIntentoDesembolso;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\AutorizacionDesembolso;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\HistorialEstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Dominios\Reestructuras\Contratos\ConsultaLiquidacionesRenovacion;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Servicios\HasherTesoreria;
use App\Dominios\Tesoreria\Servicios\ValidadorClabe;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de la solicitud de desembolso previo a la ejecución: alta (desde el evento de Originación o
 * manual), descuentos, datos de entrega (método, beneficiario, CLABE), autorización (límite por monto,
 * segregación, dual por política), recotización de la liquidación y cancelación.
 *
 * Toda operación bloquea la fila de la solicitud (FOR UPDATE) y escribe historial + auditoría + outbox
 * en la misma transacción. La verificación de personas bloqueadas es control de PROCESO: rechaza, pero el
 * rechazo queda registrado (exigirSinBloqueos confirma el registro antes de lanzar el error).
 */
final class ServicioSolicitudesDesembolso
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly BitacoraSolicitud $bitacora,
        private readonly CalculadoraDescuentos $calculadora,
        private readonly ConfiguracionDesembolsos $configuracion,
        private readonly ServicioCredito $creditos,
        private readonly VerificadorBloqueos $bloqueos,
        private readonly HasherTesoreria $hasher,
        private readonly ConsultaLiquidacionesRenovacion $reestructuras,
    ) {}

    // ------------------------------------------------------------------ alta

    /**
     * Crea (idempotente por crédito) la solicitud de desembolso de una solicitud de crédito lista para
     * desembolso. Si Créditos aún no creó el crédito, lo crea (crearDesdeSolicitud es idempotente).
     * Descuentos de producto: conceptos `descontado_desembolso` de las condiciones aprobadas.
     */
    public function crearDesdeSolicitudCredito(string $solicitudCreditoUuid, ?User $actor = null, string $origen = 'evento'): SolicitudDesembolso
    {
        if ($actor !== null) {
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_CREAR);
        }

        return DB::transaction(function () use ($solicitudCreditoUuid, $actor, $origen): SolicitudDesembolso {
            /** @var SolicitudCredito|null $solicitud */
            $solicitud = SolicitudCredito::query()->where('uuid', $solicitudCreditoUuid)->lockForUpdate()->first();
            if ($solicitud === null) {
                throw new ErrorDesembolso('solicitud_credito_inexistente', 'La solicitud de crédito no existe.', null, 404);
            }
            if ($solicitud->estado !== EstadoSolicitud::ListaParaDesembolso) {
                throw new ErrorDesembolso('solicitud_no_lista', 'La solicitud de crédito no está lista para desembolso (control de proceso).', ['estado' => $solicitud->estado->value], 409);
            }
            if ($actor !== null) {
                // Ámbito de la sucursal de la solicitud (el chequeo previo es solo de empresa).
                $this->autorizador->verificar($actor, Permisos::SOLICITUD_CREAR, new AmbitoOperacion($solicitud->empresa_id, sucursalId: $solicitud->sucursal_id, nodoId: $solicitud->nodo_id));
            }
            /** @var Credito|null $credito */
            $credito = Credito::query()->where('solicitud_credito_id', $solicitud->id)->first();
            $credito ??= $this->creditos->crearDesdeSolicitud($solicitud->uuid, $actor?->id);

            /** @var SolicitudDesembolso|null $existente */
            $existente = SolicitudDesembolso::query()->where('credito_id', $credito->id)->where('estado', '<>', EstadoSolicitudDesembolso::Cancelada->value)->first();
            if ($existente !== null) {
                return $existente;
            }
            if ($credito->estado !== EstadoCredito::PendienteDesembolso) {
                throw new ErrorDesembolso('credito_no_pendiente', 'El crédito no está pendiente de desembolso.', ['estado' => $credito->estado->value], 409);
            }
            /** @var CondicionesAprobadas $condiciones */
            $condiciones = CondicionesAprobadas::query()->findOrFail($credito->condiciones_aprobadas_id);

            $descuentos = $this->calculadora->deProducto($condiciones->id);
            $total = Decimal::cero();
            foreach ($descuentos as $d) {
                $total = $total->plus($d['monto'])->plus($d['iva']);
            }
            $neto = $credito->monto->minus($total);
            if ($neto->isNegative()) {
                throw new ErrorDesembolso('neto_negativo', 'Los descuentos superan el monto del crédito.', ['monto' => (string) $credito->monto, 'descuentos' => Decimal::texto($total)]);
            }

            $nombre = (string) DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo');
            /** @var SolicitudDesembolso $s */
            $s = SolicitudDesembolso::query()->create([
                'folio' => $this->folios->siguiente('solicitud_desembolso', '', 'SD', 8),
                'solicitud_credito_id' => $solicitud->id,
                'credito_id' => $credito->id,
                'persona_id' => $credito->persona_id,
                'cliente_id' => $credito->cliente_id,
                'sucursal_id' => $credito->sucursal_id,
                'nodo_id' => $credito->nodo_id,
                'origen' => $origen,
                'origen_credito' => $credito->origen_credito,
                'moneda' => $credito->moneda,
                'monto_credito' => $credito->monto,
                'total_descuentos' => Decimal::texto($total),
                'neto_a_entregar' => Decimal::texto($neto),
                'metodo' => MetodoDesembolso::EfectivoCaja,
                'beneficiario_nombre' => mb_substr($nombre !== '' ? $nombre : 'Titular', 0, 250),
                'referencia' => $credito->numero_contrato,
                'fecha_programada' => $credito->fecha_desembolso_estimada->toDateString(),
                'estado' => EstadoSolicitudDesembolso::Pendiente,
                'solicitada_por' => $actor !== null ? $actor->id : $condiciones->promotor_usuario_id,
                'observaciones' => [],
            ]);
            foreach ($descuentos as $d) {
                $this->insertarDescuento($s, $d['tipo'], $d['codigo'], $d['descripcion'], $d['monto'], $d['iva'], $d['cuenta'], 'producto', $actor?->id);
            }
            // Renovación/refinanciamiento/unificación aplicada en Reestructuras antes del alta: sus liquidaciones.
            $agregadas = $this->agregarLiquidacionesReestructura($s, $credito, $actor?->id);
            // Renovación tramitada en Originación con la política `renovacion_liquidar_con_nuevo` (G21).
            if ($agregadas === 0) {
                $this->agregarLiquidacionPorPolitica($s, $credito, $actor?->id);
            }
            HistorialEstadoSolicitudDesembolso::query()->create([
                'solicitud_desembolso_id' => $s->id, 'evento' => 'transicion', 'estado_anterior' => null,
                'estado_nuevo' => EstadoSolicitudDesembolso::Pendiente->value, 'motivo' => 'Alta ('.$origen.')', 'usuario_id' => $actor?->id,
            ]);
            $this->auditoria->registrar('desembolsos.solicitud.crear', $s, null, [
                'folio' => $s->folio, 'monto_credito' => (string) $s->monto_credito, 'total_descuentos' => (string) $s->total_descuentos, 'neto_a_entregar' => (string) $s->neto_a_entregar,
            ], ['credito_uuid' => $credito->uuid, 'origen' => $origen]);
            $this->outbox->registrar('desembolsos.solicitud_creada', 'solicitud_desembolso', $s->id, [
                'solicitud_desembolso_uuid' => $s->uuid, 'folio' => $s->folio, 'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato, 'solicitud_credito_uuid' => $solicitud->uuid,
                'monto_credito' => (string) $s->monto_credito, 'total_descuentos' => (string) $s->total_descuentos,
                'neto_a_entregar' => (string) $s->neto_a_entregar, 'sucursal_id' => $s->sucursal_id, 'origen' => $origen,
            ]);

            return $s;
        });
    }

    /**
     * Incorpora como descuentos `liquidacion_credito` (origen reestructura) los créditos anteriores que
     * Reestructuras relacionó con el crédito nuevo (ConsultaLiquidacionesRenovacion::paraCreditoNuevo),
     * cotizados a la fecha programada. Idempotente: un crédito ya incorporado no se repite. Solo en
     * `pendiente` (una solicitud ya autorizada debe recotizarse). Devuelve cuántos agregó.
     */
    public function incorporarLiquidacionesReestructura(SolicitudDesembolso $solicitud, ?User $actor = null): int
    {
        return DB::transaction(function () use ($solicitud, $actor): int {
            $s = $this->bloquear($solicitud);
            if ($actor !== null) {
                $this->autorizador->verificar($actor, Permisos::SOLICITUD_EDITAR, $s->ambito());
            }
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'incorporar liquidaciones de Reestructuras a');
            }
            /** @var Credito $credito */
            $credito = Credito::query()->findOrFail($s->credito_id);
            $n = $this->agregarLiquidacionesReestructura($s, $credito, $actor?->id);
            if ($n > 0) {
                $this->auditoria->registrar('desembolsos.descuento.liquidaciones_reestructura', $s, null, ['agregadas' => $n, 'total_descuentos' => (string) $s->total_descuentos, 'neto_a_entregar' => (string) $s->neto_a_entregar]);
            }

            return $n;
        });
    }

    /** Requiere transacción y la solicitud bloqueada. No recalcula totales (lo hace quien llama). */
    private function agregarLiquidacionesReestructura(SolicitudDesembolso $s, Credito $credito, ?int $usuarioId): int
    {
        $liquidacion = $this->reestructuras->paraCreditoNuevo($credito->uuid, $s->fecha_programada);
        $n = 0;
        foreach ($liquidacion->creditos ?? [] as $c) {
            /** @var Credito|null $anterior */
            $anterior = Credito::query()->where('uuid', $c->creditoUuid)->first();
            if ($anterior === null || DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('credito_liquidado_id', $anterior->id)->exists()) {
                continue;
            }
            $anterior = $this->creditoALiquidar($s, $anterior->uuid);
            $monto = Decimal::monto($c->montoCotizado);
            if (! $monto->isPositive()) {
                continue;
            }
            $this->insertarDescuento($s, TipoDescuento::LiquidacionCredito, 'LIQ-'.$anterior->numero_contrato, mb_substr('Liquidación del crédito '.$anterior->numero_contrato.' ('.$liquidacion->tipo.')', 0, 250), $monto, Decimal::cero(), $this->calculadora->cuentaDeConcepto('liquidacion_credito'), 'reestructura', $usuarioId, $anterior->id, $s->fecha_programada);
            $n++;
        }
        if ($n > 0) {
            $this->recalcularTotales($s);
        }

        return $n;
    }

    /**
     * Renovación/refinanciamiento originado en Originación (sin solicitud de Reestructuras): si la versión del
     * producto tiene `renovacion_liquidar_con_nuevo`, el desembolso del crédito nuevo liquida sola la deuda de
     * los créditos ACTIVOS de la misma persona y el mismo producto, cotizada a la fecha programada.
     * Si la liquidación no cabe en el monto o el anterior ya se liquida en otra solicitud viva, no se agrega y
     * queda una observación para que tesorería lo resuelva (nunca se pierde ni se bloquea el alta).
     * Requiere transacción y la solicitud recién creada. Devuelve cuántos agregó.
     */
    private function agregarLiquidacionPorPolitica(SolicitudDesembolso $s, Credito $credito, ?int $usuarioId): int
    {
        if (! in_array($s->origen_credito, ['renovacion', 'refinanciamiento'], true)) {
            return 0;
        }
        $liquidar = (bool) DB::table('politicas_producto')->where('version_producto_id', $credito->version_producto_id)->value('renovacion_liquidar_con_nuevo');
        if (! $liquidar) {
            return 0;
        }
        $anteriores = Credito::query()->where('persona_id', $credito->persona_id)->where('producto_crediticio_id', $credito->producto_crediticio_id)
            ->whereKeyNot($credito->id)->whereIn('estado', EstadoCredito::activos())
            ->orderBy('id')->get();
        $n = 0;
        foreach ($anteriores as $anterior) {
            try {
                DB::transaction(function () use ($s, $anterior, $usuarioId): void {
                    $anterior = $this->creditoALiquidar($s, $anterior->uuid);
                    $cotizacion = $this->creditos->cotizarLiquidacion($anterior->uuid, $s->fecha_programada);
                    $monto = Decimal::monto((string) $cotizacion['total']);
                    if (! $monto->isPositive()) {
                        return;
                    }
                    $this->insertarDescuento($s, TipoDescuento::LiquidacionCredito, 'LIQ-'.$anterior->numero_contrato, mb_substr('Liquidación del crédito '.$anterior->numero_contrato.' (renovación)', 0, 250), $monto, Decimal::cero(), $this->calculadora->cuentaDeConcepto('liquidacion_credito'), 'renovacion', $usuarioId, $anterior->id, $s->fecha_programada);
                    $this->recalcularTotales($s);
                });
                $n++;
            } catch (ErrorDesembolso $e) {
                $s->refresh();
                $this->bitacora->evento($s, 'observacion', 'liquidacion_renovacion_no_incorporada', 'No se agregó la liquidación del crédito '.$anterior->numero_contrato.': '.$e->getMessage(), $usuarioId, ['motivo' => $e->motivo]);
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------ edición (solo pendiente)

    public function agregarDescuento(SolicitudDesembolso $solicitud, DatosDescuentoManual $datos, User $actor): DescuentoDesembolso
    {
        return DB::transaction(function () use ($solicitud, $datos, $actor): DescuentoDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_EDITAR, $s->ambito());
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'editar los descuentos de');
            }

            if ($datos->tipo === TipoDescuento::LiquidacionCredito) {
                if (! in_array($s->origen_credito, ['renovacion', 'refinanciamiento', 'unificacion'], true)) {
                    throw new ErrorDesembolso('origen_sin_liquidacion', 'Solo una renovación, refinanciamiento o unificación liquida créditos anteriores.', ['origen_credito' => $s->origen_credito]);
                }
                $anterior = $this->creditoALiquidar($s, (string) $datos->creditoLiquidarUuid);
                $cotizacion = $this->creditos->cotizarLiquidacion($anterior->uuid, $s->fecha_programada);
                $monto = Decimal::monto((string) $cotizacion['total']);
                if (! $monto->isPositive()) {
                    throw new ErrorDesembolso('liquidacion_sin_saldo', 'El crédito anterior no tiene saldo por liquidar.');
                }
                $descuento = $this->insertarDescuento($s, TipoDescuento::LiquidacionCredito, 'LIQ-'.$anterior->numero_contrato, mb_substr($datos->descripcion ?? 'Liquidación del crédito '.$anterior->numero_contrato, 0, 250), $monto, Decimal::cero(), $this->calculadora->cuentaDeConcepto('liquidacion_credito'), 'renovacion', $actor->id, $anterior->id, $s->fecha_programada);
            } else {
                /** @var BigDecimal $monto */
                $monto = $datos->monto;
                $codigo = $datos->codigo ?? ($datos->tipo === TipoDescuento::GarantiaLiquida ? 'GARANTIA_LIQUIDA' : 'OTRO-'.(DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->count() + 1));
                $descuento = $this->insertarDescuento($s, $datos->tipo, mb_substr($codigo, 0, 60), mb_substr($datos->descripcion ?? ($datos->tipo === TipoDescuento::GarantiaLiquida ? 'Garantía líquida' : 'Otro descuento'), 0, 250), $monto, Decimal::cero(), $this->calculadora->cuentaDeConcepto($datos->tipo->conceptoContable()), 'manual', $actor->id);
            }
            $this->recalcularTotales($s);
            $this->auditoria->registrar('desembolsos.descuento.agregar', $s, null, ['tipo' => $descuento->tipo->value, 'codigo' => $descuento->codigo, 'total' => (string) $descuento->total, 'neto_a_entregar' => (string) $s->neto_a_entregar]);

            return $descuento;
        });
    }

    public function quitarDescuento(SolicitudDesembolso $solicitud, string $descuentoUuid, User $actor): SolicitudDesembolso
    {
        return DB::transaction(function () use ($solicitud, $descuentoUuid, $actor): SolicitudDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_EDITAR, $s->ambito());
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'editar los descuentos de');
            }
            /** @var DescuentoDesembolso|null $d */
            $d = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('uuid', $descuentoUuid)->first();
            if ($d === null) {
                throw new ErrorDesembolso('descuento_inexistente', 'El descuento no existe en la solicitud.', null, 404);
            }
            if ($d->origen === 'producto') {
                throw new ErrorDesembolso('descuento_de_producto', 'Los descuentos del producto aprobado no se eliminan.');
            }
            $d->delete();
            $this->recalcularTotales($s);
            $this->auditoria->registrar('desembolsos.descuento.quitar', $s, ['codigo' => $d->codigo, 'total' => (string) $d->total], ['neto_a_entregar' => (string) $s->neto_a_entregar]);

            return $s;
        });
    }

    /**
     * Método, beneficiario (CLABE validada con dígito de control 3-7-1), cuenta bancaria de la empresa,
     * fecha programada y referencia. Solo en pendiente.
     *
     * @param  array{metodo?: string|null, clabe?: string|null, beneficiario_nombre?: string|null, cuenta_bancaria?: string|null, fecha_programada?: string|null, referencia?: string|null}  $datos
     */
    public function actualizarEntrega(SolicitudDesembolso $solicitud, array $datos, User $actor): SolicitudDesembolso
    {
        return DB::transaction(function () use ($solicitud, $datos, $actor): SolicitudDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_EDITAR, $s->ambito());
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'editar los datos de entrega de');
            }
            $antes = ['metodo' => $s->metodo->value, 'clabe' => $s->clabeEnmascarada(), 'fecha_programada' => $s->fecha_programada->toDateString()];
            $cambios = [];
            if (isset($datos['metodo'])) {
                $cambios['metodo'] = MetodoDesembolso::tryFrom($datos['metodo']) ?? throw new ErrorDesembolso('metodo_invalido', 'Método de desembolso inválido.');
            }
            if (isset($datos['clabe']) && $datos['clabe'] !== '') {
                $clabe = ValidadorClabe::normalizar($datos['clabe']);
                if (! ValidadorClabe::esValida($clabe)) {
                    throw new ErrorDesembolso('clabe_invalida', 'La CLABE no es válida (18 dígitos con dígito de control).');
                }
                $cambios += [
                    'beneficiario_clabe_cifrada' => $clabe,
                    'beneficiario_clabe_hash' => $this->hasher->hash('clabe_beneficiario', $clabe, $s->empresa_id),
                    'beneficiario_clabe_ultimos4' => substr($clabe, -4),
                    'beneficiario_banco_clave' => ValidadorClabe::claveBanco($clabe),
                ];
            }
            if (isset($datos['beneficiario_nombre']) && trim($datos['beneficiario_nombre']) !== '') {
                $cambios['beneficiario_nombre'] = mb_substr(trim($datos['beneficiario_nombre']), 0, 250);
            }
            if (isset($datos['cuenta_bancaria'])) {
                /** @var CuentaBancaria|null $cuenta */
                $cuenta = CuentaBancaria::query()->where('uuid', $datos['cuenta_bancaria'])->first();
                $cambios['cuenta_bancaria_id'] = ($cuenta ?? throw new ErrorDesembolso('cuenta_bancaria_invalida', 'La cuenta bancaria no existe en la empresa.'))->id;
            }
            if (isset($datos['fecha_programada'])) {
                $cambios['fecha_programada'] = $datos['fecha_programada'];
            }
            if (array_key_exists('referencia', $datos) && $datos['referencia'] !== null) {
                $cambios['referencia'] = mb_substr($datos['referencia'], 0, 40);
            }
            $s->forceFill($cambios)->save();
            $this->auditoria->registrar('desembolsos.solicitud.editar', $s, $antes, ['metodo' => $s->metodo->value, 'clabe' => $s->clabeEnmascarada(), 'fecha_programada' => $s->fecha_programada->toDateString()]);

            return $s;
        });
    }

    // ------------------------------------------------------------------ autorización

    public function autorizar(SolicitudDesembolso $solicitud, User $aprobador, ?string $comentario = null): SolicitudDesembolso
    {
        $this->exigirSinBloqueos($solicitud, 'autorizacion', $aprobador);

        return DB::transaction(function () use ($solicitud, $aprobador, $comentario): SolicitudDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($aprobador, Permisos::SOLICITUD_AUTORIZAR, $s->ambito());
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'autorizar');
            }
            if ($s->solicitada_por !== null && $aprobador->id === $s->solicitada_por) {
                throw new ErrorDesembolso('segregacion', 'Segregación de funciones: nadie autoriza el desembolso que originó.', null, 403);
            }
            // Permiso + ámbito + límite por monto + segregación (Seguridad).
            $this->autorizador->verificarAprobacion($aprobador, $s->solicitada_por ?? 0, Permisos::SOLICITUD_AUTORIZAR, $s->ambito(), $s->monto_credito);
            $this->validarListaParaAutorizar($s);

            if (AutorizacionDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('ronda', $s->ronda_autorizacion)->where('usuario_id', $aprobador->id)->exists()) {
                throw new ErrorDesembolso('autorizacion_duplicada', 'El usuario ya autorizó esta solicitud: la autorización dual exige personas distintas.', null, 409);
            }
            $previas = AutorizacionDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('ronda', $s->ronda_autorizacion)->count();
            if ($previas === 0) {
                $s->forceFill(['aprobaciones_requeridas' => $this->aprobacionesRequeridas($s)])->save();
            }
            AutorizacionDesembolso::query()->create([
                'solicitud_desembolso_id' => $s->id,
                'usuario_id' => $aprobador->id,
                'ronda' => $s->ronda_autorizacion,
                'nivel' => $previas + 1,
                'monto' => $s->monto_credito,
                'comentario' => $comentario !== null ? mb_substr($comentario, 0, 500) : null,
            ]);

            if ($previas + 1 >= $s->aprobaciones_requeridas) {
                $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Autorizada, $aprobador->id, $comentario, ['aprobaciones' => $previas + 1, 'ronda' => $s->ronda_autorizacion], [
                    'autorizada_por' => $aprobador->id,
                    'autorizada_en' => Carbon::now(),
                ]);
            } else {
                $this->bitacora->evento($s, 'autorizacion_parcial', 'autorizacion_parcial', 'Autorización '.($previas + 1).' de '.$s->aprobaciones_requeridas, $aprobador->id, ['nivel' => $previas + 1]);
                $this->auditoria->registrar('desembolsos.solicitud.preautorizar', $s, null, ['nivel' => $previas + 1, 'requeridas' => $s->aprobaciones_requeridas]);
                $this->outbox->registrar('desembolsos.solicitud_preautorizada', 'solicitud_desembolso', $s->id, [
                    'solicitud_desembolso_uuid' => $s->uuid, 'folio' => $s->folio, 'aprobaciones' => $previas + 1, 'requeridas' => $s->aprobaciones_requeridas,
                ]);
            }

            return $s;
        });
    }

    /**
     * Recalcula la liquidación del crédito anterior a una nueva fecha. Si la solicitud ya estaba autorizada
     * (o fallida/reintentada) regresa a pendiente con una nueva ronda de autorización: el neto cambió.
     */
    public function recotizar(SolicitudDesembolso $solicitud, string $fecha, User $actor): SolicitudDesembolso
    {
        return DB::transaction(function () use ($solicitud, $fecha, $actor): SolicitudDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_RECOTIZAR, $s->ambito());
            if (! in_array($s->estado, [EstadoSolicitudDesembolso::Pendiente, EstadoSolicitudDesembolso::Autorizada, EstadoSolicitudDesembolso::Fallida, EstadoSolicitudDesembolso::Reintentada], true)) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'recotizar');
            }
            if ($s->estado !== EstadoSolicitudDesembolso::Pendiente) {
                $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Pendiente, $actor->id, 'Recotización de la liquidación: requiere nueva autorización', ['fecha' => $fecha], [
                    'ronda_autorizacion' => $s->ronda_autorizacion + 1,
                    'autorizada_por' => null,
                    'autorizada_en' => null,
                ]);
            }
            $s->forceFill(['fecha_programada' => $fecha])->save();
            $liquidaciones = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('tipo', TipoDescuento::LiquidacionCredito->value)->orderBy('id')->get();
            $cambios = [];
            foreach ($liquidaciones as $d) {
                /** @var Credito $anterior */
                $anterior = Credito::query()->findOrFail($d->credito_liquidado_id);
                $monto = Decimal::monto((string) $this->creditos->cotizarLiquidacion($anterior->uuid, $fecha)['total']);
                $cambios[] = ['credito' => $anterior->numero_contrato, 'antes' => (string) $d->monto, 'despues' => Decimal::texto($monto)];
                $d->delete();
                $this->insertarDescuento($s, TipoDescuento::LiquidacionCredito, $d->codigo, $d->descripcion, $monto, Decimal::cero(), $d->cuenta_contable, 'renovacion', $actor->id, $anterior->id, CarbonImmutable::parse($fecha));
            }
            $this->recalcularTotales($s);
            $this->auditoria->registrar('desembolsos.solicitud.recotizar', $s, null, ['fecha' => $fecha, 'liquidaciones' => $cambios, 'neto_a_entregar' => (string) $s->neto_a_entregar]);

            return $s;
        });
    }

    public function cancelar(SolicitudDesembolso $solicitud, User $actor, string $motivo, bool $cancelarCredito = false): SolicitudDesembolso
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorDesembolso('motivo_requerido', 'El motivo de cancelación es obligatorio (mínimo 5 caracteres).');
        }

        return DB::transaction(function () use ($solicitud, $actor, $motivo, $cancelarCredito): SolicitudDesembolso {
            $s = $this->bloquear($solicitud);
            $this->autorizador->verificar($actor, Permisos::SOLICITUD_CANCELAR, $s->ambito());
            if (! $s->estado->puedeIrA(EstadoSolicitudDesembolso::Cancelada)) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'cancelar');
            }
            $vivo = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)
                ->whereIn('estado', [EstadoIntentoDesembolso::Enviado->value, EstadoIntentoDesembolso::PendienteConfirmacion->value])->exists();
            if ($vivo) {
                throw new ErrorDesembolso('envio_en_curso', 'Hay una dispersión enviada sin confirmar: confírmela o recházela antes de cancelar.', null, 409);
            }
            $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Cancelada, $actor->id, $motivo, ['cancelar_credito' => $cancelarCredito], ['motivo_cancelacion' => mb_substr($motivo, 0, 500)]);
            if ($cancelarCredito) {
                /** @var Credito $credito */
                $credito = Credito::query()->findOrFail($s->credito_id);
                $this->creditos->cancelar($credito->uuid, 'Desembolso cancelado: '.$motivo, $actor);
            }

            return $s;
        });
    }

    // ------------------------------------------------------------------ controles de proceso

    /**
     * Personas bloqueadas (control de PROCESO, no operativo): si la persona tiene un bloqueo vigente para
     * desembolso (y para renovación cuando aplica) se registra el rechazo (historial + auditoría + outbox)
     * en su propia transacción y luego se lanza 422 `desembolsos.persona_bloqueada`.
     * Llamar FUERA de transacciones del llamador para que el registro sobreviva.
     */
    public function exigirSinBloqueos(SolicitudDesembolso $solicitud, string $momento, ?User $actor): void
    {
        $bloqueos = $this->bloqueosVigentes($solicitud);
        if ($bloqueos === []) {
            return;
        }
        DB::transaction(function () use ($solicitud, $momento, $actor, $bloqueos): void {
            $s = $this->bloquear($solicitud);
            $this->registrarRechazoBloqueo($s, $momento, $actor, $bloqueos);
        });

        throw new ErrorDesembolso('persona_bloqueada', 'La persona tiene un bloqueo vigente que impide el desembolso.', ['momento' => $momento, 'bloqueos' => array_map(fn (array $b) => ['tipo' => $b['tipo'], 'alcance' => $b['alcance']], $bloqueos)]);
    }

    /**
     * @return list<array{tipo: string, alcance: string, de_otra_empresa: bool}>
     */
    public function bloqueosVigentes(SolicitudDesembolso $s): array
    {
        $operaciones = [OperacionBloqueo::Desembolso->value];
        if (in_array($s->origen_credito, ['renovacion', 'refinanciamiento'], true)) {
            $operaciones[] = OperacionBloqueo::Renovacion->value;
        }
        $resultado = [];
        foreach ($operaciones as $op) {
            foreach ($this->bloqueos->verificar($s->persona_id, $op) as $b) {
                $resultado[] = ['tipo' => $b->tipo, 'alcance' => $b->alcance, 'de_otra_empresa' => $b->deOtraEmpresa];
            }
        }

        return $resultado;
    }

    /**
     * @param  list<array{tipo: string, alcance: string, de_otra_empresa: bool}>  $bloqueos
     */
    public function registrarRechazoBloqueo(SolicitudDesembolso $s, string $momento, ?User $actor, array $bloqueos): void
    {
        $this->bitacora->evento($s, 'rechazo_bloqueo', 'persona_bloqueada', "Rechazado en {$momento}: persona con bloqueo vigente", $actor?->id, ['momento' => $momento, 'bloqueos' => $bloqueos]);
        $this->auditoria->registrar('desembolsos.solicitud.rechazo_bloqueo', $s, null, ['momento' => $momento, 'bloqueos' => $bloqueos]);
        $this->outbox->registrar('desembolsos.rechazado_por_bloqueo', 'solicitud_desembolso', $s->id, [
            'solicitud_desembolso_uuid' => $s->uuid, 'folio' => $s->folio, 'momento' => $momento,
            'tipos_bloqueo' => array_values(array_unique(array_map(fn (array $b) => $b['tipo'], $bloqueos))),
            'sucursal_id' => $s->sucursal_id, 'usuario_id' => $actor?->id,
        ]);
    }

    public function validarListaParaAutorizar(SolicitudDesembolso $s): void
    {
        /** @var Credito $credito */
        $credito = Credito::query()->findOrFail($s->credito_id);
        if ($credito->estado !== EstadoCredito::PendienteDesembolso) {
            throw new ErrorDesembolso('credito_no_pendiente', 'El crédito no está pendiente de desembolso.', ['estado' => $credito->estado->value], 409);
        }
        if ($s->metodo->usaBanco() && $s->cuenta_bancaria_id === null) {
            throw new ErrorDesembolso('cuenta_bancaria_requerida', 'El método requiere la cuenta bancaria de la empresa que dispersa.');
        }
        if ($s->metodo === MetodoDesembolso::TransferenciaSpei) {
            if ($s->beneficiario_clabe_hash === null) {
                throw new ErrorDesembolso('clabe_requerida', 'La transferencia SPEI requiere la CLABE del beneficiario.');
            }
            if (! $s->neto_a_entregar->isPositive()) {
                throw new ErrorDesembolso('neto_cero_spei', 'Un desembolso con neto cero no se dispersa por SPEI: use efectivo (sin entrega).');
            }
        }
    }

    public function bloquear(SolicitudDesembolso $s): SolicitudDesembolso
    {
        /** @var SolicitudDesembolso $fila */
        $fila = SolicitudDesembolso::query()->whereKey($s->id)->lockForUpdate()->firstOrFail();

        return $fila;
    }

    private function aprobacionesRequeridas(SolicitudDesembolso $s): int
    {
        $desde = $this->configuracion->dualDesde();
        $dual = $desde !== null && $s->monto_credito->isGreaterThanOrEqualTo($desde);
        if (! $dual && $this->autorizador instanceof AutorizadorCoreLana) {
            $dual = $this->autorizador->requiereDual(Permisos::SOLICITUD_AUTORIZAR, $s->empresa_id);
        }

        return $dual ? 2 : 1;
    }

    private function creditoALiquidar(SolicitudDesembolso $s, string $uuid): Credito
    {
        /** @var Credito|null $anterior */
        $anterior = Credito::query()->where('uuid', $uuid)->first();
        if ($anterior === null) {
            throw new ErrorDesembolso('credito_a_liquidar_inexistente', 'El crédito a liquidar no existe en la empresa.', null, 404);
        }
        if ($anterior->id === $s->credito_id) {
            throw new ErrorDesembolso('credito_a_liquidar_invalido', 'Un crédito no se liquida a sí mismo.');
        }
        if ($anterior->persona_id !== $s->persona_id) {
            throw new ErrorDesembolso('credito_de_otra_persona', 'El crédito a liquidar pertenece a otra persona.');
        }
        if (! $anterior->estado->esActivo()) {
            throw new ErrorDesembolso('credito_a_liquidar_no_activo', 'El crédito a liquidar no está vigente ni vencido.', ['estado' => $anterior->estado->value], 409);
        }
        $repetido = DescuentoDesembolso::query()->where('credito_liquidado_id', $anterior->id)
            ->whereIn('solicitud_desembolso_id', SolicitudDesembolso::query()->where('estado', '<>', EstadoSolicitudDesembolso::Cancelada->value)->select('id'))->exists();
        if ($repetido) {
            throw new ErrorDesembolso('credito_ya_en_liquidacion', 'El crédito ya se liquida en otra solicitud de desembolso viva.', null, 409);
        }

        return $anterior;
    }

    private function insertarDescuento(SolicitudDesembolso $s, TipoDescuento $tipo, string $codigo, string $descripcion, BigDecimal $monto, BigDecimal $iva, string $cuenta, string $origen, ?int $usuarioId, ?int $creditoLiquidadoId = null, ?CarbonImmutable $fechaCotizacion = null): DescuentoDesembolso
    {
        if (DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('codigo', $codigo)->exists()) {
            throw new ErrorDesembolso('descuento_duplicado', "El descuento {$codigo} ya está registrado.", null, 409);
        }

        /** @var DescuentoDesembolso $d */
        $d = DescuentoDesembolso::query()->create([
            'solicitud_desembolso_id' => $s->id,
            'tipo' => $tipo,
            'codigo' => $codigo,
            'descripcion' => $descripcion,
            'monto' => Decimal::texto($monto),
            'iva' => Decimal::texto($iva),
            'categoria_lendus' => $tipo->categoriaLendus(),
            'concepto_contable' => $tipo->conceptoContable(),
            'concepto_contable_iva' => $tipo->conceptoContableIva(),
            'cuenta_contable' => $cuenta,
            'credito_liquidado_id' => $creditoLiquidadoId,
            'fecha_cotizacion' => $fechaCotizacion?->toDateString(),
            'origen' => $origen,
            'registrado_por' => $usuarioId,
        ]);

        return $d->refresh();
    }

    /** total_descuentos y neto = monto − Σ descuentos (neto ≥ 0; el CHECK y el trigger diferido lo garantizan en BD). */
    private function recalcularTotales(SolicitudDesembolso $s): void
    {
        $total = Decimal::monto((string) (DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->sum(DB::raw('monto + iva')) ?: '0'));
        $neto = $s->monto_credito->minus($total);
        if ($neto->isNegative()) {
            throw new ErrorDesembolso('neto_negativo', 'Los descuentos superan el monto del crédito.', ['monto' => (string) $s->monto_credito, 'descuentos' => Decimal::texto($total)]);
        }
        $s->forceFill(['total_descuentos' => Decimal::texto($total), 'neto_a_entregar' => Decimal::texto($neto)])->save();
    }
}
