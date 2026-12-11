<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Personas\Soporte\AutorizadorFalso;
use Tests\TestCase;

/*
| Ayudantes compartidos por las pruebas del dominio Personas.
*/

if (! function_exists('personasEnEmpresa')) {
    function personasEnEmpresa(?Empresa $empresa = null): Empresa
    {
        $empresa ??= Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $empresa;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    function registrarFisica(array $extra = []): Persona
    {
        return app(RegistrarPersona::class)->ejecutar($extra + [
            'tipo' => 'fisica',
            'nombres' => 'Juan',
            'primer_apellido' => 'Pérez',
            'segundo_apellido' => 'López',
            'fecha_nacimiento' => '1990-01-01',
        ]);
    }
}

if (! function_exists('autorizadorFalso')) {
    /**
     * @param  list<string>  $denegados
     */
    function autorizadorFalso(array $denegados = []): AutorizadorFalso
    {
        $falso = new AutorizadorFalso($denegados);
        app()->instance(Autorizador::class, $falso);

        return $falso;
    }
}

if (! function_exists('creditosFalsos')) {
    /**
     * Fake de ConsultaCreditosCliente: true solo para los ids de cliente dados.
     *
     * @param  list<int>  $conCredito
     */
    function creditosFalsos(array $conCredito): void
    {
        app()->instance(ConsultaCreditosCliente::class, new class($conCredito) implements ConsultaCreditosCliente
        {
            /** @param list<int> $ids */
            public function __construct(private array $ids) {}

            public function tieneCreditoVigente(int $clienteId): bool
            {
                return in_array($clienteId, $this->ids, true);
            }
        });
    }
}

if (! function_exists('actuarComoUsuarioPersonas')) {
    /**
     * Prepara una prueba HTTP: usuario Sanctum, empresa en contexto y Autorizador falso.
     * El middleware de contexto de Seguridad se omite (tiene sus propias pruebas):
     * aquí la empresa se fija directamente.
     *
     * @param  list<string>  $denegados
     */
    function actuarComoUsuarioPersonas(TestCase $prueba, array $denegados = [], ?Empresa $empresa = null): User
    {
        $prueba->withoutMiddleware(EstablecerContextoEmpresa::class);
        personasEnEmpresa($empresa);
        autorizadorFalso($denegados);
        $usuario = User::factory()->create();
        Sanctum::actingAs($usuario);

        return $usuario;
    }
}
