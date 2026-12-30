<?php

namespace App\Domain\WhatsApp;

use App\Domain\Identity\CustomerAuth;
use App\Domain\Notify\StaffAlerts;
use App\Jobs\GreetLead;
use App\Models\Enquiry;
use App\Models\Offering;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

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
     * Saves one lead (once per source and lead id) and starts the WhatsApp conversation and the automatic reminders.
     * The same person asking again within 7 days (same number, lead still open) is added to the existing lead
     * instead of a new one, so they are not greeted twice.
     *
     * @param  array{name?: ?string, phone?: ?string, email?: ?string, category?: ?string, city?: ?string, area?: ?string, message?: ?string, lead_id?: ?string}  $d
     * @param  bool  $greet  send the WhatsApp greeting (imports of old leads may switch it off)
     */
    public function add(string $source, array $d, ?int $staffId = null, bool $greet = true): ?Enquiry
    {
        $source = isset(self::SOURCES[$source]) ? $source : 'other';
        try {
            $phone = CustomerAuth::normalisePhone((string) ($d['phone'] ?? ''));
        } catch (ValidationException) {
            return null;
        }
        $leadId = isset($d['lead_id']) && $d['lead_id'] !== '' ? mb_substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $d['lead_id']), 0, 80) : null;
        if ($leadId && ($e = Enquiry::where('source', $source)->where('source_ref', $leadId)->first())) {
            $e->wasRecentlyCreated = false;

            return $e;   // Justdial sends the same lead again when we are slow to answer
        }
        $category = trim(strip_tags((string) ($d['category'] ?? '')));
        $text = trim('['.self::SOURCES[$source].'] '.implode(' · ', array_filter([
            $category !== '' ? 'Looking for: '.$category : null, trim(implode(', ', array_filter([strip_tags((string) ($d['area'] ?? '')), strip_tags((string) ($d['city'] ?? ''))]))) ?: null,
            trim(strip_tags((string) ($d['message'] ?? ''))) ?: null,
        ])));
        $repeat = ! in_array($source, LeadFollowUps::SOURCES, true) ? null : Enquiry::where('phone_e164', $phone)->whereIn('status', Enquiry::OPEN)->where('created_at', '>=', now()->subDays(7))
            ->whereIn('source', LeadFollowUps::SOURCES)->latest('id')->first();
        if ($repeat) {
            $repeat->forceFill(['message' => mb_substr(trim((string) $repeat->message."\n\nAgain ".now('Asia/Kolkata')->format('d M, g:i A').': '.$text), 0, 2000), 'updated_at' => now()])->save();
            $this->audit->record('enquiry.repeat_lead', $repeat, ['via' => $source, 'lead_id' => $leadId], null, $staffId ? null : $source);
            app(StaffAlerts::class)->send('bookings.view', 'Same person enquired again ('.self::SOURCES[$source].')', $repeat->name.' ('.$phone.'): '.$text, route('admin.enquiries.show', $repeat));
            $repeat->wasRecentlyCreated = false;

            return $repeat;
        }
        $offering = $category !== '' ? $this->matchOffering($category) : null;
        $email = filter_var(trim((string) ($d['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
        $user = DB::table('users')->where('phone_e164', $phone)->where('kind', 'customer')->whereNotNull('phone_verified_at')->value('id');
        $e = new Enquiry([
            'user_id' => $user, 'offering_id' => $offering?->id, 'name' => mb_substr(trim(strip_tags((string) ($d['name'] ?? ''))) ?: 'Customer', 0, 120),
            'phone_e164' => $phone, 'email' => $email ? mb_substr($email, 0, 190) : null, 'message' => mb_substr($text, 0, 2000),
        ]);
        $e->forceFill(['source' => $source, 'source_ref' => $leadId, 'assigned_to' => $staffId])->save();
        $this->audit->record('enquiry.created', $e, ['via' => $source], null, $staffId ? null : $source);
        app(StaffAlerts::class)->send('bookings.view', 'New '.self::SOURCES[$source].' enquiry', $e->name.' ('.$phone.'): '.$e->message, route('admin.enquiries.show', $e));
        // The AI approaches them on WhatsApp straight away, in the background, so Justdial gets its answer at once.
        GreetLead::dispatch((int) $e->id, $greet && $this->autoWhatsApp())->afterCommit();

        return $e->refresh();
    }

    /**
     * Imports leads from a file downloaded from the Justdial business panel (Excel .xlsx or CSV) or from pasted
     * rows. Columns are found by their heading (Name, Mobile, Email, Category / Requirement, City, Area, Lead ID,
     * Date…), in any order. Leads older than $greetDays days are saved without a WhatsApp greeting.
     *
     * @return array{added: int, repeated: int, invalid: int, rows: int}
     */
    public function import(string $source, string $content, string $filename, int $staffId, bool $greet, int $greetDays = 3): array
    {
        $rows = str_ends_with(strtolower($filename), '.xlsx') ? self::xlsxRows($content) : self::csvRows($content);
        $out = ['added' => 0, 'repeated' => 0, 'invalid' => 0, 'rows' => 0];
        if ($rows === []) {
            return $out;
        }
        $map = self::columns($rows[0]);
        if (! isset($map['phone'])) {
            // No heading row: read "name, mobile, requirement" by position.
            $map = ['name' => 0, 'phone' => 1, 'category' => 2];
        } else {
            array_shift($rows);
        }
        foreach (array_slice($rows, 0, 2000) as $row) {
            $get = fn (string $k) => isset($map[$k]) ? trim((string) ($row[$map[$k]] ?? '')) : '';
            if (implode('', array_map('trim', array_map('strval', $row))) === '') {
                continue;
            }
            $out['rows']++;
            $date = $get('date') !== '' ? rescue(fn () => CarbonImmutable::parse(self::excelDate($get('date')), 'Asia/Kolkata'), null, false) : null;
            $fresh = ! $date || $date->greaterThanOrEqualTo(now()->subDays($greetDays));
            $before = Enquiry::count();
            $e = $this->add($source, ['name' => $get('name'), 'phone' => $get('phone'), 'email' => $get('email'), 'category' => $get('category'),
                'city' => $get('city'), 'area' => $get('area'), 'message' => $get('message'), 'lead_id' => $get('lead_id')], $staffId, $greet && $fresh);
            if (! $e) {
                $out['invalid']++;
            } elseif (Enquiry::count() > $before) {
                $out['added']++;
            } else {
                $out['repeated']++;
            }
        }
        $this->audit->record('enquiry.imported', null, ['source' => $source, 'file' => mb_substr($filename, 0, 80)] + $out);

        return $out;
    }

    /** Excel stores dates as day numbers since 1899-12-30. */
    private static function excelDate(string $v): string
    {
        return is_numeric($v) && (float) $v > 20000 && (float) $v < 80000 ? CarbonImmutable::create(1899, 12, 30)->addDays((int) $v)->toDateString() : $v;
    }

    /**
     * Index of each known column in the heading row.
     *
     * @param  list<string>  $head
     * @return array<string, int>
     */
    private static function columns(array $head): array
    {
        $names = [
            'phone' => ['mobile', 'mobile no', 'mobile number', 'phone', 'phone no', 'phone number', 'contact', 'contact no', 'contact number', 'number', 'caller number', 'dncmobile'],
            'name' => ['name', 'customer name', 'caller name', 'customer', 'full name', 'lead name'],
            'email' => ['email', 'email id', 'e-mail', 'mail'],
            'category' => ['category', 'requirement', 'search keyword', 'keyword', 'service', 'looking for', 'interested in', 'product'],
            'city' => ['city', 'location'],
            'area' => ['area', 'locality', 'branch area', 'brancharea', 'address'],
            'lead_id' => ['lead id', 'leadid', 'lead no', 'enquiry id', 'id'],
            'date' => ['date', 'lead date', 'enquiry date', 'received on', 'date time', 'time'],
            'message' => ['message', 'remarks', 'comments', 'note', 'notes', 'query'],
        ];
        $map = [];
        foreach ($head as $i => $h) {
            $h = trim(preg_replace('/[^a-z0-9 -]+/', ' ', strtolower((string) $h)));
            $h = preg_replace('/\s+/', ' ', $h);
            foreach ($names as $key => $aliases) {
                if (! isset($map[$key]) && in_array($h, $aliases, true)) {
                    $map[$key] = $i;
                }
            }
        }

        return $map;
    }

    /** @return list<list<string>> rows of a CSV / tab-separated text (Excel "CSV UTF-8" or a paste from a sheet) */
    private static function csvRows(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        $first = $lines[0] ?? '';
        $sep = substr_count($first, "\t") > substr_count($first, ',') ? "\t" : (substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');

        return array_values(array_map(fn ($l) => str_getcsv($l, $sep, '"', ''), array_filter($lines, fn ($l) => trim($l) !== '')));
    }

    /** @return list<list<string>> rows of the first sheet of an .xlsx file (no formulas, no styles) */
    private static function xlsxRows(string $content): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'jd');
        file_put_contents($tmp, $content);
        $zip = new ZipArchive;
        $opened = false;
        try {
            if ($zip->open($tmp) !== true) {
                return [];
            }
            $opened = true;
            $strings = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                $sst = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
                foreach ($sst?->si ?? [] as $si) {
                    $strings[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', iterator_to_array($si->xpath('.//*[local-name()="t"]') ?: [])));
                }
            }
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheet === false || strlen($sheet) > 20_000_000) {
                return [];
            }
            $doc = simplexml_load_string($sheet, 'SimpleXMLElement', LIBXML_NONET);
            $rows = [];
            foreach ($doc?->sheetData->row ?? [] as $r) {
                $row = [];
                foreach ($r->c as $c) {
                    $col = 0;
                    foreach (str_split(preg_replace('/\d/', '', (string) $c['r'])) as $ch) {
                        $col = $col * 26 + (ord($ch) - 64);
                    }
                    $type = (string) $c['t'];
                    $v = $type === 'inlineStr' ? (string) $c->is->t : (string) $c->v;
                    $row[max(0, $col - 1)] = $type === 's' ? ($strings[(int) $v] ?? '') : $v;
                }
                if ($row) {
                    $max = max(array_keys($row));
                    $rows[] = array_map(fn ($i) => (string) ($row[$i] ?? ''), range(0, $max));
                }
                if (count($rows) > 2001) {
                    break;
                }
            }

            return $rows;
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($tmp);
        }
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
