<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Servicios\SincronizadorPermisos;
use Illuminate\Console\Command;

final class SincronizarPermisos extends Command
{
    protected $signature = 'corelana:permisos:sincronizar
        {--roles-base : Crear/completar los roles base en todas las empresas activas}
        {--eliminar-huerfanos : Eliminar permisos que ya no existen en ningún catálogo}';

    protected $description = 'Sincroniza los catálogos app/Dominios/*/Permisos.php con las tablas de permisos (idempotente).';

    public function handle(SincronizadorPermisos $sincronizador, CrearRolesBaseEmpresa $rolesBase): int
    {
        $r = $sincronizador->sincronizar((bool) $this->option('eliminar-huerfanos'));

        $this->info("Permisos: {$r['total']} en catálogos · {$r['creados']} creados · {$r['actualizados']} actualizados · {$r['sin_cambios']} sin cambios.");

        if ($r['huerfanos'] !== []) {
            $verbo = $r['eliminados'] > 0 ? 'eliminados' : 'sin catálogo (use --eliminar-huerfanos)';
            $this->warn(count($r['huerfanos'])." permisos {$verbo}: ".implode(', ', array_slice($r['huerfanos'], 0, 20)));
        }

        if ($this->option('roles-base')) {
            Empresa::query()->where('estado', 'activa')->orderBy('id')->each(function (Empresa $empresa) use ($rolesBase): void {
                $agregados = array_sum($rolesBase->ejecutar($empresa));
                $this->line("Roles base de {$empresa->clave}: {$agregados} permisos agregados.");
            });
        }

        return self::SUCCESS;
    }
}
