<?php

use App\Dominios\Seguridad\Http\ErroresApi;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Nucleo\Observabilidad\ControladorSalud;
use App\Nucleo\Observabilidad\Correlacion;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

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
    // + núcleo de API (OpenAPI, latido del scheduler para /api/v1/salud): app/Nucleo/Api/{Consola,Escuchas}
    ->withCommands([...(glob(__DIR__.'/../app/Dominios/*/Consola', GLOB_ONLYDIR) ?: []), __DIR__.'/../app/Nucleo/Api/Consola'])
    ->withEvents(discover: [...(glob(__DIR__.'/../app/Dominios/*/Escuchas', GLOB_ONLYDIR) ?: []), __DIR__.'/../app/Nucleo/Api/Escuchas'])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(Correlacion::class);

        // Proxies de confianza: se configuran en AppServiceProvider desde config('corelana.proxies_confianza').

        // El contexto de empresa debe existir ANTES del route-model binding: los modelos
        // multiempresa enlazados implícitamente fallan cerrado sin contexto.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EstablecerContextoEmpresa::class,
        );

        // Sanctum SPA: la UI web (mismo dominio, SANCTUM_STATEFUL_DOMAINS) llama a /api/v1 con la
        // cookie de sesión + XSRF. Las apps móviles siguen usando token Bearer.
        $middleware->statefulApi();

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

        // Sobre único de errores de la API: {error:{codigo,mensaje,detalles,id_correlacion}}.
        ErroresApi::registrar($exceptions);

        // Falta de contexto de empresa = acceso denegado, nunca error 500.
        $exceptions->map(SinContextoEmpresa::class, fn (SinContextoEmpresa $e) => new AccessDeniedHttpException($e->getMessage(), $e));
    })->create();
