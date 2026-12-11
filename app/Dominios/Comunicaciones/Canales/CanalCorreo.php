<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Canales;

use App\Dominios\Comunicaciones\Contratos\CanalEntrega;
use App\Dominios\Comunicaciones\Correo\CorreoNotificacion;
use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\MotivoDescarte;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\DirectorioContactos;
use App\Dominios\Comunicaciones\Servicios\Enmascarar;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Correo con Mailable propio (plantilla Blade de diseño fijo; el contenido de la plantilla
 * de la empresa se inserta ESCAPADO). Remitente y responder-a por empresa.
 */
final class CanalCorreo implements CanalEntrega
{
    public function __construct(
        private readonly DirectorioContactos $contactos,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    public function canal(): CanalNotificacion
    {
        return CanalNotificacion::Email;
    }

    public function proveedor(): string
    {
        return 'smtp';
    }

    public function entregar(EnvioNotificacion $envio, Notificacion $notificacion): ResultadoEnvio
    {
        $correo = $this->contactos->correo($notificacion->persona_id, $notificacion->usuario_id);
        if ($correo === null) {
            return ResultadoEnvio::descartado(MotivoDescarte::SinDestino);
        }

        $destino = Enmascarar::correo($correo);
        $remitente = $this->configuracion->remitente($envio->empresa_id);

        try {
            Mail::to($correo)->send(new CorreoNotificacion(
                asuntoCorreo: (string) $envio->asunto,
                cuerpoTexto: $envio->cuerpo,
                nombreEmpresa: $this->configuracion->nombreEmpresa($envio->empresa_id),
                remitente: $remitente,
                categoria: $notificacion->categoria->value,
            ));
        } catch (Throwable $e) {
            return ResultadoEnvio::reintentable('Correo: '.mb_substr($e->getMessage(), 0, 500), $destino);
        }

        return ResultadoEnvio::enviado(null, $destino);
    }
}
