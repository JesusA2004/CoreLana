<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Middleware\HandleAppearance;
use App\Nucleo\Observabilidad\ControladorSalud;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Support\Facades\Route;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Nucleo\Observabilidad\Correlacion;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Readiness (/listo) fuera del grupo web: sin sesión, cookies ni CSRF.
        then: function () {
            Route::get('/listo', ControladorSalud::class)->name('salud.listo');
        },
    )
    // Comandos y listeners de cada dominio: app/Dominios/<Dominio>/{Consola,Escuchas}
    ->withCommands(glob(__DIR__.'/../app/Dominios/*/Consola', GLOB_ONLYDIR) ?: [])
    ->withEvents(discover: glob(__DIR__.'/../app/Dominios/*/Escuchas', GLOB_ONLYDIR) ?: [])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(Correlacion::class);

        // Proxies de confianza: solo las subredes del balanceador (TRUSTED_PROXIES="10.0.0.0/8,...").
        $proxies = array_filter(explode(',', (string) env('TRUSTED_PROXIES', '')));
        if ($proxies !== []) {
            $middleware->trustProxies(at: $proxies);
        }

        // El contexto de empresa debe existir ANTES del route-model binding: los modelos
        // multiempresa enlazados implícitamente fallan cerrado sin contexto.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EstablecerContextoEmpresa::class,
        );

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Falta de contexto de empresa = acceso denegado, nunca error 500.
        $exceptions->map(SinContextoEmpresa::class, fn (SinContextoEmpresa $e) => new AccessDeniedHttpException($e->getMessage(), $e));
    })->create();
