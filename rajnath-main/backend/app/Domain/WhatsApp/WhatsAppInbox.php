<?php

namespace App\Domain\WhatsApp;

use Illuminate\Support\Facades\DB;

/** Stores WhatsApp contacts and messages (both directions) for the admin inbox. */
class WhatsAppInbox
{
    /**
     * The contact of a chat whose number is hidden (WhatsApp "LID"). When the number is known too, the LID chat and
     * the number's contact become one.
     */
    public function contactByJid(string $jid, ?string $e164, ?string $name = null): object
    {
        if ($e164) {
            $c = $this->contact($e164, $name);
            if (! $c->wa_jid) {
                DB::table('whatsapp_contacts')->where('wa_jid', $jid)->where('id', '!=', $c->id)->update(['wa_jid' => null]);
                DB::table('whatsapp_contacts')->where('id', $c->id)->update(['wa_jid' => $jid]);
            }

            return DB::table('whatsapp_contacts')->find($c->id);
        }
        $c = DB::table('whatsapp_contacts')->where('wa_jid', $jid)->first();
        if (! $c) {
            DB::table('whatsapp_contacts')->insertOrIgnore(['wa_jid' => $jid, 'name' => $name ? mb_substr(strip_tags($name), 0, 120) : null, 'created_at' => now(), 'updated_at' => now()]);
            $c = DB::table('whatsapp_contacts')->where('wa_jid', $jid)->first();
        }

        return $c;
    }

    /** The customer told us their number in a hidden-number chat: remember it (unless another chat already has it). */
    public function attachPhone(object $contact, string $e164): void
    {
        if ($contact->phone_e164 || DB::table('whatsapp_contacts')->where('phone_e164', $e164)->exists()) {
            return;
        }
        $userId = DB::table('users')->where('phone_e164', $e164)->where('kind', 'customer')->value('id');
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['phone_e164' => $e164, 'user_id' => $contact->user_id ?? $userId, 'updated_at' => now()]);
    }

    /** The contact row for a number, created on first use and linked to the customer account with that mobile. */
    public function contact(string $e164, ?string $name = null): object
    {
        $c = DB::table('whatsapp_contacts')->where('phone_e164', $e164)->first();
        $userId = DB::table('users')->where('phone_e164', $e164)->where('kind', 'customer')->value('id');
        if (! $c) {
            DB::table('whatsapp_contacts')->insertOrIgnore(['phone_e164' => $e164, 'name' => $name ? mb_substr(strip_tags($name), 0, 120) : null, 'user_id' => $userId,
                'created_at' => now(), 'updated_at' => now()]);

            return DB::table('whatsapp_contacts')->where('phone_e164', $e164)->first();
        }
        $upd = [];
        if ($name && ! $c->name) {
            $upd['name'] = mb_substr(strip_tags($name), 0, 120);
        }
        if ($userId && ! $c->user_id) {
            $upd['user_id'] = $userId;
        }
        if ($upd) {
            DB::table('whatsapp_contacts')->where('id', $c->id)->update($upd + ['updated_at' => now()]);
            $c = DB::table('whatsapp_contacts')->find($c->id);
        }

        return $c;
    }

    /** Saves an incoming message once (duplicates from webhook retries are ignored). Returns the new message id or null. */
    public function recordInbound(string $provider, object $contact, string $providerId, string $body): ?int
    {
        $body = mb_substr(trim($body), 0, 4000);
        if ($providerId !== '' && DB::table('whatsapp_messages')->where('provider_message_id', $providerId)->exists()) {
            return null;
        }
        $id = DB::table('whatsapp_messages')->insertGetId(['contact_id' => $contact->id, 'direction' => 'in', 'provider' => $provider,
            'provider_message_id' => $providerId !== '' ? mb_substr($providerId, 0, 128) : null, 'body' => $body, 'author' => 'customer', 'status' => 'received', 'created_at' => now()]);
        DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['last_inbound_at' => now(), 'unread' => DB::raw('unread + 1'), 'updated_at' => now()]);

        return $id;
    }

    public function recordOutbound(string $provider, object $contact, ?string $providerId, string $body, string $author, string $status = 'sent', ?string $error = null): int
    {
        $id = DB::table('whatsapp_messages')->insertGetId(['contact_id' => $contact->id, 'direction' => 'out', 'provider' => $provider,
            'provider_message_id' => $providerId ? mb_substr($providerId, 0, 128) : null, 'body' => mb_substr($body, 0, 4000), 'author' => $author,
            'status' => $status, 'error' => $error ? mb_substr($error, 0, 255) : null, 'created_at' => now()]);
        if ($status === 'sent') {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update(['last_outbound_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** @return list<array{role: string, content: string}> last messages as a chat history (oldest first) */
    public function history(int $contactId, int $limit = 12, ?int $beforeId = null): array
    {
        return DB::table('whatsapp_messages')->where('contact_id', $contactId)->when($beforeId, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')->limit($limit)->get(['direction', 'body'])->reverse()
            ->map(fn ($m) => ['role' => $m->direction === 'in' ? 'user' : 'assistant', 'content' => $m->body])->values()->all();
    }
}
