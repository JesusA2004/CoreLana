<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reactiva (alta de nuevo) a un usuario dado de baja: levanta la baja total y el bloqueo, con
 * permiso seguridad.usuario.reactivar y auditoría. NO restaura asignaciones, roles ni sesiones:
 * las sesiones anteriores quedaron revocadas para siempre y el acceso a la empresa se otorga de
 * nuevo con una asignación organizacional explícita (POST /api/v1/seguridad/asignaciones).
 */
final class ReactivarUsuario
{
    public const EVENTO = 'seguridad.usuario_reactivado';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ServicioTitulares $titulares,
    ) {}

    public function ejecutar(User $usuario, string $motivo, User $actor): bool
    {
        if ($actor->id === $usuario->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Un usuario no puede reactivarse a sí mismo.');
        }

        $this->titulares->verificar($actor, $usuario, 'seguridad.usuario.reactivar');
        $this->contexto->idRequerido();

        return DB::transaction(function () use ($usuario, $motivo, $actor): bool {
            $fila = DB::table('users')->where('id', $usuario->id)->lockForUpdate()->first(['bloqueado_en', 'dado_de_baja_en']);
            $estabaDeBaja = $fila !== null && $fila->dado_de_baja_en !== null;

            DB::table('users')->where('id', $usuario->id)->update([
                'bloqueado_en' => null,
                'motivo_bloqueo' => null,
                'dado_de_baja_en' => null,
                'motivo_baja' => null,
                // Cualquier cookie «recordarme» anterior a la baja queda inválida.
                'remember_token' => Str::random(60),
            ]);

            $this->auditoria->registrar('seguridad.usuario.reactivado', $usuario, ['dado_de_baja' => $estabaDeBaja], ['dado_de_baja' => false], [
                'motivo' => mb_substr($motivo, 0, 300), 'actor_uuid' => $actor->uuid,
            ]);
            $this->outbox->registrar(self::EVENTO, 'usuario', $usuario->id, ['usuario_id' => $usuario->id, 'usuario_uuid' => $usuario->uuid]);

            return $estabaDeBaja;
        });
    }
}
