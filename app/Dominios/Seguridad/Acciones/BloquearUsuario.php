<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bloquea a un usuario en TODA la plataforma y revoca todos sus tokens.
 * (Las bajas de colaborador del dominio Personas deben invocar esta acción.)
 */
final class BloquearUsuario
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Autorizador $autorizador) {}

    public function ejecutar(User $usuario, string $motivo, ?User $actor = null): void
    {
        if ($actor !== null) {
            if ($actor->id === $usuario->id) {
                throw new InvalidArgumentException('Un usuario no puede bloquearse a sí mismo.');
            }

            $this->autorizador->verificar($actor, 'seguridad.usuario.bloquear');
        }

        DB::transaction(function () use ($usuario, $motivo): void {
            DB::table('users')->where('id', $usuario->id)->update(['bloqueado_en' => now(), 'motivo_bloqueo' => mb_substr($motivo, 0, 300)]);
            $tokens = $usuario->tokensPersonales()->delete();
            $this->auditoria->registrar('seguridad.usuario.bloqueado', $usuario, null, null, ['motivo' => $motivo, 'tokens_revocados' => $tokens]);
        });

        $usuario->refresh();
    }
}
