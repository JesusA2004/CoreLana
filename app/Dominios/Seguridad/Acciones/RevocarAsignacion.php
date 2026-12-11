<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

final class RevocarAsignacion
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(AsignacionOrganizacional $asignacion, ?User $actor = null): void
    {
        DB::transaction(function () use ($asignacion, $actor): void {
            $asignacion->forceFill(['activa' => false, 'revocada_en' => now(), 'revocada_por' => $actor?->id])->save();

            // Si ninguna otra asignación vigente usa el rol, se retira el rol spatie en la empresa.
            if ($asignacion->role_id !== null) {
                $otra = AsignacionOrganizacional::query()->vigentes()
                    ->where('usuario_id', $asignacion->usuario_id)
                    ->where('role_id', $asignacion->role_id)
                    ->exists();

                if (! $otra) {
                    DB::table('model_has_roles')
                        ->where('role_id', $asignacion->role_id)
                        ->where('model_type', (new User)->getMorphClass())
                        ->where('model_id', $asignacion->usuario_id)
                        ->where('empresa_id', $asignacion->empresa_id)
                        ->delete();
                }
            }

            $this->auditoria->registrar('seguridad.asignacion.revocada', $asignacion, ['activa' => true], ['activa' => false]);
        });
    }
}
