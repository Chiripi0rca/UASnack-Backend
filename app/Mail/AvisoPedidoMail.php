<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

// #83: el aviso de un pedido por correo institucional, para el alumno sin push (escalera de canales, §10.1).
class AvisoPedidoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nombre,
        public string $titulo,
        public string $cuerpo,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->titulo.' - UASnack');
    }

    public function content(): Content
    {
        return new Content(text: 'emails.aviso-pedido-texto');
    }
}
