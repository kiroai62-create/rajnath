<?php

namespace App\Http\Controllers;

use App\Domain\WhatsApp\CloudApi;
use App\Domain\WhatsApp\WhatsAppConfig;
use App\Domain\WhatsApp\WhatsAppInbox;
use App\Jobs\HandleWhatsAppInbound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
            'event' => ['required', 'in:message,status'], 'from' => ['nullable', 'string', 'max:80'],
            'jid' => ['nullable', 'string', 'max:60', 'regex:/^[0-9]{5,25}@(lid|s\.whatsapp\.net)$/'],
            'name' => ['nullable', 'string', 'max:120'], 'id' => ['nullable', 'string', 'max:128'], 'text' => ['nullable', 'string', 'max:6000'],
            'state' => ['nullable', 'string', 'max:20'],
        ]);
        if ($d['event'] === 'status') {
            Cache::forget('wa.web.open');

            return response()->json(['ok' => true]);
        }
        if ($this->cfg->mode() === 'web') {
            $this->store('web', (string) ($d['from'] ?? ''), $d['name'] ?? null, (string) ($d['id'] ?? ''), (string) ($d['text'] ?? ''), $d['jid'] ?? null);
        }

        return response()->json(['ok' => true]);
    }

    private function store(string $provider, string $from, ?string $name, string $id, string $text, ?string $jid = null): void
    {
        $e164 = $from !== '' ? WhatsAppConfig::e164($from) : null;
        if ((! $e164 && ! $jid) || trim($text) === '') {
            return;
        }
        // A very chatty number (or a loop between two bots) is not answered more than 30 times in 10 minutes.
        $contact = $jid && str_ends_with($jid, '@lid') ? $this->inbox->contactByJid($jid, $e164, $name) : ($e164 ? $this->inbox->contact($e164, $name) : null);
        if (! $contact) {
            return;
        }
        $recent = DB::table('whatsapp_messages')->where('contact_id', $contact->id)->where('direction', 'in')->where('created_at', '>=', now()->subMinutes(10))->count();
        $msgId = $this->inbox->recordInbound($provider, $contact, $id, $text);
        if ($msgId && $recent < 30) {
            HandleWhatsAppInbound::dispatch($msgId);
        }
    }
}
