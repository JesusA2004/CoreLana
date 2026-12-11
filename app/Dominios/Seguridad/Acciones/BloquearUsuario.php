<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bloquea a un usuario en TODA la plataforma: revoca todos sus tokens y sesiones web.
 * (Para la baja de un colaborador use DarDeBajaUsuario, que además finaliza asignaciones,
 * desactiva push y emite seguridad.usuario_dado_de_baja.)
 */
final class BloquearUsuario
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Autorizador $autorizador,
        private readonly ServicioSesiones $sesiones,
    ) {}

    public function ejecutar(User $usuario, string $motivo, ?User $actor = null): void
    {
        if ($actor !== null) {
            if ($actor->id === $usuario->id) {
                throw new InvalidArgumentException('Un usuario no puede bloquearse a sí mismo.');
            }

            $this->autorizador->verificar($actor, 'seguridad.usuario.bloquear');
        }

        DB::transaction(function () use ($usuario, $motivo, $actor): void {
            DB::table('users')->where('id', $usuario->id)->update(['bloqueado_en' => now(), 'motivo_bloqueo' => mb_substr($motivo, 0, 300)]);
            $revocado = $this->sesiones->revocarTodo($usuario, null, 'usuario_bloqueado', $actor?->id);
            $this->auditoria->registrar('seguridad.usuario.bloqueado', $usuario, null, null, [
                'motivo' => $motivo, 'tokens_revocados' => $revocado['tokens'], 'sesiones_web_eliminadas' => $revocado['sesiones_web'],
            ]);
        });

        $usuario->refresh();
    }
}
