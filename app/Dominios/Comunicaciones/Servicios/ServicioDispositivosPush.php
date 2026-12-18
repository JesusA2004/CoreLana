<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Alta, rotación y baja de tokens FCM.
 *
 *  - El mismo token (HMAC) es un solo registro por empresa: si otro usuario inicia sesión
 *    en el equipo, el token se reasigna (nunca se entregan avisos al usuario anterior).
 *  - Rotación: al registrar un token nuevo se desactivan el `token_anterior` y los demás
 *    tokens activos del mismo usuario, dispositivo y app.
 *  - FCM UNREGISTERED / token inválido → desactivarPorInvalido().
 */
final class ServicioDispositivosPush
{
    public function registrar(
        User $usuario,
        string $token,
        PlataformaPush $plataforma,
        AppMovil $app,
        ?int $dispositivoId = null,
        ?string $tokenAnterior = null,
        ?string $identificadorDispositivo = null,
        ?string $versionApp = null,
    ): DispositivoPush {
        // Se lee de la BD: la instancia autenticada puede no traer columnas con valor por defecto.
        $esCliente = DB::table('users')->where('id', $usuario->id)->value('tipo_usuario') === 'cliente';
        if ($esCliente !== ($app === AppMovil::Cliente)) {
            throw new ErrorComunicaciones($esCliente ? 'Un usuario cliente solo puede registrar la app cliente.' : 'La app cliente es exclusiva de usuarios cliente.');
        }

        $token = trim($token);
        $hash = DispositivoPush::hashToken($token);
        $ahora = CarbonImmutable::now();

        $identificadorDispositivo = $identificadorDispositivo !== null && trim($identificadorDispositivo) !== '' ? trim($identificadorDispositivo) : null;

        return DB::transaction(function () use ($usuario, $token, $hash, $plataforma, $app, $dispositivoId, $tokenAnterior, $ahora, $identificadorDispositivo, $versionApp): DispositivoPush {
            $registro = DispositivoPush::query()->where('token_hash', $hash)->lockForUpdate()->first();

            $atributos = [
                'usuario_id' => $usuario->id,
                'dispositivo_id' => $dispositivoId,
                'plataforma' => $plataforma,
                'app' => $app,
                'identificador_dispositivo' => $identificadorDispositivo,
                'version_app' => $versionApp,
                'activo' => true,
                'ultima_actualizacion' => $ahora,
                'desactivado_en' => null,
                'motivo_desactivacion' => null,
            ];

            if ($registro === null) {
                $registro = DispositivoPush::query()->create($atributos + ['token_cifrado' => $token, 'token_hash' => $hash]);
            } else {
                $registro->fill($atributos)->save();
            }

            if ($tokenAnterior !== null && trim($tokenAnterior) !== '' && trim($tokenAnterior) !== $token) {
                DispositivoPush::query()
                    ->where('token_hash', DispositivoPush::hashToken($tokenAnterior))
                    ->where('usuario_id', $usuario->id)
                    ->where('activo', true)
                    ->update(['activo' => false, 'desactivado_en' => $ahora, 'motivo_desactivacion' => 'rotacion', 'updated_at' => $ahora]);
            }

            // Mismo equipo (id de instalación que manda la app) y app: el token nuevo reemplaza al anterior.
            if ($identificadorDispositivo !== null) {
                DispositivoPush::query()
                    ->where('usuario_id', $usuario->id)
                    ->where('identificador_dispositivo', $identificadorDispositivo)
                    ->where('app', $app->value)
                    ->where('id', '<>', $registro->id)
                    ->where('activo', true)
                    ->update(['activo' => false, 'desactivado_en' => $ahora, 'motivo_desactivacion' => 'rotacion', 'updated_at' => $ahora]);
            }

            if ($dispositivoId !== null) {
                DispositivoPush::query()
                    ->where('usuario_id', $usuario->id)
                    ->where('dispositivo_id', $dispositivoId)
                    ->where('app', $app->value)
                    ->where('id', '<>', $registro->id)
                    ->where('activo', true)
                    ->update(['activo' => false, 'desactivado_en' => $ahora, 'motivo_desactivacion' => 'rotacion', 'updated_at' => $ahora]);
            }

            return $registro;
        });
    }

    public function eliminar(User $usuario, DispositivoPush $registro): void
    {
        if ($registro->usuario_id !== $usuario->id) {
            throw new ErrorComunicaciones('El token no pertenece al usuario.');
        }

        $this->desactivar($registro, 'baja_usuario');
    }

    /**
     * Baja desde la app al cerrar sesión: por token y/o por id de instalación. Idempotente: lo que no
     * existe o ya está inactivo no es error. Devuelve cuántos registros se desactivaron.
     */
    public function eliminarDeApp(User $usuario, ?string $token, ?string $identificadorDispositivo): int
    {
        $registros = DispositivoPush::query()->where('usuario_id', $usuario->id)->where('activo', true)
            ->where(function ($q) use ($token, $identificadorDispositivo): void {
                if ($token !== null && trim($token) !== '') {
                    $q->orWhere('token_hash', DispositivoPush::hashToken($token));
                }
                if ($identificadorDispositivo !== null && trim($identificadorDispositivo) !== '') {
                    $q->orWhere('identificador_dispositivo', trim($identificadorDispositivo));
                }
            })->get();

        foreach ($registros as $registro) {
            $this->desactivar($registro, 'baja_usuario');
        }

        return $registros->count();
    }

    public function desactivarPorInvalido(DispositivoPush $registro): void
    {
        $this->desactivar($registro, 'token_invalido');
    }

    private function desactivar(DispositivoPush $registro, string $motivo): void
    {
        if (! $registro->activo) {
            return;
        }

        $registro->forceFill(['activo' => false, 'desactivado_en' => CarbonImmutable::now(), 'motivo_desactivacion' => $motivo])->save();
    }
}
