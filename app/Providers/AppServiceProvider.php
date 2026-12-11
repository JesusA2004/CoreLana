<?php

namespace App\Providers;

use App\Dominios\Gastos\Servicios\FuenteGastosConciliables;
use App\Dominios\Impresion\Servicios\ProveedorPlantillasTicket;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Sincronizacion\Contratos\ProveedorPaqueteSincronizacion;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Contexto de empresa reiniciado por solicitud/job (seguro con Octane y workers).
        $this->app->scoped(ContextoEmpresa::class);

        // Autorización de negocio (dominio Seguridad).
        $this->app->scoped(Autorizador::class, AutorizadorCoreLana::class);

        // Integraciones entre dominios (contratos con etiqueta). Tesorería ya incluye sus propias
        // fuentes; aquí se registran las de OTROS dominios (Pagos, Caja, Desembolsos… al integrarse).
        $this->app->tag([FuenteGastosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);

        // Paquete offline: secciones aportadas por otros dominios (Sincronización trae las suyas).
        $this->app->tag([ProveedorPlantillasTicket::class], ProveedorPaqueteSincronizacion::ETIQUETA);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Fuera de producción: detectar N+1, atributos inexistentes y asignación masiva silenciosa.
        Model::shouldBeStrict(! app()->isProduction());

        // Superadministrador de plataforma (bandera, no rol): pasa los Gate de Laravel.
        // La autorización de negocio usa Autorizador, que además audita cada uso.
        Gate::before(fn ($usuario) => $usuario instanceof User && $usuario->esSuperadministrador() ? true : null);

        // Proxies de confianza (balanceador) para IP real y esquema HTTPS correctos.
        /** @var list<string> $proxies */
        $proxies = config('corelana.proxies_confianza', []);
        if ($proxies !== []) {
            TrustProxies::at($proxies);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
