<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Correo;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Correo transaccional/recordatorio. El cuerpo llega como TEXTO ya renderizado por la
 * lista blanca y se escapa por completo aquí (htmlspecialchars + nl2br): ni la plantilla
 * de la empresa ni los datos pueden inyectar HTML.
 */
final class CorreoNotificacion extends Mailable
{
    /**
     * @param  array{direccion: string, nombre: string, responder_a: string|null}  $remitente
     */
    public function __construct(
        public readonly string $asuntoCorreo,
        public readonly string $cuerpoTexto,
        public readonly string $nombreEmpresa,
        public readonly array $remitente,
        public readonly string $categoria,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->remitente['direccion'], $this->remitente['nombre']),
            replyTo: $this->remitente['responder_a'] !== null ? [new Address($this->remitente['responder_a'])] : [],
            subject: $this->asuntoCorreo,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'correos.notificacion',
            text: 'correos.notificacion-texto',
            with: [
                'asunto' => $this->asuntoCorreo,
                'cuerpoHtml' => nl2br(htmlspecialchars($this->cuerpoTexto, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'), false),
                'cuerpoTexto' => $this->cuerpoTexto,
                'empresa' => $this->nombreEmpresa,
                'esTransaccional' => in_array($this->categoria, ['transaccional', 'seguridad'], true),
            ],
        );
    }
}
