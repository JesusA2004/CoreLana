<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Movimientos propios de Caja registrados por API: otros ingresos, egresos/retiros autorizados,
 * depósitos bancarios y reversos. Pagos y desembolsos NO entran por aquí: los registra su dominio
 * con ServicioCaja::registrarMovimiento().
 */
final class MovimientosControlador extends ControladorCaja
{
    public function ingreso(Request $request, string $sesion, ServicioCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $datos = $request->validate([
            'monto' => self::reglaMonto(),
            'medio' => ['sometimes', Rule::enum(MedioCaja::class)],
            'concepto' => ['required', 'string', 'min:3', 'max:300'],
            'cuenta_contrapartida' => ['required', 'string', 'max:40'],
            // Auxiliar cuando la contrapartida es Bancos (1.1.02): la cuenta bancaria de origen del efectivo.
            'cuenta_bancaria_uuid' => ['nullable', 'uuid'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $usuario = $this->autorizar($request, Permisos::INGRESO_REGISTRAR, $modelo->caja, BigDecimal::of($datos['monto']));

        return $this->idempotente($request, 'caja.movimiento.ingreso', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos) {
            $movimiento = DB::transaction(fn () => $servicio->registrarMovimiento($this->dto(fn () => new RegistroMovimientoCaja(
                sesionUuid: $modelo->uuid,
                tipo: TipoMovimientoCaja::IngresoOtro,
                monto: $datos['monto'],
                medio: MedioCaja::from($datos['medio'] ?? 'efectivo'),
                usuario: $usuario,
                fechaValor: $datos['fecha_valor'] ?? null,
                concepto: $datos['concepto'],
                cuentaContrapartida: $datos['cuenta_contrapartida'],
                metadatos: array_filter([
                    'cuenta_bancaria_uuid' => $datos['cuenta_bancaria_uuid'] ?? null,
                    'referencia' => $datos['referencia'] ?? null,
                ]),
            ))));

            return [PresentadorCaja::movimiento($movimiento), $movimiento];
        });
    }

    /**
     * Egreso autorizado, retiro autorizado o depósito bancario. Egresos y retiros exigen la
     * credencial de un supervisor (cabecera X-Autorizacion-Supervisor).
     */
    public function egreso(Request $request, string $sesion, ServicioCaja $servicio): JsonResponse
    {
        $modelo = $this->buscarSesion($sesion);
        $datos = $request->validate([
            'tipo' => ['required', 'in:egreso_autorizado,retiro_autorizado,deposito_bancario'],
            'monto' => self::reglaMonto(),
            'concepto' => ['required', 'string', 'min:3', 'max:300'],
            'cuenta_contrapartida' => ['required', 'string', 'max:40'],
            'cuenta_bancaria_uuid' => ['nullable', 'uuid', 'required_if:tipo,deposito_bancario'],
            'referencia' => ['nullable', 'string', 'max:100'],
        ]);
        $tipo = TipoMovimientoCaja::from($datos['tipo']);
        $permiso = $tipo === TipoMovimientoCaja::DepositoBancario ? Permisos::DEPOSITO_REGISTRAR : Permisos::EGRESO_REGISTRAR;
        $usuario = $this->autorizar($request, $permiso, $modelo->caja, BigDecimal::of($datos['monto']));
        if ($modelo->caja->esBoveda()) {
            // Bóveda → banco requiere además caja.boveda.depositar.
            $this->autorizador->verificar($usuario, $tipo === TipoMovimientoCaja::DepositoBancario ? Permisos::BOVEDA_DEPOSITAR : Permisos::BOVEDA_TRASPASAR, $modelo->caja->ambito(), BigDecimal::of($datos['monto']));
        }
        $supervisor = $tipo->requiereAutorizacion() ? $this->supervisor($request) : null;

        return $this->idempotente($request, 'caja.movimiento.egreso', ['sesion' => $modelo->uuid] + $datos, function () use ($servicio, $modelo, $usuario, $datos, $tipo, $supervisor) {
            $movimiento = DB::transaction(fn () => $servicio->registrarMovimiento($this->dto(fn () => new RegistroMovimientoCaja(
                sesionUuid: $modelo->uuid,
                tipo: $tipo,
                monto: $datos['monto'],
                medio: MedioCaja::Efectivo,
                usuario: $usuario,
                concepto: $datos['concepto'],
                autorizadoPor: $supervisor,
                cuentaContrapartida: $datos['cuenta_contrapartida'],
                metadatos: array_filter([
                    'cuenta_bancaria_uuid' => $datos['cuenta_bancaria_uuid'] ?? null,
                    'referencia' => $datos['referencia'] ?? null,
                ]),
            ))));

            return [PresentadorCaja::movimiento($movimiento), $movimiento];
        });
    }

    public function reversar(Request $request, string $movimiento, ServicioCaja $servicio): JsonResponse
    {
        $original = MovimientoCaja::query()->where('uuid', $movimiento)->first()
            ?? throw new ErrorCaja('movimiento_no_encontrado', 'Movimiento de caja no encontrado.', null, 404);
        $caja = Caja::query()->findOrFail($original->caja_id);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);
        $usuario = $this->autorizar($request, Permisos::MOVIMIENTO_REVERSAR, $caja, $original->monto);
        $supervisor = $this->supervisor($request);

        return $this->idempotente($request, 'caja.movimiento.reversar', ['movimiento' => $original->uuid] + $datos, function () use ($servicio, $original, $usuario, $datos, $supervisor) {
            $reverso = DB::transaction(fn () => $servicio->reversarMovimiento($original->uuid, $usuario, $datos['motivo'], $supervisor));

            return [PresentadorCaja::movimiento($reverso), $reverso];
        });
    }

    /**
     * @param  \Closure(): RegistroMovimientoCaja  $crear
     */
    private function dto(\Closure $crear): RegistroMovimientoCaja
    {
        try {
            return $crear();
        } catch (InvalidArgumentException $e) {
            throw new ErrorCaja('datos_invalidos', $e->getMessage());
        }
    }
}
