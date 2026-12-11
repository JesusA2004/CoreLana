<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Canales;

use App\Dominios\Comunicaciones\Contratos\CanalEntrega;
use App\Dominios\Comunicaciones\Datos\RespuestaFcm;
use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\MotivoDescarte;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\ClienteFcm;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use Illuminate\Support\Facades\DB;

/**
 * Push vía FCM HTTP v1: un mensaje por token activo del usuario en las apps que
 * corresponden a su tipo (cliente → app cliente; interno → apps operativas).
 * Tokens UNREGISTERED/inválidos se desactivan.
 */
final class CanalPush implements CanalEntrega
{
    public function __construct(
        private readonly ClienteFcm $fcm,
        private readonly ServicioDispositivosPush $dispositivos,
    ) {}

    public function canal(): CanalNotificacion
    {
        return CanalNotificacion::Push;
    }

    public function proveedor(): string
    {
        return 'fcm';
    }

    public function entregar(EnvioNotificacion $envio, Notificacion $notificacion): ResultadoEnvio
    {
        if ($notificacion->usuario_id === null) {
            return ResultadoEnvio::descartado(MotivoDescarte::SinUsuario);
        }

        $tipoUsuario = (string) DB::table('users')->where('id', $notificacion->usuario_id)->value('tipo_usuario');
        $tokens = DispositivoPush::query()
            ->where('usuario_id', $notificacion->usuario_id)
            ->where('activo', true)
            ->whereIn('app', AppMovil::paraTipoUsuario($tipoUsuario))
            ->orderBy('id')
            ->get();

        if ($tokens->isEmpty()) {
            return ResultadoEnvio::descartado(MotivoDescarte::SinDispositivos);
        }

        $ids = [];
        $invalidos = 0;
        $errores = [];
        $reintentar = false;

        foreach ($tokens as $registro) {
            $respuesta = $this->fcm->enviar($envio->empresa_id, $this->mensaje($registro->token_cifrado, $envio, $notificacion));

            match ($respuesta->estado) {
                RespuestaFcm::OK => $ids[] = (string) $respuesta->idExterno,
                RespuestaFcm::TOKEN_INVALIDO => (function () use ($registro, &$invalidos): void {
                    $this->dispositivos->desactivarPorInvalido($registro);
                    $invalidos++;
                })(),
                RespuestaFcm::REINTENTABLE => $reintentar = true,
                default => null,
            };

            if ($respuesta->error !== null) {
                $errores[] = $respuesta->error;
            }
        }

        $destino = $tokens->count().' token(s)';
        if ($ids !== []) {
            return ResultadoEnvio::enviado(mb_substr(implode(',', $ids), 0, 300), $destino);
        }

        if ($reintentar) {
            return ResultadoEnvio::reintentable(implode(' | ', $errores), $destino);
        }

        if ($invalidos === $tokens->count()) {
            return ResultadoEnvio::descartado(MotivoDescarte::TokensInvalidos, implode(' | ', $errores));
        }

        return ResultadoEnvio::fallido(implode(' | ', $errores) ?: 'Error de FCM', $destino);
    }

    /**
     * @return array<string, mixed>
     */
    public function mensaje(string $token, EnvioNotificacion $envio, Notificacion $notificacion): array
    {
        $alta = $notificacion->prioridad === PrioridadNotificacion::Alta;
        $datos = ['notificacion_uuid' => $notificacion->uuid, 'categoria' => $notificacion->categoria->value];
        foreach ($notificacion->datos ?? [] as $clave => $valor) {
            // FCM exige valores de datos como cadenas.
            $datos[(string) $clave] = is_scalar($valor) || $valor === null ? (string) $valor : (string) json_encode($valor);
        }

        return [
            'token' => $token,
            'notification' => ['title' => (string) $envio->asunto, 'body' => mb_substr($envio->cuerpo, 0, 1000)],
            'data' => $datos,
            'android' => ['priority' => $alta ? 'high' : 'normal', 'notification' => ['channel_id' => $notificacion->categoria->value]],
            'apns' => [
                'headers' => ['apns-priority' => $alta ? '10' : '5'],
                'payload' => ['aps' => ['sound' => 'default']],
            ],
        ];
    }
}
