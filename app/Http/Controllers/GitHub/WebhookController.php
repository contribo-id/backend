<?php

namespace App\Http\Controllers\GitHub;

use App\Jobs\ProcessWebhookDelivery;
use App\Models\WebhookDelivery;
use App\Services\GitHub\PayloadReducer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Terima cepat, proses belakangan. GitHub menganggap gagal bila balasan lebih dari 10 detik. */
class WebhookController
{
    public function __invoke(Request $request)
    {
        $guid = (string) $request->header('X-GitHub-Delivery');
        $event = (string) $request->header('X-GitHub-Event');
        $payload = json_decode($request->getContent(), true);

        abort_unless(Str::isUuid($guid) && $event !== '' && is_array($payload), 400);

        try {
            $delivery = WebhookDelivery::create([
                'delivery_guid' => $guid,
                'event' => mb_substr($event, 0, 50),
                'action' => $payload['action'] ?? null,
                'payload' => PayloadReducer::reduce($payload),
                'status' => 'received',
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Redelivery memakai GUID yang sama: hanya yang dulu gagal diproses ulang.
            $delivery = WebhookDelivery::where('delivery_guid', $guid)->firstOrFail();
            if ($delivery->status !== 'failed') {
                return response()->json(['status' => 'duplicate']);
            }
            $delivery->update(['status' => 'received']);
        }

        ProcessWebhookDelivery::dispatch($delivery->id);

        return response()->json(['status' => 'accepted'], 202);
    }
}
