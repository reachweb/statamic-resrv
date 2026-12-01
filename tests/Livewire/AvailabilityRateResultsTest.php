<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityRateResults;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\RatePrice;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesCruises;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry;
use Statamic\Fields\Field;
use Statamic\Fields\Value;

/**
 * One rate across several entries: a cruise page lists every boat that could sail the cruise on
 * the searched day, and the visitor books the boat they pick.
 */
class AvailabilityRateResultsTest extends TestCase
{
    use CreatesCruises;

    protected Entry $cyclades;

    protected Entry $checkoutEntry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->createCruiseFleet();
        $this->checkoutEntry = $this->createCheckoutEntry();

        // A third boat with the same time blocks, which doesn't sail the full day.
        $this->cyclades = $this->makeBoat('Cyclades');
        foreach ($this->blocks as $block) {
            $this->createAvailabilityForEntry($this->cyclades, 0, 1, $block->id, 10, from: today());
        }

        $this->cruises['full-day']->update(['apply_to_all' => false]);
        $this->cruises['full-day']->entries()->sync([$this->boats['aegean']->id(), $this->boats['ionian']->id()]);
    }

    protected function boatIds(): array
    {
        return [$this->boats['aegean']->id(), $this->boats['ionian']->id(), $this->cyclades->id()];
    }

    protected function results(string $cruise = 'full-day', ?array $entries = null)
    {
        return Livewire::test(AvailabilityRateResults::class, [
            'rate' => $this->cruises[$cruise]->id,
            'entries' => $entries ?? $this->boatIds(),
        ]);
    }

    protected function search($component, int $day = 1)
    {
        $trip = $this->trip($day);

        return $component->dispatch('availability-search-updated', [
            'dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']],
            'quantity' => 1,
        ]);
    }

    protected function statuses($component): array
    {
        return collect($component->get('rows'))->map(fn ($row) => [$row['status'], $row['price']])->all();
    }

    public function test_lists_each_entry_with_its_price_and_status()
    {
        $this->bookCruise('aegean', 'morning-cruise');

        $results = $this->search($this->results())->assertHasNoErrors();

        $this->assertSame([
            $this->boats['aegean']->id() => ['booked', '500.00'],
            $this->boats['ionian']->id() => ['available', '510.00'],
            $this->cyclades->id() => ['not_offered', null],
        ], $this->statuses($results));

        $results->assertSeeInOrder(['Aegean', '500', 'Ionian', '510', 'Cyclades'])
            ->assertDispatched('availability-results-updated', rateId: (int) $this->cruises['full-day']->id);
    }

    public function test_an_entry_without_a_price_for_the_day_is_not_offered()
    {
        RatePrice::where('rate_id', $this->cruises['full-day']->id)
            ->where('statamic_id', $this->boats['ionian']->id())
            ->whereDate('date', today()->addDays(3)->toDateString())
            ->delete();

        $results = $this->search($this->results(entries: [$this->boats['aegean']->id(), $this->boats['ionian']->id()]), day: 3);

        $this->assertSame([
            $this->boats['aegean']->id() => ['available', '500.00'],
            $this->boats['ionian']->id() => ['not_offered', null],
        ], $this->statuses($results));
    }

    public function test_an_entry_outside_the_season_or_without_a_schedule_for_the_day_is_not_offered()
    {
        // The full day's season ends after day 2, though prices were entered beyond it.
        $this->cruises['full-day']->update(['date_end' => today()->addDays(2)->toDateString()]);
        $entries = [$this->boats['aegean']->id(), $this->boats['ionian']->id()];

        $this->assertSame(
            [$this->boats['aegean']->id() => ['not_offered', null], $this->boats['ionian']->id() => ['not_offered', null]],
            $this->statuses($this->search($this->results(entries: $entries), day: 3)),
        );

        // The ionian has no morning block on day 2: it doesn't sail that day, prices or not.
        Availability::where('statamic_id', $this->boats['ionian']->id())
            ->where('rate_id', $this->blocks['morning']->id)
            ->whereDate('date', today()->addDays(2)->toDateString())
            ->delete();

        $this->assertSame(
            [$this->boats['aegean']->id() => ['available', '500.00'], $this->boats['ionian']->id() => ['not_offered', null]],
            $this->statuses($this->search($this->results(entries: $entries), day: 2)),
        );
    }

    public function test_booking_the_chosen_entry_reserves_it_with_the_rate()
    {
        $this->search($this->results())
            ->call('selectEntry', $this->boats['ionian']->id())
            ->assertHasNoErrors()
            ->assertSet('entryId', $this->boats['ionian']->id())
            ->assertDispatched('availability-entry-selected', entryId: $this->boats['ionian']->id())
            ->call('checkout')
            ->assertHasNoErrors()
            ->assertRedirect($this->checkoutEntry->url());

        $reservation = Reservation::sole();
        $this->assertSame($this->boats['ionian']->id(), $reservation->item_id);
        $this->assertSame((int) $this->cruises['full-day']->id, (int) $reservation->rate_id);
        $this->assertSame('510.00', $reservation->price->format());
        $this->assertSame($reservation->id, session('resrv_reservation'));

        // The ionian's morning and afternoon are taken; the aegean's are not.
        foreach (['morning' => 0, 'afternoon' => 0, 'evening' => 1] as $block => $left) {
            $this->assertSame($left, $this->blockLeft('ionian', $block));
            $this->assertSame(1, $this->blockLeft('aegean', $block));
        }
    }

    public function test_refuses_an_entry_that_was_not_searched()
    {
        $results = $this->search($this->results(entries: [$this->boats['aegean']->id()]));

        foreach ([$this->boats['ionian']->id(), 'not-an-entry'] as $forged) {
            $results->call('selectEntry', $forged)->assertHasErrors('entry')->assertSet('entryId', null);
        }

        $results->call('checkout')->assertHasErrors('entry')->assertNoRedirect();
        $this->assertSame(0, Reservation::count());
    }

    public function test_refuses_an_entry_the_rate_does_not_apply_to()
    {
        $this->search($this->results())
            ->call('selectEntry', $this->cyclades->id())
            ->assertHasErrors('entry')
            ->assertSet('entryId', null)
            ->call('checkout')
            ->assertHasErrors('entry');

        $this->assertSame(0, Reservation::count());
    }

    public function test_refuses_an_entry_that_is_booked()
    {
        $this->bookCruise('aegean', 'afternoon-cruise');

        $this->search($this->results())
            ->call('selectEntry', $this->boats['aegean']->id())
            ->assertHasErrors('entry')
            ->assertSet('entryId', null);

        $this->assertSame(1, Reservation::count());
    }

    public function test_the_rate_the_entries_and_the_choice_cannot_be_set_from_the_browser()
    {
        $results = $this->search($this->results());

        foreach ([
            'entryId' => $this->cyclades->id(),
            'rateId' => $this->cruises['sunset']->id,
            'entryIds' => [$this->cyclades->id()],
            'rows' => [$this->cyclades->id() => ['status' => 'available', 'price' => '1.00', 'original_price' => null, 'payment' => '1.00']],
        ] as $property => $value) {
            try {
                $results->set($property, $value);
                $this->fail("The locked {$property} property was set from the browser.");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_books_the_components_rate_whatever_rate_the_search_carries()
    {
        $this->search($this->results())
            ->call('selectEntry', $this->boats['ionian']->id())
            ->set('data.rate', (string) $this->cruises['sunset']->id)
            ->call('checkout')
            ->assertHasNoErrors();

        $reservation = Reservation::sole();
        $this->assertSame((int) $this->cruises['full-day']->id, (int) $reservation->rate_id);
        $this->assertSame('510.00', $reservation->price->format());
        $this->assertSame(1, $this->blockLeft('ionian', 'evening'));
    }

    public function test_checkout_fails_when_the_entry_was_booked_after_the_search()
    {
        $results = $this->search($this->results())->call('selectEntry', $this->boats['ionian']->id());

        $this->bookCruise('ionian', 'afternoon-cruise');

        $results->call('checkout')->assertHasErrors('availability')->assertNoRedirect();

        $this->assertSame(1, Reservation::count());
        $this->assertSame(1, $this->blockLeft('ionian', 'morning'));
    }

    public function test_checkout_fails_when_the_price_changed_after_the_search()
    {
        $results = $this->search($this->results())->call('selectEntry', $this->boats['ionian']->id());

        RatePrice::where('rate_id', $this->cruises['full-day']->id)
            ->where('statamic_id', $this->boats['ionian']->id())
            ->whereDate('date', today()->addDay()->toDateString())
            ->update(['price' => 600]);

        $results->call('checkout')->assertHasErrors('availability');

        $this->assertSame(0, Reservation::count());
    }

    public function test_a_new_search_drops_a_choice_it_can_no_longer_book()
    {
        $results = $this->search($this->results())->call('selectEntry', $this->boats['ionian']->id());

        $this->bookCruise('ionian', 'morning-cruise', day: 2);

        $this->search($results, day: 2)->assertSet('entryId', null);
        $this->search($results, day: 3)->call('selectEntry', $this->boats['ionian']->id());
        $this->search($results, day: 4)->assertSet('entryId', $this->boats['ionian']->id());
    }

    public function test_lists_every_entry_the_rate_applies_to_when_none_are_given()
    {
        $fullDay = Livewire::test(AvailabilityRateResults::class, ['rate' => $this->cruises['full-day']->id]);
        $this->assertEqualsCanonicalizing([$this->boats['aegean']->id(), $this->boats['ionian']->id()], $fullDay->get('entryIds'));

        $sunset = Livewire::test(AvailabilityRateResults::class, ['rate' => $this->cruises['sunset']->id]);
        $this->assertEqualsCanonicalizing($this->boatIds(), $sunset->get('entryIds'));
    }

    public function test_takes_the_rate_by_slug_and_the_entries_as_a_comma_separated_list()
    {
        $results = Livewire::test(AvailabilityRateResults::class, [
            'rate' => 'full-day',
            'entries' => $this->boats['aegean']->id().', '.$this->boats['ionian']->id(),
        ]);

        $this->assertSame((int) $this->cruises['full-day']->id, $results->get('rateId'));
        $this->assertSame([$this->boats['aegean']->id(), $this->boats['ionian']->id()], $results->get('entryIds'));
    }

    public function test_takes_the_entries_from_an_entries_field()
    {
        // Antlers passes `:entries="boats"` as the field's value: a query builder, or the one
        // entry's augmented array when the field holds a single entry.
        $ids = [$this->boats['ionian']->id(), $this->boats['aegean']->id()];
        $boats = new Value($ids, 'boats', (new Field('boats', ['type' => 'entries']))->fieldtype());
        $boat = new Value($ids[0], 'boat', (new Field('boat', ['type' => 'entries', 'max_items' => 1]))->fieldtype());

        foreach ([$boats->value(), $boats->value()->get(), collect(['entries' => $boat->value()])->toArray()['entries']] as $entries) {
            $results = Livewire::test(AvailabilityRateResults::class, ['rate' => 'full-day', 'entries' => $entries]);

            $this->assertSame(is_array($entries) ? [$ids[0]] : $ids, $results->get('entryIds'));
        }
    }

    public function test_extras_picked_for_the_chosen_entry_reach_the_checkout_and_a_new_choice_clears_them()
    {
        $extra = Extra::factory()->create();
        foreach (['ionian', 'aegean'] as $boat) {
            ResrvEntry::whereItemId($this->boats[$boat]->id())->extras()->attach($extra->id);
        }

        $results = $this->search($this->results());

        // The Extras child the results render for the chosen entry: it prices under the cruise
        // and saves the selection for that entry.
        $extrasFor = fn (string $boat) => Livewire::test(Extras::class, [
            'data' => $results->get('data'),
            'entryId' => $this->boats[$boat]->id(),
            'resultsId' => $results->id(),
            'effectiveRateId' => $results->get('rateId'),
        ]);

        $results->call('selectEntry', $this->boats['ionian']->id());
        $extrasFor('ionian')->call('toggleExtra', $extra->id)->assertSet('enabledExtras.extras.'.$extra->id.'.price', '4.65');

        // A new search tells the chosen entry's children, and only theirs, what to price under.
        $this->search($results, day: 2)->assertDispatched('availability-results-updated', fn ($name, $params) => $params['entryId'] === $this->boats['ionian']->id()
            && $params['resultsId'] === $results->id()
            && $params['rateId'] === (int) $this->cruises['full-day']->id
            && $params['search']['rate'] === (string) $this->cruises['full-day']->id
            && $params['search']['dates'] === $results->get('data.dates'));

        // A choice of another entry starts the selection over: the extras belong to the boat.
        $results->call('selectEntry', $this->boats['aegean']->id());
        $this->assertCount(0, $results->get('enabledExtras.extras'));
        $this->assertCount(0, $extrasFor('aegean')->get('enabledExtras.extras'));

        $results->call('selectEntry', $this->boats['ionian']->id());
        $extrasFor('ionian')->call('toggleExtra', $extra->id);
        $results->call('checkout')->assertHasNoErrors();

        // The normal checkout takes it from there, with the boat, the cruise and the extra.
        Livewire::test(Checkout::class, ['enableExtrasStep' => false])->assertHasNoErrors()->assertSet('step', 2);

        $reservation = Reservation::sole();
        $this->assertSame($this->boats['ionian']->id(), $reservation->item_id);
        $this->assertSame([$extra->id], $reservation->extras()->pluck('resrv_extras.id')->all());
        $this->assertSame('514.65', $reservation->total->format());
    }

    public function test_reads_the_visitors_search_and_never_saves_it()
    {
        $trip = $this->trip(1);
        $seeded = [
            'dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']],
            'quantity' => 1,
            'rate' => (string) $this->cruises['sunset']->id,
            'customer' => [],
        ];
        session([BookingSession::SEARCH => $seeded]);

        $results = $this->results()
            ->assertSet('data.rate', (string) $this->cruises['full-day']->id)
            ->assertSet('rows.'.$this->boats['ionian']->id().'.status', 'available')
            ->call('selectEntry', $this->boats['ionian']->id())
            ->call('checkout')
            ->assertHasNoErrors();

        $this->assertSame((int) $this->cruises['full-day']->id, (int) Reservation::sole()->rate_id);
        $this->assertSame($seeded, session(BookingSession::SEARCH));
    }

    public function test_a_search_the_engine_rejects_shows_an_error_and_no_rows()
    {
        $this->results()
            ->dispatch('availability-search-updated', [
                'dates' => ['date_start' => today()->subDay()->toDateString(), 'date_end' => today()->addDay()->toDateString()],
                'quantity' => 1,
            ])
            ->assertHasErrors('availability')
            ->assertSet('rows', []);
    }

    public function test_the_model_reports_each_entrys_status_for_a_rate()
    {
        $this->bookCruise('ionian', 'morning-cruise');

        $statuses = collect(app(Availability::class)->getRateAvailabilityForEntries($this->trip(1, 'full-day'), $this->boatIds()))
            ->map(fn ($row) => $row['status'])
            ->all();

        $this->assertSame([
            $this->boats['aegean']->id() => 'available',
            $this->boats['ionian']->id() => 'booked',
            $this->cyclades->id() => 'not_offered',
        ], $statuses);
    }

    protected function blockLeft(string $boat, string $block, int $day = 1): int
    {
        return Availability::where('statamic_id', $this->boats[$boat]->id())
            ->where('rate_id', $this->blocks[$block]->id)
            ->whereDate('date', today()->addDays($day)->toDateString())
            ->value('available');
    }
}
