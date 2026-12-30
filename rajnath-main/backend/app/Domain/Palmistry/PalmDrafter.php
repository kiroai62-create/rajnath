<?php

namespace App\Domain\Palmistry;

use App\Domain\Assistant\AiProviders;
use App\Domain\Content\RashifalWriter;
use App\Domain\Notify\StaffAlerts;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * First draft of a palmistry reading from the customer's two palm photos, written by an AI that reads images
 * (for example Gemini, OpenAI GPT-4o/4.1, Groq Llama 4, Mistral Pixtral, or an OpenRouter vision model; chosen in
 * Admin › AI assistant › "Palmistry readings"). The team reviews, edits and approves before the customer sees it.
 */
class PalmDrafter
{
    public function __construct(private AiProviders $ai, private SettingsRepository $settings, private AuditLogger $audit) {}

    /** @var list<array{provider: string, model: string, ok: bool, error: ?string}> every provider tried for the last draft */
    private array $attempts = [];

    public function available(): bool
    {
        return (bool) $this->settings->get('ai.palm.enabled', true) && $this->ai->withPurpose('palm')->available();
    }

    /** Cache key that marks a draft being written in the background (the editor shows "AI is writing…"). */
    public static function busyKey(int $readingId): string
    {
        return 'ai.drafting.palm.'.$readingId;
    }

    /** Who wrote the last draft and which providers failed before it (shown to staff). */
    public function lastAttempts(): string
    {
        return $this->ai->describeAttempts($this->attempts);
    }

    /**
     * @param  string|null  $provider  AI chosen by staff (null = the "Palmistry" choice in Admin › AI, then the order)
     * @param  string|null  $model  model chosen for that AI (null = its model for photos)
     * @return array<string, string> the drafted sections (saved on the reading)
     */
    public function draft(object $r, ?string $provider = null, ?string $model = null): array
    {
        $this->attempts = [];
        if (! in_array($r->status, ['submitted', 'in_review'], true) || ! $r->left_photo || ! $r->right_photo) {
            throw new RuntimeException('The palm photos are not there yet.');
        }
        $img = function (string $path): string {
            $bytes = Storage::disk(PalmReadings::DISK)->get($path);
            if (! $bytes) {
                throw new RuntimeException('Palm photo missing.');
            }

            return 'data:image/jpeg;base64,'.base64_encode($bytes);
        };
        $lang = $r->report_language === 'hi' ? 'Hindi (Devanagari script, simple words)' : 'English (simple, warm Indian English)';
        $words = max(150, (int) round(((int) $this->settings->get('ai.reports.words', 700)) * 0.6));
        $keys = array_keys(PalmReadings::SECTIONS);
        $system = 'You are the senior palmist of Acharya Dr. Rajnath Jha (Patna). Read the two palm photos carefully, following classical Indian Hasta Samudrika Shastra. '
            .'Describe only what is visible in the photos (shape of the hand, fingers, the lines, mounts and signs); where a line is unclear, say so. '
            .'No fear, no certainty about death, illness or disaster, no medical, legal or financial instructions; remedies are simple and traditional. '
            ."Write in $lang. Each section at least $words words, several short paragraphs separated by a blank line, no markdown, no bullet symbols. "
            .'Reply with ONLY a JSON object whose keys are exactly: '.implode(', ', $keys).'.';
        $about = 'Sections (key: title): '.collect(PalmReadings::SECTIONS)->map(fn ($t, $k) => "$k: $t")->implode('; ').'. '
            .'Dominant (writing) hand: '.($r->dominant_hand ?: 'not given').'. Age: '.($r->age ?: 'not given').'. Gender: '.($r->gender ?: 'not given').'.'
            .($r->question ? ' The customer asks: '.mb_substr((string) $r->question, 0, 800) : '');
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => $about.' First photo: LEFT palm. Second photo: RIGHT palm.'],
            ['type' => 'image_url', 'image_url' => ['url' => $img($r->left_photo)]],
            ['type' => 'image_url', 'image_url' => ['url' => $img($r->right_photo)]],
        ]]];
        // A reply without a real overview (a model that could not see the photos, or not JSON) goes to the next AI.
        $usable = function (string $text): bool {
            $j = RashifalWriter::extractJson($text);

            return is_string($j['overview'] ?? null) && mb_strlen(trim($j['overview'])) >= 50 && count(array_filter($j, fn ($v) => is_string($v) && trim($v) !== '')) >= 3;
        };
        $ai = $this->ai->withPurpose('palm')->prefer($provider, $model);
        [$p, $usedModel, $text, , , , $this->attempts] = $ai->complete($messages, min(16000, $words * count($keys) * 3 + 1500), $usable);
        $used = $this->ai->label($p).' · '.$usedModel;
        $json = RashifalWriter::extractJson($text);
        $sections = [];
        foreach ($keys as $k) {
            $sections[$k] = is_string($json[$k] ?? null) ? trim(preg_replace('/^#+\s*/m', '', $json[$k])) : '';
        }
        if (mb_strlen($sections['overview']) < 50) {
            throw new RuntimeException('The AI could not read the photos ('.$used.'). Choose a model that reads images, e.g. Gemini or GPT-4o.');
        }
        DB::table('palm_readings')->where('id', $r->id)->whereIn('status', ['submitted', 'in_review'])->update([
            'report' => json_encode($sections, JSON_UNESCAPED_UNICODE), 'status' => 'in_review', 'ai_drafted_at' => now(), 'ai_provider' => mb_substr($used, 0, 60), 'ai_error' => null, 'updated_at' => now(),
        ]);
        $this->audit->record('palm.ai_drafted', null, ['reading' => $r->ref, 'written_by' => $used, 'chosen' => $provider, 'tried' => collect($this->attempts)->pluck('provider')->values()->all()], null, 'system');

        return $sections;
    }

    /** Background draft (job). $rewrite: staff asked for it, so an existing draft is replaced. */
    public function draftAndNotify(int $id, ?string $provider = null, ?string $model = null, bool $rewrite = false): void
    {
        try {
            $r = DB::table('palm_readings')->find($id);
            if (! $r || ! in_array($r->status, ['submitted', 'in_review'], true) || ($r->ai_drafted_at && ! $rewrite)) {
                return;
            }
            try {
                $this->draft($r, $provider, $model);
                app(StaffAlerts::class)->send('reports.fulfil', 'AI palm draft ready to review', "The AI has written the draft of palm reading {$r->ref}. ".$this->lastAttempts().' Please check, edit and approve it.', route('admin.palm.show', $r->ref));
            } catch (Throwable $e) {
                report($e);
                DB::table('palm_readings')->where('id', $r->id)->update(['ai_error' => mb_substr($e->getMessage(), 0, 250)]);
            }
        } finally {
            Cache::forget(self::busyKey($id));
        }
    }
}
