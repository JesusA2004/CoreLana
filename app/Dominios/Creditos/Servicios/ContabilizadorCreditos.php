<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Excepciones\ReglaContableNoEncontrada;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Creditos\Acciones\InstalarReglasContablesCreditos;
use App\Dominios\Creditos\Modelos\Credito;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Contabilización síncrona de los eventos del crédito (MotorContabilizacion, idempotente por
 * tipo + uuid de origen) dentro de la transacción de negocio.
 *
 * Eventos (InstalarCatalogoBase::REGLAS): pago.aplicado, pago.reversado, interes.devengado,
 * moratorio.devengado, condonacion.aplicada, cargo.devengado, cartera.traspasada_vencida,
 * cartera.traspasada_vigente; y los ajustes interes.devengo_ajustado y moratorio.ajustado, cuya regla
 * instala InstalarReglasContablesCreditos la primera vez. El desembolso (desembolso.ejecutado) lo contabiliza Desembolsos.
 *
 * Sin regla/catálogo instalado NO se omite en silencio: se registra el outbox
 * `creditos.contabilizacion_pendiente` con el EventoContable completo (mismo patrón que Tesorería).
 * Con regla, cualquier error contable revierte la operación del crédito.
 */
final class ContabilizadorCreditos
{
    public function __construct(
        private readonly MotorContabilizacion $motor,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, BigDecimal|string>  $importes  concepto contable => importe (≥ 0; los ceros se omiten)
     * @param  array<string, string>  $cuentas
     * @return array{estado: string, poliza_uuid: string|null}
     */
    public function contabilizar(Credito $credito, string $tipo, string $uuidOrigen, CarbonImmutable $fecha, array $importes, string $concepto, ?int $usuarioId = null, array $cuentas = []): array
    {
        $limpios = [];
        foreach ($importes as $clave => $valor) {
            $v = Decimal::monto($valor instanceof BigDecimal ? $valor : (string) $valor);
            if ($v->isNegative()) {
                throw new \LogicException("Importe contable negativo en {$tipo}.{$clave}");
            }
            if ($v->isPositive()) {
                $limpios[$clave] = (string) $v;
            }
        }
        if ($limpios === []) {
            return ['estado' => 'sin_importe', 'poliza_uuid' => null];
        }

        $evento = new EventoContable(
            empresaId: $credito->empresa_id,
            tipo: $tipo,
            uuidOrigen: $uuidOrigen,
            fechaContable: $fecha,
            importes: $limpios,
            moneda: $credito->moneda,
            dimensiones: new DimensionesContables(
                sucursalId: $credito->sucursal_id,
                nodoId: $credito->nodo_id,
                productoId: $credito->producto_crediticio_id,
                versionProductoId: $credito->version_producto_id,
            ),
            terceros: ['principal' => new TerceroContable('credito', $credito->id, $credito->uuid)],
            cuentas: $cuentas,
            concepto: mb_substr($concepto.' '.$credito->numero_contrato, 0, 250),
            usuarioId: $usuarioId,
        );

        if (isset(InstalarReglasContablesCreditos::REGLAS[$tipo])) {
            app(InstalarReglasContablesCreditos::class)->asegurar($tipo);
        }
        try {
            $this->motor->resolverRegla($evento);
        } catch (ReglaContableNoEncontrada) {
            $this->outbox->registrar('creditos.contabilizacion_pendiente', 'credito', $credito->id, [
                'evento_contable' => $evento->contenidoCanonico() + ['concepto' => $evento->concepto, 'usuario_id' => $usuarioId],
                'motivo' => 'sin_regla',
            ]);

            return ['estado' => 'pendiente', 'poliza_uuid' => null];
        }

        $poliza = $this->motor->contabilizar($evento);

        return ['estado' => 'contabilizado', 'poliza_uuid' => $poliza->uuid];
    }
}
