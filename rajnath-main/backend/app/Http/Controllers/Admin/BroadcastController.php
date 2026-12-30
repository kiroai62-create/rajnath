<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Assistant\AiProviders;
use App\Domain\Content\RashifalWriter;
use App\Domain\Notify\Fcm;
use App\Http\Controllers\Controller;
use App\Jobs\SendBroadcast;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/**
 * Admin › Push messages: write a message (by hand or with AI) and send it to every customer's
 * app inbox, phone (push) and email. Sending needs a fresh step-up; AI only fills the form.
 */
class BroadcastController extends Controller
{
    public const AUDIENCES = ['all' => 'All customers (website and app)', 'app' => 'App users only (signed in on a phone)', 'web' => 'Website-only customers (never used the app)', 'one' => 'One customer'];

    /** Allowed notification links: https://, one website path (not protocol-relative "//host") or an app: screen. */
    public const LINK_RULE = 'regex:#^(https://|/(?![/\\\\])|app:)#';

    public const KINDS = ['offer' => 'Offer or promotion (customers who turned off offers do not get it)', 'general' => 'Important announcement (sent to everyone)'];

    public function index(Fcm $fcm): View
    {
        $this->authorize('content.publish');

        $customers = fn () => User::query()->where('kind', User::KIND_CUSTOMER)->where('status', User::STATUS_ACTIVE);
        $app = fn ($q) => $q->select('tokenable_id')->from('personal_access_tokens')->where('tokenable_type', User::class);
        $all = $customers()->count();
        $appUsers = $customers()->whereIn('id', $app)->count();

        return view('admin.broadcast.index', [
            'audience' => $all, 'counts' => ['all' => $all, 'app' => $appUsers, 'web' => $all - $appUsers],
            'devices' => DB::table('push_tokens')->count(), 'pushReady' => $fcm->configured(), 'aiReady' => app(AiProviders::class)->available(),
            'recent' => DB::table('user_notifications')->where('ref', 'like', 'bc%')->whereRaw('CHAR_LENGTH(ref) = 26')->groupBy('ref')
                ->selectRaw('ref, MIN(title) as title, MIN(kind) as kind, COUNT(*) as recipients, MIN(created_at) as sent_at')->orderByDesc('sent_at')->limit(15)->get(),
        ]);
    }

    /** "Write with AI": fills the title and message from a topic. Nothing is sent. */
    public function ai(Request $request, AiProviders $ai, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('content.publish');
        $d = $request->validate(['topic' => ['required', 'string', 'min:3', 'max:400'], 'language' => ['nullable', Rule::in(['en', 'hi', 'both'])], 'kind' => ['nullable', Rule::in(array_keys(self::KINDS))], 'link' => ['nullable', 'string', 'max:255']]);
        try {
            if (! $ai->available()) {
                throw new RuntimeException('AI is not switched on. Add a key in Admin › AI & automation › AI control centre first.');
            }
            $lang = ['en' => 'simple English', 'hi' => 'simple Hindi (Devanagari)', 'both' => 'Hindi first, then the same in English'][$d['language'] ?? 'en'];
            [, , $text] = $ai->complete([
                ['role' => 'system', 'content' => 'You write short, warm, honest app notifications for an Indian Vedic astrology practice. Return strict JSON only.'],
                ['role' => 'user', 'content' => "Write a push notification for Acharya Dr. Rajnath Jha's app (astrorajnathjha.com) about: {$d['topic']}\n"
                    ."Language: {$lang}. Title max 60 characters, message max 220 characters, one emoji at most. Do not invent prices, dates or discounts that are not in the topic; never promise results.\n"
                    .'Return ONLY {"title": "...", "body": "..."}'],
            ], 600);
            $j = RashifalWriter::extractJson($text);
            if (empty($j['title']) || empty($j['body'])) {
                throw new RuntimeException('The AI answer could not be read. Please try again.');
            }
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->withErrors(['topic' => mb_substr($e->getMessage(), 0, 300)]);
        }
        $audit->record('broadcast.ai_draft', null, ['topic' => Str::limit($d['topic'], 80)]);

        return back()->withInput(['topic' => $d['topic'], 'language' => $d['language'] ?? 'en', 'kind' => $d['kind'] ?? 'offer', 'link' => $d['link'] ?? null,
            'title' => mb_substr(strip_tags((string) $j['title']), 0, 80), 'body' => mb_substr(strip_tags((string) $j['body']), 0, 300)])
            ->with('status', 'AI draft ready. Read it, change anything, then send.');
    }

