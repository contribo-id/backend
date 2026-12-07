<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\GitHub\WebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessWebhookDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $deliveryId) {}

    public function handle(WebhookProcessor $processor): void
    {
        $delivery = WebhookDelivery::find($this->deliveryId);

        if (! $delivery || in_array($delivery->status, ['processed', 'ignored'], true)) {
            return;
        }

        try {
            // Satu transaksi: bila gagal di tengah, percobaan ulang tidak menggandakan efek.
            $handled = DB::transaction(fn () => $processor->process($delivery->event, $delivery->payload));
        } catch (Throwable $e) {
            $delivery->update(['status' => 'failed', 'error' => mb_substr($e::class.': '.$e->getMessage(), 0, 500)]);
            throw $e;
        }

        $delivery->update(['status' => $handled ? 'processed' : 'ignored', 'error' => null, 'processed_at' => now()]);
    }
}
