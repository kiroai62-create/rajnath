<?php

namespace App\Http\Controllers;

use App\Domain\Practitioners\RazorpayX;
use App\Domain\Store\Shiprocket;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Signed provider callbacks (CSRF-exempt):
 * - POST /webhooks/razorpayx — payout.processed / failed / reversed / rejected, HMAC-SHA256 of the
 *   raw body with the RazorpayX webhook secret (X-Razorpay-Signature).
 * - POST /webhooks/courier-tracking — Shiprocket tracking updates, authenticated by the token
 *   set in Shiprocket (header x-api-key). Shiprocket rejects URLs containing its own name.
 * Each event is stored once in payment_events and marked processed only after it succeeded; replays are harmless.
 */
class ProviderWebhookController extends Controller
{
    public function razorpayx(Request $request, RazorpayX $rzx): JsonResponse
    {
        $raw = $request->getContent();
        if (! $rzx->verifyWebhook($raw, (string) $request->header('X-Razorpay-Signature'))) {
            return response()->json(['error' => 'invalid signature'], 400);
        }
        $event = json_decode($raw, true) ?: [];
        $id = 'rzx:'.($request->header('X-Razorpay-Event-Id') ?: hash('sha256', $raw));
        $result = $this->once($id, 'razorpayx.'.($event['event'] ?? 'unknown'), $raw, function () use ($event, $rzx) {
            $e = $event['payload']['payout']['entity'] ?? null;
            if (! $e || ! str_starts_with((string) ($event['event'] ?? ''), 'payout.')) {
                return 'ignored';
            }
            $p = DB::table('payouts')->where('provider_payout_id', $e['id'] ?? '')->first() ?? DB::table('payouts')->where('ref', $e['reference_id'] ?? '')->where('provider', 'razorpayx')->first();

            return $p ? $rzx->apply($p, (string) ($e['status'] ?? ''), $e['utr'] ?? null, $e['status_details']['description'] ?? null) : 'unknown_payout';
        });

        return response()->json(['status' => $result]);
    }

    public function courier(Request $request, SettingsRepository $settings, Shiprocket $shiprocket): JsonResponse
    {
        $token = (string) $settings->get('courier.shiprocket.webhook_token');
        if ($token === '' || ! hash_equals($token, (string) $request->header('x-api-key'))) {
            return response()->json(['error' => 'unauthorised'], 401);
        }
        $raw = $request->getContent();
        $d = json_decode($raw, true) ?: [];
        $awb = (string) ($d['awb'] ?? '');
        $status = (string) ($d['current_status'] ?? $d['shipment_status'] ?? '');
        $result = $this->once('sr:'.hash('sha256', $raw), 'courier.tracking', $raw,
            fn () => $awb !== '' && $status !== '' ? ($shiprocket->applyStatus($awb, $status) ?? 'unknown_awb') : 'ignored');

        // Shiprocket expects 200 for every accepted call.
        return response()->json(['status' => $result]);
    }

    /**
     * Runs $process once per event id. The event row and the processing commit together, so a failure rolls the
     * row back and the provider's retry is processed again; an event already processed answers "duplicate".
     *
     * @param  callable(): string  $process
     */
    private function once(string $id, string $type, string $raw, callable $process): string
    {
        $id = mb_substr($id, 0, 80);

        return DB::transaction(function () use ($id, $type, $raw, $process) {
            DB::table('payment_events')->insertOrIgnore(['provider_event_id' => $id, 'type' => mb_substr($type, 0, 40), 'payload_hash' => hash('sha256', $raw),
                'payload' => json_validate($raw) ? $raw : '{}', 'created_at' => now()]);
            $row = DB::table('payment_events')->where('provider_event_id', $id)->lockForUpdate()->first();
            if ($row->processed_at) {
                return 'duplicate';
            }
            $result = (string) $process();
            DB::table('payment_events')->where('id', $row->id)->update(['processed_at' => now(), 'result' => mb_substr($result, 0, 120)]);

            return $result;
        });
    }
}
