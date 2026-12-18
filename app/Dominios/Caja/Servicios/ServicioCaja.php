<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Datos\SaldosSesion;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Servicio público de movimientos de caja. CONTRATO para Pagos, Desembolsos y Tesorería en
 * docs/caja.md §5.
 *
 * Toda operación exige una transacción activa del LLAMADOR (el movimiento se confirma o revierte
 * junto con el hecho de origen) y bloquea la fila de la sesión (`SELECT … FOR UPDATE`): el cierre
 * toma el mismo candado, así un movimiento concurrente con el cierre o entra ANTES (y queda en el
 * corte) o encuentra la sesión cerrada y se rechaza. Orden de candados: agregado del llamador
 * (crédito, desembolso) → sesión de caja.
 */
final class ServicioCaja
{
    /** Tipos cuyo hecho de origen es obligatorio (llave de idempotencia). */
    private const REQUIEREN_ORIGEN = [
        TipoMovimientoCaja::IngresoPago, TipoMovimientoCaja::DesembolsoEfectivo,
        TipoMovimientoCaja::FondeoEntrada, TipoMovimientoCaja::RemesaSalida,
    ];

    /** Operaciones de campo que NUNCA se rechazan por el estado de la caja (ADR 0006). */
    public const CONTINUABLES = [TipoMovimientoCaja::IngresoPago, TipoMovimientoCaja::DesembolsoEfectivo];

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ContabilizadorCaja $contabilizador,
    ) {}

    /**
     * Registra un movimiento en una sesión ABIERTA dentro de la transacción del llamador.
     *
     * @throws ErrorCaja sesión no abierta / efectivo insuficiente / política / conflicto de origen
     */
    public function registrarMovimiento(RegistroMovimientoCaja $dto): MovimientoCaja
    {
        self::exigirTransaccion();

        if (! in_array($dto->tipo, TipoMovimientoCaja::registrablesExternamente(), true)) {
            throw new ErrorCaja('tipo_no_registrable', "El tipo {$dto->tipo->value} lo genera Caja internamente.");
        }
        if (in_array($dto->tipo, self::REQUIEREN_ORIGEN, true) && $dto->origenUuid === null) {
            throw new ErrorCaja('origen_requerido', "El tipo {$dto->tipo->value} requiere origenTipo y origenUuid.");
        }

        $sesion = $this->bloquearSesion($dto->sesionUuid);

        // Idempotencia por hecho de origen (serializada por el candado de la sesión y el índice único).
        if ($dto->origenUuid !== null) {
            $existente = MovimientoCaja::query()
                ->where('origen_tipo', $dto->origenTipo)
                ->where('origen_uuid', $dto->origenUuid)
                ->where('tipo', $dto->tipo->value)
                ->first();
            if ($existente !== null) {
                // Misma caja (la repetición puede haberse registrado en su sesión de continuidad).
                if ($existente->caja_id === $sesion->caja_id && $existente->monto->isEqualTo($dto->monto) && $existente->medio === $dto->medio) {
                    return $existente;
                }
                throw new ErrorCaja('origen_duplicado', 'El hecho de origen ya tiene un movimiento de caja con datos distintos.', [
                    'movimiento' => $existente->uuid,
                ], 409);
            }
        }

        $caja = $this->caja($sesion);
        // Seguridad (sí rechaza): operar sesiones ajenas y manejar efectivo requieren permiso.
        $this->verificarOperador($sesion, $caja, $dto->usuario);
        if ($dto->medio->esEfectivo()) {
            $this->autorizador->verificar($dto->usuario, Permisos::EFECTIVO_OPERAR, $caja->ambito());
        }

        // ADR 0006: un cobro/desembolso de campo nunca se rechaza por el estado de la caja: si la
        // sesión no está abierta (en corte, pendiente de entrega, cerrada) o es de otra fecha
        // operativa, entra a la sesión de continuidad de la caja.
        $origenSesion = null;
        $continuable = in_array($dto->tipo, self::CONTINUABLES, true);
        if ($continuable && ($sesion->estado !== EstadoSesionCaja::Abierta || ServicioContinuidadCaja::vencida($sesion, $caja))) {
            $origenSesion = $sesion;
            $sesion = app(ServicioContinuidadCaja::class)->sesionDeContinuidad($caja, $dto->usuario, $sesion, $sesion->estado !== EstadoSesionCaja::Abierta ? 'sesion_'.$sesion->estado->value : 'ciclo_diario_vencido');
        }
        $enContinuidad = $sesion->es_continuidad;

        self::exigirAbierta($sesion);
        if (! $enContinuidad && ServicioContinuidadCaja::vencida($sesion, $caja)) {
            throw new ErrorCaja('ciclo_diario_vencido', 'La sesión es de una fecha operativa anterior: debe cerrarse antes de seguir operando.', null, 409);
        }

        if ($dto->moneda !== null && $dto->moneda !== $caja->moneda) {
            throw new ErrorCaja('moneda_distinta', "La caja opera en {$caja->moneda}.");
        }
        if ($dto->tipo === TipoMovimientoCaja::IngresoPago && ! $caja->permite_pagos) {
            throw new ErrorCaja('caja_no_permite_pagos', "La caja {$caja->codigo} no recibe pagos.");
        }
        if ($dto->tipo === TipoMovimientoCaja::DesembolsoEfectivo && ! $caja->permite_desembolsos) {
            throw new ErrorCaja('caja_no_permite_desembolsos', "La caja {$caja->codigo} no realiza desembolsos.");
        }
        if ($dto->tipo->requiereContrapartida() && ($dto->cuentaContrapartida === null || $dto->cuentaContrapartida === '')) {
            throw new ErrorCaja('contrapartida_requerida', "El tipo {$dto->tipo->value} requiere la cuenta contable de contrapartida.");
        }
        if ($dto->tipo->requiereAutorizacion()) {
            $this->verificarSupervisor($dto->autorizadoPor, $dto->usuario, Permisos::EGRESO_AUTORIZAR, $caja, $dto->monto);
        }

        /** @var NaturalezaMovimiento $naturaleza */
        $naturaleza = $dto->tipo->naturaleza();

        $movimiento = $this->insertarMovimiento($sesion, $caja, $dto->tipo, $naturaleza, $dto->medio, $dto->monto, $dto->usuario, [
            'origen_tipo' => $dto->origenTipo,
            'origen_uuid' => $dto->origenUuid,
            'fecha_valor' => $dto->fechaValor,
            'concepto' => $dto->concepto,
            'autorizado_por' => $dto->autorizadoPor?->id,
            'cuenta_contrapartida' => $dto->cuentaContrapartida,
            'metadatos' => $enContinuidad ? $dto->metadatos + ['continuidad' => true] : $dto->metadatos,
            'ruta_id' => $dto->rutaId,
            'cobertura_id' => $dto->coberturaId,
            'continuidad' => $enContinuidad && $continuable,
        ]);

        if ($enContinuidad) {
            $this->outbox->registrar('caja.cobro_en_continuidad', 'sesion_caja', $sesion->id, [
                'movimiento' => $movimiento->uuid, 'tipo' => $dto->tipo->value, 'monto' => (string) $dto->monto,
                'caja' => $caja->uuid, 'sesion' => $sesion->uuid, 'sesion_origen' => $origenSesion?->uuid,
                'usuario' => $dto->usuario->uuid,
                'destinatarios' => app(ServicioContinuidadCaja::class)->destinatarios($caja, $dto->usuario),
            ]);
        }

        return $movimiento;
    }

    /**
     * Sesión donde registrar un cobro/desembolso del usuario (Pagos/Desembolsos/Sincronización):
     * su sesión abierta o la de continuidad (con caja provisional si no tiene caja). Nunca falla por
     * el estado de la caja; solo por seguridad (caja.efectivo.operar).
     */
    public function sesionParaOperar(User $usuario, ?string $cajaUuid = null, ?int $sucursalId = null): SesionCaja
    {
        return app(ServicioContinuidadCaja::class)->sesionParaOperar($usuario, $cajaUuid, $sucursalId);
    }

    /**
     * Revierte un movimiento propio de Caja (ingreso_otro, egreso, retiro, depósito) con un
     * movimiento `reverso` en la MISMA sesión (debe seguir abierta). El original queda intacto.
     * Si Caja lo había contabilizado, revierte su póliza (reversarPorOrigen).
     */
    public function reversarMovimiento(string $movimientoUuid, User $usuario, string $motivo, ?User $autorizadoPor): MovimientoCaja
    {
        self::exigirTransaccion();

        $original = MovimientoCaja::query()->where('uuid', $movimientoUuid)->first()
            ?? throw new ErrorCaja('movimiento_no_encontrado', 'Movimiento de caja no encontrado.', null, 404);

        if (! $original->tipo->reversiblePorCaja()) {
            throw new ErrorCaja('movimiento_no_reversible', "Un movimiento {$original->tipo->value} no se revierte desde Caja: lo revierte su dominio de origen o su flujo propio.");
        }

        $sesion = $this->bloquearSesionPorId($original->sesion_id);
        $caja = $this->caja($sesion);
        $this->verificarSupervisor($autorizadoPor, $usuario, Permisos::REVERSO_AUTORIZAR, $caja, $original->monto);

        return $this->revertir($original, $sesion, $caja, $usuario, $motivo, $autorizadoPor, contabilizar: true);
    }

    /**
     * Para dominios de origen (Pagos, Desembolsos, Tesorería): revierte el movimiento de caja de un
     * hecho que su dominio está revirtiendo (p. ej. pagos.pago_reversado). La póliza la revierte el
     * dominio de origen (evento propio). Idempotente: si ya existe el reverso lo devuelve.
     */
    public function reversarMovimientoDeOrigen(string $origenTipo, string $origenUuid, TipoMovimientoCaja $tipo, User $usuario, string $motivo): MovimientoCaja
    {
        self::exigirTransaccion();

        $original = MovimientoCaja::query()
            ->where('origen_tipo', $origenTipo)->where('origen_uuid', $origenUuid)->where('tipo', $tipo->value)
            ->first() ?? throw new ErrorCaja('movimiento_no_encontrado', 'No hay movimiento de caja para el hecho de origen.', null, 404);

        $sesion = $this->bloquearSesionPorId($original->sesion_id);
        $existente = MovimientoCaja::query()->where('movimiento_revertido_id', $original->id)->first();
        if ($existente !== null) {
            return $existente;
        }

        return $this->revertir($original, $sesion, $this->caja($sesion), $usuario, $motivo, null, contabilizar: false);
    }

    private function revertir(MovimientoCaja $original, SesionCaja $sesion, Caja $caja, User $usuario, string $motivo, ?User $autorizadoPor, bool $contabilizar): MovimientoCaja
    {
        if ($original->tipo === TipoMovimientoCaja::Reverso) {
            throw new ErrorCaja('reverso_de_reverso', 'Un reverso no se revierte.');
        }
        if (MovimientoCaja::query()->where('movimiento_revertido_id', $original->id)->exists()) {
            throw new ErrorCaja('ya_revertido', 'El movimiento ya fue revertido.', null, 409);
        }
        self::exigirAbierta($sesion);
        $this->verificarOperador($sesion, $caja, $usuario);

        $reverso = $this->insertarMovimiento($sesion, $caja, TipoMovimientoCaja::Reverso, $original->naturaleza->contraria(), $original->medio, $original->monto, $usuario, [
            'origen_tipo' => $original->origen_tipo,
            'origen_uuid' => $original->origen_uuid,
            'fecha_valor' => $sesion->fecha_operativa,
            'concepto' => mb_substr('Reverso: '.$motivo, 0, 300),
            'autorizado_por' => $autorizadoPor?->id,
            'movimiento_revertido_id' => $original->id,
            'cuenta_contrapartida' => $original->cuenta_contrapartida,
            'metadatos' => ['motivo' => $motivo, 'revierte' => $original->uuid],
        ]);

        if ($contabilizar) {
            $this->contabilizador->reversarMovimiento($original, $motivo, $autorizadoPor?->id, $usuario->id, $sesion->fecha_operativa);
        }

        $this->auditoria->registrar('caja.movimiento.reversar', $reverso, null, [
            'original' => $original->uuid, 'tipo' => $original->tipo->value, 'monto' => (string) $original->monto,
        ], ['motivo' => $motivo, 'autorizado_por' => $autorizadoPor?->id]);

        return $reverso;
    }

    /**
     * @internal Para los servicios del dominio Caja: inserta el movimiento con la sesión YA bloqueada.
     *           Valida disponibilidad de efectivo, alerta de límite, contabiliza si es propio de Caja.
     *
     * @param  array{origen_tipo?: string|null, origen_uuid?: string|null, fecha_valor?: CarbonImmutable|null, concepto?: string|null, autorizado_por?: int|null, movimiento_revertido_id?: int|null, cuenta_contrapartida?: string|null, metadatos?: array<string, mixed>, ruta_id?: int|null, cobertura_id?: int|null, continuidad?: bool}  $extra
     */
    public function insertarMovimiento(SesionCaja $sesion, Caja $caja, TipoMovimientoCaja $tipo, NaturalezaMovimiento $naturaleza, MedioCaja $medio, BigDecimal $monto, User $usuario, array $extra = []): MovimientoCaja
    {
        self::exigirTransaccion();

        $metadatos = $extra['metadatos'] ?? [];
        if ($medio->esEfectivo()) {
            $saldo = $this->saldoEfectivo($sesion);
            if ($naturaleza === NaturalezaMovimiento::Salida && $saldo->isLessThan($monto)) {
                if (! ($extra['continuidad'] ?? false)) {
                    throw ErrorCaja::efectivoInsuficiente((string) $saldo, (string) $monto);
                }
                // Continuidad: el desembolso de campo no se detiene; queda con alerta para el supervisor.
                $metadatos['alerta_efectivo_insuficiente'] = true;
                $this->outbox->registrar('caja.efectivo_insuficiente_continuidad', 'sesion_caja', $sesion->id, [
                    'caja' => $caja->uuid, 'sesion' => $sesion->uuid, 'efectivo' => (string) $saldo, 'monto' => (string) $monto,
                ]);
            }
            $nuevo = $naturaleza === NaturalezaMovimiento::Entrada ? $saldo->plus($monto) : $saldo->minus($monto);
            if ($naturaleza === NaturalezaMovimiento::Entrada && $caja->limite_efectivo !== null && $nuevo->isGreaterThan($caja->limite_efectivo)) {
                $metadatos['alerta_limite_efectivo'] = true;
                $this->outbox->registrar('caja.limite_efectivo_excedido', 'sesion_caja', $sesion->id, [
                    'caja' => $caja->uuid, 'sesion' => $sesion->uuid,
                    'limite' => (string) $caja->limite_efectivo, 'efectivo' => (string) $nuevo,
                ]);
            }
        }

        $movimiento = new MovimientoCaja([
            'sesion_id' => $sesion->id,
            'caja_id' => $caja->id,
            'tipo' => $tipo,
            'naturaleza' => $naturaleza,
            'medio' => $medio,
            'monto' => $monto,
            'moneda' => $caja->moneda,
            'origen_tipo' => $extra['origen_tipo'] ?? null,
            'origen_uuid' => $extra['origen_uuid'] ?? null,
            'fecha_valor' => ($extra['fecha_valor'] ?? null) ?? $sesion->fecha_operativa,
            'registrado_en' => Carbon::now(),
            'usuario_id' => $usuario->id,
            'autorizado_por' => $extra['autorizado_por'] ?? null,
            'movimiento_revertido_id' => $extra['movimiento_revertido_id'] ?? null,
            'concepto' => isset($extra['concepto']) ? mb_substr((string) $extra['concepto'], 0, 300) : null,
            'cuenta_contrapartida' => $extra['cuenta_contrapartida'] ?? null,
            'ruta_id' => $extra['ruta_id'] ?? null,
            'cobertura_id' => $extra['cobertura_id'] ?? null,
            'metadatos' => $metadatos === [] ? null : $metadatos,
        ]);
        $movimiento->save();

        if ($tipo !== TipoMovimientoCaja::Reverso) {
            $this->contabilizador->movimiento($movimiento, $caja);
        }

        if ($tipo->requiereContrapartida() || $tipo === TipoMovimientoCaja::AjusteFaltante || $tipo === TipoMovimientoCaja::AjusteSobrante) {
            $this->auditoria->registrar('caja.movimiento.registrar', $movimiento, null, [
                'tipo' => $tipo->value, 'monto' => (string) $monto, 'medio' => $medio->value,
            ]);
        }

        return $movimiento;
    }

    /** Efectivo esperado de la sesión: Σ entradas − Σ salidas en efectivo. */
    public function saldoEfectivo(SesionCaja $sesion): BigDecimal
    {
        $valor = DB::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN naturaleza = 'entrada' THEN monto ELSE -monto END), 0)::text AS saldo
               FROM movimientos_caja WHERE empresa_id = ? AND sesion_id = ? AND medio = 'efectivo'",
            [$sesion->empresa_id, $sesion->id]
        );

        return Decimal::monto((string) $valor->saldo);
    }

    /** Saldos por medio y por tipo, derivados de los movimientos (lectura del primario). */
    public function saldos(SesionCaja $sesion): SaldosSesion
    {
        $filas = DB::select(
            'SELECT medio, naturaleza, tipo, SUM(monto)::text AS total, COUNT(*) AS n, MAX(id) AS ultimo
               FROM movimientos_caja WHERE empresa_id = ? AND sesion_id = ?
              GROUP BY medio, naturaleza, tipo ORDER BY medio, tipo',
            [$sesion->empresa_id, $sesion->id]
        );

        $cero = Decimal::monto('0');
        $porMedio = [];
        $porTipo = [];
        $efectivo = $cero;
        $movimientos = 0;
        $ultimo = null;
        foreach ($filas as $f) {
            $total = Decimal::monto((string) $f->total);
            $medio = (string) $f->medio;
            $esEntrada = $f->naturaleza === NaturalezaMovimiento::Entrada->value;
            $porMedio[$medio] ??= ['entradas' => $cero, 'salidas' => $cero, 'neto' => $cero];
            $porMedio[$medio][$esEntrada ? 'entradas' : 'salidas'] = $porMedio[$medio][$esEntrada ? 'entradas' : 'salidas']->plus($total);
            $porMedio[$medio]['neto'] = $porMedio[$medio]['entradas']->minus($porMedio[$medio]['salidas']);
            $porTipo[(string) $f->tipo][(string) $f->naturaleza] = ($porTipo[(string) $f->tipo][(string) $f->naturaleza] ?? $cero)->plus($total);
            if ($medio === MedioCaja::Efectivo->value) {
                $efectivo = $esEntrada ? $efectivo->plus($total) : $efectivo->minus($total);
            }
            $movimientos += (int) $f->n;
            $ultimo = max($ultimo ?? 0, (int) $f->ultimo);
        }

        return new SaldosSesion($efectivo, $porMedio, $porTipo, $movimientos, $ultimo);
    }

    /**
     * "Efectivo por aplicar" de la caja (ADR 0006): efectivo registrado en sus sesiones de
     * continuidad vivas (abierta, en corte, pendiente de entrega) que aún no se entrega ni cierra.
     * Misma fórmula que el saldo de efectivo de sesión (Σ entradas − Σ salidas en efectivo).
     *
     * @return array{monto: BigDecimal, sesiones: list<string>}
     */
    public function efectivoPorAplicar(Caja $caja): array
    {
        $fila = DB::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN m.naturaleza = 'entrada' THEN m.monto ELSE -m.monto END), 0)::text AS saldo,
                    COALESCE(string_agg(DISTINCT s.uuid::text, ','), '') AS sesiones
               FROM sesiones_caja s
               LEFT JOIN movimientos_caja m ON m.empresa_id = s.empresa_id AND m.sesion_id = s.id AND m.medio = 'efectivo'
              WHERE s.empresa_id = ? AND s.caja_id = ? AND s.es_continuidad = true AND s.estado IN ('abierta', 'en_corte', 'pendiente_entrega')",
            [$caja->empresa_id, $caja->id]
        );
        $sesiones = (string) ($fila->sesiones ?? '');

        return ['monto' => Decimal::monto((string) ($fila->saldo ?? '0')), 'sesiones' => $sesiones === '' ? [] : explode(',', $sesiones)];
    }

    /** Sesión viva (abierta, en corte o pendiente de entrega) de una caja, si existe. */
    public function sesionViva(Caja $caja): ?SesionCaja
    {
        return SesionCaja::query()->where('caja_id', $caja->id)
            ->whereIn('estado', EstadoSesionCaja::valoresVivos())
            ->where('es_continuidad', false)
            ->first();
    }

    /**
     * Caja PROPIA y activa del usuario (encargado vigente; si no, suplente). El efectivo es por
     * persona: lo que cobra un gestor volante entra a SU caja aunque cubra la ruta de otro.
     * Para Pagos/Desembolsos/Cobranza. Null si el usuario no maneja efectivo.
     */
    public function cajaOperativaDe(User $usuario): ?Caja
    {
        return app(ServicioAsignacionesCaja::class)->cajaOperativaDe($usuario);
    }

    /**
     * Caja ligada a una ruta (rutas.caja_id del dominio Rutas: la caja del gestor fijo). Null si la
     * ruta no tiene caja o la columna aún no existe.
     */
    public function cajaDeRuta(int $rutaId): ?Caja
    {
        if (! Schema::hasColumn('rutas', 'caja_id')) {
            return null;
        }
        $cajaId = DB::table('rutas')->where('id', $rutaId)->where('empresa_id', app(ContextoEmpresa::class)->idRequerido())->value('caja_id');

        return $cajaId === null ? null : Caja::query()->find((int) $cajaId);
    }

    /** Sesión ABIERTA del usuario (opcionalmente en una caja): útil para Pagos/Desembolsos. */
    public function sesionAbiertaDeUsuario(User $usuario, ?string $cajaUuid = null): ?SesionCaja
    {
        return SesionCaja::query()
            ->where('usuario_id', $usuario->id)
            ->where('estado', EstadoSesionCaja::Abierta->value)
            ->where('es_continuidad', false)
            ->when($cajaUuid !== null, fn ($q) => $q->whereHas('caja', fn ($c) => $c->where('uuid', $cajaUuid)))
            ->orderByDesc('id')
            ->first();
    }

    public function bloquearSesion(string $uuid): SesionCaja
    {
        return SesionCaja::query()->where('uuid', $uuid)->lockForUpdate()->first()
            ?? throw new ErrorCaja('sesion_no_encontrada', 'Sesión de caja no encontrada.', null, 404);
    }

    public function bloquearSesionPorId(int $id): SesionCaja
    {
        return SesionCaja::query()->whereKey($id)->lockForUpdate()->first()
            ?? throw new ErrorCaja('sesion_no_encontrada', 'Sesión de caja no encontrada.', null, 404);
    }

    public function caja(SesionCaja $sesion): Caja
    {
        return Caja::query()->findOrFail($sesion->caja_id);
    }

    /**
     * El operador debe ser el dueño de la sesión o tener caja.sesion.operar_otras en la caja.
     */
    public function verificarOperador(SesionCaja $sesion, Caja $caja, User $usuario): void
    {
        if ($sesion->usuario_id !== $usuario->id) {
            $this->autorizador->verificar($usuario, Permisos::SESION_OPERAR_OTRAS, $caja->ambito());
        }
    }

    /**
     * Autorización de un supervisor DISTINTO del operador (segregación explícita + Autorizador).
     */
    public function verificarSupervisor(?User $supervisor, User $solicitante, string $permiso, Caja $caja, BigDecimal $monto): void
    {
        if ($supervisor === null) {
            throw new ErrorCaja('autorizacion_requerida', 'La operación requiere la autorización de un supervisor.', ['permiso' => $permiso], 403);
        }
        if ($supervisor->id === $solicitante->id) {
            throw new ErrorCaja('segregacion', 'Nadie puede autorizar una operación propia.', null, 403);
        }
        $this->autorizador->verificarAprobacion($supervisor, $solicitante->id, $permiso, $caja->ambito(), $monto->abs());
    }

    public static function exigirAbierta(SesionCaja $sesion): void
    {
        if ($sesion->estado !== EstadoSesionCaja::Abierta) {
            throw ErrorCaja::sesionNoAbierta($sesion->estado->value);
        }
    }

    public static function exigirTransaccion(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Las operaciones de caja deben ejecutarse dentro de la transacción del llamador.');
        }
    }
}
