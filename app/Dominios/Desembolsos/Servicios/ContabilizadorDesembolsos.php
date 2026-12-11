<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Excepciones\ReglaContableNoEncontrada;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Originacion\Modelos\ConceptoCondicionAprobada;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Póliza `desembolso.ejecutado` (MotorContabilizacion, idempotente por uuid del desembolso) dentro de la
 * transacción de la ejecución:
 *
 *   capital (principal = monto + cargos financiados): cargo 1.2.01 cartera / abono @medio_pago
 *   cada descuento y cada cargo inicial financiado:   cargo @medio_pago / abono a su cuenta
 *
 * Así el neto que sale de @medio_pago (caja o banco) = principal − financiados − descontados = neto entregado.
 * Sin regla/catálogo NO se omite en silencio: outbox `desembolsos.contabilizacion_pendiente` con el evento
 * completo (mismo patrón que Créditos y Tesorería); ADR 0006: la falta de regla no detiene el desembolso.
 */
final class ContabilizadorDesembolsos
{
    public function __construct(
        private readonly MotorContabilizacion $motor,
        private readonly Outbox $outbox,
        private readonly ConfiguracionDesembolsos $configuracion,
    ) {}

    /**
     * Importes por concepto contable (cadenas con 2 decimales; ceros omitidos).
     *
     * @return array<string, string>
     */
    public function importes(SolicitudDesembolso $solicitud, Credito $credito): array
    {
        $importes = ['capital' => Decimal::cero()];
        $importes['capital'] = $credito->principal;
        $sumar = function (string $concepto, BigDecimal $valor) use (&$importes): void {
            if ($valor->isPositive()) {
                $importes[$concepto] = ($importes[$concepto] ?? Decimal::cero())->plus($valor);
            }
        };
        foreach (DescuentoDesembolso::query()->where('solicitud_desembolso_id', $solicitud->id)->orderBy('id')->get() as $d) {
            $sumar($d->concepto_contable, $d->monto);
            if ($d->concepto_contable_iva !== null) {
                $sumar($d->concepto_contable_iva, $d->iva);
            }
        }
        // Cargos iniciales FINANCIADOS: forman parte del principal pero no salen del medio de pago.
        $financiados = ConceptoCondicionAprobada::query()->where('condiciones_aprobadas_id', $credito->condiciones_aprobadas_id)
            ->where('forma_cobro', 'financiado')->whereNotNull('monto_inicial')->orderBy('id')->get();
        foreach ($financiados as $c) {
            $tipo = CalculadoraDescuentos::tipoDeConcepto($c->tipo_concepto);
            $sumar($tipo->conceptoContable(), $c->monto_inicial ?? Decimal::cero());
            $iva = $tipo->conceptoContableIva();
            if ($iva !== null) {
                $sumar($iva, $c->iva_inicial ?? Decimal::cero());
            }
        }

        return array_map(fn (BigDecimal $v) => Decimal::texto($v), array_filter($importes, fn (BigDecimal $v) => $v->isPositive()));
    }

    /**
     * @param  array{tipo: string, id: int, uuid?: string|null, cuenta: string}  $medio  caja o cuenta_bancaria
     * @return array{estado: string, poliza_uuid: string|null}
     */
    public function contabilizar(SolicitudDesembolso $solicitud, Credito $credito, string $desembolsoUuid, CarbonImmutable $fecha, array $medio, ?int $usuarioId): array
    {
        $importes = $this->importes($solicitud, $credito);
        $cuentas = ['medio_pago' => $medio['cuenta']];
        foreach (array_keys(ConfiguracionDesembolsos::CUENTAS_DEFECTO) as $variable) {
            if ($variable !== 'cuenta_bancos') {
                $cuentas[$variable] = $this->configuracion->cuenta($variable);
            }
        }
        $evento = new EventoContable(
            empresaId: $solicitud->empresa_id,
            tipo: 'desembolso.ejecutado',
            uuidOrigen: $desembolsoUuid,
            fechaContable: $fecha,
            importes: $importes,
            moneda: $credito->moneda,
            dimensiones: new DimensionesContables(
                sucursalId: $credito->sucursal_id,
                nodoId: $credito->nodo_id,
                productoId: $credito->producto_crediticio_id,
                versionProductoId: $credito->version_producto_id,
            ),
            terceros: [
                'principal' => new TerceroContable('credito', $credito->id, $credito->uuid),
                'medio_pago' => new TerceroContable($medio['tipo'], $medio['id'], $medio['uuid'] ?? null),
            ],
            cuentas: $cuentas,
            concepto: mb_substr('Desembolso '.$solicitud->folio.' '.$credito->numero_contrato, 0, 250),
            usuarioId: $usuarioId,
        );

        try {
            $poliza = DB::transaction(fn () => $this->motor->contabilizar($evento));
        } catch (ReglaContableNoEncontrada $e) {
            $this->outbox->registrar('desembolsos.contabilizacion_pendiente', 'solicitud_desembolso', $solicitud->id, [
                'evento_contable' => $evento->contenidoCanonico() + ['concepto' => $evento->concepto, 'usuario_id' => $usuarioId],
                'motivo' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return ['estado' => 'pendiente', 'poliza_uuid' => null];
        }

        return ['estado' => 'contabilizado', 'poliza_uuid' => $poliza->uuid];
    }
}
