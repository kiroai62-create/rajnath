<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Practitioners\Practitioners;
use App\Domain\Puja\PujaBookings;
use App\Http\Controllers\Controller;
use App\Models\Offering;
use App\Models\OfferingVariant;
use App\Models\ServiceFamily;
use App\Support\Audit\AuditLogger;
use App\Support\Money;
use App\Support\Navigation;
use App\Support\Uploads\SafeImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CatalogueController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->authorize('catalogue.view');
        $status = (string) $request->query('status', '');
        $family = (string) $request->query('family', '');
        $q = trim((string) $request->query('q', ''));
        $offerings = Offering::with(['translations', 'family', 'variants'])
            ->when($status !== '', fn ($w) => $w->where('status', $status))
            ->when($family !== '', fn ($w) => $w->whereHas('family', fn ($f) => $f->where('code', $family)))
            ->when($q !== '', fn ($w) => $w->whereHas('translations', fn ($t) => $t->where('title', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy('family_id')->orderBy('sort')->paginate(30)->withQueryString();

        return view('admin.catalogue.index', ['offerings' => $offerings, 'families' => ServiceFamily::orderBy('sort')->get(), 'status' => $status, 'family' => $family, 'q' => $q]);
    }

    public function create(): View
    {
        $this->authorize('catalogue.manage');

        return view('admin.catalogue.edit', ['o' => new Offering(['status' => 'draft']), 't' => null, 'families' => ServiceFamily::orderBy('sort')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('catalogue.manage');
        $data = $this->validated($request);
        $o = DB::transaction(function () use ($data) {
            $o = Offering::create(['family_id' => $data['family_id'], 'slug' => $data['slug'], 'status' => 'draft', 'featured' => $data['featured'], 'sort' => $data['sort'], 'image_path' => $data['image_path']]);
            $o->translations()->create($this->translationData($data));
            $o->variants()->create(['name' => 'Standard', 'mode' => null]);

            return $o;
        });
        $this->audit->record('catalogue.offering_created', $o, ['slug' => $o->slug]);

        return redirect()->route('admin.catalogue.edit', $o->ref)->with('status', 'Created as a draft. Add variants and prices, then activate it.');
    }

    public function edit(string $ref): View
    {
        $this->authorize('catalogue.view');
        $o = Offering::with(['translations', 'variants', 'family'])->where('ref', $ref)->firstOrFail();

        $langs = array_diff_key(config('locales.available'), ['en' => true]);
        $lang = array_key_exists((string) request('locale'), $langs) ? request('locale') : array_key_first($langs);

        return view('admin.catalogue.edit', ['o' => $o, 't' => $o->t('en'), 'families' => ServiceFamily::orderBy('sort')->get(),
            'langs' => $langs, 'lang' => $lang, 'tl' => $o->translations->firstWhere('locale', $lang)]);
    }

    /**
     * Text of a service in another language (RP-24). A language without a title is not used,
     * so the page falls back to English. Empty title removes the translation.
     */
    public function saveTranslation(Request $request, string $ref, string $locale): RedirectResponse
    {
        $this->authorize('catalogue.manage');
        abort_unless($locale !== 'en' && array_key_exists($locale, config('locales.available')), 404);
        $o = Offering::with('variants')->where('ref', $ref)->firstOrFail();
        $d = $request->validate(['title' => ['nullable', 'string', 'max:160'], 'summary' => ['required_with:title', 'nullable', 'string', 'max:300'],
            'body' => ['nullable', 'string', 'max:10000'], 'includes' => ['nullable', 'string', 'max:4000'], 'audience' => ['nullable', 'string', 'max:4000'],
            'process' => ['nullable', 'string', 'max:6000'], 'benefits' => ['nullable', 'string', 'max:4000'], 'faqs' => ['nullable', 'string', 'max:10000'],
            'exclusions' => ['nullable', 'string', 'max:2000'], 'disclaimer' => ['nullable', 'string', 'max:2000'],
            'variant_names' => ['nullable', 'array'], 'variant_names.*' => ['nullable', 'string', 'max:120']]);
        DB::transaction(function () use ($o, $d, $locale) {
            if (empty($d['title'])) {
                $o->translations()->where('locale', $locale)->delete();
            } else {
                $o->translations()->updateOrCreate(['locale' => $locale], $this->translationData($d));
            }
            foreach ($o->variants as $v) {
                $name = trim((string) ($d['variant_names'][$v->ref] ?? ''));
                $tr = $v->translations ?? [];
                if ($name === '') {
                    unset($tr[$locale]);
                } else {
                    $tr[$locale] = ['name' => $name];
                }
                $v->forceFill(['translations' => $tr ?: null])->save();
            }
        });
        $this->audit->record('catalogue.translation_saved', $o, ['locale' => $locale, 'removed' => empty($d['title'])]);

        return back()->with('status', empty($d['title']) ? 'Translation removed; English is shown.' : config('locales.available')[$locale].' text saved.');
    }

    public function update(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('catalogue.manage');
        $o = Offering::where('ref', $ref)->firstOrFail();
        $data = $this->validated($request, $o);
        if ($o->status === 'active' && ((int) $data['family_id'] !== (int) $o->family_id || $data['slug'] !== $o->slug)) {
            $family = ServiceFamily::findOrFail($data['family_id']);
            if ($problem = $this->publishProblem($o->id, $data['slug'], $family->code)) {
                throw ValidationException::withMessages([(int) $data['family_id'] !== (int) $o->family_id ? 'family_id' : 'slug' => 'This service is live. '.$problem.' Or move it back to draft first.']);
            }
        }
        DB::transaction(function () use ($o, $data) {
            $o->fill(['family_id' => $data['family_id'], 'slug' => $data['slug'], 'featured' => $data['featured'], 'sort' => $data['sort'], 'image_path' => $data['image_path']]);
            $o->updated_by = auth()->id();
            $o->save();
            $o->translations()->updateOrCreate(['locale' => 'en'], $this->translationData($data));
        });
        $this->audit->record('catalogue.offering_updated', $o, ['slug' => $o->slug]);
        Navigation::forget();

        return back()->with('status', 'Saved.');
    }

    public function setStatus(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('catalogue.manage');
        $o = Offering::with(['family', 'variants', 'translations'])->where('ref', $ref)->firstOrFail();
        $status = $request->validate(['status' => ['required', Rule::in(array_keys(Offering::STATUSES))]])['status'];
        if ($status === 'active') {
            if ($o->variants->where('active', true)->isEmpty()) {
                throw ValidationException::withMessages(['status' => 'Add at least one active variant before activating.']);
            }
            if ($problem = $this->publishProblem($o->id, $o->slug, $o->family->code)) {
                throw ValidationException::withMessages(['status' => $problem]);
            }
            if (! $o->t('en')?->title || ! $o->t('en')?->summary) {
                throw ValidationException::withMessages(['status' => 'Add a title and summary before activating.']);
            }
        }
        $before = $o->status;
        $o->forceFill(['status' => $status, 'activated_at' => $status === 'active' ? ($o->activated_at ?? now()) : $o->activated_at, 'updated_by' => auth()->id()])->save();
        $this->audit->record('catalogue.status_changed', $o, ['from' => $before, 'to' => $status]);
        Navigation::forget();

        return back()->with('status', 'Status changed to '.Offering::STATUSES[$status].'.');
    }

    /** Why an offering with this family and web address may not be live, or null when it may. */
    private function publishProblem(int $offeringId, string $slug, string $familyCode): ?string
    {
        if (in_array($familyCode, ['puja', 'chadhava'], true) && ! PujaBookings::canPublish($offeringId, $slug)) {
            return 'Link at least one priest/temple with a verified, current authorisation (Admin › Priests & temples) before publishing this puja.';
        }
        if (! Practitioners::canPublish($slug)) {
            return 'Approve at least one astrologer of this tier, with an approved commission, before publishing (Admin › Practitioners).';
        }

        return null;
    }

    /**
     * Variants and prices. Price changes require prices.manage + step-up (route middleware).
     * A price must be at least ₹1 (the gateway minimum) or empty for "Price on request", and a
     * live service keeps at least one offered variant.
     */
    public function saveVariant(Request $request, string $ref): RedirectResponse
    {
        $this->authorize('prices.manage');
        $o = Offering::where('ref', $ref)->firstOrFail();
        $data = $request->validate([
            'variant' => ['nullable', 'string', 'size:26'],
            'name' => ['required', 'string', 'max:120'],
            'mode' => ['nullable', Rule::in(array_keys(OfferingVariant::MODES))],
            'duration_min' => ['nullable', 'integer', 'min:5', 'max:600'],
            'participants' => ['required', 'integer', 'min:1', 'max:10'],
            'price' => ['nullable', 'string', 'max:20'],
            'urgent' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ]);
        try {
            $price = Money::parseRupees($data['price'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['price' => $e->getMessage()]);
        }
        if ($price !== null && $price < 100) {
            throw ValidationException::withMessages(['price' => 'Enter at least ₹1, or leave empty for "Price on request".']);
        }
        $v = $data['variant'] ? $o->variants()->where('ref', $data['variant'])->firstOrFail() : new OfferingVariant;
        if ($v->exists && $v->active && ! ($data['active'] ?? false) && $o->status === 'active'
            && ! $o->variants()->where('active', true)->whereKeyNot($v->id)->exists()) {
            throw ValidationException::withMessages(['active' => 'This is the only option offered on a live service. Add or switch on another option first, or move the service back to draft.']);
        }
        $before = $v->exists ? ['price_minor' => $v->price_minor, 'active' => $v->active] : null;
        $v->fill(['name' => $data['name'], 'mode' => $data['mode'] ?? null, 'duration_min' => $data['duration_min'] ?? null,
            'participants' => $data['participants'], 'urgent' => (bool) ($data['urgent'] ?? false), 'price_minor' => $price,
            'active' => (bool) ($data['active'] ?? false), 'currency' => 'INR']);
        $v->offering_id = $o->id;
        $v->save();
        $this->audit->record('catalogue.variant_saved', $o, ['variant' => $v->ref, 'before' => $before, 'price_minor' => $price, 'active' => $v->active]);

        return back()->with('status', 'Variant saved'.($price === null ? ' (shown as "Price on request").' : ' at '.Money::format($price).'.'));
    }

    private function validated(Request $request, ?Offering $o = null): array
    {
        $data = $request->validate([
            'family_id' => ['required', 'exists:service_families,id'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['required', 'string', 'max:300'],
            'body' => ['nullable', 'string', 'max:10000'],
            'includes' => ['nullable', 'string', 'max:4000'],
            'audience' => ['nullable', 'string', 'max:4000'],
            'process' => ['nullable', 'string', 'max:6000'],
            'benefits' => ['nullable', 'string', 'max:4000'],
            'faqs' => ['nullable', 'string', 'max:10000'],
            'exclusions' => ['nullable', 'string', 'max:2000'],
            'disclaimer' => ['nullable', 'string', 'max:2000'],
            'image_path' => ['nullable', 'string', 'max:255', 'regex:#^(images|uploads)/[A-Za-z0-9/_\-]+\.(jpg|jpeg|png|webp)$#'],
            'image' => ['nullable', 'file', 'max:8192'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
        $data += ['slug' => null, 'image_path' => null, 'body' => null, 'includes' => null, 'audience' => null, 'process' => null, 'benefits' => null, 'faqs' => null, 'exclusions' => null, 'disclaimer' => null];
        $data['slug'] = $data['slug'] ?: Str::slug($data['title']);
        if (Offering::where('slug', $data['slug'])->when($o, fn ($q) => $q->whereKeyNot($o->id))->exists()) {
            throw ValidationException::withMessages(['slug' => 'Another service already uses this web address.']);
        }
        if ($request->hasFile('image')) {
            $data['image_path'] = 'uploads/'.SafeImage::storeForWeb($request->file('image'), 'uploads', 'services', 'image')['path'];
        } elseif ($data['image_path'] && ! is_file(public_path($data['image_path']))) {
            throw ValidationException::withMessages(['image_path' => 'Image not found on the server.']);
        }
        unset($data['image']);
        $data['featured'] = (bool) ($data['featured'] ?? false);
        $data['sort'] = (int) ($data['sort'] ?? 0);

        return $data;
    }

    private function translationData(array $d): array
    {
        $lines = fn (?string $s) => $s ? array_values(array_filter(array_map('trim', preg_split('/\R/', $s)))) : null;

        return ['title' => $d['title'], 'summary' => $d['summary'], 'body' => $d['body'] ?? null, 'includes' => $lines($d['includes'] ?? null),
            'audience' => $lines($d['audience'] ?? null), 'process' => $lines($d['process'] ?? null), 'benefits' => $lines($d['benefits'] ?? null),
            'faqs' => self::parseFaqs($d['faqs'] ?? null), 'exclusions' => $d['exclusions'] ?? null, 'disclaimer' => $d['disclaimer'] ?? null,
            'meta_description' => mb_substr($d['summary'], 0, 300)];
    }

    /**
     * One question per line, written "Question? | Answer".
     *
     * @return array<int, array{0: string, 1: string}>|null
     */
    public static function parseFaqs(?string $text): ?array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $text) as $line) {
            [$q, $a] = array_map('trim', explode('|', $line, 2) + [1 => '']);
            if ($q !== '' && $a !== '') {
                $out[] = [$q, $a];
            }
        }

        return $out ?: null;
    }

    /** @param array<int, array{0: string, 1: string}>|null $faqs */
    public static function faqText(?array $faqs): string
    {
        return collect($faqs ?? [])->map(fn ($f) => ($f[0] ?? '').' | '.($f[1] ?? ''))->implode("\n");
    }
}
