<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Notificación en cola de prueba (viaja en `SendQueuedNotifications`): siempre de organización. */
final class ProbeQueuedNotification extends Notification implements OrganizationJob, ShouldQueue
{
    use Queueable;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Notificación de prueba')->line('sintético');
    }
}
