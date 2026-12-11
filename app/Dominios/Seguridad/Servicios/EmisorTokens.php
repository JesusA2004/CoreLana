<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Enums\PlataformaDispositivo;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioSuscripcion;
use App\Dominios\Seguridad\Enums\EstadoSesion;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;

/**
 * Emite tokens Sanctum ligados a (usuario, empresa, dispositivo).
 *
 * - El dispositivo se identifica por HMAC de su identificador; se registra la primera vez
 *   (autorizado o pendiente según `seguridad.dispositivos.autorizacion_automatica`).
 * - Un dispositivo asignado a otro usuario, revocado, bloqueado o pendiente no recibe token.
 * - Un token por (usuario, dispositivo, empresa): emitir uno nuevo revoca el anterior.
 * - Vigencia: `seguridad.token.dias_vigencia` (defecto 30 días).
 */
final class EmisorTokens
{
    public const DIAS_VIGENCIA_DEFECTO = 30;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioConfiguracion $configuracion,
        private readonly ServicioSuscripcion $suscripcion,
        private readonly Auditoria $auditoria,
        private readonly ServicioSesiones $sesiones,
    ) {}

    /**
     * @param  array{identificador: string, plataforma: string, nombre?: string|null, modelo?: string|null, version_app?: string|null}  $datosDispositivo
     * @return array{token: NewAccessToken, dispositivo: Dispositivo}
     */
    public function emitir(User $usuario, Empresa $empresa, array $datosDispositivo): array
    {
        if (! $this->suscripcion->permiteOperar($empresa->id)) {
            throw new ExcepcionApi(403, 'suscripcion_inactiva', 'La suscripción de la empresa no está vigente.');
        }

        $resultado = $this->contexto->ejecutarEn($empresa->id, fn () => DB::transaction(function () use ($usuario, $empresa, $datosDispositivo): array {
            $hash = Dispositivo::hashIdentificador($datosDispositivo['identificador']);

            /** @var Dispositivo|null $dispositivo */
            $dispositivo = Dispositivo::query()->where('identificador_hash', $hash)->lockForUpdate()->first();

            if ($dispositivo === null) {
                $this->suscripcion->verificarLimite($empresa->id, 'dispositivos', Dispositivo::query()->whereIn('estado', ['pendiente', 'autorizado', 'bloqueado'])->count());

                $automatica = $this->configuracion->booleano($empresa->id, 'seguridad.dispositivos.autorizacion_automatica', true);

                $dispositivo = Dispositivo::query()->create([
                    'identificador_hash' => $hash,
                    'plataforma' => PlataformaDispositivo::from($datosDispositivo['plataforma']),
                    'nombre' => $datosDispositivo['nombre'] ?? null,
                    'modelo' => $datosDispositivo['modelo'] ?? null,
                    'version_app' => $datosDispositivo['version_app'] ?? null,
                    'usuario_id' => $usuario->id,
                    'estado' => $automatica ? EstadoDispositivo::Autorizado : EstadoDispositivo::Pendiente,
                ]);

                $this->auditoria->registrar('organizacion.dispositivo.registrado', $dispositivo, null, [
                    'plataforma' => $dispositivo->plataforma->value, 'estado' => $dispositivo->estado->value, 'usuario_uuid' => $usuario->uuid,
                ]);
            }

            $resultado = $this->validarYCrearToken($usuario, $empresa, $dispositivo, $datosDispositivo['version_app'] ?? null);

            return $resultado instanceof NewAccessToken
                ? ['token' => $resultado, 'dispositivo' => $dispositivo]
                : ['error' => $resultado, 'dispositivo' => $dispositivo];
        }));

        if (isset($resultado['error'])) {
            /** @var array{0: string, 1: string} $error */
            $error = $resultado['error'];

            throw new ExcepcionApi(403, $error[0], $error[1], ['dispositivo_uuid' => $resultado['dispositivo']->uuid]);
        }

        /** @var array{token: NewAccessToken, dispositivo: Dispositivo} $resultado */
        return $resultado;
    }

    /**
     * Emite token para un dispositivo YA registrado en la empresa (cambio de empresa).
     */
    public function emitirParaDispositivo(User $usuario, Empresa $empresa, Dispositivo $dispositivo): NewAccessToken
    {
        if (! $this->suscripcion->permiteOperar($empresa->id)) {
            throw new ExcepcionApi(403, 'suscripcion_inactiva', 'La suscripción de la empresa no está vigente.');
        }

        $resultado = $this->contexto->ejecutarEn($empresa->id, fn () => DB::transaction(
            fn () => $this->validarYCrearToken($usuario, $empresa, $dispositivo, null)
        ));

        if (! $resultado instanceof NewAccessToken) {
            throw new ExcepcionApi(403, $resultado[0], $resultado[1], ['dispositivo_uuid' => $dispositivo->uuid]);
        }

        return $resultado;
    }

    /**
     * @return NewAccessToken|array{0: string, 1: string} token o [código, mensaje] de rechazo
     */
    private function validarYCrearToken(User $usuario, Empresa $empresa, Dispositivo $dispositivo, ?string $versionApp): NewAccessToken|array
    {
        $error = match (true) {
            $dispositivo->usuario_id !== null && $dispositivo->usuario_id !== $usuario->id => ['dispositivo_asignado_a_otro_usuario', 'El dispositivo está asignado a otro usuario.'],
            $dispositivo->estado === EstadoDispositivo::Pendiente => ['dispositivo_pendiente_autorizacion', 'El dispositivo está pendiente de autorización.'],
            $dispositivo->estado !== EstadoDispositivo::Autorizado => ['dispositivo_no_autorizado', 'El dispositivo no está autorizado.'],
            default => null,
        };

        if ($error !== null) {
            $this->auditoria->registrar('seguridad.token.rechazado', $dispositivo, null, null, ['motivo' => $error[0], 'usuario_uuid' => $usuario->uuid]);

            return $error;
        }

        $dispositivo->forceFill([
            'usuario_id' => $usuario->id,
            'ultima_conexion_en' => now(),
            'version_app' => $versionApp ?? $dispositivo->version_app,
        ])->save();

        $anteriores = $usuario->tokensPersonales()->where('dispositivo_id', $dispositivo->id)->where('empresa_id', $empresa->id);
        $this->sesiones->marcar((clone $anteriores)->whereNotNull('uuid')->pluck('uuid')->map(fn ($u) => (string) $u)->all(),
            EstadoSesion::Cerrada, 'reemplazada_por_nuevo_inicio', $usuario->id, $usuario->id);
        $anteriores->delete();

        $dias = $this->configuracion->entero($empresa->id, 'seguridad.token.dias_vigencia', self::DIAS_VIGENCIA_DEFECTO);
        $token = $usuario->createToken(
            'dispositivo:'.$dispositivo->uuid,
            ['empresa:'.$empresa->uuid, 'dispositivo:'.$dispositivo->uuid],
            now()->addDays(max(1, $dias)),
        );
        $token->accessToken->forceFill([
            'uuid' => (string) Str::uuid7(),
            'empresa_id' => $empresa->id,
            'dispositivo_id' => $dispositivo->id,
        ])->save();

        $this->sesiones->registrarToken($usuario, $token->accessToken, $dispositivo, app()->bound('request') ? request() : null);

        DB::table('users')->where('id', $usuario->id)->update(['ultimo_acceso_en' => now()]);

        $this->auditoria->registrar('seguridad.token.emitido', $usuario, null, null, [
            'dispositivo_uuid' => $dispositivo->uuid, 'token_uuid' => $token->accessToken->getAttribute('uuid'),
        ]);

        return $token;
    }
}
