<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Controlador delgado de páginas Inertia: solo verifica el permiso de la página y la renderiza.
 * Los datos los pide la página a /api/v1 (cookie Sanctum SPA), donde cada acción vuelve a
 * autorizar con su propio permiso, ámbito y monto.
 *
 * Uso en routes/dominios/<dominio>.php:
 *   Route::get('caja', ControladorPagina::class)->defaults('componente', 'caja/MiCaja')
 *       ->defaults('permiso', 'caja.caja.ver');
 * `->defaults('alguno', [...])` exige al menos uno de la lista.
 * Parámetros de ruta adicionales (p. ej. {credito}) se pasan como props.
 */
final class ControladorPagina
{
    public function __construct(private readonly Autorizador $autorizador) {}

    public function __invoke(Request $request): Response
    {
        $ruta = $request->route();
        $componente = (string) $ruta?->defaults['componente'];
        $permiso = $ruta?->defaults['permiso'] ?? null;

        /** @var User $usuario */
        $usuario = $request->user();

        foreach ((array) $permiso as $p) {
            if (! $this->autorizador->puede($usuario, (string) $p)) {
                throw new AccessDeniedHttpException('No tiene permiso para ver esta página.');
            }
        }

        // `alguno`: basta con uno de la lista (p. ej. cola propia o cola del equipo).
        $alguno = (array) ($ruta?->defaults['alguno'] ?? []);

        if ($alguno !== [] && ! collect($alguno)->contains(fn ($p): bool => $this->autorizador->puede($usuario, (string) $p))) {
            throw new AccessDeniedHttpException('No tiene permiso para ver esta página.');
        }

        $props = [];

        foreach ($ruta?->parameters() ?? [] as $nombre => $valor) {
            if (is_string($valor)) {
                $props[$nombre] = $valor;
            }
        }

        return Inertia::render($componente, $props);
    }
}
