<?php

namespace Tests\Feature\Caja\Soporte;

use App\Dominios\Caja\Acciones\InstalarDenominacionesBase;
use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\EstadoEntregaEfectivo;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioAsignacionesCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioEntregasEfectivo;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Utilidades compartidas por las pruebas del dominio Caja.
 */
final class EscenarioCaja
{
    /** Empresa en contexto con catálogo contable, reglas de Caja y denominaciones MXN. */
    public static function empresa(): Empresa
    {
        $empresa = Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);
        app(InstalarCatalogoBase::class)->ejecutar();
        app(InstalarReglasContablesCaja::class)->ejecutar();
        app(InstalarDenominacionesBase::class)->ejecutar();

        return $empresa;
    }

    public static function autorizador(): AutorizadorFalsoCaja
    {
        $falso = new AutorizadorFalsoCaja;
        app()->instance(Autorizador::class, $falso);

        return $falso;
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    public static function caja(array $atributos = [], ?Sucursal $sucursal = null): Caja
    {
        $fabrica = Caja::factory();
        if ($sucursal !== null) {
            $fabrica = $fabrica->enSucursal($sucursal);
        }

        return $fabrica->create($atributos);
    }

    /**
     * Conteo por denominación: [valor => cantidad]; valores >= 20 como billete (salvo 'm20'), el resto moneda.
     *
     * @param  array<string|int, int>  $piezas
     */
    public static function conteo(array $piezas): ConteoEfectivo
    {
        $renglones = [];
        foreach ($piezas as $valor => $cantidad) {
            $valor = (string) $valor;
            $moneda = str_starts_with($valor, 'm');
            $numero = $moneda ? substr($valor, 1) : $valor;
            $decimal = BigDecimal::of($numero)->toScale(2);
            $renglones[] = [
                'tipo' => ($moneda || $decimal->isLessThan(20)) ? 'moneda' : 'billete',
                'valor' => (string) $decimal,
                'cantidad' => $cantidad,
            ];
        }

        return ConteoEfectivo::desdeArreglo($renglones);
    }

    /**
     * Conteo que suma exactamente $monto (billetes de 500 / 100 / 20 y monedas).
     */
    public static function conteoDe(string $monto): ConteoEfectivo
    {
        $centavos = BigDecimal::of($monto)->toScale(2)->getUnscaledValue()->toInt();
        $piezas = [];
        foreach (['1000' => 100000, '500' => 50000, '200' => 20000, '100' => 10000, '50' => 5000, '20' => 2000, 'm10' => 1000, 'm5' => 500, 'm2' => 200, 'm1' => 100, 'm0.50' => 50, 'm0.20' => 20, 'm0.10' => 10] as $clave => $valor) {
            $n = intdiv($centavos, $valor);
            if ($n > 0) {
                $piezas[$clave] = $n;
                $centavos -= $n * $valor;
            }
        }
        if ($centavos !== 0) {
            throw new \RuntimeException("No se puede formar {$monto} con denominaciones MXN");
        }

        return self::conteo($piezas);
    }

    /** Asigna al usuario como encargado (si la caja no tiene) o suplente. */
    public static function asignar(Caja $caja, User $usuario, ?RolAsignacionCaja $rol = null): AsignacionCaja
    {
        $servicio = app(ServicioAsignacionesCaja::class);
        $rol ??= $servicio->encargadoVigente($caja) === null ? RolAsignacionCaja::Encargado : RolAsignacionCaja::Suplente;

        return $servicio->asignar($caja->uuid, $usuario, $rol, $usuario, 'Prueba');
    }

    public static function abrir(Caja $caja, User $cajero, string $fondo = '0.00', ?User $supervisor = null): SesionCaja
    {
        if (! app(ServicioAsignacionesCaja::class)->puedeOperar($caja->fresh() ?? $caja, $cajero)) {
            self::asignar($caja, $cajero);
        }

        return app(ServicioSesionesCaja::class)->abrir(new DatosAperturaSesion(
            cajaUuid: $caja->uuid,
            usuario: $cajero,
            conteo: $fondo === '0.00' ? ConteoEfectivo::vacio() : self::conteoDe($fondo),
            autorizadoPor: $supervisor,
        ));
    }

    /**
     * Bóveda con su coordinadora (encargada) y sesión abierta.
     *
     * @param  array<string, mixed>  $atributos
     * @return array{0: Caja, 1: User, 2: SesionCaja}
     */
    public static function boveda(?Sucursal $sucursal = null, ?User $coordinadora = null, array $atributos = [], string $fondo = '0.00'): array
    {
        $boveda = self::caja($atributos + ['tipo' => TipoCaja::Boveda, 'fondo_fijo' => $fondo, 'permite_pagos' => false, 'permite_desembolsos' => false], $sucursal);
        $coordinadora ??= User::factory()->create();
        $sesion = self::abrir($boveda, $coordinadora, $fondo);

        return [$boveda, $coordinadora, $sesion];
    }

    /** Efectivo que se entrega al cerrar con $contado (replica la regla del servicio). */
    public static function aEntregar(Caja $caja, string $contado): BigDecimal
    {
        $contadoD = BigDecimal::of($contado)->toScale(2);
        if ($caja->tipo->esCustodia()) {
            return BigDecimal::of('0')->toScale(2);
        }
        if ($caja->conserva_fondo_fijo) {
            return $contadoD->minus($contadoD->isLessThan($caja->fondo_fijo) ? $contadoD : $caja->fondo_fijo);
        }

        return $contadoD;
    }

    /**
     * Cierre completo: conteo → entrega a una coordinadora (se crea con su bóveda si no se indica)
     * → recepción con el mismo conteo (si $recibir). Devuelve el corte final.
     */
    public static function cerrar(SesionCaja $sesion, User $cajero, string $contado, ?User $supervisor = null, ?User $coordinadora = null, bool $recibir = true): CorteCaja
    {
        $caja = Caja::query()->findOrFail($sesion->caja_id);
        $entregar = self::aEntregar($caja, $contado);
        if ($entregar->isPositive() && $coordinadora === null) {
            [, $coordinadora] = self::boveda(Sucursal::query()->find($caja->sucursal_id));
        }
        $corte = app(ServicioSesionesCaja::class)->cerrar($sesion->uuid, new DatosCierreSesion(
            $cajero,
            $contado === '0.00' ? ConteoEfectivo::vacio() : self::conteoDe($contado),
            $supervisor,
            null,
            $entregar->isPositive() ? $coordinadora : null,
            $entregar->isPositive() && ! $entregar->isEqualTo(BigDecimal::of($contado)) ? self::conteoDe((string) $entregar) : null,
        ));
        if ($recibir && $entregar->isPositive() && $coordinadora !== null) {
            app(ServicioEntregasEfectivo::class)->recibir(self::entregaPendiente($sesion)->uuid, $coordinadora, self::conteoDe((string) $entregar));
        }

        return $corte;
    }

    public static function entregaPendiente(SesionCaja $sesion): EntregaEfectivo
    {
        return EntregaEfectivo::query()->where('sesion_id', $sesion->id)
            ->where('estado', EstadoEntregaEfectivo::PendienteRecepcion->value)->sole();
    }

    /**
     * Registra un movimiento como lo haría otro dominio (dentro de su transacción).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function movimiento(SesionCaja $sesion, User $usuario, TipoMovimientoCaja $tipo, string $monto, MedioCaja $medio = MedioCaja::Efectivo, array $extra = []): MovimientoCaja
    {
        $origen = in_array($tipo, [TipoMovimientoCaja::IngresoPago, TipoMovimientoCaja::DesembolsoEfectivo, TipoMovimientoCaja::FondeoEntrada, TipoMovimientoCaja::RemesaSalida], true);

        return DB::transaction(fn () => app(ServicioCaja::class)->registrarMovimiento(new RegistroMovimientoCaja(
            sesionUuid: $sesion->uuid,
            tipo: $tipo,
            monto: $monto,
            medio: $medio,
            usuario: $usuario,
            origenTipo: $extra['origenTipo'] ?? ($origen ? self::origenTipo($tipo) : null),
            origenUuid: $extra['origenUuid'] ?? ($origen ? (string) Str::uuid7() : null),
            concepto: $extra['concepto'] ?? null,
            autorizadoPor: $extra['autorizadoPor'] ?? null,
            cuentaContrapartida: $extra['cuentaContrapartida'] ?? ($tipo->requiereContrapartida() ? '5.3.01' : null),
            metadatos: $extra['metadatos'] ?? [],
            rutaId: $extra['rutaId'] ?? null,
            coberturaId: $extra['coberturaId'] ?? null,
        )));
    }

    private static function origenTipo(TipoMovimientoCaja $tipo): string
    {
        return match ($tipo) {
            TipoMovimientoCaja::IngresoPago => 'pago',
            TipoMovimientoCaja::DesembolsoEfectivo => 'desembolso',
            TipoMovimientoCaja::FondeoEntrada => 'fondeo',
            default => 'remesa',
        };
    }

    /**
     * Ejecuta SQL que DEBE fallar, aislado en un SAVEPOINT. Devuelve el mensaje de error.
     */
    public static function errorBd(\Closure $operacion): string
    {
        $nombre = 'sp_'.Str::lower(Str::random(8));
        DB::statement("SAVEPOINT {$nombre}");
        try {
            $operacion();
        } catch (QueryException $e) {
            DB::statement("ROLLBACK TO SAVEPOINT {$nombre}");

            return $e->getMessage();
        }
        DB::statement("RELEASE SAVEPOINT {$nombre}");

        throw new \RuntimeException('Se esperaba un error de base de datos y la operación tuvo éxito.');
    }
}
