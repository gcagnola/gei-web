<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PortalCampanaAutogestionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $urlVideo,
        public string $urlVistaPrevia,
        public string $urlActivacion,
        public string $urlIngreso,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Conocé nuestro Portal de Autogestión',
            replyTo: [new Address('guastavinoeimbertycia@gmail.com')],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.campana-autogestion',
            text: 'emails.campana-autogestion-texto',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
