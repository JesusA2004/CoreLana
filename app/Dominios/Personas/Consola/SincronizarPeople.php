<?php

namespace App\Dominios\Personas\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Dominios\Personas\Modelos\IntegracionPeople;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;
use Throwable;

/**
 * corelana:people:sincronizar {empresa}   (uuid o clave de la empresa)
 * corelana:people:sincronizar --todas     (programado cada hora)
 */
final class SincronizarPeople extends Command
{
    protected $signature = 'corelana:people:sincronizar {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas con integración activa} {--completa : Ignora actualizado_desde}';

    protected $description = 'Sincroniza colaboradores (altas, cambios y bajas) desde People';

    public function handle(SincronizadorColaboradores $sincronizador, ContextoEmpresa $contexto): int
    {
        if ($this->option('todas')) {
            $ids = $contexto->ejecutarComoSistema(fn () => IntegracionPeople::query()->where('activa', true)->pluck('empresa_id')->all());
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
                $resumen = $sincronizador->sincronizar((int) $empresaId, (bool) $this->option('completa'));
                $this->info("Empresa {$empresaId}: ".json_encode($resumen));
            } catch (Throwable $e) {
                $fallas++;
                $contexto->ejecutarEn((int) $empresaId, fn () => IntegracionPeople::query()->update(['ultimo_error' => mb_substr($e->getMessage(), 0, 2000)]));
                $this->error("Empresa {$empresaId}: {$e->getMessage()}");
            }
        }

        return $fallas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
