<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Consola;

use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Concilia el historial de sesiones con las tablas vivas (sessions / personal_access_tokens):
 * marca expiradas las sesiones web vencidas o recolectadas y los tokens vencidos. Programable
 * (p. ej. cada hora); los listados también concilian al consultar.
 */
final class ConciliarSesiones extends Command
{
    protected $signature = 'corelana:sesiones:conciliar';

    protected $description = 'Concilia historial_sesiones con las sesiones web y tokens vigentes';

    public function handle(ServicioSesiones $sesiones): int
    {
        $total = 0;

        DB::table('historial_sesiones')->where('estado', 'activa')->select('usuario_id')->distinct()->orderBy('usuario_id')
            ->chunk(500, function ($filas) use ($sesiones, &$total): void {
                User::query()->whereIn('id', $filas->pluck('usuario_id'))->get()->each(function (User $u) use ($sesiones, &$total): void {
                    $sesiones->conciliar($u);
                    $total++;
                });
            });

        $this->info("Usuarios conciliados: {$total}");

        return self::SUCCESS;
    }
}
