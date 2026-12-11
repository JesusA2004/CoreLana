<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Reasigna un dispositivo a otro usuario (o lo libera). Cierra las sesiones existentes del equipo.
 */
final class AsignarDispositivo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(Dispositivo $dispositivo, ?User $usuario): Dispositivo
    {
        return DB::transaction(function () use ($dispositivo, $usuario): Dispositivo {
            /** @var Dispositivo $d */
            $d = Dispositivo::query()->whereKey($dispositivo->id)->lockForUpdate()->firstOrFail();
            $anterior = $d->usuario_id;
            $d->usuario_id = $usuario?->id;
            $d->save();

            DB::table('personal_access_tokens')->where('dispositivo_id', $d->id)->delete();

            $this->auditoria->registrar('organizacion.dispositivo.asignado', $d, ['usuario_id' => $anterior], ['usuario_id' => $usuario?->id]);

            return $d;
        });
    }
}
