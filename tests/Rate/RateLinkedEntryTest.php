<?php

namespace Reach\StatamicResrv\Tests\Rate;

use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\ChildReservation;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Support\Str;

/**
 * A rate can point at a content entry in any collection, such as a cruise rate at the cruise's page,
 * so a site doesn't have to match slugs. The link holds the entry's origin and resolves to the
 * entry on the visitor's site, or on the reservation's site.
 */
class RateLinkedEntryTest extends TestCase
{
    use CreatesEntries;

    protected Rate $rate;

    protected StatamicEntry $boat;

    protected StatamicEntry $page;

    protected StatamicEntry $greekPage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));

        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US', 'lang' => 'en'],
            'el' => ['name' => 'Greek', 'url' => 'http://localhost/el/', 'locale' => 'el_GR', 'lang' => 'el'],
        ]);
        Site::setCurrent('en');

        $boats = Collection::make('boats')->routes('/{slug}')->sites(['en', 'el']);
        $boats->save();
        $this->makeBlueprint($boats);
        $this->boat = Entry::make()->collection('boats')->locale('en')->slug('aegean')
            ->data(['title' => 'Aegean', 'resrv_availability' => 'aegean']);
        $this->boat->save();

        // A plain content collection, without Resrv.
        Collection::make('cruises')->title('Cruises')->routes('/cruises/{slug}')->sites(['en', 'el'])->save();
        $this->page = Entry::make()->collection('cruises')->locale('en')->slug('full-day')->data(['title' => 'Full day cruise']);
        $this->page->save();
        $this->greekPage = $this->page->makeLocalization('el')->slug('oloimeri')->data(['title' => 'Ολοήμερη κρουαζιέρα']);
        $this->greekPage->save();

        $this->rate = Rate::factory()->create(['collection' => 'boats', 'slug' => 'full-day', 'linked_entry_id' => $this->page->id()]);
        $this->createAvailabilityForEntry($this->boat, 100, 2, $this->rate->id, 5, from: today());
    }

    protected function search(int $rateId): array
    {
        return [
            'date_start' => today()->addDay()->toDateString(),
            'date_end' => today()->addDays(2)->toDateString(),
            'quantity' => 1,
            'rate_id' => $rateId,
        ];
    }

    public function test_a_rate_links_to_an_entry_in_any_collection_on_the_current_site()
    {
        $this->assertSame($this->page->id(), $this->rate->linkedEntry()->id());
        $this->assertSame($this->greekPage->id(), $this->rate->linkedEntry('el')->id());

        Site::setCurrent('el');
        $this->assertSame($this->greekPage->id(), $this->rate->linkedEntry()->id());
        $this->assertSame($this->page->id(), $this->rate->linkedEntry('en')->id());

        // An entry with no localization on the site: the origin.
        $englishOnly = Entry::make()->collection('cruises')->locale('en')->slug('sunset')->data(['title' => 'Sunset cruise']);
        $englishOnly->save();
        $this->rate->update(['linked_entry_id' => $englishOnly->id()]);
        $this->assertSame($englishOnly->id(), $this->rate->fresh()->linkedEntry('el')->id());

        // No link, or a link to an entry that was deleted.
        $this->assertNull(Rate::factory()->create(['collection' => 'boats', 'slug' => 'plain'])->linkedEntry());
        $englishOnly->delete();
        $this->assertNull($this->rate->fresh()->linkedEntry());
    }

    public function test_search_results_carry_the_linked_entry_on_the_visitors_site()
    {
        $plain = Rate::factory()->create(['collection' => 'boats', 'slug' => 'plain']);
        $this->createAvailabilityForEntry($this->boat, 80, 2, $plain->id, 5, from: today());

        $this->assertSame($this->page->id(), (new Availability)->getAvailabilityForEntry($this->search($this->rate->id), $this->boat->id())['data']['linked_entry_id']);
        $this->assertNull((new Availability)->getAvailabilityForEntry($this->search($plain->id), $this->boat->id())['data']['linked_entry_id']);

        // A search over several entries, on the Greek site.
        Site::setCurrent('el');
        $rows = app(Availability::class)->getAvailable($this->search($this->rate->id), [$this->boat->id()])['data'][$this->boat->id()];
        $this->assertSame([$this->rate->id => $this->greekPage->id()], collect($rows)->pluck('linked_entry_id', 'rate_id')->all());
    }

    public function test_a_reservation_gives_its_rates_entry_on_its_site()
    {
        $reservation = fn (?string $site, ?int $rateId = null, array $attributes = []) => Reservation::factory()->create([
            'item_id' => $this->boat->id(),
            'rate_id' => $rateId ?? $this->rate->id,
            'site' => $site,
            ...$attributes,
        ]);

        $greek = $reservation('el');
        $this->assertSame($this->greekPage->id(), $greek->getRateEntry()->id());
        $this->assertSame($this->page->id(), $greek->getRateEntry('en')->id());
        // Booked before v6.7.0, without a site: the default site's.
        $this->assertSame($this->page->id(), $reservation(null)->getRateEntry()->id());
        $this->assertNull($reservation('el', Rate::factory()->create(['collection' => 'boats', 'slug' => 'plain'])->id)->getRateEntry());

        // A cart's stays each have their own rate, so ask each stay, which takes the cart's site.
        $cart = $reservation('el', attributes: ['type' => 'parent', 'reference' => 'CART']);
        $stay = ChildReservation::factory()->create([
            'reservation_id' => $cart->id,
            'rate_id' => $this->rate->id,
            'date_start' => today()->addDay(),
            'date_end' => today()->addDays(2),
        ]);
        $this->assertNull($cart->fresh()->getRateEntry());
        $this->assertSame($this->greekPage->id(), $stay->fresh()->getRateEntry()->id());
    }

    public function test_the_cp_rate_form_links_an_entry_from_any_collection_and_refuses_unknown_ones()
    {
        $this->signInAdmin();

        // The picker searches every collection on every site, and lists each entry once, as its origin.
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['search' => 'κρουαζιέρα']))
            ->assertOk()
            ->assertExactJson([['id' => $this->page->id(), 'title' => 'Full day cruise', 'collection' => 'Cruises']]);
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['search' => 'aegean']))
            ->assertExactJson([['id' => $this->boat->id(), 'title' => 'Aegean', 'collection' => 'Boats']]);
        // The linked entry comes first, whatever the search.
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['search' => 'aegean', 'selected' => $this->page->id()]))
            ->assertExactJson([
                ['id' => $this->page->id(), 'title' => 'Full day cruise', 'collection' => 'Cruises'],
                ['id' => $this->boat->id(), 'title' => 'Aegean', 'collection' => 'Boats'],
            ]);

        $payload = fn (array $attributes) => [
            'collection' => 'boats',
            'apply_to_all' => true,
            'title' => 'Sunset cruise',
            'slug' => 'sunset',
            'pricing_type' => 'independent',
            'availability_type' => 'independent',
            'published' => true,
            ...$attributes,
        ];

        // Picking a localization links its origin.
        $this->postJson(cp_route('resrv.rate.store'), $payload(['linked_entry_id' => $this->greekPage->id()]))->assertOk();
        $sunset = Rate::where('slug', 'sunset')->sole();
        $this->assertSame($this->page->id(), $sunset->linked_entry_id);

        $this->patchJson(cp_route('resrv.rate.update', $sunset), $payload([]))->assertOk();
        $this->assertSame($this->page->id(), $sunset->fresh()->linked_entry_id);
        $this->patchJson(cp_route('resrv.rate.update', $sunset), $payload(['linked_entry_id' => null]))->assertOk();
        $this->assertNull($sunset->fresh()->linked_entry_id);

        $this->withExceptionHandling();
        foreach (['no-such-entry', [$this->page->id()]] as $invalid) {
            $this->patchJson(cp_route('resrv.rate.update', $sunset), $payload(['linked_entry_id' => $invalid]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('linked_entry_id');
        }
        $this->assertNull($sunset->fresh()->linked_entry_id);
    }

    public function test_the_linked_entry_picker_lists_only_entries_in_collections_the_user_can_view()
    {
        $actingAs = function (array $permissions) {
            $role = Role::make('role_'.Str::random(8))->addPermission($permissions)->save();
            $this->actingAs(User::make()->id('user-'.Str::random(8))->email(Str::random(8).'@test.com')->assignRole($role));
        };

        $actingAs(['access cp', 'use resrv']);
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['search' => 'cruise']))->assertOk()->assertExactJson([]);
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['selected' => $this->page->id()]))->assertOk()->assertExactJson([]);

        $actingAs(['access cp', 'use resrv', 'view boats entries', 'access en site', 'access el site']);
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['search' => 'cruise']))->assertOk()->assertExactJson([]);
        $this->getJson(cp_route('resrv.rate.linkableEntries', ['selected' => $this->page->id()]))
            ->assertOk()
            ->assertExactJson([['id' => $this->boat->id(), 'title' => 'Aegean', 'collection' => 'Boats']]);
    }
}
