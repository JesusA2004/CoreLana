<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Throwable;

/**
 * Ejecuta un proceso de Cobranza en una empresa ({empresa}: uuid o clave) o en todas las activas (--todas),
 * dentro del contexto de cada empresa. Una empresa que falla no detiene a las demás.
 */
trait PorEmpresa
{
    /**
     * @param  Closure(): string  $proceso  devuelve el resumen a imprimir
     */
    protected function porEmpresa(ContextoEmpresa $contexto, Closure $proceso): int
    {
        if ($this->option('todas')) {
            $ids = Empresa::query()->where('estado', 'activa')->orderBy('id')->pluck('id')->all();
        } else {
            $clave = (string) $this->argument('empresa');
            $empresa = Empresa::query()->where('clave', $clave)
                ->when(preg_match('/^[0-9a-f-]{36}$/i', $clave) === 1, fn ($q) => $q->orWhere('uuid', $clave))
                ->first();
            if ($empresa === null) {
                $this->error('Empresa no encontrada.');

                return self::FAILURE;
            }
            $ids = [$empresa->id];
        }

        $fallas = 0;
        foreach ($ids as $empresaId) {
            try {
                $this->info("Empresa {$empresaId}: ".$contexto->ejecutarEn((int) $empresaId, $proceso));
            } catch (Throwable $e) {
                $fallas++;
                $this->error("Empresa {$empresaId}: ".class_basename($e).' '.$e->getMessage());
                report($e);
            }
        }

        return $fallas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
