<?php

namespace App\Http\Controllers;

use App\Domain\Messaging\DeliveryLog;
use App\Domain\WhatsApp\CloudApi;
use App\Domain\WhatsApp\LeadFollowUps;
use App\Domain\WhatsApp\WhatsAppBot;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Domain\WhatsApp\WhatsAppInbox;
use App\Jobs\HandleWhatsAppInbound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Incoming WhatsApp messages (CSRF-exempt, authenticated per source):
 *  - Meta Cloud API: GET verification with the verify token, POST signed with X-Hub-Signature-256.
 *  - WhatsApp Web sidecar: POST with the shared X-Sidecar-Secret header (internal network).
 * Messages are stored once and answered by the bot on the queue.
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private WhatsAppConfig $cfg, private WhatsAppInbox $inbox) {}

    public function verify(Request $request): Response
    {
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        if ($request->query('hub_mode', $request->query('hub.mode')) === 'subscribe' && $token !== '' && hash_equals($this->cfg->verifyToken(), $token)) {
            return response((string) $request->query('hub_challenge', $request->query('hub.challenge', '')), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function cloud(Request $request, CloudApi $api): JsonResponse
    {
        $raw = $request->getContent();
        if (! $api->validSignature($raw, $request->header('X-Hub-Signature-256'))) {
            return response()->json(['error' => 'bad signature'], 401);
        }
        if ($this->cfg->mode() !== 'cloud') {
            return response()->json(['ok' => true, 'ignored' => 'cloud mode is off']);
        }
        foreach (CloudApi::messages((array) json_decode($raw, true)) as $m) {
            $this->store('cloud', $m['from'], $m['name'], $m['id'], $m['text']);
        }

        return response()->json(['ok' => true]);
    }

    public function web(Request $request): JsonResponse
    {
        $secret = (string) config('services.whatsapp.sidecar_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Sidecar-Secret'))) {
            return response()->json(['error' => 'unauthorised'], 401);
        }
        $d = $request->validate([
            'event' => ['required', 'in:message,status,delivered'], 'from' => ['nullable', 'string', 'max:80'],
            'out_id' => ['nullable', 'integer'], 'ok' => ['nullable', 'boolean'], 'error' => ['nullable', 'string', 'max:300'],
            'jid' => ['nullable', 'string', 'max:60', 'regex:/^[0-9]{5,25}@(lid|s\.whatsapp\.net)$/'],
            'name' => ['nullable', 'string', 'max:120'], 'id' => ['nullable', 'string', 'max:128'], 'text' => ['nullable', 'string', 'max:6000'],
            'state' => ['nullable', 'string', 'max:20'],
        ]);
        if ($d['event'] === 'status') {
            Cache::forget('wa.web.open');

            return response()->json(['ok' => true]);
        }
        if ($d['event'] === 'delivered') {
            return $this->delivered($d);
        }
        if ($this->cfg->mode() !== 'web') {
            return response()->json(['ok' => true, 'ignored' => 'WhatsApp Web mode is off (Admin › WhatsApp automation)']);
        }
        $msgId = $this->store('web', (string) ($d['from'] ?? ''), $d['name'] ?? null, (string) ($d['id'] ?? ''), (string) ($d['text'] ?? ''), $d['jid'] ?? null, queue: false);
        if (! $msgId) {
            return response()->json(['ok' => true]);
        }
        // The reply goes back in this response: the WhatsApp service sends it (with "typing…") at once,
        // so answers never wait for the background queue.
        if (! app()->runningInConsole()) {
            @set_time_limit(120);   // web requests only: in a long-lived CLI process (tests) it would end the whole run
        }
        try {
            $reply = app(WhatsAppBot::class)->respond($msgId);
        } catch (Throwable $e) {
            report($e);
            $reply = 'Namaste 🙏 Thank you for your message. Our team will reply to you shortly.';
        }
        if ($reply === null || trim($reply) === '') {
            return response()->json(['ok' => true]);
        }
        $contact = DB::table('whatsapp_contacts')->find(DB::table('whatsapp_messages')->where('id', $msgId)->value('contact_id'));
        $outId = $this->inbox->recordOutbound('web', $contact, null, $reply, 'bot', 'queued');

        return response()->json(['ok' => true, 'reply' => $reply, 'delay_ms' => $this->cfg->replyDelayMs(), 'out_id' => $outId]);
    }

    /** The WhatsApp service reports whether a reply it sent was delivered. */
    private function delivered(array $d): JsonResponse
    {
        $m = DB::table('whatsapp_messages')->where('id', (int) ($d['out_id'] ?? 0))->where('direction', 'out')->first();
        if ($m) {
            $ok = (bool) ($d['ok'] ?? false);
            DB::table('whatsapp_messages')->where('id', $m->id)->update(['status' => $ok ? 'sent' : 'failed',
                'provider_message_id' => $ok && ! empty($d['id']) && ! DB::table('whatsapp_messages')->where('provider_message_id', $d['id'])->exists() ? mb_substr((string) $d['id'], 0, 128) : $m->provider_message_id,
                'error' => $ok ? null : mb_substr((string) ($d['error'] ?? 'not sent'), 0, 255)]);
            if ($ok) {
                DB::table('whatsapp_contacts')->where('id', $m->contact_id)->update(['last_outbound_at' => now(), 'updated_at' => now()]);
            }
            $c = DB::table('whatsapp_contacts')->find($m->contact_id);
            app(DeliveryLog::class)->record('whatsapp', 'web', 'bot_reply', (string) ($c->phone_e164 ?? $c->wa_jid ?? ''), $ok, $d['id'] ?? null, $ok ? null : ($d['error'] ?? null));
        }

        return response()->json(['ok' => true]);
    }

    /** Saves one incoming message and (Cloud API) queues the reply. Returns the stored message id when it is new. */
    private function store(string $provider, string $from, ?string $name, string $id, string $text, ?string $jid = null, bool $queue = true): ?int
    {
        $e164 = $from !== '' ? WhatsAppConfig::e164($from) : null;
        if ((! $e164 && ! $jid) || trim($text) === '') {
            return null;
        }
        // A very chatty number (or a loop between two bots) is not answered more than 30 times in 10 minutes.
        $contact = $jid && str_ends_with($jid, '@lid') ? $this->inbox->contactByJid($jid, $e164, $name) : ($e164 ? $this->inbox->contact($e164, $name) : null);
        if (! $contact) {
            return null;
        }
        if ($e164) {
            // The number came from WhatsApp itself: the customer really writes from it. A different hidden chat that
            // was tied to this number without proof is detached (see WhatsAppInbox::confirmFromChat).
            $contact = $this->inbox->confirmFromChat($contact, $e164, $jid);
        }
        $recent = DB::table('whatsapp_messages')->where('contact_id', $contact->id)->where('direction', 'in')->where('created_at', '>=', now()->subMinutes(10))->count();
        $msgId = $this->inbox->recordInbound($provider, $contact, $id, $text);
        if ($msgId && $e164 && ! preg_match('/^\s*(stop|unsubscribe|band karo|बंद)\s*$/iu', $text)) {
            // A lead wrote back: reminders stop and the assistant takes over (the number came from WhatsApp itself).
            // STOP is handled by the bot (no more messages); START lets us message them again.
            rescue(fn () => app(LeadFollowUps::class)->onInbound($e164, $contact), null, true);
            if (preg_match('/^\s*(start|unstop)\s*$/iu', $text)) {
                DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['opted_out_at' => null]);
            }
        }
        if (! $msgId || $recent >= 30) {
            return null;
        }
        if ($queue) {
            HandleWhatsAppInbound::dispatch($msgId);
        }

        return $msgId;
    }
}
