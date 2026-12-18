<?php

/*
| Apoyo compartido de las pruebas de Originación (require_once).
| Dobles: Autorizador (permite todo salvo denegados; segregación capturista ≠ aprobador),
| GeneradorPdfFalso, ConsultaExposicionCliente configurable. Sin proveedores reales.
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\AprobarSolicitud;
use App\Dominios\Originacion\Acciones\CapturarSolicitud;
use App\Dominios\Originacion\Acciones\ConcluirInvestigacion;
use App\Dominios\Originacion\Acciones\DictaminarSolicitud;
use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\EvaluarSolicitud;
use App\Dominios\Originacion\Acciones\GestionarVisitas;
use App\Dominios\Originacion\Acciones\RegistrarEstudioSocioeconomico;
use App\Dominios\Originacion\Acciones\ValidarMesaControl;
use App\Dominios\Originacion\Contratos\ConsultaExposicionCliente;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Dominios\Riesgos\Servicios\ServicioPoliticasRiesgo;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\GeneradorPdfFalso;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../../Productos/ApoyoProductos.php';

if (! class_exists('AutorizadorPruebaOriginacion')) {
    final class AutorizadorPruebaOriginacion implements Autorizador
    {
        /** @var list<array{string, int, string|null}> */
        public array $verificados = [];

        /** @var array<int, string> límite de aprobación por usuario (monto máximo) */
        public array $limites = [];

        /**
         * @param  list<string>  $denegados
         * @param  array<int, list<string>>  $denegadosPorUsuario
         */
        public function __construct(public array $denegados = [], public array $denegadosPorUsuario = []) {}

        public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            $this->verificados[] = [$permiso, $usuario->id, $monto === null ? null : (string) $monto];
            if (! $this->puede($usuario, $permiso, $ambito, $monto)) {
                throw new AuthorizationException("Permiso denegado: {$permiso}");
            }
        }

        public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
        {
            if (in_array($permiso, $this->denegados, true) || in_array($permiso, $this->denegadosPorUsuario[$usuario->id] ?? [], true)) {
                return false;
            }
            if ($monto !== null && isset($this->limites[$usuario->id]) && $monto->isGreaterThan(BigDecimal::of($this->limites[$usuario->id]))) {
                return false;
            }

            return true;
        }

        public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            if ($aprobador->id === $solicitanteId) {
                throw new AuthorizationException('Segregación de funciones.');
            }
            $this->verificar($aprobador, $permiso, $ambito, $monto);
        }
    }

    final class ExposicionPrueba implements ConsultaExposicionCliente
    {
        public function __construct(public int $creditos = 0, public string $saldo = '0.00') {}

        public function creditosActivos(int $clienteId): int
        {
            return $this->creditos;
        }

        public function exposicion(int $clienteId): BigDecimal
        {
            return BigDecimal::of($this->saldo);
        }
    }
}

/**
 * Contexto de prueba: empresa, sucursal, capturista autenticado, dobles registrados.
 *
 * Con $empresa se reutiliza una empresa ya creada (p. ej. la de otro escenario de prueba).
 *
 * @param  list<string>  $denegados
 * @return array{empresa: Empresa, sucursal: Sucursal, usuario: User, autorizador: AutorizadorPruebaOriginacion, pdf: GeneradorPdfFalso, exposicion: ExposicionPrueba}
 */
function prepararOriginacion(TestCase $prueba, array $denegados = [], ?Empresa $empresa = null): array
{
    // Fecha fija: la captura del caso verificado a mano (desembolso 2026-01-15) es anterior.
    Carbon::setTestNow('2026-01-10 16:00:00');
    $empresa ??= Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($empresa->id);
    $sucursal = Sucursal::factory()->create(['prefijo_contrato' => 'ORI']);
    $usuario = usuarioOriginacion($empresa);

    $autorizador = new AutorizadorPruebaOriginacion($denegados);
    app()->instance(Autorizador::class, $autorizador);
    $pdf = new GeneradorPdfFalso;
    app()->instance(GeneradorPdf::class, $pdf);
    $exposicion = new ExposicionPrueba;
    app()->instance(ConsultaExposicionCliente::class, $exposicion);
    Storage::fake((string) config('documentos.disco', 'local'));

    $prueba->withoutMiddleware(EstablecerContextoEmpresa::class);
    Sanctum::actingAs($usuario);
    politicaRiesgoOriginacion($usuario);

    return compact('empresa', 'sucursal', 'usuario', 'autorizador', 'pdf', 'exposicion');
}

/**
 * Política de riesgo general publicada (EvaluarSolicitud falla cerrado sin política). Regla siempre
 * disponible (variable propia de Riesgos): persona fuera de listas de control ⇒ aprobar.
 */
