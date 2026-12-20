<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\NmsSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Receives the Provolt NMS webhook (POST /api/v1/webhooks/provolt): `onu.status_changed` with a batch of ONU status
 * changes, or `ping` from the "Test webhook" button. Each request is signed with the key's webhook secret:
 * X-Provolt-Signature = "sha256=" + HMAC-SHA256(secret, timestamp + "." + raw body). Unsigned, wrongly signed or
 * older than five minutes is refused; a delivery id seen before is acknowledged without being applied again.
 * The two-minute sync (nms:sinkron) stays as the safety net for anything a webhook misses.
 */
class ProvoltWebhookController extends Controller
{
    public const LAST_WEBHOOK_KEY = 'nms.last_webhook_at';

    /** Largest clock difference accepted between Provolt and FiberMap, in seconds. */
    private const MAX_AGE = 300;

    public function __invoke(Request $request, NmsSync $sync): JsonResponse
    {
        $secret = (string) config('services.provolt.webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Webhook NMS belum diaktifkan (PROVOLT_WEBHOOK_SECRET).'], 404);
        }

        $timestamp = (string) $request->header('X-Provolt-Timestamp', '');
        if (! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > self::MAX_AGE) {
            return response()->json(['message' => 'Timestamp tidak valid atau terlalu lama.'], 401);
        }

        // Signed over the raw bytes as received, never a re-encoded copy.
        $body = $request->getContent();
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        if (! hash_equals($expected, (string) $request->header('X-Provolt-Signature', ''))) {
            return response()->json(['message' => 'Tanda tangan tidak cocok.'], 401);
        }

        $payload = json_decode($body, true);
        $id = is_array($payload) ? ($payload['id'] ?? null) : null;
        if (! is_string($id) || $id === '' || strlen($id) > 100) {
            return response()->json(['message' => 'Body webhook tidak valid.'], 400);
        }

        Setting::put(self::LAST_WEBHOOK_KEY, now()->toIso8601String());

        if (($payload['type'] ?? null) !== 'onu.status_changed') {
            return response()->json(['ok' => true]);
        }

        $events = array_values(array_filter(is_array($payload['events'] ?? null) ? $payload['events'] : [], 'is_array'));
        $fresh = DB::table('nms_webhook_deliveries')->insertOrIgnore([
            'id' => $id, 'events' => count($events), 'received_at' => now(),
        ]);
        if (! $fresh) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        return response()->json(['ok' => true, 'applied' => $sync->applyEvents($events)]);
    }
}
