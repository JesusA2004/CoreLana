<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Riesgos\Servicios\GeneradorAlertasRiesgo;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;
use Throwable;

/**
 * corelana:riesgos:alertas {empresa}   (uuid o clave)
 * corelana:riesgos:alertas --todas     (programar diario con onOneServer en routes/console.php)
 */
final class GenerarAlertasRiesgo extends Command
{
    protected $signature = 'corelana:riesgos:alertas {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Genera alertas tempranas de riesgo (concentración, atraso creciente, múltiples créditos, garantía cruzada)';

    public function handle(GeneradorAlertasRiesgo $generador, ContextoEmpresa $contexto): int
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
                $nuevas = $contexto->ejecutarEn((int) $empresaId, fn () => $generador->generar());
                $this->info("Empresa {$empresaId}: {$nuevas} alertas nuevas");
            } catch (Throwable $e) {
                $fallas++;
                $this->error("Empresa {$empresaId}: ".class_basename($e).' '.$e->getMessage());
            }
        }

        return $fallas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
