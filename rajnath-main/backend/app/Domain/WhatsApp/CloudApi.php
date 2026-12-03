<?php

namespace App\Domain\WhatsApp;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Meta WhatsApp Cloud API: send messages, verify webhook signatures and read incoming messages. */
class CloudApi
{
    public function __construct(private WhatsAppConfig $cfg) {}

    private function endpoint(): string
    {
        $id = (string) $this->cfg->get('whatsapp.cloud.phone_number_id');
        if (! preg_match('/^\d{6,20}$/', $id)) {
            throw new RuntimeException('WhatsApp phone number ID looks wrong.');
        }

        return 'https://graph.facebook.com/'.config('services.whatsapp.graph_version', 'v21.0').'/'.$id.'/messages';
    }

    /** @return string provider message id */
    private function post(array $body): string
    {
        $res = Http::withToken((string) $this->cfg->get('whatsapp.cloud.token'))->acceptJson()->timeout(15)->connectTimeout(5)
            ->post($this->endpoint(), ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $body);
        if (! $res->successful()) {
            throw new RuntimeException('WhatsApp Cloud API: '.mb_substr((string) ($res->json('error.message') ?? 'HTTP '.$res->status()), 0, 200));
        }

        return (string) $res->json('messages.0.id');
    }

    public function sendText(string $e164, string $text): string
    {
        return $this->post(['to' => ltrim($e164, '+'), 'type' => 'text', 'text' => ['preview_url' => true, 'body' => mb_substr($text, 0, 4000)]]);
    }

    /**
     * Business-initiated message outside the 24-hour window: an approved template with one body
     * parameter ({{1}}) that carries the text.
     */
    public function sendTemplate(string $e164, string $name, string $language, string $text): string
    {
        return $this->post(['to' => ltrim($e164, '+'), 'type' => 'template', 'template' => [
            'name' => $name, 'language' => ['code' => $language],
            'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr(preg_replace('/\s*\n\s*/', ' · ', $text), 0, 1000)]]]],
        ]]);
    }

    /** X-Hub-Signature-256 check with the app secret. */
    public function validSignature(string $raw, ?string $header): bool
    {
        $secret = (string) $this->cfg->get('whatsapp.cloud.app_secret');
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $header);
    }

    /**
     * Incoming messages of one webhook payload.
     *
     * @return list<array{from: string, name: ?string, id: string, text: string}>
     */
    public static function messages(array $payload): array
    {
        $out = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                $names = collect($v['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ($v['messages'] ?? [] as $m) {
                    $text = match ($m['type'] ?? '') {
                        'text' => $m['text']['body'] ?? '',
                        'button' => $m['button']['text'] ?? '',
                        'interactive' => $m['interactive']['button_reply']['title'] ?? ($m['interactive']['list_reply']['title'] ?? ''),
                        'image', 'video', 'audio', 'document', 'sticker' => '['.$m['type'].($m[$m['type']]['caption'] ?? '' ? ': '.$m[$m['type']]['caption'] : '').']',
                        'location' => '[location '.($m['location']['latitude'] ?? '').','.($m['location']['longitude'] ?? '').']',
                        default => '['.($m['type'] ?? 'message').']',
                    };
                    $out[] = ['from' => (string) ($m['from'] ?? ''), 'name' => $names[$m['from'] ?? ''] ?? null, 'id' => (string) ($m['id'] ?? ''), 'text' => (string) $text];
                }
            }
        }

        return $out;
    }
}
