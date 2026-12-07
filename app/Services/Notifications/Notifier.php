<?php

namespace App\Services\Notifications;

use App\Notifications\ActivityNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/** Satu pintu untuk notifikasi dalam aplikasi. */
class Notifier
{
    public function send(Collection $users, string $type, string $message, string $url): void
    {
        if ($users->isNotEmpty()) {
            Notification::send($users, new ActivityNotification($type, mb_substr($message, 0, 300), $url));
        }
    }
}
