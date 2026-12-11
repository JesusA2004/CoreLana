<?php

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\CuotaParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Contacto;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
| Ayudantes de las pruebas del dominio Comunicaciones (prefijo com*).
*/

if (! function_exists('comEmpresa')) {
    /** Crea una empresa y la deja en contexto. */
    function comEmpresa(array $atributos = []): Empresa
    {
        $empresa = Empresa::factory()->create($atributos);
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $empresa;
    }

    /**
     * Usuario interno con asignación en la empresa (y los permisos indicados).
     *
     * @param  list<string>  $permisos
     */
    function comInterno(Empresa $empresa, array $permisos = ['comunicaciones.notificacion.ver_propio'], array $atributos = []): User
    {
        $usuario = User::factory()->create($atributos);
        usuarioConPermisos($empresa, $permisos, null, $usuario);
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $usuario;
    }

    /**
     * Cliente: persona + usuario de app (tipo cliente) + correo de contacto.
     *
     * @param  list<string>  $consentimientos
     * @param  list<string>  $permisos  permisos spatie directos (rol de la empresa)
     * @return array{0: Persona, 1: User}
     */
    function comCliente(Empresa $empresa, array $consentimientos = [], ?string $correo = 'cliente@example.com', array $permisos = [], bool $conUsuario = true, string $nombre = 'María Hernández López'): array
    {
        return enEmpresa($empresa, function () use ($empresa, $consentimientos, $correo, $permisos, $conUsuario, $nombre) {
            $persona = Persona::factory()->create(['nombre_completo' => $nombre]);
            if ($correo !== null) {
                Contacto::query()->create(['persona_id' => $persona->id, 'tipo' => 'correo', 'valor_cifrado' => $correo, 'principal' => true, 'vigente' => true]);
            }
            Contacto::query()->create(['persona_id' => $persona->id, 'tipo' => 'celular', 'valor_cifrado' => '5512345678', 'principal' => true, 'vigente' => true]);
            foreach ($consentimientos as $tipo) {
                comConsentir($persona, $tipo);
            }

            $usuario = null;
            if ($conUsuario) {
                $usuario = User::factory()->create(['email' => 'app.'.Str::lower(Str::random(8)).'@example.com']);
                DB::table('users')->where('id', $usuario->id)->update(['tipo_usuario' => 'cliente', 'persona_id' => $persona->id, 'empresa_id' => $empresa->id]);
                $usuario->refresh();

                if ($permisos !== []) {
                    $rol = crearRolConPermisos($empresa, $permisos);
                    DB::table('model_has_roles')->insert(['role_id' => $rol->id, 'model_type' => $usuario->getMorphClass(), 'model_id' => $usuario->id, 'empresa_id' => $empresa->id]);
                }
            }

            return [$persona, $usuario];
        });
    }

    function comConsentir(Persona $persona, string $tipo): Consentimiento
    {
        return Consentimiento::query()->create([
            'persona_id' => $persona->id,
            'tipo' => $tipo,
            'version_texto' => 'v1',
            'hash_texto' => hash('sha256', 'texto '.$tipo),
            'medio' => 'app',
            'otorgado_en' => CarbonImmutable::now()->subDay(),
        ]);
    }

    /**
     * Cuenta de servicio de prueba con llave RSA real (generada una vez por proceso).
     *
     * @return array<string, string>
     */
    function comCuentaServicio(): array
    {
        static $pem = null;
        if ($pem === null) {
            $llave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($llave, $pem);
        }

        return [
            'type' => 'service_account',
            'project_id' => 'corelana-prueba',
            'client_email' => 'push@corelana-prueba.iam.gserviceaccount.com',
            'private_key' => $pem,
            'token_uri' => 'https://atacante.example/token',
        ];
    }

    function comConfigurarFcm(Empresa $empresa): void
    {
        app(ConfiguracionComunicaciones::class)->guardarCuentaServicioFcm($empresa->id, comCuentaServicio(), null);
    }

    /**
     * Sustituye la fuente de cuotas (dominio Créditos) por un doble que registra los filtros recibidos.
     *
     * @param  list<CuotaParaRecordatorio>  $cuotas
     */
    function comCuotasFalsas(array $cuotas): object
    {
        $falsa = new class($cuotas) implements ConsultaCuotasParaRecordatorio
        {
            /** @var list<array{filtro: FiltroAudienciaRecordatorio, fecha: string, empresa: int|null}> */
            public array $llamadas = [];

            /** @param list<CuotaParaRecordatorio> $cuotas */
            public function __construct(public array $cuotas) {}

            public function cuotas(FiltroAudienciaRecordatorio $filtro, CarbonImmutable $fechaReferencia): iterable
            {
                $this->llamadas[] = ['filtro' => $filtro, 'fecha' => $fechaReferencia->toDateString(), 'empresa' => app(ContextoEmpresa::class)->id()];

                yield from $this->cuotas;
            }
        };
        app()->instance(ConsultaCuotasParaRecordatorio::class, $falsa);

        return $falsa;
    }

    function comCuota(Persona $persona, string $vence, array $extra = []): CuotaParaRecordatorio
    {
        return new CuotaParaRecordatorio(...$extra + [
            'cuotaUuid' => (string) Str::uuid7(),
            'creditoUuid' => (string) Str::uuid7(),
            'creditoFolio' => 'CR-000123',
            'personaId' => $persona->id,
            'clienteNombre' => $persona->nombre_completo,
            'monto' => '1250.50',
            'fechaVencimiento' => $vence,
            'numeroCuota' => 3,
            'referenciaPago' => 'REF123',
            'clabeEnmascarada' => '************1234',
            'bancoDeposito' => 'Banco Ejemplo',
        ]);
    }

    /** Prueba HTTP: usuario Sanctum, empresa en contexto, Autorizador REAL, sin middleware de contexto. */
    function comActuarComo(TestCase $prueba, User $usuario, Empresa $empresa): void
    {
        $prueba->withoutMiddleware(EstablecerContextoEmpresa::class);
        app('auth')->forgetGuards();
        // Sin token simulado: el Autorizador real valida empresa/dispositivo del token cuando existe.
        $prueba->actingAs($usuario, 'sanctum');
        app(ContextoEmpresa::class)->establecer($empresa->id);
    }

    function comEvento(Empresa $empresa, string $tipo, array $carga, ?string $uuid = null): EventoOutbox
    {
        return new EventoOutbox($uuid ?? (string) Str::uuid7(), $empresa->id, $tipo, 'prueba', 1, $carga, null);
    }
}