    /**
     * Queues the broadcast. The form carries a one-time nonce: the broadcast ref is derived from it and
     * claimed in the cache, so a double-click or a resubmitted page never sends the message twice.
     * At least one of push and email must be chosen (the inbox always gets the message).
     */
    public function send(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('content.publish');
        $d = $request->validate([
            'title' => ['required', 'string', 'max:80'], 'body' => ['required', 'string', 'max:300'],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'link' => ['nullable', 'string', 'max:255', self::LINK_RULE], 'confirm' => ['accepted'], 'nonce' => ['required', 'string', 'alpha_num', 'size:32'],
            'audience' => ['nullable', Rule::in(array_keys(self::AUDIENCES))], 'customer' => ['nullable', 'required_if:audience,one', 'string', 'max:190'],
            'channels' => ['required', 'array', 'min:1'], 'channels.*' => [Rule::in(['push', 'email'])],
        ], ['channels.required' => 'Choose how to send it: phone notification, email or both.', 'channels.min' => 'Choose how to send it: phone notification, email or both.',
            'nonce.*' => 'This form is out of date. Reload the page and send again.', 'link.regex' => 'Start the link with https://, / (a page on the website) or app: (a screen in the app).', 'confirm.accepted' => 'Tick the box to confirm sending.',
            'customer.required_if' => 'Enter the customer\'s email or mobile number.']);
        $audience = $d['audience'] ?? 'all';
        $one = null;
        if ($audience === 'one') {
            $c = trim($d['customer']);
            $digits = preg_replace('/\D/', '', $c);
            $one = User::where('kind', User::KIND_CUSTOMER)->where(fn ($w) => $w->where('email', mb_strtolower($c))->orWhere('phone_e164', '+91'.substr($digits, -10))->orWhere('phone_e164', '+'.$digits))->first();
            if (! $one) {
                return back()->withInput()->withErrors(['customer' => 'No customer found with this email or mobile number.']);
            }
            if ($one->status !== User::STATUS_ACTIVE) {
                return back()->withInput()->withErrors(['customer' => 'This customer\'s account is not active, so nothing can be sent to it.']);
            }
        }
        // The inbox (app and website account) always gets it; push and email as chosen.
        $skip = array_values(array_diff(['push', 'email'], $d['channels']));
        // 26 characters like other refs: "bc" + 24 hex characters from the form nonce, so sent messages can be listed together.
        $ref = 'bc'.substr(hash('sha256', $request->user()->id.'|'.$d['nonce']), 0, 24);
        if (! Cache::add('broadcast:sent:'.$ref, 1, now()->addDay())) {
            return redirect()->route('admin.broadcast.index')->with('status', 'This message was already sent; the second submit was ignored.');
        }
        $link = $d['link'] ?? null;
        SendBroadcast::dispatch($ref, $d['kind'], trim(strip_tags($d['title'])), trim(strip_tags($d['body'])), $link !== null && str_starts_with($link, '/') ? url($link) : $link, $audience, $one?->id, $skip);
        $audit->record('broadcast.sent', null, ['ref' => $ref, 'kind' => $d['kind'], 'title' => $d['title'], 'audience' => $audience, 'skip' => $skip]);

        return redirect()->route('admin.broadcast.index')->with('status', $one ? 'Sent to '.$one->name.'.' : 'Sending started. Customers get it in the app and website inbox'.(in_array('push', $skip, true) ? '' : ', as a phone notification').(in_array('email', $skip, true) ? '' : ' and by email').' within a few minutes.');
    }
}
