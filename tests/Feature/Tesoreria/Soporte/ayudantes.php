<?php

/*
| Apoyo compartido de las pruebas del dominio Tesorería (se incluye con require_once).
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasBancarias;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** CLABE válidas calculadas a mano (ver tests/Unit/Tesoreria/ValidadorClabeTest.php). */
const CLABE_IXE = '032180000118359719';
const CLABE_BBVA = '012180001234567899';
const CLABE_BANAMEX = '002180000000000009';

if (! class_exists('AutorizadorPruebaTesoreria')) {
    /**
     * Doble del contrato Autorizador: permite todo salvo los permisos denegados (globales o por
     * usuario); verificarAprobacion aplica segregación (nadie aprueba lo propio). Registra lo verificado.
     */
    final class AutorizadorPruebaTesoreria implements Autorizador
    {
        /** @var list<array{0: string, 1: int, 2: string|null}> */
        public array $verificados = [];

        /** @var array<int, list<string>> */
        public array $denegadosPorUsuario = [];

        /**
         * @param  list<string>  $denegados
         */
        public function __construct(public array $denegados = []) {}

        public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            $this->verificados[] = [$permiso, $usuario->id, $monto !== null ? (string) $monto : null];
            if (! $this->puede($usuario, $permiso, $ambito, $monto)) {
                throw new AuthorizationException("Permiso denegado: {$permiso}");
            }
        }

        public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
        {
            return ! in_array($permiso, $this->denegados, true) && ! in_array($permiso, $this->denegadosPorUsuario[$usuario->id] ?? [], true);
        }

        public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            if ($aprobador->id === $solicitanteId) {
                throw new AuthorizationException('Segregación de funciones: no puede aprobar lo propio.');
            }
            $this->verificar($aprobador, $permiso, $ambito, $monto);
        }

        /** @return list<string> */
        public function permisos(): array
        {
            return array_map(fn (array $v) => $v[0], $this->verificados);
        }
    }
}

/**
 * Empresa + usuario autenticado + contexto + autorizador doble.
 *
 * @param  list<string>  $denegados
 * @return array{0: Empresa, 1: User, 2: AutorizadorPruebaTesoreria}
 */
function prepararTesoreria(TestCase $prueba, array $denegados = []): array
{
    $empresa = Empresa::factory()->create();
    $usuario = User::factory()->create();
    app(ContextoEmpresa::class)->establecer($empresa->id);
    $autorizador = new AutorizadorPruebaTesoreria($denegados);
    app()->instance(Autorizador::class, $autorizador);
    $prueba->withoutMiddleware(EstablecerContextoEmpresa::class);
    Sanctum::actingAs($usuario);

    return [$empresa, $usuario, $autorizador];
}

function bancoPrueba(string $clave = '032', string $nombre = 'IXE'): Banco
{
    return Banco::query()->firstOrCreate(['clave_banxico' => $clave], ['nombre' => $nombre, 'codigo_spei' => '40'.$clave]);
}

/**
 * @param  array<string, mixed>  $datos
 */
function cuentaPrueba(array $datos = [], ?string $clabe = CLABE_IXE, string $claveBanco = '032'): CuentaBancaria
{
    static $n = 0;
    $n++;
    $banco = bancoPrueba($claveBanco, 'BANCO '.$claveBanco);

    return app(ServicioCuentasBancarias::class)->crear(array_merge([
        'banco' => $banco->uuid,
        'alias' => 'Cuenta '.$n,
        'titular' => 'Financiera Ejemplo SA de CV',
        'numero_cuenta' => '00011835'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
        'clabe' => $clabe,
        'tipo' => 'concentradora',
    ], $datos));
}

/**
 * Layout CSV: Fecha,Concepto,Referencia,Cargo,Abono,Saldo (d/m/Y, punto decimal, coma de miles).
 *
 * @param  array<string, mixed>  $extra
 */
function layoutCsv(array $extra = []): LayoutEstadoCuenta
{
    return LayoutEstadoCuenta::query()->create(array_merge([
        'nombre' => 'CSV genérico '.uniqid(),
        'formato' => 'csv',
        'delimitador' => ',',
        'filas_encabezado' => 1,
        'formato_fecha' => 'd/m/Y',
        'separador_decimal' => '.',
        'separador_miles' => ',',
        'mapeo' => ['fecha_operacion' => 0, 'concepto' => 1, 'referencia' => 2, 'cargo' => 3, 'abono' => 4, 'saldo' => 5],
    ], $extra));
}

/**
 * Escribe un CSV temporal con encabezado y devuelve la ruta.
 *
 * @param  list<list<string>>  $filas
 */
function csvTemporal(array $filas): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'edocta').'.csv';
    $f = fopen($ruta, 'wb');
    fputcsv($f, ['Fecha', 'Concepto', 'Referencia', 'Cargo', 'Abono', 'Saldo'], ',', '"', '');
    foreach ($filas as $fila) {
        fputcsv($f, $fila, ',', '"', '');
    }
    fclose($f);

    return $ruta;
}
