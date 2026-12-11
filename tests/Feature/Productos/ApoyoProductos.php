<?php

/*
| Apoyo compartido de las pruebas del dominio Productos (se incluye con require_once).
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CrearProducto;
use App\Dominios\Productos\Acciones\CrearVersionBorrador;
use App\Dominios\Productos\Acciones\GuardarReglaTasa;
use App\Dominios\Productos\Acciones\PublicarVersion;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

if (! class_exists('AutorizadorPruebaProductos')) {
    /**
     * Doble del contrato Autorizador: permite todo salvo los permisos denegados.
     * verificarAprobacion aplica segregación (el solicitante no aprueba lo propio).
     */
    final class AutorizadorPruebaProductos implements Autorizador
    {
        /** @var list<array{string, int}> */
        public array $verificados = [];

        /**
         * @param  list<string>  $denegados
         */
        public function __construct(public array $denegados = [], public bool $denegarTodo = false) {}

        public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            $this->verificados[] = [$permiso, $usuario->id];
            if (! $this->puede($usuario, $permiso, $ambito, $monto)) {
                throw new AuthorizationException("Permiso denegado: {$permiso}");
            }
        }

        public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
        {
            return ! $this->denegarTodo && ! in_array($permiso, $this->denegados, true);
        }

        public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            if ($aprobador->id === $solicitanteId) {
                throw new AuthorizationException('Segregación de funciones.');
            }
            $this->verificar($aprobador, $permiso, $ambito, $monto);
        }
    }
}

/**
 * Empresa + usuario autenticado + contexto + autorizador doble. Devuelve [empresa, usuario, autorizador].
 *
 * @param  list<string>  $denegados
 * @return array{0: Empresa, 1: User, 2: AutorizadorPruebaProductos}
 */
function prepararProductos(TestCase $prueba, array $denegados = []): array
{
    $empresa = Empresa::factory()->create();
    $usuario = User::factory()->create();
    app(ContextoEmpresa::class)->establecer($empresa->id);
    $autorizador = new AutorizadorPruebaProductos($denegados);
    app()->instance(Autorizador::class, $autorizador);
    $prueba->withoutMiddleware(EstablecerContextoEmpresa::class);
    Sanctum::actingAs($usuario);

    return [$empresa, $usuario, $autorizador];
}

/**
 * Configuración publicable: monto 1,000–20,000, plazo 4–52, semanal/quincenal/mensual,
 * cuota nivelada, tasa base 96 %, moratorio 1.5x, IVA 16 % sobre interés y moratorio.
 *
 * @return array<string, mixed>
 */
function configuracionValidaProducto(): array
{
    return [
        'monto_minimo' => '1000.00',
        'monto_maximo' => '20000.00',
        'plazo_minimo' => 4,
        'plazo_maximo' => 52,
        'frecuencias' => ['semanal', 'quincenal', 'mensual'],
        'metodo_amortizacion' => 'cuota_nivelada',
        'convencion_dias' => 'periodica',
        'tasa_base_anual' => '0.96',
        'tipo_moratorio' => 'factor_ordinaria',
        'factor_moratorio' => '1.5',
        'iva_tasa' => '0.16',
        'iva_sobre_interes' => true,
        'iva_sobre_moratorios' => true,
        'orden_prelacion' => ['iva_interes_moratorio', 'interes_moratorio', 'iva_interes_ordinario', 'interes_ordinario', 'capital'],
        'estrategia_prelacion' => 'por_cuota',
    ];
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $producto
 * @return array{0: ProductoCrediticio, 1: VersionProducto}
 */
function productoConBorrador(array $config = [], array $producto = []): array
{
    $p = app(CrearProducto::class)->ejecutar(array_merge([
        'clave' => 'P'.Str::upper(Str::random(6)),
        'nombre' => 'Crédito semanal',
        'tipo' => 'individual',
    ], $producto));
    $v = app(CrearVersionBorrador::class)->ejecutar($p);
    $v = app(ActualizarVersionBorrador::class)->ejecutar($v, array_merge(configuracionValidaProducto(), $config));

    return [$p->fresh(), $v];
}

/**
 * @param  array<string, mixed>  $datos
 */
function reglaTasa(VersionProducto $v, array $datos): ReglaTasa
{
    return app(GuardarReglaTasa::class)->ejecutar($v, $datos);
}

function publicarVersion(VersionProducto $v, User $usuario): VersionProducto
{
    return app(PublicarVersion::class)->ejecutar($v, $usuario);
}
