<?php

namespace App\Models;

use App\Domain\Payments\PaymentPlan;
use App\Domain\Payments\ServiceDetails;
use App\Domain\Puja\PujaRequests;
use App\Domain\Reports\ReportJobs;
use App\Support\BookingSteps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Offering extends Model
{
    public const STATUSES = ['draft' => 'Draft (hidden)', 'active' => 'Active (public)', 'paused' => 'Paused (hidden)', 'retired' => 'Retired'];

    /** Service addresses that moved (old slug => new slug); old links redirect permanently. */
    public const MOVED = [
        'santan-badha-puja' => 'santan-prapti-puja',
        'shatru-badha-nazar-dosh-puja' => 'shatru-badha-puja',
        'nasha-mukti-prarthana' => 'nasha-mukti-puja',
        'palmistry-photo-report' => 'palmistry',
    ];

    protected $fillable = ['family_id', 'slug', 'status', 'featured', 'image_path', 'sort'];

    protected static function booted(): void
    {
        static::creating(fn (Offering $o) => $o->ref ??= (string) Str::ulid());
    }

    protected function casts(): array
    {
        return ['featured' => 'boolean', 'activated_at' => 'datetime'];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(ServiceFamily::class, 'family_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(OfferingTranslation::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(OfferingVariant::class)->orderBy('sort')->orderBy('id');
    }

    public function bundleItems(): BelongsToMany
    {
        return $this->belongsToMany(Offering::class, 'bundle_items', 'bundle_offering_id', 'item_offering_id');
    }

    /**
     * Offerings visitors can see and buy. Online puja and chadhava are no longer sold: those
     * families are replaced by the "Puja on request" form (App\Domain\Puja\PujaRequests).
     */
    public function scopePublic(Builder $q): Builder
    {
        return $q->where('status', 'active')
            ->whereDoesntHave('family', fn (Builder $f) => $f->whereIn('code', PujaRequests::RETIRED_FAMILIES));
    }

    public function t(?string $locale = null): ?OfferingTranslation
    {
        $locale ??= app()->getLocale();
        $all = $this->relationLoaded('translations') ? $this->translations : $this->translations()->get();

        $t = $all->firstWhere('locale', $locale);

        // A translation is used only once it has a title; otherwise English is shown.
        return $t && $t->title ? $t : $all->firstWhere('locale', 'en');
    }

    public function fromPriceMinor(): ?int
    {
        $prices = $this->variants->where('active', true)->pluck('price_minor')->filter(fn ($p) => $p !== null);

        return $prices->isEmpty() ? null : (int) $prices->min();
    }

    public function toApi(bool $detail = false): array
    {
        $t = $this->t();
        $out = [
            'ref' => $this->ref, 'slug' => $this->slug, 'family' => $this->family?->code, 'family_name' => $this->family?->label(),
            'title' => $t?->title, 'summary' => $t?->summary, 'featured' => $this->featured,
            'image_url' => $this->image_path ? asset($this->image_path) : null,
            'from_price_minor' => $this->fromPriceMinor(), 'currency' => 'INR',
        ];
        if ($detail) {
            $plan = app(PaymentPlan::class)->forOffering($this);
            $out += [
                'body' => $t?->body, 'includes' => $t?->includes ?? [], 'audience' => $t?->audience ?? [],
                'process' => $t?->process ?? [], 'benefits' => $t?->benefits ?? [],
                'faqs' => array_map(fn ($f) => ['q' => $f[0], 'a' => $f[1]], $t?->faqList() ?? []),
                'steps' => BookingSteps::for($this),
                // {type: full} or {type: advance, percent}: how much is paid at booking.
                'payment_plan' => $plan,
                'has_period' => ReportJobs::hasPeriod($this->slug) && in_array($this->family?->code, ['report', 'bundle', 'written_question'], true),
                'default_period_days' => ReportJobs::defaultPeriod($this->slug),
                'exclusions' => $t?->exclusions, 'disclaimer' => $t?->disclaimer,
                'variants' => $this->variants->where('active', true)->values()->map(fn ($v) => [
                    'ref' => $v->ref, 'name' => $v->label(), 'mode' => $v->mode, 'duration_min' => $v->duration_min,
                    'participants' => $v->participants, 'urgent' => $v->urgent, 'price_minor' => $v->price_minor, 'currency' => $v->currency,
                    'details' => ServiceDetails::kind($v->setRelation('offering', $this)), 'needs_two' => ReportJobs::needsTwo($this->slug), 'needs_address' => ReportJobs::printed($this->slug), 'delivery_minor' => ReportJobs::printed($this->slug) ? ReportJobs::deliveryFee() : null,
                    // Paid at booking when the service is booked with an advance (null = full price).
                    'advance_percent' => ($vp = app(PaymentPlan::class)->forOffering($this, $v))['type'] === 'advance' ? $vp['percent'] : null,
                    'advance_minor' => $vp['type'] === 'advance' && $v->price_minor ? PaymentPlan::advanceOf((int) $v->price_minor + (ReportJobs::printed($this->slug) ? ReportJobs::deliveryFee() : 0), (int) $vp['percent']) : null,
                ])->all(),
            ];
        }

        return $out;
    }
}
