<?php

declare(strict_types=1);

namespace Tests\Feature\Reportes\Soporte;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use App\Dominios\Reportes\Contratos\ProveedorSnapshotCorte;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;

final class EscenarioReportes
{
    /**
     * @param  array<string, mixed>  $atributos
     */
    public static function empresa(array $atributos = []): Empresa
    {
        $empresa = Empresa::factory()->create($atributos);
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $empresa;
    }

    /**
     * La conexión `reportes` (réplica) es otro PDO y no vería los datos de la transacción de la prueba:
     * se le asigna el mismo PDO. Las consultas siguen registrándose con connectionName = reportes.
     */
    public static function compartirConexionReportes(): void
    {
        $pdo = DB::connection()->getPdo();
        DB::connection('reportes')->setPdo($pdo)->setReadPdo($pdo);
    }

    /**
     * @param  class-string<DefinicionReporte>  $clase
     */
    public static function registrarDefinicion(string $clase): void
    {
        app()->tag([$clase], DefinicionReporte::ETIQUETA);
    }

    public static function registrarFuente(FuenteMovimientosCorte $fuente): void
    {
        $clase = $fuente::class;
        app()->instance($clase, $fuente);
        app()->tag([$clase], FuenteMovimientosCorte::ETIQUETA);
    }

    public static function registrarProveedor(ProveedorSnapshotCorte $proveedor): void
    {
        $clase = $proveedor::class;
        app()->instance($clase, $proveedor);
        app()->tag([$clase], ProveedorSnapshotCorte::ETIQUETA);
    }

    /**
     * Lee un XLSX y devuelve [hoja => filas (arreglos de valores)].
     *
     * @return array<string, list<list<mixed>>>
     */
    public static function leerXlsx(string $contenido): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($ruta, $contenido);
        $lector = new Reader;
        $lector->open($ruta);
        $hojas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            $filas = [];
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            $hojas[$hoja->getName()] = $filas;
        }
        $lector->close();
        @unlink($ruta);

        return $hojas;
    }
}
