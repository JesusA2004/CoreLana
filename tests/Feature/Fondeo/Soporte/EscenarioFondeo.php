<?php

namespace Tests\Feature\Fondeo\Soporte;

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Fondeo\Acciones\InstalarReglasFondeo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Servicios\ServicioDisposiciones;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Utilidades compartidas por las pruebas de Fondeo.
 */
final class EscenarioFondeo
{
    /** Empresa en contexto con catálogo base y reglas de fondeo instaladas. */
    public static function empresa(): Empresa
    {
        $empresa = Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);
        app(InstalarCatalogoBase::class)->ejecutar();
        app(InstalarReglasFondeo::class)->ejecutar();

        return $empresa;
    }

    /**
     * @param  array<string, mixed>  $fuente
     * @param  array<string, mixed>  $linea
     */
    public static function linea(array $linea = [], array $fuente = []): LineaFondeo
    {
        $f = FuenteFondeo::factory()->create($fuente);

        return LineaFondeo::factory()->create(['fuente_fondeo_id' => $f->id] + $linea)->refresh();
    }

    /**
     * Disposición de referencia calculable a mano: 30E/360, capital constante mensual.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function disponer(LineaFondeo $linea, string $monto, array $extra = []): DisposicionFondeo
    {
        return app(ServicioDisposiciones::class)->disponer($linea, $extra + [
            'monto' => $monto,
            'fecha_disposicion' => '2026-01-15',
            'plazo' => 3,
            'frecuencia' => 'mensual',
            'metodo_amortizacion' => 'capital_constante',
            'convencion_dias' => '30_360',
            'tasa_anual' => '0.12',
            'cuenta_contable_banco' => '1.1.02',
        ]);
    }

    /**
     * Saldo (cargos − abonos) de una cuenta en pólizas contabilizadas.
     */
    public static function saldoCuenta(string $codigo): string
    {
        $fila = DB::selectOne(
            "SELECT coalesce(sum(p.cargo),0) - coalesce(sum(p.abono),0) AS saldo
               FROM partidas_contables p
               JOIN cuentas_contables c ON c.id = p.cuenta_id
               JOIN polizas po ON po.id = p.poliza_id
              WHERE c.codigo = ? AND po.estado = 'contabilizada' AND p.empresa_id = ?",
            [$codigo, app(ContextoEmpresa::class)->idRequerido()]
        );

        return (string) $fila->saldo;
    }
}
