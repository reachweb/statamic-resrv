<?php

namespace Reach\StatamicResrv\Tests\Multisite;

use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityRateResults;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Mail\ReservationMade;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\ChildReservation;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * A site in English and Greek: a rate's title and description have a value per site, and fall back
 * to the default site's. The visitor's site picks the value on the frontend and at checkout, and the
 * reservation's site in emails and the Control Panel.
 */
class RateTranslationsTest extends TestCase
{
    use CreatesEntries;

    protected Rate $rate;

    protected StatamicEntry $origin;

    protected StatamicEntry $localized;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));

        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US', 'lang' => 'en'],
            'el' => ['name' => 'Greek', 'url' => 'http://localhost/el/', 'locale' => 'el_GR', 'lang' => 'el'],
        ]);
        Site::setCurrent('en');

        $collection = Collection::make('rooms')->routes('/{slug}')->sites(['en', 'el']);
        $collection->save();
        $this->makeBlueprint($collection);

        $this->origin = Entry::make()->collection('rooms')->locale('en')->slug('aegean')
            ->data(['title' => 'Aegean', 'resrv_availability' => 'aegean']);
        $this->origin->save();
        $this->localized = $this->origin->makeLocalization('el')->slug('aigaio')->data(['title' => 'Αιγαίο']);
        $this->localized->save();

        $this->rate = Rate::factory()->create([
            'collection' => 'rooms',
            'slug' => 'full-day',
            'title' => 'Full day cruise',
            'description' => 'Three beaches.',
            'translations' => ['el' => ['title' => 'Ολοήμερη κρουαζιέρα', 'description' => 'Τρεις παραλίες.']],
        ]);
        $this->createAvailabilityForEntry($this->origin, 100, 2, $this->rate->id, 5, from: today());
    }

    protected function reservation(?string $site, array $attributes = []): Reservation
    {
        return Reservation::factory()->withCustomer()->create([
            'item_id' => $this->origin->id(),
            'rate_id' => $this->rate->id,
            'site' => $site,
            'status' => 'confirmed',
            ...$attributes,
        ]);
    }

    public function test_a_rate_has_its_title_and_description_per_site_and_falls_back_to_the_default()
    {
        $this->assertSame('Full day cruise', $this->rate->titleFor('en'));
        $this->assertSame('Ολοήμερη κρουαζιέρα', $this->rate->titleFor('el'));
        $this->assertSame('Τρεις παραλίες.', $this->rate->descriptionFor('el'));
        $this->assertSame('Full day cruise', $this->rate->titleFor('fr'));

        // Without a site, the current one.
        Site::setCurrent('el');
        $this->assertSame('Ολοήμερη κρουαζιέρα', $this->rate->titleFor());

        // A site with a title but a blank description falls back for the description only.
        $this->rate->update(['translations' => ['el' => ['title' => 'Ολοήμερη', 'description' => '']]]);
        $this->assertSame('Ολοήμερη', $this->rate->fresh()->titleFor('el'));
        $this->assertSame('Three beaches.', $this->rate->fresh()->descriptionFor('el'));
    }

    public function test_the_visitor_searches_and_books_in_their_site()
    {
        Site::setCurrent('el');
        $this->createCheckoutEntry();

        Livewire::test(AvailabilitySearch::class, ['entry' => $this->localized->id(), 'rates' => true])
            ->assertSet('data.rate', (string) $this->rate->id)
            ->assertSee('Ολοήμερη κρουαζιέρα')
            ->assertDontSee('Full day cruise');

        Livewire::test(AvailabilityResults::class, ['entry' => $this->localized->id(), 'rates' => true])
            ->dispatch('availability-search-updated', [
                'dates' => ['date_start' => today()->addDay()->toDateString(), 'date_end' => today()->addDays(2)->toDateString()],
                'quantity' => 1,
                'rate' => (string) $this->rate->id,
            ])
            ->assertHasNoErrors()
            ->call('checkout')
            ->assertHasNoErrors();

        $this->assertSame('el', Reservation::sole()->site);

        // The rows of a collection search, as the resrv_search scope and live_availability get them.
        $rows = app(Availability::class)->getAvailable([
            'date_start' => today()->addDay()->toDateString(),
            'date_end' => today()->addDays(2)->toDateString(),
            'quantity' => 1,
        ], [$this->origin->id()])['data'][$this->origin->id()];
        $this->assertSame([$this->rate->id => 'Ολοήμερη κρουαζιέρα'], collect($rows)->pluck('rateLabel', 'rate_id')->all());
    }

    public function test_rate_results_list_and_book_only_the_entries_published_in_the_visitors_site()
    {
        Site::setCurrent('el');
        $this->createCheckoutEntry();
        $search = [
            'dates' => ['date_start' => today()->addDay()->toDateString(), 'date_end' => today()->addDays(2)->toDateString()],
            'quantity' => 1,
        ];

        // Chosen in Greek, then unpublished there before the checkout.
        $chosen = Livewire::test(AvailabilityRateResults::class, ['rate' => $this->rate->id])
            ->dispatch('availability-search-updated', $search)
            ->call('selectEntry', $this->origin->id())->assertHasNoErrors();
        $this->localized->published(false)->save();
        $chosen->call('checkout')->assertHasErrors('entry')->assertNoRedirect();
        $this->assertSame(0, Reservation::count());

        // Published in English, unpublished in Greek: a Greek visitor can't see or book it.
        foreach ([['rate' => $this->rate->id], ['rate' => $this->rate->id, 'entries' => [$this->origin->id()]]] as $params) {
            $results = Livewire::test(AvailabilityRateResults::class, $params)
                ->dispatch('availability-search-updated', $search)
                ->assertDontSee('Αιγαίο');
            $this->assertFalse($results->instance()->entries->has($this->origin->id()));

            $results->call('selectEntry', $this->origin->id())->assertHasErrors('entry')->assertSet('entryId', null)
                ->call('checkout')->assertHasErrors('entry');
            $this->assertSame(0, Reservation::count());
        }

        // Unpublished in English, published in Greek: a Greek visitor sees and books it.
        $this->origin->published(false)->save();
        $this->localized->published(true)->save();

        Livewire::test(AvailabilityRateResults::class, ['rate' => $this->rate->id])
            ->dispatch('availability-search-updated', $search)
            ->assertSee('Αιγαίο')
            ->call('selectEntry', $this->origin->id())->assertHasNoErrors()
            ->call('checkout')->assertHasNoErrors();
        $this->assertSame('el', Reservation::sole()->site);
    }

    public function test_the_checkout_shows_the_visitors_site()
    {
        session(['resrv_reservation' => $this->reservation('el', ['status' => 'pending'])->id]);

        Livewire::test(Checkout::class)->assertSee('Full day cruise')->assertDontSee('Ολοήμερη κρουαζιέρα');

        Site::setCurrent('el');
        Livewire::test(Checkout::class)->assertSee('Ολοήμερη κρουαζιέρα')->assertDontSee('Full day cruise');
    }

    public function test_emails_show_the_reservations_site()
    {
        $greek = (new ReservationMade($this->reservation('el')))->render();
        $this->assertStringContainsString('Ολοήμερη κρουαζιέρα', $greek);
        $this->assertStringNotContainsString('Full day cruise', $greek);

        // A reservation made before v6.7.0 has no site: the default site's title.
        $this->assertStringContainsString('Full day cruise', (new ReservationMade($this->reservation(null)))->render());

        // A cart's stays take the site of the reservation they belong to.
        $parent = $this->reservation('el', ['type' => 'parent', 'reference' => 'PARENT']);
        ChildReservation::factory()->create([
            'reservation_id' => $parent->id,
            'rate_id' => $this->rate->id,
            'date_start' => today()->addDay(),
            'date_end' => today()->addDays(2),
        ]);
        $cart = (new ReservationMade($parent->fresh()))->render();
        $this->assertStringContainsString('Ολοήμερη κρουαζιέρα', $cart);
        $this->assertSame('Ολοήμερη κρουαζιέρα', $parent->fresh()->getRateLabel());
        // On the frontend, the visitor's site, for the cart's stays too.
        $this->assertSame('Full day cruise', $parent->fresh()->getRateLabel('en'));
    }

    public function test_the_cp_reservation_view_shows_the_reservations_site()
    {
        $this->signInAdmin();

        $this->get(cp_route('resrv.reservation.show', $this->reservation('el')->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reservation.rate_label', 'Ολοήμερη κρουαζιέρα'));
    }

    public function test_the_cp_rate_form_saves_the_other_sites_and_refuses_unknown_ones()
    {
        $this->signInAdmin();

        $this->get(cp_route('resrv.rates.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('sites', [['handle' => 'el', 'name' => 'Greek']]));

        $payload = fn (array|string $translations) => [
            'collection' => 'rooms',
            'apply_to_all' => true,
            'title' => 'Sunset cruise',
            'slug' => 'sunset',
            'pricing_type' => 'independent',
            'availability_type' => 'independent',
            'published' => true,
            'translations' => $translations,
        ];

        $this->postJson(cp_route('resrv.rate.store'), $payload(['el' => ['title' => 'Ηλιοβασίλεμα', 'description' => '']]))->assertOk();
        $sunset = Rate::where('slug', 'sunset')->sole();
        // Blank values are dropped, so they fall back to the default site's.
        $this->assertSame(['el' => ['title' => 'Ηλιοβασίλεμα']], $sunset->translations);

        $this->patchJson(cp_route('resrv.rate.update', $sunset), $payload(['el' => ['title' => '', 'description' => '']]))->assertOk();
        $this->assertNull($sunset->fresh()->translations);

        $this->withExceptionHandling();
        foreach ([['fr' => ['title' => 'Coucher']], ['en' => ['title' => 'Sunset']], ['el' => ['subtitle' => 'x']], 'abc'] as $invalid) {
            $this->patchJson(cp_route('resrv.rate.update', $sunset), $payload($invalid))->assertStatus(422);
        }
    }
}
