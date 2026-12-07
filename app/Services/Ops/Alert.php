<?php

namespace App\Services\Ops;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Peringatan operasional ke Discord; tanpa URL webhook hanya ditulis ke log. */
class Alert
{
    public function send(string $key, string $message, string $severity = 'warning'): void
    {
        // Satu alert per kunci per jam agar tidak banjir.
        if (! Cache::add("alert:{$key}:{$severity}", true, 3600)) {
            return;
        }

        $text = strtoupper($severity)." [contribo] {$message}";
        Log::warning($text);

        $url = config('services.alerts.discord_url');
        if (! $url) {
            return;
        }

        try {
            Http::timeout(5)->post($url, ['content' => $text])->throw();
        } catch (Throwable $e) {
            // URL webhook bersifat rahasia, jadi pesan error aslinya tidak dicatat.
            Log::warning('alert.delivery_failed', ['error' => $e::class]);
        }
    }
}
