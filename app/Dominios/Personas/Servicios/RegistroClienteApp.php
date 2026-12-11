<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\InvitacionRegistro;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Flujo público (sin sesión) de registro del cliente en la app mediante el token del QR.
 *
 * - El contexto de empresa se fija desde el uuid de empresa del QR y solo tras
 *   localizar una invitación cuyo hash de token pertenece a esa empresa.
 * - Respuestas genéricas ante token desconocido (no filtra existencia).
 * - Un solo uso. Repetir completar() desde el MISMO dispositivo devuelve el mismo
 *   usuario (idempotente); desde otro dispositivo se rechaza.
 * - Segundo factor: fecha de nacimiento del titular; los fallos se cuentan y al
 *   llegar al máximo la invitación queda bloqueada.
 */
final class RegistroClienteApp
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ConsultaCreditosCliente $creditos,
        private readonly VerificadorBloqueos $bloqueos,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function validar(string $token, string $empresaUuid): array
    {
        return $this->enEmpresa($empresaUuid, function () use ($token) {
            $inv = $this->localizar($token);
            $estado = $inv->estado();

            return [
                'estado' => $estado,
                'valida' => $estado === 'vigente',
                'codigo_corto' => $inv->codigo_corto,
                'nombre' => $estado === 'vigente' ? self::nombreParcial((string) $inv->persona->nombre_completo) : null,
                'expira_en' => $inv->expira_en->toIso8601String(),
            ];
        });
    }

    /**
     * @param  array{id: string, plataforma?: string|null, modelo?: string|null}  $dispositivo
     * @return array{usuario_id: int, persona_uuid: string, repetida: bool}
     */
    public function completar(string $token, string $empresaUuid, string $correo, string $password, string $fechaNacimiento, array $dispositivo): array
    {
        return $this->enEmpresa($empresaUuid, function () use ($token, $correo, $password, $fechaNacimiento, $dispositivo) {
            $resultado = DB::transaction(function () use ($token, $correo, $password, $fechaNacimiento, $dispositivo) {
                /** @var InvitacionRegistro $inv */
                $inv = InvitacionRegistro::query()->whereKey($this->localizar($token)->id)->lockForUpdate()->firstOrFail();

                if ($inv->usado_en !== null) {
                    if (($inv->dispositivo['id'] ?? null) === $dispositivo['id'] && $inv->usuario_creado_id !== null) {
                        return ['usuario_id' => $inv->usuario_creado_id, 'persona_uuid' => $inv->persona->uuid, 'repetida' => true];
                    }
                    throw new ReglaNegocioPersonas('La invitación ya fue utilizada.', 410);
                }
                if (($estado = $inv->estado()) !== 'vigente') {
                    throw new ReglaNegocioPersonas("La invitación no es válida ({$estado}).", 410);
                }

                $nacimiento = $inv->persona->fisica?->fecha_nacimiento?->toDateString();
                if ($nacimiento === null || $nacimiento !== $fechaNacimiento) {
                    return ['fallo' => $inv->id];
                }

                if (! $this->creditos->tieneCreditoVigente($inv->cliente_id)
                    || $this->bloqueos->verificar($inv->persona_id, OperacionBloqueo::RegistroApp->value) !== []) {
                    throw new ReglaNegocioPersonas('El cliente no cumple las condiciones para registrarse; acuda a su sucursal.');
                }
                if (User::query()->where('email', mb_strtolower($correo))->exists()) {
                    throw new ReglaNegocioPersonas('El correo ya está registrado.');
                }

                $usuario = new User;
                $usuario->forceFill([
                    'name' => $inv->persona->nombre_completo,
                    'email' => mb_strtolower($correo),
                    'password' => $password,
                    'persona_id' => $inv->persona_id,
                    'empresa_id' => $inv->empresa_id,
                    'tipo_usuario' => 'cliente',
                ])->save();

                $inv->forceFill([
                    'usado_en' => Carbon::now(),
                    'usuario_creado_id' => $usuario->id,
                    'dispositivo' => array_intersect_key($dispositivo, array_flip(['id', 'plataforma', 'modelo'])),
                ])->save();

                $this->auditoria->registrar('personas.invitacion.usada', $inv, null, ['usuario_id' => $usuario->id, 'dispositivo_id' => $dispositivo['id']]);
                $this->outbox->registrar('personas.cliente_registrado_en_app', 'usuario', $usuario->id, [
                    'usuario_id' => $usuario->id,
                    'persona_uuid' => $inv->persona->uuid,
                    'cliente_uuid' => $inv->cliente->uuid,
                    'rol' => 'cliente',
                ]);

                return ['usuario_id' => $usuario->id, 'persona_uuid' => $inv->persona->uuid, 'repetida' => false];
            });

            if (isset($resultado['fallo'])) {
                // Se confirma el contador fuera de la transacción del intento.
                DB::table('invitaciones_registro')->where('id', $resultado['fallo'])->increment('intentos_fallidos');
                throw new ReglaNegocioPersonas('Los datos de verificación no coinciden.');
            }

            return $resultado;
        });
    }

    private function localizar(string $token): InvitacionRegistro
    {
        $inv = InvitacionRegistro::query()->where('token_hash', InvitacionRegistro::hashToken($token))->first();
        if ($inv === null) {
            throw new ReglaNegocioPersonas('Invitación inválida.', 404);
        }

        return $inv;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $bloque
     * @return T
     */
    private function enEmpresa(string $empresaUuid, \Closure $bloque): mixed
    {
        $empresaId = Empresa::query()->where('uuid', $empresaUuid)->where('estado', 'activa')->value('id');
        if ($empresaId === null) {
            throw new ReglaNegocioPersonas('Invitación inválida.', 404);
        }

        return $this->contexto->ejecutarEn((int) $empresaId, $bloque);
    }

    private static function nombreParcial(string $nombre): string
    {
        $partes = explode(' ', $nombre);

        return $partes[0].(isset($partes[1]) ? ' '.mb_substr($partes[1], 0, 1).'.' : '');
    }
}
