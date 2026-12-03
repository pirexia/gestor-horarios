<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Correo en cola de prueba (viaja en `SendQueuedMailable`): siempre de organización. Datos sintéticos. */
final class ProbeQueuedMail extends Mailable implements OrganizationJob, ShouldQueue
{
    use Queueable;

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Correo de prueba');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>sintético</p>');
    }
}
