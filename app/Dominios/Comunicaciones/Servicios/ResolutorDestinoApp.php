<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\AppMovil;

/**
 * Adónde lleva un aviso en la app, decidido en UN lugar para el push (data.destino / data.enlace /
 * webpush.fcm_options.link) y la bandeja (GET /comunicaciones/notificaciones → destino).
 *
 * Entrada: el `datos` de la notificación (pantalla + uuids, sin PII). Salida por audiencia:
 *  - app GESTOR (y ejecutivo/supervisor): pago, alerta de ruta o de cobranza, operación en revisión,
 *    ruta del día, cobertura, cartera, promesa, entrega de caja, crédito, caso de revisión;
 *  - app CLIENTE: recibo/pago, crédito (estado de cuenta), inicio.
 * Lo que la audiencia no tiene (o un uuid faltante) cae a `bandeja`: el aviso se queda en la bandeja.
 * Solo presentación: cada pantalla vuelve a autorizar en el backend al abrirse.
 */
final class ResolutorDestinoApp
{
    /**
     * pantalla ⇒ [destino, plantilla de ruta con {campo}, apps que la tienen].
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private const MAPA = [
        'pago' => ['pago', 'pagos/{pago_uuid}', ['gestor', 'ejecutivo', 'supervisor', 'cliente']],
        'recibo' => ['recibo', 'recibos/{recibo_uuid}', ['cliente', 'gestor']],
        'credito' => ['credito', 'creditos/{credito_uuid}', ['gestor', 'ejecutivo', 'supervisor', 'cliente']],
        'alerta_ruta' => ['alerta', 'alertas/{alerta_uuid}', ['gestor', 'supervisor']],
        'alerta_cobranza' => ['alerta', 'cobranza/alertas/{alerta_uuid}', ['gestor', 'supervisor', 'ejecutivo']],
        'revision' => ['revision', 'operaciones/{operacion_uuid}', ['gestor', 'supervisor']],
        'caso_revision' => ['revision', 'revisiones/{caso_uuid}', ['supervisor', 'gestor']],
        'ruta_dia' => ['ruta_del_dia', 'ruta/hoy', ['gestor']],
        'cobertura' => ['cobertura', 'coberturas/{cobertura_uuid}', ['gestor', 'supervisor']],
        'cartera' => ['cartera', 'cartera', ['gestor', 'ejecutivo']],
        'promesa' => ['promesa', 'promesas/{promesa_uuid}', ['gestor', 'ejecutivo']],
        'entrega_caja' => ['entrega_caja', 'caja/entregas/{entrega_uuid}', ['gestor', 'ejecutivo', 'supervisor']],
        'inicio' => ['inicio', 'inicio', ['gestor', 'ejecutivo', 'supervisor', 'cliente']],
    ];

    /**
     * @param  array<string, mixed>|null  $datos
     * @return array{destino: string, ruta: string, enlace: string}
     */
    public function resolver(?array $datos, AppMovil $app): array
    {
        $pantalla = is_string($datos['pantalla'] ?? null) ? $datos['pantalla'] : null;
        $def = $pantalla !== null ? (self::MAPA[$pantalla] ?? null) : null;

        if ($def === null || ! in_array($app->value, $def[2], true)) {
            return $this->bandeja($app);
        }

        $faltante = false;
        $ruta = (string) preg_replace_callback('/\{([a-z_]+)\}/', function (array $m) use ($datos, &$faltante): string {
            $valor = $datos[$m[1]] ?? null;

            // Solo uuids/identificadores seguros en el enlace.
            if (! is_string($valor) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $valor) !== 1) {
                $faltante = true;

                return '';
            }

            return $valor;
        }, $def[1]);

        if ($faltante) {
            return $this->bandeja($app);
        }

        return ['destino' => $def[0], 'ruta' => $ruta, 'enlace' => $this->esquema($app).'://'.$ruta];
    }

    /**
     * @return array{destino: string, ruta: string, enlace: string}
     */
    private function bandeja(AppMovil $app): array
    {
        return ['destino' => 'bandeja', 'ruta' => 'bandeja', 'enlace' => $this->esquema($app).'://bandeja'];
    }

    private function esquema(AppMovil $app): string
    {
        $esquema = config('comunicaciones.apps.'.$app->value);

        return is_string($esquema) && preg_match('/^[a-z][a-z0-9+.-]{1,40}$/', $esquema) === 1 ? $esquema : 'corelana-'.$app->value;
    }
}
