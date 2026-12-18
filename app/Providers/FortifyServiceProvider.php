<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Dominios\Seguridad\Http\Autenticacion\RespuestaInicioSesion;
use App\Dominios\Seguridad\Http\Autenticacion\RespuestaRecuperacionGenerica;
use App\Dominios\Seguridad\Http\Autenticacion\VerificarBloqueoCuenta;
use App\Dominios\Seguridad\Http\Solicitudes\SolicitudInicioSesionWeb;
use App\Dominios\Seguridad\Http\Solicitudes\SolicitudRecuperarContrasena;
use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Inicio de sesión endurecido (docs/seguridad.md, "Inicio de sesión"): validación barata y campo
        // trampa antes de tocar la base; recuperación de contraseña con respuesta genérica.
        $this->app->bind(LoginRequest::class, SolicitudInicioSesionWeb::class);
        $this->app->bind(SendPasswordResetLinkRequest::class, SolicitudRecuperarContrasena::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, RespuestaRecuperacionGenerica::class);
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, RespuestaRecuperacionGenerica::class);
        // Tras iniciar sesión se regresa a la ruta que se intentaba abrir (url.intended, solo rutas locales).
        $this->app->singleton(LoginResponse::class, RespuestaInicioSesion::class);
        $this->app->singleton(TwoFactorLoginResponse::class, RespuestaInicioSesion::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configurarAutenticacion();
    }

    /**
     * Pipeline web: bloqueo temporal de la cuenta (solo caché) → [2FA opcional] → verificación con
     * GuardiaInicioSesion (hash ficticio si el correo no existe; mismo mensaje para cuenta bloqueada
     * o dada de baja) → sesión. Los límites por correo+IP e IP los aplica la ruta (throttle:login).
     */
    private function configurarAutenticacion(): void
    {
        Fortify::authenticateUsing(function (Request $request) {
            $correo = $request->input(Fortify::username());
            $contrasena = $request->input('password');

            return is_string($correo) && is_string($contrasena)
                ? app(GuardiaInicioSesion::class)->autenticar($correo, $contrasena, 'web')
                : null;
        });

        Fortify::authenticateThrough(fn (Request $request) => array_filter([
            VerificarBloqueoCuenta::class,
            Features::enabled(Features::twoFactorAuthentication()) ? RedirectsIfTwoFactorAuthenticatable::class : null,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ]));
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmarContrasena'));

    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {

        // 5/min por correo+IP y 20/min por IP; respuesta en español con Retry-After.
        RateLimiter::for('login', fn (Request $request) => GuardiaInicioSesion::limites(
            $request, Fortify::username(), 'web-login',
            fn (Request $r, int $segundos, array $cabeceras) => GuardiaInicioSesion::respuestaEsperaWeb($r, $segundos, Fortify::username(), $cabeceras),
        ));

        RateLimiter::for('recuperar-contrasena', fn (Request $request) => GuardiaInicioSesion::limites(
            $request, Fortify::email(), 'web-recuperacion',
            fn (Request $r, int $segundos, array $cabeceras) => GuardiaInicioSesion::respuestaEsperaWeb($r, $segundos, Fortify::email(), $cabeceras),
        ));

        RateLimiter::for('login-api', fn (Request $request) => GuardiaInicioSesion::limites(
            $request, 'correo', 'api-login',
            fn (Request $r, int $segundos, array $cabeceras) => GuardiaInicioSesion::respuestaEsperaApi($segundos, $cabeceras),
        ));

    }
}
