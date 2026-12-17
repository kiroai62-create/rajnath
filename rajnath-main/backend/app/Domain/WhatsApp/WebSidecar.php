<?php

namespace App\Domain\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Client for the WhatsApp Web sidecar (deploy/whatsapp, Node.js + Baileys). The sidecar runs on
 * the internal Docker network only; every call carries the shared secret from the server .env.
 */
class WebSidecar
{
    private function http(int $timeout = 8): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.whatsapp.sidecar_url'), '/'))
            ->withHeaders(['X-Sidecar-Secret' => (string) config('services.whatsapp.sidecar_secret')])
            ->acceptJson()->timeout($timeout)->connectTimeout(3);
    }

    /** @return array{state: string, qr?: ?string, me?: ?string, error?: string} state: open | qr | connecting | closed | unreachable */
    public function status(): array
    {
        if ((string) config('services.whatsapp.sidecar_secret') === '') {
            return ['state' => 'unreachable', 'error' => 'WA_SIDECAR_SECRET is not set in the server .env.'];
        }
        try {
            $res = $this->http(5)->get('/status');
            if (! $res->successful()) {
                return ['state' => 'unreachable', 'error' => 'HTTP '.$res->status()];
            }
            $s = (array) $res->json();
            $state = in_array($s['state'] ?? '', ['open', 'qr', 'connecting', 'closed'], true) ? $s['state'] : 'connecting';
            $qr = isset($s['qr']) && is_string($s['qr']) && str_starts_with($s['qr'], 'data:image/png;base64,') ? $s['qr'] : null;

            $w = is_array($s['webhook'] ?? null) ? $s['webhook'] : [];

            return ['state' => $state, 'qr' => $qr, 'me' => isset($s['me']) ? WhatsAppConfig::e164((string) $s['me']) : null,
                'webhook' => ['ok' => $w['ok'] ?? null, 'status' => isset($w['status']) ? (int) $w['status'] : null, 'at' => isset($w['at']) ? mb_substr((string) $w['at'], 0, 30) : null,
                    'error' => isset($w['error']) ? mb_substr(strip_tags((string) $w['error']), 0, 200) : null,
                    'received' => (int) ($w['received'] ?? 0), 'replied' => (int) ($w['replied'] ?? 0), 'failed' => (int) ($w['failed'] ?? 0)]];
        } catch (Throwable $e) {
            return ['state' => 'unreachable', 'error' => 'The WhatsApp service is not running (start it with deploy/deploy.sh).'];
        }
    }

    /** @return string provider message id */
    /** @param int $delayMs wait with "typing…" shown before sending (bot replies feel human) */
    public function sendText(?string $e164, string $text, int $delayMs = 0, ?string $jid = null): string
    {
        $res = $this->http(20 + intdiv(max(0, $delayMs), 1000))->post('/send', array_filter(['to' => $e164 ? ltrim($e164, '+') : null, 'jid' => $jid,
            'text' => mb_substr($text, 0, 4000), 'delay_ms' => max(0, min(30000, $delayMs))], fn ($v) => $v !== null));
        if (! $res->successful()) {
            Cache::forget('wa.web.open');
            throw new RuntimeException('WhatsApp Web: '.mb_substr((string) ($res->json('error') ?? 'HTTP '.$res->status()), 0, 200));
        }

        return (string) ($res->json('id') ?? '');
    }

    public function logout(): void
    {
        Cache::forget('wa.web.open');
        $this->http(15)->post('/logout');
    }

    public function restart(): void
    {
        Cache::forget('wa.web.open');
        $this->http(15)->post('/restart');
    }
}
