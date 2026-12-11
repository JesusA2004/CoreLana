<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Enums\EstadoConciliacion;
use App\Dominios\Tesoreria\Enums\EstadoConciliacionMovimiento;
use App\Dominios\Tesoreria\Enums\OrigenMovimiento;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Movimientos bancarios manuales/de sistema y su compensación. Los movimientos son inmutables:
 * una corrección es un movimiento contrario que referencia al original.
 */
final class ServicioMovimientos
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly RelojTesoreria $reloj,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  (validado por la API)
     */
    public function registrar(CuentaBancaria $cuenta, array $datos, ?int $usuarioId = null, OrigenMovimiento $origen = OrigenMovimiento::Manual, ?int $revierteA = null): MovimientoBancario
    {
        if ($origen === OrigenMovimiento::EstadoCuenta) {
            throw new ErrorTesoreria('Los movimientos de estado de cuenta solo entran por importación.', 'tesoreria.origen_invalido');
        }

        $cargo = Decimal::desdeEntrada($datos['cargo'] ?? '0');
        $abono = Decimal::desdeEntrada($datos['abono'] ?? '0');
        if ($cargo->isNegative() || $abono->isNegative() || $cargo->isPositive() === $abono->isPositive()) {
            throw new ErrorTesoreria('Indique exactamente uno de cargo o abono, mayor a cero.', 'tesoreria.importe_invalido');
        }
        if ($cargo->strippedOfTrailingZeros()->getScale() > 2 || $abono->strippedOfTrailingZeros()->getScale() > 2) {
            throw new ErrorTesoreria('Los importes admiten máximo 2 decimales.', 'tesoreria.importe_invalido');
        }

        return DB::transaction(function () use ($cuenta, $datos, $usuarioId, $origen, $revierteA, $cargo, $abono) {
            /** @var CuentaBancaria $cuenta */
            $cuenta = CuentaBancaria::query()->lockForUpdate()->findOrFail($cuenta->id);
            if (! $cuenta->estaActiva()) {
                throw new ErrorTesoreria('La cuenta bancaria está inactiva.', 'tesoreria.cuenta_inactiva');
            }

            $uuid = (string) Str::uuid7();
            $fechaOperacion = isset($datos['fecha_operacion']) ? CarbonImmutable::parse($datos['fecha_operacion'])->startOfDay() : $this->reloj->hoy();
            $movimiento = (new MovimientoBancario)->forceFill([
                'uuid' => $uuid,
                'cuenta_bancaria_id' => $cuenta->id,
                'fecha_operacion' => $fechaOperacion,
                'fecha_valor' => isset($datos['fecha_valor']) ? CarbonImmutable::parse($datos['fecha_valor'])->startOfDay() : $fechaOperacion,
                'registrado_en' => CarbonImmutable::now(),
                'cargo' => $cargo,
                'abono' => $abono,
                'referencia' => $datos['referencia'] ?? null,
                'referencia_normalizada' => MovimientoBancario::normalizarReferencia($datos['referencia'] ?? null),
                'concepto' => mb_substr($datos['concepto'], 0, 500),
                'origen' => $origen,
                'hash_linea' => hash('sha256', $origen->value.'|'.$uuid),
                'movimiento_revertido_id' => $revierteA,
                'registrado_por' => $usuarioId,
                'metadatos' => $datos['metadatos'] ?? null,
            ]);
            $movimiento->save();

            $this->auditoria->registrar('tesoreria.movimiento.registrado', $movimiento, null, [
                'cuenta_bancaria_uuid' => $cuenta->uuid, 'cargo' => (string) $movimiento->cargo, 'abono' => (string) $movimiento->abono,
                'origen' => $origen->value, 'revierte_a' => $revierteA,
            ]);
            $this->outbox->registrar('tesoreria.movimiento_registrado', 'movimiento_bancario', $movimiento->id, [
                'movimiento_uuid' => $movimiento->uuid, 'cuenta_bancaria_uuid' => $cuenta->uuid, 'cargo' => (string) $movimiento->cargo,
                'abono' => (string) $movimiento->abono, 'fecha_valor' => $movimiento->fecha_valor->toDateString(), 'origen' => $origen->value,
            ]);

            return $movimiento;
        });
    }

    public function reversar(MovimientoBancario $movimiento, string $motivo, ?int $usuarioId = null): MovimientoBancario
    {
        if ($movimiento->origen === OrigenMovimiento::EstadoCuenta) {
            throw new ErrorTesoreria('Un movimiento del estado de cuenta refleja al banco y no se reversa; concílielo o regístrelo como excepción.', 'tesoreria.reverso_no_permitido');
        }
        if ($movimiento->movimiento_revertido_id !== null) {
            throw new ErrorTesoreria('No se reversa un reverso.', 'tesoreria.reverso_no_permitido');
        }
        if (MovimientoBancario::query()->where('movimiento_revertido_id', $movimiento->id)->exists()) {
            throw new ErrorTesoreria('El movimiento ya fue reversado.', 'tesoreria.reverso_duplicado', 409);
        }
        if ($this->estados([$movimiento->id])[$movimiento->id] === EstadoConciliacionMovimiento::Conciliado) {
            throw new ErrorTesoreria('Deshaga la conciliación del movimiento antes de reversarlo.', 'tesoreria.movimiento_conciliado', 409);
        }

        return $this->registrar($movimiento->cuentaBancaria, [
            'fecha_operacion' => $this->reloj->hoy()->toDateString(),
            'cargo' => $movimiento->abono->isPositive() ? (string) $movimiento->abono : '0',
            'abono' => $movimiento->cargo->isPositive() ? (string) $movimiento->cargo : '0',
            'referencia' => $movimiento->referencia,
            'concepto' => mb_substr('Reverso: '.$motivo, 0, 500),
            'metadatos' => ['motivo' => $motivo, 'movimiento_original_uuid' => $movimiento->uuid],
        ], $usuarioId, $movimiento->origen, $movimiento->id);
    }

    /**
     * Estado de conciliación derivado por movimiento.
     *
     * @param  array<int>  $ids
     * @return array<int, EstadoConciliacionMovimiento>
     */
    public function estados(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $conciliados = DB::table('partidas_conciliacion')->whereIn('movimiento_bancario_id', $ids)->where('activa', true)->where('lado', 'movimiento')->pluck('movimiento_bancario_id')->all();
        $excepciones = DB::table('conciliaciones_bancarias')->whereIn('movimiento_bancario_id', $ids)->where('estado', EstadoConciliacion::Excepcion->value)->pluck('movimiento_bancario_id')->all();

        $estados = [];
        foreach ($ids as $id) {
            $estados[$id] = match (true) {
                in_array($id, $conciliados) => EstadoConciliacionMovimiento::Conciliado,
                in_array($id, $excepciones) => EstadoConciliacionMovimiento::Excepcion,
                default => EstadoConciliacionMovimiento::Pendiente,
            };
        }

        return $estados;
    }
}
