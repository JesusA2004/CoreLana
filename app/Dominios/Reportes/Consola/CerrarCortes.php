<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Consola;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cierra cortes por empresa. Sin --fecha usa AYER en la zona horaria de cada empresa. Idempotente:
 * un corte ya cerrado se omite y uno en `cerrando` se reanuda. Programación sugerida (docs/cortes.md):
 *   Schedule::command('corelana:cortes:cerrar --tipo=cartera,cobranza')->dailyAt('00:30')->withoutOverlapping()->onOneServer();
 */
final class CerrarCortes extends Command
{
    protected $signature = 'corelana:cortes:cerrar {--empresa= : clave o uuid de la empresa (todas las activas si se omite)} {--tipo=cartera,cobranza : tipos separados por coma} {--fecha= : fecha de corte Y-m-d}';

    protected $description = 'Cierra cortes (asigna movimientos registrados antes del cierre y genera snapshots inmutables)';

    public function handle(ServicioCortes $cortes, ContextoEmpresa $contexto): int
    {
        $tipos = array_map(fn (string $t) => TipoCorte::from(trim($t)), array_filter(explode(',', (string) $this->option('tipo'))));
        $empresas = DB::table('empresas')->where('estado', 'activa')
            ->when($this->option('empresa'), fn ($q, $e) => Str::isUuid((string) $e) ? $q->where('uuid', $e) : $q->where('clave', $e))
            ->orderBy('id')->get(['id', 'clave', 'zona_horaria']);
        $errores = 0;
        foreach ($empresas as $empresa) {
            $fecha = $this->option('fecha')
                ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('fecha'))
                : CarbonImmutable::now((string) $empresa->zona_horaria)->subDay()->startOfDay();
            if (! $fecha instanceof CarbonImmutable) {
                $this->error('Fecha inválida.');

                return self::INVALID;
            }
            foreach ($tipos as $tipo) {
                try {
                    $corte = $contexto->ejecutarEn((int) $empresa->id, fn () => $cortes->cerrar($tipo, $fecha));
                    $this->info("{$empresa->clave} {$tipo->value} {$fecha->toDateString()}: {$corte->estado->value}");
                } catch (Throwable $e) {
                    $errores++;
                    $this->error("{$empresa->clave} {$tipo->value} {$fecha->toDateString()}: {$e->getMessage()}");
                }
            }
        }

        return $errores === 0 ? self::SUCCESS : self::FAILURE;
    }
}
