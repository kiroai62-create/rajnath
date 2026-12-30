<?php

namespace Tests\Feature\Phase13;

use App\Models\Offering;
use App\Models\ServiceFamily;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\StaffHelpers;
use Tests\TestCase;

/** Catalogue admin: variant price limits, live-service checks and per-form old input. */
class CatalogueAdminSafetyTest extends TestCase
{
    use RefreshDatabase, StaffHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogueSeeder::class);
        $this->syncRbac();
    }

    private function liveOffering(): Offering
    {
        $o = Offering::with(['variants', 'family'])->where('status', 'active')->whereHas('family', fn ($f) => $f->whereNotIn('code', ['puja', 'chadhava']))
            ->has('variants', '>=', 2)->firstOrFail();
        $o->variants()->update(['active' => false]);
        $o->variants()->first()->update(['active' => true, 'price_minor' => 110000]);

        return $o->fresh(['variants', 'family']);
    }

    /** @return array<string, mixed> */
    private function variantForm(object $v, array $over = []): array
    {
        return $over + ['_form' => 'v-'.$v->ref, 'variant' => $v->ref, 'name' => $v->name, 'participants' => 1, 'price' => '1100', 'active' => '1'];
    }

    public function test_variant_price_must_be_at_least_one_rupee_and_the_last_offered_option_stays_on(): void
    {
        $o = $this->liveOffering();
        $v = $o->variants->firstWhere('active', true);
        $owner = $this->makeStaff(['owner']);
        $url = route('admin.catalogue.variant', $o->ref);

        $this->asStaff($owner)->post($url, $this->variantForm($v, ['price' => '0']))->assertSessionHasErrors('price');
        $this->asStaff($owner)->post($url, $this->variantForm($v, ['price' => '0.50']))->assertSessionHasErrors('price');
        $this->asStaff($owner)->post($url, $this->variantForm($v, ['price' => '']))->assertSessionHasNoErrors();
        $this->assertNull($v->fresh()->price_minor);

        $this->asStaff($owner)->post($url, $this->variantForm($v, ['active' => null]))->assertSessionHasErrors('active');
        $this->assertTrue($v->fresh()->active);
    }

    public function test_a_live_service_cannot_move_to_a_family_it_could_not_be_published_in(): void
    {
        $o = $this->liveOffering();
        $puja = ServiceFamily::where('code', 'puja')->firstOrFail();
        $t = $o->t('en');
        $this->asStaff($this->makeStaff(['owner']))->put(route('admin.catalogue.update', $o->ref), ['_form' => 'details', 'family_id' => $puja->id, 'slug' => $o->slug, 'title' => $t->title, 'summary' => $t->summary])
            ->assertSessionHasErrors('family_id');
        $this->assertSame($o->family_id, $o->fresh()->family_id);
    }

    public function test_a_failed_variant_form_does_not_fill_the_other_variant_forms(): void
    {
        $o = $this->liveOffering();
        [$a, $b] = [$o->variants[0], $o->variants[1]];
        $owner = $this->makeStaff(['owner']);
        $edit = route('admin.catalogue.edit', $o->ref);

        $this->asStaff($owner)->from($edit)->post(route('admin.catalogue.variant', $o->ref), $this->variantForm($a, ['name' => 'Typed Name', 'price' => '1.999']))
            ->assertRedirect($edit)->assertSessionHasErrors('price');
        $html = $this->get($edit)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'value="Typed Name"'));
        $this->assertStringContainsString('id="v-'.$b->ref.'-name" name="name" type="text" value="'.e($b->name).'"', $html);
        $this->assertSame(1, substr_count($html, 'value="1.999"'));
    }
}
