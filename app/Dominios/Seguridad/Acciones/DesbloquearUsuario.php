<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Levanta un bloqueo. Un usuario DADO DE BAJA no se desbloquea aquí: requiere ReactivarUsuario
 * (permiso seguridad.usuario.reactivar).
 */
final class DesbloquearUsuario
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Autorizador $autorizador) {}

    public function ejecutar(User $usuario, User $actor): void
    {
        $this->autorizador->verificar($actor, 'seguridad.usuario.desbloquear');

        if (DB::table('users')->where('id', $usuario->id)->value('dado_de_baja_en') !== null) {
            throw new ExcepcionApi(409, 'usuario_dado_de_baja', 'El usuario está dado de baja; use la reactivación.');
        }

        DB::transaction(function () use ($usuario): void {
            DB::table('users')->where('id', $usuario->id)->update(['bloqueado_en' => null, 'motivo_bloqueo' => null]);
            $this->auditoria->registrar('seguridad.usuario.desbloqueado', $usuario);
        });

        $usuario->refresh();
    }
}
