<?php

namespace App\Http\Controllers;

use App\Models\WebhookDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Dipantau monitor eksternal (docs/04 §2.2). Tidak membocorkan detail error. */
class HealthController
{
    public function __invoke()
    {
        try {
            DB::select('select 1');
            $beat = (int) Cache::get('heartbeat:scheduler', 0);
            $oldestJob = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', now()->timestamp)->min('available_at');
            $failed = WebhookDelivery::where('status', 'failed')->where('received_at', '>=', now()->subHour())->exists();
            $last = WebhookDelivery::max('received_at');
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'down', 'checks' => ['database' => 'fail']], 503);
        }

        $checks = [
            'database' => 'ok',
            'scheduler' => now()->timestamp - $beat < 300 ? 'ok' : 'fail',
            'queue' => ! $oldestJob || now()->timestamp - $oldestJob < 600 ? 'ok' : 'fail',
            'webhook' => $failed ? 'degraded' : 'ok',
        ];
        $down = in_array('fail', $checks, true);

        return response()->json([
            'status' => $down ? 'down' : ($failed ? 'degraded' : 'ok'),
            'checks' => $checks,
            'last_webhook_at' => $last ? Carbon::parse($last)->toIso8601ZuluString() : null,
        ], $down ? 503 : 200);
    }
}
