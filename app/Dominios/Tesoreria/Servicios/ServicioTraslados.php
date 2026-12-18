<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Enums\DestinoFondeo;
use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Enums\MedioTraslado;
use App\Dominios\Tesoreria\Enums\OrigenRemesa;
use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\HistorialTraslado;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fondeos y remesas: máquina de estados (EstadoTraslado) con
 *  - autorización de negocio en cada acción (Autorizador, ámbito sucursal, monto);
 *  - segregación: quien solicita no autoriza ni rechaza; quien envía no confirma la recepción;
 *  - autorización dual desde el umbral configurado: dos autorizadores distintos (verificarAprobacion);
 *  - lockForUpdate sobre el traslado, historial inmutable, auditoría, outbox y contabilización
 *    síncrona en la misma transacción.
 * La idempotencia por Idempotency-Key se aplica en la API (Idempotencia::ejecutar).
 */
final class ServicioTraslados
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ContabilizadorTesoreria $contabilizador,
        private readonly RelojTesoreria $reloj,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  cuenta_origen, destino_tipo, sucursal, caja_uuid, caja_id, cuenta_destino, monto, moneda, medio, concepto, fecha_valor
     */
    public function solicitarFondeo(array $datos, User $usuario): Fondeo
    {
        $monto = $this->monto($datos['monto']);
        $destino = DestinoFondeo::from($datos['destino_tipo']);

        return DB::transaction(function () use ($datos, $usuario, $monto, $destino) {
            $origen = $this->cuenta($datos['cuenta_origen']);
            $sucursalId = isset($datos['sucursal']) ? $this->sucursal($datos['sucursal']) : null;
            $cuentaDestino = $destino === DestinoFondeo::CuentaBancaria ? $this->cuenta((string) ($datos['cuenta_destino'] ?? '')) : null;
            if ($destino !== DestinoFondeo::CuentaBancaria && $sucursalId === null) {
                throw new ErrorTesoreria('El fondeo a sucursal o caja requiere la sucursal destino.', 'tesoreria.destino_invalido');
            }
            if ($destino === DestinoFondeo::Caja && empty($datos['caja_uuid'])) {
                throw new ErrorTesoreria('El fondeo a caja requiere caja_uuid.', 'tesoreria.destino_invalido');
            }
            $moneda = $datos['moneda'] ?? $origen->moneda;
            if ($moneda !== $origen->moneda || ($cuentaDestino !== null && $cuentaDestino->moneda !== $moneda)) {
                throw new ErrorTesoreria('La moneda del fondeo debe coincidir con la de las cuentas.', 'tesoreria.moneda_distinta');
            }

            $this->autorizador->verificar($usuario, TipoTraslado::Fondeo->permiso('solicitar'), $this->ambito($sucursalId), $monto);

            $umbral = ConfiguracionTesoreria::actual()->umbral_dual_fondeo;
            $fondeo = new Fondeo;
            $fondeo->fill([
                'folio' => $this->folios->siguiente(TipoTraslado::Fondeo->serieFolio(), '', TipoTraslado::Fondeo->prefijoFolio(), 8),
                'cuenta_bancaria_origen_id' => $origen->id,
                'destino_tipo' => $destino,
                'destino_sucursal_id' => $sucursalId,
                'destino_caja_id' => $datos['caja_id'] ?? null,
                'destino_caja_uuid' => $destino === DestinoFondeo::Caja ? $datos['caja_uuid'] : null,
                'destino_cuenta_bancaria_id' => $cuentaDestino?->id,
                'monto' => $monto,
                'moneda' => $moneda,
                'medio' => MedioTraslado::from($datos['medio']),
                'estado' => EstadoTraslado::Solicitado,
                'requiere_dual' => $umbral !== null && $monto->isGreaterThanOrEqualTo($umbral),
                'concepto' => $datos['concepto'] ?? null,
                'fecha_valor' => $datos['fecha_valor'] ?? null,
                'solicitado_por' => $usuario->id,
            ]);
            $fondeo->save();

            $this->registrarHecho($fondeo, 'solicitar', null, $usuario, null);

            return $fondeo;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  origen_tipo, sucursal, caja_uuid, caja_id, cuenta_destino, monto, moneda, medio, concepto, referencia, evidencia
     */
    public function registrarRemesa(array $datos, User $usuario): Remesa
    {
        $monto = $this->monto($datos['monto']);
        $origenTipo = OrigenRemesa::from($datos['origen_tipo']);

        return DB::transaction(function () use ($datos, $usuario, $monto, $origenTipo) {
            $sucursalId = $this->sucursal($datos['sucursal']);
            $destino = $this->cuenta($datos['cuenta_destino']);
            if ($origenTipo === OrigenRemesa::Caja && empty($datos['caja_uuid'])) {
                throw new ErrorTesoreria('La remesa desde caja requiere caja_uuid.', 'tesoreria.origen_invalido');
            }
            $moneda = $datos['moneda'] ?? $destino->moneda;
            if ($moneda !== $destino->moneda) {
                throw new ErrorTesoreria('La moneda de la remesa debe coincidir con la de la cuenta destino.', 'tesoreria.moneda_distinta');
            }

            $this->autorizador->verificar($usuario, TipoTraslado::Remesa->permiso('solicitar'), $this->ambito($sucursalId), $monto);

            $umbral = ConfiguracionTesoreria::actual()->umbral_dual_remesa;
            $remesa = new Remesa;
            $remesa->fill([
                'folio' => $this->folios->siguiente(TipoTraslado::Remesa->serieFolio(), '', TipoTraslado::Remesa->prefijoFolio(), 8),
                'origen_tipo' => $origenTipo,
                'origen_sucursal_id' => $sucursalId,
                'origen_caja_id' => $datos['caja_id'] ?? null,
                'origen_caja_uuid' => $origenTipo === OrigenRemesa::Caja ? $datos['caja_uuid'] : null,
                'destino_cuenta_bancaria_id' => $destino->id,
                'monto' => $monto,
                'moneda' => $moneda,
                'medio' => MedioTraslado::from($datos['medio']),
                'estado' => EstadoTraslado::Solicitado,
                'requiere_dual' => $umbral !== null && $monto->isGreaterThanOrEqualTo($umbral),
                'concepto' => $datos['concepto'] ?? null,
                'referencia' => $datos['referencia'] ?? null,
                'evidencia' => $datos['evidencia'] ?? null,
                'solicitado_por' => $usuario->id,
            ]);
            $remesa->save();

            $this->registrarHecho($remesa, 'solicitar', null, $usuario, null);

            return $remesa;
        });
    }

    public function autorizar(TrasladoTesoreria $traslado, User $usuario): TrasladoTesoreria
    {
        return DB::transaction(function () use ($traslado, $usuario) {
            $t = $this->bloquear($traslado);
            $this->exigirEstado($t, EstadoTraslado::Solicitado, EstadoTraslado::Autorizado);
            $this->autorizador->verificarAprobacion($usuario, $t->solicitado_por, $t->tipoTraslado()->permiso('autorizar'), $this->ambito($t->sucursalAmbito()), $t->monto);

            $ahora = CarbonImmutable::now();
            if ($t->requiere_dual && $t->primer_autorizador_id === null) {
                $t->primer_autorizador_id = $usuario->id;
                $t->primera_autorizacion_en = $ahora;
                $t->save();
                $this->historial($t, EstadoTraslado::Solicitado, 'primera_autorizacion', $usuario, null);
                $this->auditoria->registrar('tesoreria.'.$t->tipoTraslado()->value.'.primera_autorizacion', $t, null, ['monto' => (string) $t->monto]);

                return $t;
            }

            if ($t->requiere_dual && $t->primer_autorizador_id === $usuario->id) {
                throw new ErrorTesoreria('La autorización dual requiere un segundo autorizador distinto al primero.', 'tesoreria.autorizacion_dual', 403);
            }

            $anterior = $t->estado;
            $t->estado = EstadoTraslado::Autorizado;
            $t->autorizado_por = $usuario->id;
            $t->autorizado_en = $ahora;
            $t->save();
            $this->registrarHecho($t, 'autorizar', $anterior, $usuario, null);

            return $t;
        });
    }

    /**
     * @param  array{referencia?: string|null, fecha_valor?: string|null, evidencia?: array<string, mixed>|null}  $datos
     */
    public function enviar(TrasladoTesoreria $traslado, User $usuario, array $datos = []): TrasladoTesoreria
    {
        return DB::transaction(function () use ($traslado, $usuario, $datos) {
            $t = $this->bloquear($traslado);
            $this->exigirEstado($t, EstadoTraslado::Autorizado, EstadoTraslado::Enviado);
            $this->autorizador->verificar($usuario, $t->tipoTraslado()->permiso('enviar'), $this->ambito($t->sucursalAmbito()), $t->monto);

            $anterior = $t->estado;
            $t->estado = EstadoTraslado::Enviado;
            $t->enviado_por = $usuario->id;
            $t->enviado_en = CarbonImmutable::now();
            $t->fecha_valor = isset($datos['fecha_valor']) ? CarbonImmutable::parse($datos['fecha_valor'])->startOfDay() : ($t->fecha_valor ?? $this->reloj->hoy());
            if (! empty($datos['referencia'])) {
                $t->referencia = $datos['referencia'];
            }
            $t->evidencia = $this->agregarEvidencia($t, 'envio', $datos['evidencia'] ?? null);
            $t->save();

            $contable = $this->contabilizador->contabilizar($t->tipoTraslado()->evento('enviar'), $t, $t->fecha_valor, $usuario->id);
            $this->registrarHecho($t, 'enviar', $anterior, $usuario, null, ['contabilidad' => $contable]);

            return $t;
        });
    }

    /**
     * @param  array{evidencia?: array<string, mixed>|null, fecha?: string|null}  $datos
     */
    public function confirmarRecepcion(TrasladoTesoreria $traslado, User $usuario, array $datos = []): TrasladoTesoreria
    {
        return DB::transaction(function () use ($traslado, $usuario, $datos) {
            $t = $this->bloquear($traslado);
            $this->exigirEstado($t, EstadoTraslado::Enviado, EstadoTraslado::Recibido);
            $this->autorizador->verificar($usuario, $t->tipoTraslado()->permiso('confirmar_recepcion'), $this->ambito($t->sucursalAmbito()), $t->monto);
            if ($t->enviado_por === $usuario->id) {
                throw new ErrorTesoreria('Segregación de funciones: quien envía no puede confirmar la recepción.', 'tesoreria.segregacion', 403);
            }

            $anterior = $t->estado;
            $t->estado = EstadoTraslado::Recibido;
            $t->recibido_por = $usuario->id;
            $t->recibido_en = CarbonImmutable::now();
            $t->evidencia = $this->agregarEvidencia($t, 'recepcion', $datos['evidencia'] ?? null);
            $t->save();

            $fecha = isset($datos['fecha']) ? CarbonImmutable::parse($datos['fecha'])->startOfDay() : $this->reloj->hoy();
            $contable = $this->contabilizador->contabilizar($t->tipoTraslado()->evento('confirmar_recepcion'), $t, $fecha, $usuario->id);
            $movimientoCaja = $t instanceof Fondeo && $t->destino_tipo === DestinoFondeo::Caja ? $this->entrarACaja($t, $usuario, $fecha) : null;
            $this->registrarHecho($t, 'confirmar_recepcion', $anterior, $usuario, null, array_filter(['contabilidad' => $contable, 'movimiento_caja_uuid' => $movimientoCaja]));

            return $t;
        });
    }

    /**
     * El efectivo del fondeo recibido entra al libro de la caja destino (movimiento fondeo_entrada en su
     * sesión abierta, idempotente por uuid del fondeo). La póliza ya la generó Tesorería (fondeo_recibido),
     * así que Caja no contabiliza este movimiento. Sin sesión abierta no se confirma: el fondeo sigue
     * enviado (el efectivo está en tránsito, no se pierde) hasta que el encargado abra su caja.
     */
    private function entrarACaja(Fondeo $f, User $usuario, CarbonImmutable $fecha): string
    {
        $cajas = app(ServicioCaja::class);
        $caja = $f->destino_caja_uuid !== null ? Caja::query()->where('uuid', $f->destino_caja_uuid)->first() : null;
        if ($caja === null) {
            throw new ErrorTesoreria('No encontramos la caja destino de este fondeo. Revisa que la caja siga activa.', 'tesoreria.caja_no_encontrada', 422);
        }
        $sesion = $cajas->sesionViva($caja);
        if ($sesion === null || $sesion->estado !== EstadoSesionCaja::Abierta) {
            throw new ErrorTesoreria("La caja {$caja->codigo} no tiene una sesión abierta. Pide a su encargado que la abra y vuelve a confirmar la recepción del fondeo.", 'tesoreria.caja_sin_sesion_abierta', 409);
        }

        $movimiento = $cajas->registrarMovimiento(new RegistroMovimientoCaja(
            sesionUuid: $sesion->uuid,
            tipo: TipoMovimientoCaja::FondeoEntrada,
            monto: (string) $f->monto,
            medio: MedioCaja::from($f->medio->value),
            usuario: $usuario,
            origenTipo: 'fondeo',
            origenUuid: $f->uuid,
            fechaValor: $fecha,
            concepto: mb_substr('Fondeo '.$f->folio.' de Tesorería', 0, 300),
            moneda: $f->moneda,
            metadatos: ['folio_fondeo' => $f->folio],
        ));

        return $movimiento->uuid;
    }

    public function rechazar(TrasladoTesoreria $traslado, User $usuario, string $motivo): TrasladoTesoreria
    {
        return DB::transaction(function () use ($traslado, $usuario, $motivo) {
            $t = $this->bloquear($traslado);
            $this->exigirEstado($t, null, EstadoTraslado::Rechazado);
            $this->autorizador->verificarAprobacion($usuario, $t->solicitado_por, $t->tipoTraslado()->permiso('rechazar'), $this->ambito($t->sucursalAmbito()), $t->monto);

            return $this->finalizar($t, EstadoTraslado::Rechazado, 'rechazar', $usuario, $motivo);
        });
    }

    public function cancelar(TrasladoTesoreria $traslado, User $usuario, string $motivo): TrasladoTesoreria
    {
        return DB::transaction(function () use ($traslado, $usuario, $motivo) {
            $t = $this->bloquear($traslado);
            $this->exigirEstado($t, null, EstadoTraslado::Cancelado);
            $this->autorizador->verificar($usuario, $t->tipoTraslado()->permiso('cancelar'), $this->ambito($t->sucursalAmbito()), $t->monto);

            return $this->finalizar($t, EstadoTraslado::Cancelado, 'cancelar', $usuario, $motivo);
        });
    }

    private function finalizar(TrasladoTesoreria $t, EstadoTraslado $estado, string $accion, User $usuario, string $motivo): TrasladoTesoreria
    {
        $anterior = $t->estado;
        $t->estado = $estado;
        $t->finalizado_en = CarbonImmutable::now();
        $t->motivo = mb_substr($motivo, 0, 500);
        if ($estado === EstadoTraslado::Rechazado) {
            $t->rechazado_por = $usuario->id;
        } else {
            $t->cancelado_por = $usuario->id;
        }
        $t->save();
        $this->registrarHecho($t, $accion, $anterior, $usuario, $motivo);

        return $t;
    }

    /**
     * @param  array<string, mixed>  $metadatos
     */
    private function registrarHecho(TrasladoTesoreria $t, string $accion, ?EstadoTraslado $anterior, User $usuario, ?string $motivo, array $metadatos = []): void
    {
        $this->historial($t, $anterior, $accion, $usuario, $motivo, $metadatos);
        $tipo = $t->tipoTraslado();
        $evento = $tipo->evento($accion);

        $this->auditoria->registrar('tesoreria.'.$tipo->value.'.'.$accion, $t, $anterior !== null ? ['estado' => $anterior->value] : null, [
            'estado' => $t->estado->value, 'monto' => (string) $t->monto, 'folio' => $t->folio, 'motivo' => $motivo,
        ]);
        $this->outbox->registrar($evento, $tipo->value, $t->id, $this->carga($t, $usuario, $motivo) + $metadatos);
    }

    /**
     * Carga pública del evento: solo uuids (Caja liga sus movimientos por uuid del traslado).
     *
     * @return array<string, mixed>
     */
    private function carga(TrasladoTesoreria $t, User $usuario, ?string $motivo): array
    {
        $uuidCuenta = fn (?int $id) => $id !== null ? CuentaBancaria::query()->whereKey($id)->value('uuid') : null;
        $uuidSucursal = fn (?int $id) => $id !== null ? Sucursal::query()->whereKey($id)->value('uuid') : null;

        $base = [
            'tipo' => $t->tipoTraslado()->value,
            'uuid' => $t->uuid,
            'folio' => $t->folio,
            'estado' => $t->estado->value,
            'monto' => (string) $t->monto,
            'moneda' => $t->moneda,
            'medio' => $t->medio->value,
            'referencia' => $t->referencia,
            'fecha_valor' => $t->fecha_valor?->toDateString(),
            'usuario_id' => $usuario->id,
            'motivo' => $motivo,
        ];

        if ($t instanceof Fondeo) {
            return $base + [
                'cuenta_origen_uuid' => $uuidCuenta($t->cuenta_bancaria_origen_id),
                'destino_tipo' => $t->destino_tipo->value,
                'destino_sucursal_uuid' => $uuidSucursal($t->destino_sucursal_id),
                'destino_caja_uuid' => $t->destino_caja_uuid,
                'destino_cuenta_uuid' => $uuidCuenta($t->destino_cuenta_bancaria_id),
            ];
        }

        /** @var Remesa $t */
        return $base + [
            'origen_tipo' => $t->origen_tipo->value,
            'origen_sucursal_uuid' => $uuidSucursal($t->origen_sucursal_id),
            'origen_caja_uuid' => $t->origen_caja_uuid,
            'destino_cuenta_uuid' => $uuidCuenta($t->destino_cuenta_bancaria_id),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadatos
     */
    private function historial(TrasladoTesoreria $t, ?EstadoTraslado $anterior, string $accion, User $usuario, ?string $motivo, array $metadatos = []): void
    {
        HistorialTraslado::query()->create([
            'traslado_tipo' => $t->tipoTraslado()->value,
            'traslado_id' => $t->id,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $t->estado->value,
            'accion' => $accion,
            'usuario_id' => $usuario->id,
            'motivo' => $motivo,
            'metadatos' => $metadatos !== [] ? $metadatos : null,
            'ocurrido_en' => CarbonImmutable::now(),
        ]);
    }

    private function bloquear(TrasladoTesoreria $traslado): TrasladoTesoreria
    {
        /** @var TrasladoTesoreria $bloqueado */
        $bloqueado = $traslado->newQuery()->lockForUpdate()->findOrFail($traslado->getKey());

        return $bloqueado;
    }

    private function exigirEstado(TrasladoTesoreria $t, ?EstadoTraslado $esperado, EstadoTraslado $destino): void
    {
        if (($esperado !== null && $t->estado !== $esperado) || ! $t->estado->puedePasarA($destino)) {
            throw new ErrorTesoreria("Transición no permitida: {$t->estado->value} → {$destino->value}.", 'tesoreria.transicion_invalida', 409);
        }
    }

    /**
     * @param  array<string, mixed>|null  $nueva
     * @return array<string, mixed>|null
     */
    private function agregarEvidencia(TrasladoTesoreria $t, string $etapa, ?array $nueva): ?array
    {
        if ($nueva === null || $nueva === []) {
            return $t->evidencia;
        }
        $evidencia = $t->evidencia ?? [];
        $evidencia[$etapa] = $nueva;

        return $evidencia;
    }

    private function monto(mixed $valor): BigDecimal
    {
        $monto = Decimal::desdeEntrada($valor);
        if (! $monto->isPositive()) {
            throw new ErrorTesoreria('El monto debe ser mayor a cero.', 'tesoreria.importe_invalido');
        }
        if ($monto->strippedOfTrailingZeros()->getScale() > 2) {
            throw new ErrorTesoreria('El monto admite máximo 2 decimales.', 'tesoreria.importe_invalido');
        }

        return $monto->toScale(2);
    }

    private function cuenta(string $uuid): CuentaBancaria
    {
        $cuenta = CuentaBancaria::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorTesoreria('La cuenta bancaria no existe en la empresa.', 'tesoreria.cuenta_inexistente');
        if (! $cuenta->estaActiva()) {
            throw new ErrorTesoreria('La cuenta bancaria está inactiva.', 'tesoreria.cuenta_inactiva');
        }

        return $cuenta;
    }

    private function sucursal(string $uuid): int
    {
        $id = Sucursal::query()->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorTesoreria('La sucursal no existe en la empresa.', 'tesoreria.sucursal_inexistente');
    }

    private function ambito(?int $sucursalId): AmbitoOperacion
    {
        return new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursalId);
    }
}
