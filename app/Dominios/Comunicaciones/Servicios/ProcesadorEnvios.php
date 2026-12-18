<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\EstadoEnvio;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Entrega un envío pendiente:
 *  1. Límite de tasa por empresa y proveedor (no consume intento).
 *  2. Reclama el envío con UPDATE condicional (bloqueado_hasta): dos workers nunca
 *     entregan el mismo envío a la vez; un envío ya enviado/descartado no se repite.
 *  3. Llama al adaptador y registra el resultado.
 *
 * Devuelve null si terminó (o no había nada que hacer) o los segundos tras los cuales
 * reintentar.
 */
final class ProcesadorEnvios
{
    public const MAX_INTENTOS = 5;

    /** @var list<int> */
    private const ESPERAS = [30, 120, 600, 1800, 3600];

    public function __construct(
        private readonly RegistroCanales $canales,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    public function procesar(int $envioId): ?int
    {
        $envio = EnvioNotificacion::query()->find($envioId);
        if ($envio === null || $envio->estado !== EstadoEnvio::Pendiente) {
            return null;
        }

        $ahora = CarbonImmutable::now();
        if ($envio->programado_para !== null && $envio->programado_para->greaterThan($ahora)) {
            return max(1, (int) ceil($ahora->diffInSeconds($envio->programado_para)));
        }

        $llave = "comunicaciones:{$envio->empresa_id}:{$envio->proveedor}";
        $limite = $this->configuracion->limitePorMinuto($envio->empresa_id, $envio->canal);
        if (RateLimiter::tooManyAttempts($llave, $limite)) {
            return max(1, RateLimiter::availableIn($llave));
        }

        $reclamado = DB::update(
            "UPDATE envios_notificacion
                SET bloqueado_hasta = ?, intentos = intentos + 1, updated_at = ?
              WHERE id = ? AND estado = 'pendiente'
                AND (programado_para IS NULL OR programado_para <= ?)
                AND (bloqueado_hasta IS NULL OR bloqueado_hasta < ?)",
            [$ahora->addMinutes(5), $ahora, $envio->id, $ahora, $ahora]
        );
        if ($reclamado === 0) {
            return null;
        }

        RateLimiter::hit($llave, 60);
        $envio->refresh();
        $notificacion = $envio->notificacion()->firstOrFail();
        $resultado = $this->canales->para($envio->canal)->entregar($envio, $notificacion);

        $cambios = [
            'bloqueado_hasta' => null,
            'destino_enmascarado' => $resultado->destinoEnmascarado ?? $envio->destino_enmascarado,
            'codigo_error' => $resultado->tipo === 'enviado' ? null : $resultado->codigo,
            'ultimo_intento_en' => CarbonImmutable::now(),
        ];
        $reintentarEn = null;
        [$maximo, $esperas] = self::politicaReintento($envio->canal);

        switch ($resultado->tipo) {
            case 'enviado':
                $cambios += ['estado' => EstadoEnvio::Enviado, 'enviado_en' => CarbonImmutable::now(), 'id_externo' => $resultado->idExterno, 'error' => null];
                break;
            case 'descartado':
                $cambios += ['estado' => EstadoEnvio::Descartado, 'motivo_descarte' => $resultado->motivo?->value, 'error' => $resultado->error !== null ? mb_substr($resultado->error, 0, 1000) : null];
                break;
            case 'reintentable':
                if ($envio->intentos >= $maximo) {
                    $cambios += ['estado' => EstadoEnvio::Fallido, 'error' => mb_substr((string) $resultado->error, 0, 1000)];
                } else {
                    $cambios += ['error' => mb_substr((string) $resultado->error, 0, 1000)];
                    $reintentarEn = $esperas[min($envio->intentos, count($esperas)) - 1];
                }
                break;
            default:
                $cambios += ['estado' => EstadoEnvio::Fallido, 'error' => mb_substr((string) $resultado->error, 0, 1000)];
        }

        $envio->forceFill($cambios)->save();

        return $reintentarEn;
    }

    /**
     * Push: comunicaciones.push.max_intentos (3) con espera exponencial (15 s, 60 s, 240 s); un aviso
     * operativo viejo ya no sirve. Los demás canales: MAX_INTENTOS con ESPERAS.
     *
     * @return array{0: int, 1: non-empty-list<int>}
     */
    public static function politicaReintento(CanalNotificacion $canal): array
    {
        if ($canal === CanalNotificacion::Push) {
            $esperas = array_values(array_map('intval', (array) config('comunicaciones.push.esperas_segundos', [15, 60, 240])));

            return [max(1, (int) config('comunicaciones.push.max_intentos', 3)), $esperas === [] ? [15] : $esperas];
        }

        return [self::MAX_INTENTOS, self::ESPERAS];
    }

    /** El job agotó su tiempo: lo pendiente queda como fallido. */
    public function marcarFallido(int $envioId, string $error): void
    {
        EnvioNotificacion::query()->whereKey($envioId)->where('estado', EstadoEnvio::Pendiente->value)
            ->update(['estado' => EstadoEnvio::Fallido->value, 'error' => mb_substr($error, 0, 1000), 'bloqueado_hasta' => null, 'updated_at' => CarbonImmutable::now()]);
    }
}
