<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Reestructuras\Contratos\ConsultaLiquidacionesRenovacion;
use App\Dominios\Reestructuras\Datos\CreditoALiquidar;
use App\Dominios\Reestructuras\Datos\LiquidacionCreditosAnteriores;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Implementación del contrato con Desembolsos. La cotización siempre es VIVA (Créditos::cotizarLiquidacion
 * a la fecha pedida; por omisión la fecha efectiva de la solicitud): el monto a descontar es el del día
 * del desembolso, no el de la simulación.
 */
final class ServicioLiquidacionesRenovacion implements ConsultaLiquidacionesRenovacion
{
    public function __construct(
        private readonly ServicioCredito $creditos,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function cotizacionesParaRenovacion(string $solicitudReestructuraUuid, CarbonImmutable|string|null $fecha = null): LiquidacionCreditosAnteriores
    {
        /** @var SolicitudReestructura|null $s */
        $s = SolicitudReestructura::query()->with('creditos', 'creditoNuevo')->where('uuid', $solicitudReestructuraUuid)->first();
        if ($s === null) {
            throw ErrorReestructura::noEncontrada();
        }
        if (! $s->tipo->creaCreditoNuevo()) {
            throw new ErrorReestructura('tipo_sin_liquidacion', 'La solicitud no es de renovación, refinanciamiento ni unificación.', null, 409);
        }
        if (! in_array($s->estado, [EstadoSolicitudReestructura::Autorizada, EstadoSolicitudReestructura::Aplicada], true)) {
            throw new ErrorReestructura('solicitud_no_autorizada', 'La liquidación solo se cotiza para solicitudes autorizadas o aplicadas.', ['estado' => $s->estado->value], 409);
        }
        $f = $fecha === null ? $s->fecha_efectiva : (is_string($fecha) ? FechaNegocio::de($fecha) : $fecha->startOfDay());

        $lista = [];
        $total = Decimal::monto(0);
        foreach ($s->creditos as $c) {
            if (! $c->estado->esActivo()) {
                continue; // ya liquidado (p. ej. por el propio desembolso)
            }
            $cot = $this->creditos->cotizarLiquidacion($c->uuid, $f);
            $lista[] = new CreditoALiquidar($c->uuid, $c->numero_contrato, (string) $cot['total'], (string) $s->tipo->tipoRelacion(), $cot);
            $total = $total->plus((string) $cot['total']);
        }

        return new LiquidacionCreditosAnteriores($s->uuid, $s->tipo->value, $s->creditoNuevo?->uuid, $f->toDateString(), $lista, Decimal::texto($total));
    }

    public function paraCreditoNuevo(string $creditoNuevoUuid, CarbonImmutable|string|null $fecha = null): ?LiquidacionCreditosAnteriores
    {
        $id = Credito::query()->where('uuid', $creditoNuevoUuid)->value('id');
        if ($id === null) {
            return null;
        }
        /** @var SolicitudReestructura|null $s */
        $s = SolicitudReestructura::query()->where('credito_nuevo_id', $id)->where('estado', EstadoSolicitudReestructura::Aplicada->value)->first();

        return $s === null ? null : $this->cotizacionesParaRenovacion($s->uuid, $fecha);
    }

    public function registrarLiquidacion(string $creditoAnteriorUuid, string $creditoNuevoUuid, string $monto, string $movimientoUuid): void
    {
        $montoDecimal = Decimal::monto(Decimal::desdeEntrada($monto));
        if (! $montoDecimal->isPositive()) {
            throw new ErrorReestructura('monto_invalido', 'El monto liquidado debe ser mayor a cero.');
        }
        DB::transaction(function () use ($creditoAnteriorUuid, $creditoNuevoUuid, $montoDecimal, $movimientoUuid): void {
            $origen = Credito::query()->where('uuid', $creditoAnteriorUuid)->value('id');
            $destino = Credito::query()->where('uuid', $creditoNuevoUuid)->value('id');
            /** @var RelacionCredito|null $r */
            $r = RelacionCredito::query()->where('credito_origen_id', $origen)->where('credito_destino_id', $destino)
                ->where('tipo', '<>', 'reestructura')->lockForUpdate()->first();
            if ($r === null) {
                throw ErrorReestructura::noEncontrada('Relación entre créditos');
            }
            if ($r->liquidado_en !== null) {
                return; // idempotente
            }
            $this->marcar($r, $montoDecimal->__toString(), $movimientoUuid);
        });
    }

    public function registrarRelacionLiquidada(string $creditoAnteriorUuid, string $creditoNuevoUuid, string $tipo, string $monto, string $movimientoUuid, CarbonImmutable $fecha): void
    {
        if (! in_array($tipo, ['renovacion', 'refinanciamiento', 'unificacion'], true)) {
            throw new ErrorReestructura('tipo_relacion_invalido', 'Solo una renovación, refinanciamiento o unificación liga el crédito anterior con el nuevo.');
        }
        $montoDecimal = Decimal::monto(Decimal::desdeEntrada($monto));
        if (! $montoDecimal->isPositive()) {
            throw new ErrorReestructura('monto_invalido', 'El monto liquidado debe ser mayor a cero.');
        }
        DB::transaction(function () use ($creditoAnteriorUuid, $creditoNuevoUuid, $tipo, $montoDecimal, $movimientoUuid, $fecha): void {
            $origen = Credito::query()->where('uuid', $creditoAnteriorUuid)->value('id');
            $destino = Credito::query()->where('uuid', $creditoNuevoUuid)->value('id');
            if ($origen === null || $destino === null) {
                throw ErrorReestructura::noEncontrada('Crédito');
            }
            $existe = RelacionCredito::query()->where('credito_origen_id', $origen)->where('credito_destino_id', $destino)->exists();
            if ($existe) {
                return; // idempotente (o ya la registró Reestructuras)
            }
            $texto = $montoDecimal->__toString();
            /** @var RelacionCredito $r */
            $r = RelacionCredito::query()->create([
                'credito_origen_id' => $origen, 'credito_destino_id' => $destino, 'tipo' => $tipo, 'solicitud_reestructura_id' => null,
                'fecha' => $fecha->toDateString(), 'monto_cotizado' => $texto, 'monto_trasladado' => '0.00',
                'monto_liquidado' => $texto, 'movimiento_liquidacion_uuid' => $movimientoUuid, 'liquidado_en' => Carbon::now(),
            ]);
            $this->auditoria->registrar('reestructuras.relacion.registrar', $r, null, ['tipo' => $tipo, 'monto_liquidado' => $texto], ['movimiento_uuid' => $movimientoUuid, 'origen' => 'desembolsos']);
            $this->outbox->registrar('reestructuras.credito_anterior_liquidado', 'relacion_credito', $r->id, [
                'relacion_uuid' => $r->uuid, 'tipo' => $tipo, 'credito_origen_id' => $origen, 'credito_destino_id' => $destino,
                'monto_cotizado' => $texto, 'monto_liquidado' => $texto, 'movimiento_uuid' => $movimientoUuid,
            ]);
        });
    }

    /** Registra la liquidación en la relación (una sola vez). Requiere transacción. */
    public function marcar(RelacionCredito $r, string $monto, string $movimientoUuid): void
    {
        $r->forceFill(['monto_liquidado' => $monto, 'movimiento_liquidacion_uuid' => $movimientoUuid, 'liquidado_en' => Carbon::now()])->save();
        $this->auditoria->registrar('reestructuras.relacion.liquidada', $r, null, ['monto_liquidado' => $monto], ['movimiento_uuid' => $movimientoUuid]);
        $this->outbox->registrar('reestructuras.credito_anterior_liquidado', 'relacion_credito', $r->id, [
            'relacion_uuid' => $r->uuid,
            'tipo' => $r->tipo,
            'credito_origen_id' => $r->credito_origen_id,
            'credito_destino_id' => $r->credito_destino_id,
            'monto_cotizado' => (string) $r->monto_cotizado,
            'monto_liquidado' => $monto,
            'movimiento_uuid' => $movimientoUuid,
        ]);
    }
}
