<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Hanya disimpan di database; belum dikirim lewat email. */
class ActivityNotification extends Notification
{
    public function __construct(public string $kind, public string $message, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['type' => $this->kind, 'message' => $this->message, 'url' => $this->url];
    }
}
