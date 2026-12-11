<?php

namespace Tests\Feature\Gastos\Soporte;

use App\Dominios\Caja\Acciones\InstalarDenominacionesBase;
use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Gastos\Acciones\InstalarCatalogoGastosBase;
use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasBancarias;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Utilidades de las pruebas de Gastos.
 */
final class EscenarioGastos
{
    /** Empresa en contexto con catálogo contable, reglas de Caja y Gastos, denominaciones y catálogo de gastos. */
    public static function empresa(array $atributos = []): Empresa
    {
        $empresa = Empresa::factory()->create($atributos);
        app(ContextoEmpresa::class)->establecer($empresa->id);
        app(InstalarCatalogoBase::class)->ejecutar();
        app(InstalarReglasContablesCaja::class)->ejecutar();
        app(InstalarDenominacionesBase::class)->ejecutar();
        app(InstalarCatalogoGastosBase::class)->ejecutar();

        return $empresa;
    }

    public static function categoria(string $clave): CategoriaGasto
    {
        return CategoriaGasto::query()->where('clave', $clave)->firstOrFail();
    }

    public static function sucursal(): Sucursal
    {
        return Sucursal::factory()->create();
    }

    /**
     * Gasto en borrador creado como lo haría la API.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function gasto(User $solicitante, Sucursal $sucursal, string $subtotal, string $iva = '0.00', string $categoria = 'combustible', MedioPagoGasto $medio = MedioPagoGasto::EfectivoCaja, array $extra = []): Gasto
    {
        return app(ServicioGastos::class)->crear(new DatosGasto(
            sucursalId: $sucursal->id,
            categoriaId: self::categoria($categoria)->id,
            concepto: $extra['concepto'] ?? 'Gasto de prueba',
            subtotal: $subtotal,
            iva: $iva,
            fechaGasto: $extra['fecha'] ?? '2026-12-10',
            medioPago: $medio,
            proveedorId: $extra['proveedor'] ?? null,
            cuentaBancariaId: $extra['cuenta_bancaria'] ?? null,
            montoEmpleado: $extra['monto_empleado'] ?? null,
            observacion: $extra['observacion'] ?? null,
            justificacion: $extra['justificacion'] ?? null,
            alcance: array_key_exists('alcance', $extra) ? $extra['alcance'] : AlcanceAtribucionGasto::Sucursal,
            atribuidoUsuarioId: $extra['atribuido_usuario'] ?? null,
            atribuidoRutaId: $extra['atribuido_ruta'] ?? null,
            prorrateo: $extra['prorrateo'] ?? [],
        ), $solicitante);
    }

    public static function cuentaBancaria(): CuentaBancaria
    {
        $banco = Banco::query()->firstOrCreate(['clave_banxico' => '012'], ['nombre' => 'BBVA', 'codigo_spei' => '40012']);

        return app(ServicioCuentasBancarias::class)->crear([
            'banco' => $banco->uuid,
            'alias' => 'Operativa '.Str::random(5),
            'titular' => 'Financiera Ejemplo SA de CV',
            'numero_cuenta' => (string) random_int(10000000, 99999999),
            'tipo' => 'operativa',
        ]);
    }

    /**
     * Partidas de la póliza de un evento: [codigo => ['cargo' => x, 'abono' => y]] (sumadas por cuenta).
     *
     * @return array<string, array{cargo: string, abono: string}>
     */
    public static function partidas(string $evento, string $uuid): array
    {
        $poliza = Poliza::query()->where('evento_tipo', $evento)->where('evento_uuid', strtolower($uuid))->firstOrFail();
        $filas = DB::select(
            'SELECT c.codigo, SUM(p.cargo)::text AS cargo, SUM(p.abono)::text AS abono
               FROM partidas_contables p JOIN cuentas_contables c ON c.id = p.cuenta_id
              WHERE p.poliza_id = ? GROUP BY c.codigo ORDER BY c.codigo',
            [$poliza->id]
        );
        $resultado = [];
        foreach ($filas as $f) {
            $resultado[(string) $f->codigo] = ['cargo' => (string) $f->cargo, 'abono' => (string) $f->abono];
        }

        return $resultado;
    }

    /** ¿Existe el contra-asiento de la póliza de un evento? */
    public static function reversada(string $evento, string $uuid): bool
    {
        $poliza = Poliza::query()->where('evento_tipo', $evento)->where('evento_uuid', strtolower($uuid))->first();

        return $poliza !== null && Poliza::query()->where('poliza_reversada_id', $poliza->id)->exists();
    }

    /** Ejecuta SQL que DEBE fallar dentro de un SAVEPOINT; devuelve el mensaje. */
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

        throw new \RuntimeException('Se esperaba un error de base de datos.');
    }
}
