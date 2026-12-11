<?php

namespace Tests\Feature\Contabilidad\Soporte;

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Utilidades compartidas por las pruebas del dominio Contabilidad.
 */
final class EscenarioContable
{
    /**
     * Crea una empresa, fija el contexto e instala el catálogo base.
     */
    public static function empresaConCatalogo(): Empresa
    {
        $empresa = Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);
        app(InstalarCatalogoBase::class)->ejecutar();

        return $empresa;
    }

    public static function cuenta(string $codigo): CuentaContable
    {
        return CuentaContable::query()->where('codigo', $codigo)->firstOrFail();
    }

    public static function fecha(string $fecha): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $fecha) ?: throw new \RuntimeException('fecha');
    }

    /**
     * Póliza manual contabilizada con pares [código cargo, código abono, importe].
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $movimientos
     */
    public static function polizaManual(string $fecha, array $movimientos, TipoPoliza $tipo = TipoPoliza::Diario, bool $contabilizar = true): Poliza
    {
        $partidas = [];
        foreach ($movimientos as [$cargo, $abono, $importe]) {
            $partidas[] = self::partida($cargo, $importe, '0');
            $partidas[] = self::partida($abono, '0', $importe);
        }

        $servicio = app(ServicioPolizas::class);
        $poliza = $servicio->crearBorrador(new DatosPoliza($tipo, self::fecha($fecha), 'Póliza de prueba'), $partidas);

        return $contabilizar ? $servicio->contabilizar($poliza) : $poliza;
    }

    public static function partida(string $codigo, string $cargo, string $abono, ?string $moneda = null, ?string $tipoCambio = null, ?TerceroContable $tercero = null): DatosPartida
    {
        $cuenta = self::cuenta($codigo);
        $tercero ??= $cuenta->requiere_auxiliar ? new TerceroContable('prueba', 1) : null;

        return new DatosPartida(
            cuentaId: $cuenta->id,
            cargo: $cargo,
            abono: $abono,
            tercero: $tercero,
            moneda: $moneda,
            tipoCambio: $tipoCambio !== null ? BigDecimal::of($tipoCambio) : null,
        );
    }

    /**
     * Evento de pago aplicado en caja (medio_pago = 1.1.01) para un crédito.
     *
     * @param  array<string, string>  $importes
     */
    public static function eventoPago(array $importes, string $fecha = '2026-03-15', ?string $uuid = null, int $creditoId = 15): EventoContable
    {
        return new EventoContable(
            empresaId: app(ContextoEmpresa::class)->idRequerido(),
            tipo: 'pago.aplicado',
            uuidOrigen: $uuid ?? (string) Str::uuid7(),
            fechaContable: $fecha,
            importes: $importes,
            terceros: [
                'principal' => new TerceroContable('credito', $creditoId),
                'medio_pago' => new TerceroContable('caja', 3),
            ],
            cuentas: ['medio_pago' => '1.1.01'],
        );
    }

    /**
     * Ejecuta SQL que DEBE fallar en PostgreSQL, aislado en un SAVEPOINT para que la
     * transacción envolvente de la prueba siga utilizable. Devuelve el mensaje de error.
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

    public static function autorizadorPermisivo(): Autorizador
    {
        return new class implements Autorizador
        {
            /** @var list<string> */
            public array $verificados = [];

            public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
            {
                $this->verificados[] = $permiso;
            }

            public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
            {
                return true;
            }

            public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void {}
        };
    }

    public static function autorizadorDenegador(): Autorizador
    {
        return new class implements Autorizador
        {
            public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
            {
                throw new AuthorizationException("Sin permiso {$permiso}");
            }

            public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
            {
                return false;
            }

            public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
            {
                throw new AuthorizationException("Sin permiso {$permiso}");
            }
        };
    }
}