function politicaRiesgoOriginacion(User $usuario): PoliticaRiesgo
{
    // RefreshDatabase envuelve la prueba en una transacción: ese es el nivel "exterior" (ADR 0006).
    config()->set('riesgos.buro.nivel_transaccion_base', DB::transactionLevel());
    $servicio = app(ServicioPoliticasRiesgo::class);
    $politica = $servicio->crear(['clave' => 'general-originacion', 'nombre' => 'Política general', 'reglas' => [
        ['clave' => 'lista', 'variable' => 'en_lista_control', 'operador' => '=', 'valor' => '0', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Persona en lista de control.'],
    ]], $usuario->id);

    return $servicio->publicar($politica, $usuario->id);
}

/** Usuario interno con asignación activa (nivel empresa) en la empresa. */
function usuarioOriginacion(Empresa $empresa): User
{
    $u = User::factory()->create();
    asignarAmbito($u, $empresa);
    app(ContextoEmpresa::class)->establecer($empresa->id);

    return $u->fresh() ?? $u;
}

/**
 * Producto publicado SIN IVA, tasa 12 % anual, monto 1,000–20,000, plazo 4–52 (semanal/
 * quincenal/mensual). $niveles: niveles de autorización por monto.
 *
 * @param  array<string, mixed>  $config
 * @param  list<array<string, mixed>>|null  $niveles
 * @return array{0: ProductoCrediticio, 1: VersionProducto}
 */
function productoOriginacion(User $usuario, array $config = [], ?array $niveles = null): array
{
    [$p, $v] = productoConBorrador(array_merge([
        'iva_tasa' => '0',
        'iva_sobre_interes' => false,
        'iva_sobre_moratorios' => false,
        'orden_prelacion' => ['interes_moratorio', 'interes_ordinario', 'capital'],
        'tasa_base_anual' => '0.12',
    ], $config));
    app(ActualizarVersionBorrador::class)->ejecutar($v, ['niveles_autorizacion' => $niveles ?? [
        ['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => '15000.00', 'instancia' => 'gerente_sucursal', 'aprobaciones_requeridas' => 1],
        ['nivel' => 2, 'monto_desde' => '15000.01', 'monto_hasta' => null, 'instancia' => 'comite', 'aprobaciones_requeridas' => 1],
    ]]);
    publicarVersion($v, $usuario);

    return [$p->fresh(), $v->fresh()];
}

/** Cliente (persona física) con datos aleatorios. */
function clienteOriginacion(?Sucursal $sucursal = null, array $persona = []): Cliente
{
    $p = app(RegistrarPersona::class)->ejecutar(array_merge([
        'tipo' => 'fisica',
        'nombres' => fake()->firstName(),
        'primer_apellido' => fake()->lastName(),
        'segundo_apellido' => fake()->lastName(),
        'fecha_nacimiento' => fake()->dateTimeBetween('-60 years', '-25 years')->format('Y-m-d'),
    ], $persona));

    return app(GestionarRoles::class)->altaCliente($p, array_filter(['sucursal_id' => $sucursal?->id, 'segmento' => 'A']));
}

/**
 * Datos para CapturarSolicitud::ejecutar.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function datosCaptura(Cliente $cliente, ProductoCrediticio $producto, Sucursal $sucursal, array $extra = []): array
{
    return array_merge([
        'cliente_id' => $cliente->id,
        'producto' => $producto,
        'sucursal_id' => $sucursal->id,
        'monto' => '10000.00',
        'plazo' => 12,
        'frecuencia' => 'mensual',
        'destino' => 'capital_trabajo',
        'canal' => 'sucursal',
        'fecha_desembolso_estimada' => '2026-01-15',
    ], $extra);
}

/**
 * Payload API de alta de solicitud.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function payloadSolicitud(Cliente $cliente, ProductoCrediticio $producto, Sucursal $sucursal, array $extra = []): array
{
    return array_merge([
        'cliente' => $cliente->uuid,
        'producto' => $producto->uuid,
        'sucursal' => $sucursal->uuid,
        'monto' => '10000.00',
        'plazo' => 12,
        'frecuencia' => 'mensual',
        'destino' => 'capital_trabajo',
        'canal' => 'sucursal',
        'fecha_desembolso_estimada' => '2026-01-15',
    ], $extra);
}

function capturar(Cliente $cliente, ProductoCrediticio $producto, Sucursal $sucursal, User $usuario, array $extra = []): SolicitudCredito
{
    return app(CapturarSolicitud::class)->ejecutar(datosCaptura($cliente, $producto, $sucursal, $extra), $usuario);
}

/**
 * Lleva una solicitud capturada hasta dictaminada (con estudio, visita y evaluación).
 * Devuelve el analista (dictaminador).
 *
 * @param  array<string, mixed>  $estudio
 */
function llevarADictaminada(SolicitudCredito $s, User $operador, Empresa $empresa, array $estudio = [], string $recomendacion = 'aprobar'): User
{
    app(EnviarARevision::class)->ejecutar($s, $operador);
    app(ValidarMesaControl::class)->ejecutar($s, $operador);
    app(RegistrarEstudioSocioeconomico::class)->ejecutar($s, array_merge([
        'ingreso_principal_mensual' => '15000.00',
        'otros_ingresos_mensuales' => '0.00',
        'gastos_familiares_mensuales' => '5000.00',
        'renta_vivienda_mensual' => '0.00',
        'pagos_deudas_mensuales' => '0.00',
        'otros_egresos_mensuales' => '0.00',
        'fuente_ingresos' => 'negocio_propio',
    ], $estudio), $operador);
    $visitas = app(GestionarVisitas::class);
    $visita = $visitas->programar($s, ['tipo' => 'domicilio', 'programada_para' => now()->addDay()->toIso8601String(), 'investigador_usuario_id' => $operador->id], $operador);
    $visitas->registrarResultado($visita, ['resultado' => 'positiva'], $operador);
    app(ConcluirInvestigacion::class)->ejecutar($s, $operador);
    app(EvaluarSolicitud::class)->ejecutar($s, $operador);

    $analista = usuarioOriginacion($empresa);
    app(DictaminarSolicitud::class)->ejecutar($s, ['recomendacion' => $recomendacion, 'justificacion' => 'Capacidad de pago suficiente y visita positiva.'], $analista);

    return $analista;
}

/** Aprueba con un usuario nuevo (no participante). */
function aprobarConNuevo(SolicitudCredito $s, Empresa $empresa): User
{
    $aprobador = usuarioOriginacion($empresa);
    app(AprobarSolicitud::class)->ejecutar($s, $aprobador);

    return $aprobador;
}

function claveIdem(): array
{
    return ['Idempotency-Key' => (string) Str::uuid()];
}
