<?php

namespace App\Nucleo\Tenancy;

use Closure;

/**
 * Middleware de jobs: restaura la empresa con la que se despachó el job.
 *
 * Uso en un job:
 *   public function __construct(public int $empresaId, ...) {}
 *   public function middleware(): array { return [new MantenerContextoEmpresa($this->empresaId)]; }
 *
 * Todo job de negocio DEBE transportar empresa_id explícito (no depender de estado global).
 */
final class MantenerContextoEmpresa
{
    public function __construct(private readonly int $empresaId) {}

    public function handle(object $job, Closure $next): mixed
    {
        $contexto = app(ContextoEmpresa::class);

        return $contexto->ejecutarEn($this->empresaId, fn () => $next($job));
    }
}
