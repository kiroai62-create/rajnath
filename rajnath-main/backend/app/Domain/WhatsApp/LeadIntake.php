<?php

namespace App\Domain\WhatsApp;

use App\Domain\Identity\CustomerAuth;
use App\Domain\Notify\StaffAlerts;
use App\Models\Enquiry;
use App\Models\Offering;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Enquiries from outside the website: Justdial leads (pushed by Justdial's lead API to our secret address, or
 * typed in by the team) and leads from phone calls or walk-ins. Each becomes an enquiry in Admin › Enquiries, and
 * the AI greets the person on WhatsApp, answers their questions and can book the service there.
 */
class LeadIntake
{
    public const SOURCES = ['website' => 'Website', 'app' => 'App', 'whatsapp' => 'WhatsApp', 'justdial' => 'Justdial', 'phone' => 'Phone call', 'walk_in' => 'Walk-in', 'other' => 'Other'];

    public function __construct(private SettingsRepository $settings, private AuditLogger $audit) {}

    /** Secret part of the Justdial lead address, made once. */
    public function justdialToken(bool $renew = false): string
    {
        $t = (string) $this->settings->get('leads.justdial.token');
        if ($t === '' || $renew) {
            $t = Str::random(40);
            $this->settings->set('leads.justdial.token', $t, secret: true, group: 'leads');
        }

        return $t;
    }

    public function autoWhatsApp(): bool
    {
        return (bool) $this->settings->get('leads.auto_whatsapp', true);
    }

    /**
     * Saves one lead (once per source and lead id) and starts the WhatsApp conversation.
     *
     * @param  array{name?: ?string, phone?: ?string, email?: ?string, category?: ?string, city?: ?string, area?: ?string, message?: ?string, lead_id?: ?string}  $d
     */
    public function add(string $source, array $d, ?int $staffId = null): ?Enquiry
    {
        $source = isset(self::SOURCES[$source]) ? $source : 'other';
        try {
            $phone = CustomerAuth::normalisePhone((string) ($d['phone'] ?? ''));
        } catch (ValidationException) {
            return null;
        }
        $leadId = isset($d['lead_id']) && $d['lead_id'] !== '' ? mb_substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $d['lead_id']), 0, 80) : null;
        if ($leadId && ($e = Enquiry::where('source', $source)->where('source_ref', $leadId)->first())) {
            return $e;   // Justdial sends the same lead again when we are slow to answer
        }
        $category = trim(strip_tags((string) ($d['category'] ?? '')));
        $offering = $category !== '' ? $this->matchOffering($category) : null;
        $email = filter_var(trim((string) ($d['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
        $user = DB::table('users')->where('phone_e164', $phone)->where('kind', 'customer')->value('id');
        $e = new Enquiry([
            'user_id' => $user, 'offering_id' => $offering?->id, 'name' => mb_substr(trim(strip_tags((string) ($d['name'] ?? ''))) ?: 'Customer', 0, 120),
            'phone_e164' => $phone, 'email' => $email ? mb_substr($email, 0, 190) : null,
            'message' => mb_substr(trim('['.self::SOURCES[$source].'] '.implode(' · ', array_filter([
                $category !== '' ? 'Looking for: '.$category : null, trim(implode(', ', array_filter([strip_tags((string) ($d['area'] ?? '')), strip_tags((string) ($d['city'] ?? ''))]))) ?: null,
                trim(strip_tags((string) ($d['message'] ?? ''))) ?: null,
            ]))), 0, 2000),
        ]);
        $e->forceFill(['source' => $source, 'source_ref' => $leadId])->save();
        $this->audit->record('enquiry.created', $e, ['via' => $source], null, $staffId ? null : $source);
        app(StaffAlerts::class)->send('bookings.view', 'New '.self::SOURCES[$source].' enquiry', $e->name.' ('.$phone.'): '.$e->message, route('admin.enquiries.show', $e));
        if ($this->autoWhatsApp()) {
            rescue(fn () => app(FollowUps::class)->lead($e, self::SOURCES[$source]), null, true);
        }

        return $e;
    }

    private function matchOffering(string $text): ?Offering
    {
        $t = mb_strtolower($text);
        try {
            return Offering::public()->with('translations')->get()->first(function ($o) use ($t) {
                $title = mb_strtolower((string) $o->t('en')?->title);

                return $title !== '' && (str_contains($t, $title) || str_contains($title, $t));
            });
        } catch (Throwable) {
            return null;
        }
    }
}
