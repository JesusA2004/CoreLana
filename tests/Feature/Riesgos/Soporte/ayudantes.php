<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Permisos;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Ayudantes de las pruebas del dominio Riesgos. Nunca se llama a un proveedor real:
| simulador determinista o Http::fake.
*/

if (! function_exists('riesgosEmpresa')) {
    function riesgosEmpresa(?Empresa $empresa = null): Empresa
    {
        $empresa ??= Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);
        // RefreshDatabase envuelve cada prueba en una transacción: ese es el nivel "exterior".
        config()->set('riesgos.buro.nivel_transaccion_base', DB::transactionLevel());

        return $empresa;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    function personaRiesgo(array $extra = []): Persona
    {
        return app(RegistrarPersona::class)->ejecutar($extra + [
            'tipo' => 'fisica',
            'nombres' => 'Juan',
            'primer_apellido' => 'Pérez',
            'segundo_apellido' => 'López',
            'fecha_nacimiento' => '1990-01-01',
            'curp' => 'PELJ900101HDFRPN09',
        ]);
    }

    function consentimientoBuro(Persona $persona, ?CarbonImmutable $otorgado = null, string $tipo = 'consulta_buro', ?CarbonImmutable $revocado = null): Consentimiento
    {
        return Consentimiento::create([
            'persona_id' => $persona->id,
            'tipo' => $tipo,
            'version_texto' => 'v1',
            'hash_texto' => hash('sha256', 'Autorizo la consulta de mi historial crediticio'),
            'medio' => 'firma_autografa',
            'otorgado_en' => $otorgado ?? CarbonImmutable::now()->subDay(),
            'revocado_en' => $revocado,
            'motivo_revocacion' => $revocado !== null ? 'Revocado por el titular' : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    function configurarSimulador(array $extra = []): ConfiguracionBuroEmpresa
    {
        $proveedor = CatalogoProveedorBuro::query()->where('clave', 'simulador')->firstOrFail();

        return ConfiguracionBuroEmpresa::create($extra + [
            'proveedor_buro_id' => $proveedor->id,
            'ambiente' => AmbienteBuro::Sandbox,
            'activo' => true,
            'limite_consultas_dia' => 100,
            'costo_consulta' => '35.50',
            'ventana_reutilizacion_dias' => 30,
        ]);
    }

    /**
     * Consulta ya realizada con valores conocidos (para probar políticas sin depender del simulador).
     *
     * @param  array<string, mixed>  $valores
     */
    function consultaConocida(Persona $persona, array $valores, ?User $usuario = null): ConsultaBuro
    {
        $config = ConfiguracionBuroEmpresa::query()->first() ?? configurarSimulador();
        $usuario ??= User::factory()->create();
        $consulta = new ConsultaBuro($valores + [
            'folio' => 'BURT'.Str::upper(Str::random(8)),
            'persona_id' => $persona->id,
            'proveedor_buro_id' => $config->proveedor_buro_id,
            'configuracion_buro_empresa_id' => $config->id,
            'ambiente' => 'sandbox',
            'tipo' => 'informe_completo',
            'consentimiento_id' => consentimientoBuro($persona)->id,
            'solicitada_por' => $usuario->id,
            'estado' => 'exitosa',
            'alertas' => [],
            'costo' => '0',
            'solicitada_en' => CarbonImmutable::now(),
            'respondida_en' => CarbonImmutable::now(),
        ]);
        $consulta->save();

        return $consulta;
    }

    /** @return list<string> */
    function permisosRiesgos(): array
    {
        return array_keys(Permisos::definiciones());
    }
}
