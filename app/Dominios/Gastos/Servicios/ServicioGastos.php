<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Gastos\Acciones\InstalarReglasContablesGastos as Reglas;
use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Enums\DecisionAutorizacionGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MomentoContableGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\AutorizacionGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\HistorialEstadoGasto;
use App\Dominios\Gastos\Modelos\PlantillaGastoRecurrente;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Servicios\ConciliadorBancario;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Casos de uso del gasto (1 método = 1 operación), cada uno en su transacción con la fila del
 * gasto bloqueada (`FOR UPDATE`).
 *
 * Orden de candados (evita deadlocks): gasto → sesión de caja (la toma ServicioCaja dentro de la
 * misma transacción). Ningún flujo de Caja bloquea gastos, así que el orden es consistente.
 *
 * Autorización:
 *  - crear/editar/solicitar/comprobar/cancelar: permiso en el ámbito de la sucursal/nodo del gasto.
 *  - autorizar: Autorizador::verificarAprobacion (segregación: nadie autoriza su propio gasto; límite
 *    por monto del rol/usuario = nivel de autorización). Aprobaciones requeridas: 0 si el total está
 *    bajo `requiere_autorizacion_desde` de la categoría, 2 si aplica autorización dual (política de
 *    Seguridad o `autorizacion_dual_desde`), 1 en otro caso. Cada aprobador vota una vez.
 *  - pagar/reversar: permiso con monto.
 */
final class ServicioGastos
{
    public const ORIGEN_CAJA = 'gasto';

