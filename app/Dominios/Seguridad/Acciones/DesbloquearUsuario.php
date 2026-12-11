<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

final class DesbloquearUsuario
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Autorizador $autorizador) {}

    public function ejecutar(User $usuario, User $actor): void
    {
        $this->autorizador->verificar($actor, 'seguridad.usuario.desbloquear');

        DB::transaction(function () use ($usuario): void {
            DB::table('users')->where('id', $usuario->id)->update(['bloqueado_en' => null, 'motivo_bloqueo' => null]);
            $this->auditoria->registrar('seguridad.usuario.desbloqueado', $usuario);
        });

        $usuario->refresh();
    }
}
