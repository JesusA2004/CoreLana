<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Configuración por empresa: remitente de correo, horario de silencio, límites y FCM.
 * La llave privada de FCM nunca se devuelve.
 */
final class ConfiguracionControlador extends ControladorComunicaciones
{
    public function mostrar(Request $request, ConfiguracionComunicaciones $config): JsonResponse
    {
        $this->autorizar($request, 'comunicaciones.configuracion.ver');

        return response()->json(['data' => $this->vista($config)]);
    }

    public function actualizar(Request $request, ConfiguracionComunicaciones $config): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.configuracion.editar');
        $hora = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';
        /** @var array{silencio_inicio?: string|null, silencio_fin?: string|null, remitente?: string|null, nombre_remitente?: string|null, responder_a?: string|null, limite_push_por_minuto?: int|null, limite_email_por_minuto?: int|null, limite_sms_por_minuto?: int|null} $datos */
        $datos = $request->validate([
            'silencio_inicio' => ['nullable', 'required_with:silencio_fin', $hora],
            'silencio_fin' => ['nullable', 'required_with:silencio_inicio', $hora, 'different:silencio_inicio'],
            'remitente' => ['nullable', 'email:rfc', 'max:150'],
            'nombre_remitente' => ['nullable', 'string', 'max:120'],
            'responder_a' => ['nullable', 'email:rfc', 'max:150'],
            'limite_push_por_minuto' => ['nullable', 'integer', 'between:1,100000'],
            'limite_email_por_minuto' => ['nullable', 'integer', 'between:1,100000'],
            'limite_sms_por_minuto' => ['nullable', 'integer', 'between:1,100000'],
        ]);

        $this->ejecutar(fn () => $config->guardarGenerales($this->contexto->idRequerido(), $datos, $usuario->id));

        return response()->json(['data' => $this->vista($config)]);
    }

    public function configurarFcm(Request $request, ConfiguracionComunicaciones $config): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.integracion.configurar');
        $datos = $request->validate(['cuenta_servicio' => ['required', 'array']]);

        $this->ejecutar(fn () => $config->guardarCuentaServicioFcm($this->contexto->idRequerido(), (array) $datos['cuenta_servicio'], $usuario->id));

        return response()->json(['data' => $this->vista($config)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function vista(ConfiguracionComunicaciones $config): array
    {
        $empresaId = $this->contexto->idRequerido();
        $fcm = $config->cuentaServicioFcm($empresaId);

        return [
            'zona_horaria' => $config->zonaHoraria($empresaId),
            'silencio' => $config->silencioEmpresa($empresaId),
            'correo' => $config->remitente($empresaId),
            'limites_por_minuto' => [
                'push' => $config->limitePorMinuto($empresaId, CanalNotificacion::Push),
                'email' => $config->limitePorMinuto($empresaId, CanalNotificacion::Email),
                'sms' => $config->limitePorMinuto($empresaId, CanalNotificacion::Sms),
            ],
            'fcm' => $fcm === null ? ['configurado' => false] : ['configurado' => true, 'project_id' => $fcm['project_id'], 'client_email' => $fcm['client_email']],
        ];
    }
}