    public const ORIGEN_REINTEGRO = 'gasto_reintegro';

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly ServicioCatalogosGasto $catalogos,
        private readonly ContabilizadorGastos $contabilizador,
        private readonly ConfiguracionGastos $configuracion,
        private readonly ServicioCaja $caja,
        private readonly AtribucionGastos $atribucion,
    ) {}

    // ------------------------------------------------------------------ alta y edición

    public function crear(DatosGasto $datos, User $actor, ?PlantillaGastoRecurrente $plantilla = null, ?string $periodo = null, bool $verificarPermiso = true): Gasto
    {
        return DB::transaction(function () use ($datos, $actor, $plantilla, $periodo, $verificarPermiso) {
            $gasto = new Gasto([
                'estado' => EstadoGasto::Borrador,
                'solicitado_por' => $actor->id,
                'creado_por' => $actor->id,
                'registrado_en' => CarbonImmutable::now(),
                'plantilla_id' => $plantilla?->id,
                'periodo_recurrente' => $periodo,
            ]);
            $this->asignarDatos($gasto, $datos);
            if ($verificarPermiso) {
                $this->autorizador->verificar($actor, Permisos::GASTO_CREAR, $gasto->ambito());
            }
            $gasto->folio = $this->folios->siguiente('gasto', '', 'G-', 8);
            $gasto->save();
            $this->atribucion->guardarProrrateo($gasto, $datos);

            $this->historial($gasto, null, EstadoGasto::Borrador, $actor->id, $plantilla !== null ? "Generado por plantilla recurrente {$plantilla->uuid} ({$periodo})" : null);
            $this->auditoria->registrar('gastos.gasto.crear', $gasto, null, $this->resumen($gasto));

            return $gasto;
        });
    }

    public function actualizar(Gasto $gasto, DatosGasto $datos, User $actor): Gasto
    {
        return DB::transaction(function () use ($gasto, $datos, $actor) {
            $gasto = $this->bloquear($gasto);
            if ($gasto->estado !== EstadoGasto::Borrador) {
                throw ErrorGasto::estadoInvalido($gasto->estado->value, 'editar');
            }
            $this->autorizador->verificar($actor, Permisos::GASTO_EDITAR, $gasto->ambito());
            $antes = $this->resumen($gasto);
            $this->asignarDatos($gasto, $datos);
            $this->autorizador->verificar($actor, Permisos::GASTO_EDITAR, $gasto->ambito());
            $gasto->save();
            $this->atribucion->guardarProrrateo($gasto, $datos);
            $this->auditoria->registrar('gastos.gasto.editar', $gasto, $antes, $this->resumen($gasto));

            return $gasto;
        });
    }

    // ------------------------------------------------------------------ flujo de autorización

    public function solicitar(Gasto $gasto, User $actor): Gasto
    {
        return DB::transaction(function () use ($gasto, $actor) {
            $gasto = $this->bloquear($gasto);
            $this->exigirTransicion($gasto, EstadoGasto::Solicitado, 'solicitar');
            $this->autorizador->verificar($actor, Permisos::GASTO_SOLICITAR, $gasto->ambito());

            $categoria = CategoriaGasto::query()->findOrFail($gasto->categoria_id);
            if (! $categoria->activa) {
                throw new ErrorGasto('categoria_inactiva', "La categoría {$categoria->clave} está inactiva.");
            }
            $requeridas = $this->aprobacionesRequeridas($gasto, $categoria);
            $gasto->aprobaciones_requeridas = $requeridas;
            $gasto->solicitado_en = CarbonImmutable::now();

            if ($requeridas === 0) {
                $gasto->autorizado_en = CarbonImmutable::now();
                $this->transicion($gasto, EstadoGasto::Autorizado, $actor, 'Total bajo el umbral de autorización de la categoría', ['umbral' => (string) $categoria->requiere_autorizacion_desde]);
            } else {
                $this->transicion($gasto, EstadoGasto::Solicitado, $actor, null, ['aprobaciones_requeridas' => $requeridas]);
            }

            return $gasto;
        });
    }

    public function autorizar(Gasto $gasto, User $aprobador, ?string $comentario = null): Gasto
    {
        return DB::transaction(function () use ($gasto, $aprobador, $comentario) {
            $gasto = $this->bloquear($gasto);
            $this->autorizador->verificar($aprobador, Permisos::GASTO_AUTORIZAR, $gasto->ambito());
            if ($gasto->estado !== EstadoGasto::Solicitado) {
                throw ErrorGasto::estadoInvalido($gasto->estado->value, 'autorizar');
            }
            if ($aprobador->id === $gasto->solicitado_por) {
                throw new ErrorGasto('segregacion', 'Segregación de funciones: nadie autoriza su propio gasto.', null, 403);
            }
            // Permiso + ámbito + límite por monto (nivel) + segregación.
            $this->autorizador->verificarAprobacion($aprobador, $gasto->solicitado_por, Permisos::GASTO_AUTORIZAR, $gasto->ambito(), $gasto->total);

            if (AutorizacionGasto::query()->where('gasto_id', $gasto->id)->where('usuario_id', $aprobador->id)->exists()) {
                throw new ErrorGasto('autorizacion_duplicada', 'El usuario ya votó este gasto: la autorización dual exige personas distintas.', null, 409);
            }
            $previas = AutorizacionGasto::query()->where('gasto_id', $gasto->id)->where('decision', DecisionAutorizacionGasto::Aprobado->value)->count();

            AutorizacionGasto::query()->create([
                'gasto_id' => $gasto->id,
                'usuario_id' => $aprobador->id,
                'decision' => DecisionAutorizacionGasto::Aprobado,
                'nivel' => $previas + 1,
                'monto' => $gasto->total,
                'comentario' => $comentario !== null ? mb_substr($comentario, 0, 500) : null,
            ]);
            $this->auditoria->registrar('gastos.gasto.autorizar', $gasto, null, ['nivel' => $previas + 1, 'total' => (string) $gasto->total], ['requeridas' => $gasto->aprobaciones_requeridas]);

            if ($previas + 1 >= $gasto->aprobaciones_requeridas) {
                $gasto->autorizado_por = $aprobador->id;
                $gasto->autorizado_en = CarbonImmutable::now();
                $this->transicion($gasto, EstadoGasto::Autorizado, $aprobador, $comentario, ['aprobaciones' => $previas + 1]);
            } else {
                $gasto->touch();
                $this->outbox->registrar('gastos.gasto_preautorizado', 'gasto', $gasto->id, [
                    'gasto' => $gasto->uuid, 'folio' => $gasto->folio, 'aprobaciones' => $previas + 1, 'requeridas' => $gasto->aprobaciones_requeridas,
                ]);
            }

            return $gasto;
        });
    }

    public function rechazar(Gasto $gasto, User $aprobador, string $motivo): Gasto
    {
        return DB::transaction(function () use ($gasto, $aprobador, $motivo) {
            $gasto = $this->bloquear($gasto);
            $this->autorizador->verificar($aprobador, Permisos::GASTO_RECHAZAR, $gasto->ambito());
            if ($gasto->estado !== EstadoGasto::Solicitado) {
                throw ErrorGasto::estadoInvalido($gasto->estado->value, 'rechazar');
            }
            $this->autorizador->verificarAprobacion($aprobador, $gasto->solicitado_por, Permisos::GASTO_RECHAZAR, $gasto->ambito());

            AutorizacionGasto::query()->create([
                'gasto_id' => $gasto->id,
                'usuario_id' => $aprobador->id,
                'decision' => DecisionAutorizacionGasto::Rechazado,
                'nivel' => AutorizacionGasto::query()->where('gasto_id', $gasto->id)->count() + 1,
                'monto' => $gasto->total,
                'comentario' => mb_substr($motivo, 0, 500),
            ]);
            $this->cerrar($gasto, EstadoGasto::Rechazado, $aprobador, $motivo);

            return $gasto;
        });
    }

    public function cancelar(Gasto $gasto, User $actor, string $motivo): Gasto
    {
        return DB::transaction(function () use ($gasto, $actor, $motivo) {
            $gasto = $this->bloquear($gasto);
            $this->exigirTransicion($gasto, EstadoGasto::Cancelado, 'cancelar');
            $this->autorizador->verificar($actor, Permisos::GASTO_CANCELAR, $gasto->ambito());
            $this->cerrar($gasto, EstadoGasto::Cancelado, $actor, $motivo);

            return $gasto;
        });
    }

    // ------------------------------------------------------------------ pago

    public function pagar(Gasto $gasto, User $pagador, DatosPagoGasto $datos): Gasto
    {
        return DB::transaction(function () use ($gasto, $pagador, $datos) {
            $gasto = $this->bloquear($gasto);
            if ($gasto->estado !== EstadoGasto::Autorizado) {
                throw ErrorGasto::estadoInvalido($gasto->estado->value, 'pagar');
            }
            $this->autorizador->verificar($pagador, Permisos::GASTO_PAGAR, $gasto->ambito(), $gasto->monto_empresa);

            if ($gasto->medio_pago->esEfectivo()) {
                $movimiento = $this->pagarEnEfectivo($gasto, $pagador, $datos);
                $gasto->movimiento_caja_id = $movimiento->id;
                $gasto->sesion_caja_id = $movimiento->sesion_id;
                $gasto->caja_id = (int) DB::table('sesiones_caja')->where('id', $movimiento->sesion_id)->value('caja_id');
                $fechaPago = $movimiento->fecha_valor;
                $gasto->fecha_pago = $fechaPago;
            } else {
                $cuenta = $this->cuentaBancaria($datos->cuentaBancariaId ?? $gasto->cuenta_bancaria_id, $gasto);
                $gasto->cuenta_bancaria_id = $cuenta->id;
                $gasto->referencia_pago = $datos->referencia !== null ? mb_substr($datos->referencia, 0, 100) : $gasto->referencia_pago;
                $fechaPago = $datos->fechaPago ?? $this->configuracion->hoy();
                $gasto->fecha_pago = $fechaPago;
                $gasto->poliza_pago_id = $this->contabilizador->pagoBanco($gasto, $cuenta, $fechaPago, $pagador->id)->id;
            }

            if ($this->configuracion->momentoContable() === MomentoContableGasto::Pago) {
                $gasto->poliza_reconocimiento_id = $this->contabilizador->reconocimiento($gasto, $fechaPago, $pagador->id)->id;
            }

            $gasto->pagado_por = $pagador->id;
            $gasto->pagado_en = CarbonImmutable::now();
            $this->transicion($gasto, EstadoGasto::Pagado, $pagador, null, [
                'medio' => $gasto->medio_pago->value, 'monto' => (string) $gasto->monto_empresa, 'fecha_pago' => $gasto->fecha_pago->toDateString(),
            ]);
            $this->auditoria->registrar('gastos.gasto.pagar', $gasto, null, [
                'medio' => $gasto->medio_pago->value, 'monto' => (string) $gasto->monto_empresa,
                'movimiento_caja' => $gasto->movimiento_caja_id, 'cuenta_bancaria' => $gasto->cuenta_bancaria_id,
            ]);

            return $gasto;
        });
    }

    private function pagarEnEfectivo(Gasto $gasto, User $pagador, DatosPagoGasto $datos): MovimientoCaja
    {
        $caja = $this->caja->cajaOperativaDe($pagador)
            ?? throw new ErrorGasto('sin_caja', 'El pagador no tiene una caja propia activa para pagar en efectivo.');
        $sesion = $this->caja->sesionViva($caja)
            ?? throw new ErrorGasto('caja_sin_sesion', "La caja {$caja->codigo} no tiene una sesión abierta.", null, 409);

        $supervisor = $datos->autorizadorCaja ?? ($gasto->autorizado_por !== null ? User::query()->find($gasto->autorizado_por) : null);
        if ($supervisor === null) {
            throw new ErrorGasto('autorizador_caja_requerido', 'El egreso de caja requiere la autorización de un supervisor (cabecera X-Autorizacion-Supervisor).', null, 403);
        }

        // ServicioCaja bloquea la sesión (segundo candado) y valida sesión abierta, operador,
        // caja.efectivo.operar, efectivo suficiente y supervisor distinto con caja.egreso.autorizar.
        return $this->caja->registrarMovimiento(new RegistroMovimientoCaja(
            sesionUuid: $sesion->uuid,
            tipo: TipoMovimientoCaja::EgresoAutorizado,
            monto: $gasto->monto_empresa,
            medio: MedioCaja::Efectivo,
            usuario: $pagador,
            origenTipo: self::ORIGEN_CAJA,
            origenUuid: $gasto->uuid,
            concepto: "Gasto {$gasto->folio}: {$gasto->concepto}",
            autorizadoPor: $supervisor,
            cuentaContrapartida: $this->configuracion->cuentaAcreedor(),
            moneda: $gasto->moneda,
            metadatos: ['gasto' => $gasto->uuid, 'folio' => $gasto->folio],
        ));
    }

    private function cuentaBancaria(?int $id, Gasto $gasto): CuentaBancaria
    {
        if ($id === null) {
            throw new ErrorGasto('cuenta_bancaria_requerida', 'El pago bancario requiere la cuenta bancaria de salida.');
        }
        $cuenta = CuentaBancaria::query()->find($id) ?? throw new ErrorGasto('cuenta_bancaria_invalida', 'La cuenta bancaria no existe.');
        if (! $cuenta->estaActiva()) {
            throw new ErrorGasto('cuenta_bancaria_inactiva', 'La cuenta bancaria está inactiva.');
        }
        if ($cuenta->moneda !== $gasto->moneda) {
            throw new ErrorGasto('moneda_distinta', "La cuenta bancaria opera en {$cuenta->moneda}.");
        }

        return $cuenta;
    }

    // ------------------------------------------------------------------ comprobación

    public function comprobar(Gasto $gasto, User $actor): Gasto
    {
        return DB::transaction(function () use ($gasto, $actor) {
            $gasto = $this->bloquear($gasto);
            $this->exigirTransicion($gasto, EstadoGasto::Comprobado, 'comprobar');
            $this->autorizador->verificar($actor, Permisos::GASTO_COMPROBAR, $gasto->ambito());

            $categoria = CategoriaGasto::query()->findOrFail($gasto->categoria_id);
            if ($categoria->requiere_comprobante && ! $gasto->comprobantes()->exists()) {
                throw new ErrorGasto('comprobante_requerido', "La categoría {$categoria->clave} exige comprobante antes de comprobar el gasto.");
            }

            if ($gasto->poliza_reconocimiento_id === null && $this->configuracion->momentoContable() === MomentoContableGasto::Comprobacion) {
                $gasto->poliza_reconocimiento_id = $this->contabilizador->reconocimiento($gasto, $this->configuracion->hoy(), $actor->id)->id;
            }
            $gasto->comprobado_por = $actor->id;
            $gasto->comprobado_en = CarbonImmutable::now();
            $this->transicion($gasto, EstadoGasto::Comprobado, $actor);

            return $gasto;
        });
    }

    // ------------------------------------------------------------------ reverso

    /**
     * Reversa un gasto pagado/comprobado: contra-asiento de sus pólizas y devolución del dinero.
     *  - Efectivo con la sesión original aún abierta: reverso del movimiento de caja (misma sesión) y
     *    contra-asiento de la póliza caja.egreso_autorizado.
     *  - Efectivo con la sesión ya cerrada: reintegro (`ingreso_otro`, origen gasto_reintegro) en la sesión
     *    abierta de la caja propia de quien reversa; lo contabiliza Caja contra el acreedor.
     *  - Banco: contra-asiento de gastos.gasto_pagado_banco; se rechaza si Tesorería ya lo concilió.
     */
    public function reversar(Gasto $gasto, User $actor, string $motivo): Gasto
    {
        return DB::transaction(function () use ($gasto, $actor, $motivo) {
            $gasto = $this->bloquear($gasto);
            $this->exigirTransicion($gasto, EstadoGasto::Reversado, 'reversar');
            $this->autorizador->verificar($actor, Permisos::GASTO_REVERSAR, $gasto->ambito(), $gasto->total);
            $fecha = $this->configuracion->hoy();
            $datos = [];

            if ($gasto->medio_pago->esEfectivo()) {
                /** @var MovimientoCaja $movimiento */
                $movimiento = MovimientoCaja::query()->findOrFail($gasto->movimiento_caja_id);
                $sesion = SesionCaja::query()->findOrFail($movimiento->sesion_id);
                if ($sesion->estado === EstadoSesionCaja::Abierta) {
                    $reverso = $this->caja->reversarMovimientoDeOrigen(self::ORIGEN_CAJA, $gasto->uuid, TipoMovimientoCaja::EgresoAutorizado, $actor, $motivo);
                    $this->contabilizador->reversar('caja.egreso_autorizado', $movimiento->uuid, $motivo, $actor->id, null, $fecha);
                    $datos['reverso_caja'] = $reverso->uuid;
                } else {
                    $datos['reintegro_caja'] = $this->reintegrar($gasto, $actor, $motivo)->uuid;
                }
            } else {
                $conciliacion = app(ConciliadorBancario::class)->conciliacionDeOperacion(FuenteGastosConciliables::TIPO, $gasto->uuid);
                if ($conciliacion !== null) {
                    throw new ErrorGasto('pago_conciliado', 'El pago bancario ya está conciliado: deshaga la conciliación en Tesorería antes de reversar.', ['conciliacion' => $conciliacion->uuid], 409);
                }
                $this->contabilizador->reversar(Reglas::EVENTO_PAGO_BANCO, $gasto->uuid, $motivo, $actor->id, null, $fecha);
            }

            if ($gasto->poliza_reconocimiento_id !== null) {
                $this->contabilizador->reversar(Reglas::EVENTO_RECONOCIDO, $gasto->uuid, $motivo, $actor->id, null, $fecha);
            }

            $this->cerrar($gasto, EstadoGasto::Reversado, $actor, $motivo, $datos);

            return $gasto;
        });
    }

    private function reintegrar(Gasto $gasto, User $actor, string $motivo): MovimientoCaja
    {
        $caja = $this->caja->cajaOperativaDe($actor)
            ?? throw new ErrorGasto('reintegro_sin_caja', 'La sesión de caja del pago ya cerró: quien reversa necesita una caja propia con sesión abierta para el reintegro.', null, 409);
        $sesion = $this->caja->sesionViva($caja)
            ?? throw new ErrorGasto('caja_sin_sesion', "La caja {$caja->codigo} no tiene una sesión abierta para el reintegro.", null, 409);

        return $this->caja->registrarMovimiento(new RegistroMovimientoCaja(
            sesionUuid: $sesion->uuid,
            tipo: TipoMovimientoCaja::IngresoOtro,
            monto: $gasto->monto_empresa,
            medio: MedioCaja::Efectivo,
            usuario: $actor,
            origenTipo: self::ORIGEN_REINTEGRO,
            origenUuid: $gasto->uuid,
            concepto: mb_substr("Reintegro gasto {$gasto->folio}: {$motivo}", 0, 300),
            cuentaContrapartida: $this->configuracion->cuentaAcreedor(),
            moneda: $gasto->moneda,
            metadatos: ['gasto' => $gasto->uuid, 'folio' => $gasto->folio],
        ));
    }

    // ------------------------------------------------------------------ apoyo

    public function bloquear(Gasto $gasto): Gasto
    {
        return Gasto::query()->whereKey($gasto->id)->lockForUpdate()->firstOrFail();
    }

    private function aprobacionesRequeridas(Gasto $gasto, CategoriaGasto $categoria): int
    {
        if ($categoria->requiere_autorizacion_desde !== null && $gasto->total->isLessThan($categoria->requiere_autorizacion_desde)) {
            return 0;
        }
        $dual = $categoria->autorizacion_dual_desde !== null && $gasto->total->isGreaterThanOrEqualTo($categoria->autorizacion_dual_desde);
        if (! $dual && $this->autorizador instanceof AutorizadorCoreLana) {
            $dual = $this->autorizador->requiereDual(Permisos::GASTO_AUTORIZAR, $gasto->empresa_id);
        }

        return $dual ? 2 : 1;
    }

    private function asignarDatos(Gasto $gasto, DatosGasto $d): void
    {
        $categoria = CategoriaGasto::query()->find($d->categoriaId) ?? throw new ErrorGasto('categoria_invalida', 'La categoría no existe.');
        if (! $categoria->activa) {
            throw new ErrorGasto('categoria_inactiva', "La categoría {$categoria->clave} está inactiva.");
        }
        if (! $categoria->iva_aplicable && ! $d->iva->isZero()) {
            throw new ErrorGasto('iva_no_aplicable', "La categoría {$categoria->clave} no admite IVA.");
        }
        if ($d->proveedorId !== null && ! ProveedorGasto::query()->whereKey($d->proveedorId)->where('activo', true)->exists()) {
            throw new ErrorGasto('proveedor_invalido', 'El proveedor no existe o está inactivo.');
        }
        if ($d->nodoOperativoId !== null && ! DB::table('nodos_operativos')->where('id', $d->nodoOperativoId)->where('sucursal_id', $d->sucursalId)->exists()) {
            throw new ErrorGasto('nodo_invalido', 'El nodo operativo no pertenece a la sucursal del gasto.');
        }
        if ($d->medioPago->esEfectivo() && $d->cuentaBancariaId !== null) {
            throw new ErrorGasto('cuenta_bancaria_no_aplica', 'Un gasto en efectivo de caja no lleva cuenta bancaria.');
        }
        $resuelta = $this->catalogos->resolver($categoria);

        $gasto->fill([
            'sucursal_id' => $d->sucursalId,
            'nodo_operativo_id' => $d->nodoOperativoId,
            'centro_costo_id' => $d->centroCostoId,
            'categoria_id' => $categoria->id,
            'clasificacion_id' => $resuelta['clasificacion_id'],
            'cuenta_contable_id' => $resuelta['cuenta_contable_id'],
            'proveedor_id' => $d->proveedorId,
            'sucursal_destino_id' => $d->sucursalDestinoId,
            'concepto' => mb_substr(trim($d->concepto), 0, 300),
            'observacion' => $d->observacion,
            'justificacion' => $d->justificacion,
            'subtotal' => $d->subtotal,
            'iva' => $d->iva,
            'total' => $d->total,
            'monto_empleado' => $d->montoEmpleado,
            'monto_empresa' => $d->montoEmpresa,
            'moneda' => $d->moneda,
            'fecha_gasto' => $d->fechaGasto,
            'medio_pago' => $d->medioPago,
            'cuenta_bancaria_id' => $d->cuentaBancariaId,
        ]);
        $this->atribucion->asignar($gasto, $d, $resuelta['alcance']);
    }

    private function exigirTransicion(Gasto $gasto, EstadoGasto $destino, string $accion): void
    {
        if (! $gasto->estado->puedeIrA($destino)) {
            throw ErrorGasto::estadoInvalido($gasto->estado->value, $accion);
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function transicion(Gasto $gasto, EstadoGasto $nuevo, User $actor, ?string $motivo = null, array $datos = []): void
    {
        $anterior = $gasto->estado;
        if (! $anterior->puedeIrA($nuevo)) {
            throw ErrorGasto::estadoInvalido($anterior->value, $nuevo->value);
        }
        $gasto->estado = $nuevo;
        $gasto->save();
        $this->historial($gasto, $anterior, $nuevo, $actor->id, $motivo, $datos);
        $this->outbox->registrar('gastos.gasto_'.$nuevo->value, 'gasto', $gasto->id, [
            'gasto' => $gasto->uuid,
            'folio' => $gasto->folio,
            'estado_anterior' => $anterior->value,
            'sucursal_id' => $gasto->sucursal_id,
            'total' => (string) $gasto->total,
            'solicitante_id' => $gasto->solicitado_por,
            'usuario_id' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function cerrar(Gasto $gasto, EstadoGasto $estado, User $actor, string $motivo, array $datos = []): void
    {
        $gasto->cerrado_por = $actor->id;
        $gasto->cerrado_en = CarbonImmutable::now();
        $gasto->motivo_cierre = mb_substr($motivo, 0, 500);
        $this->transicion($gasto, $estado, $actor, $motivo, $datos);
        $this->auditoria->registrar('gastos.gasto.'.$estado->value, $gasto, null, ['estado' => $estado->value, 'total' => (string) $gasto->total], ['motivo' => $motivo] + $datos);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function historial(Gasto $gasto, ?EstadoGasto $anterior, EstadoGasto $nuevo, ?int $usuarioId, ?string $motivo = null, array $datos = []): void
    {
        HistorialEstadoGasto::query()->create([
            'gasto_id' => $gasto->id,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value,
            'usuario_id' => $usuarioId,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'datos' => $datos === [] ? null : $datos,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(Gasto $g): array
    {
        return [
            'folio' => $g->folio, 'sucursal_id' => $g->sucursal_id, 'categoria_id' => $g->categoria_id,
            'subtotal' => (string) $g->subtotal, 'iva' => (string) $g->iva, 'total' => (string) $g->total,
            'monto_empleado' => (string) $g->monto_empleado, 'medio_pago' => $g->medio_pago->value,
            'fecha_gasto' => $g->fecha_gasto->toDateString(),
            'alcance' => $g->alcance_atribucion->value, 'atribuido_usuario_id' => $g->atribuido_usuario_id,
            'atribuido_ruta_id' => $g->atribuido_ruta_id, 'prorrateado' => $g->prorrateado,
        ];
    }
}
