<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityCollection;
use Reach\StatamicResrv\Livewire\AvailabilityList;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry;

/**
 * Only search bars save the search. Results, lists and collections read it and reconcile it for
 * their own context, but never write their copy back: the search in the session stays the
 * visitor's own, whatever these components do with it.
 *
 * The seeded search carries a rate from another collection, which every component here drops,
 * and dates the search events below replace, so any write changes the stored value.
 */
class SessionOwnershipTest extends TestCase
{
    use CreatesEntries;

    protected $date;

    protected Entry $entry;

    protected Rate $rateA;

    protected Rate $rateB;

    protected array $seeded;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->date = now()->addDay()->setTime(12, 0, 0);

        $this->entry = $this->makeStatamicItemWithAvailability(collection: 'pages', available: 5, price: 50, rateSlug: 'rate-a');
        $this->rateA = Rate::where('collection', 'pages')->where('slug', 'rate-a')->firstOrFail();
        $this->rateB = $this->createRateForEntry($this->entry, ['slug' => 'rate-b', 'title' => 'Rate B']);
        $this->createAvailabilityForEntry($this->entry, 30, 5, $this->rateB->id, 10);

        $this->createCheckoutEntry();

        $foreign = Rate::factory()->create(['collection' => 'rooms', 'slug' => 'foreign', 'title' => 'Foreign']);

        $this->seeded = [
            'dates' => [
                'date_start' => $this->date->toISOString(),
                'date_end' => $this->date->copy()->addDays(2)->toISOString(),
            ],
            'quantity' => 1,
            'rate' => (string) $foreign->id,
            'customer' => ['adults' => 2],
        ];

        session([BookingSession::SEARCH => $this->seeded]);
    }

    protected function anotherSearch(): array
    {
        return [
            'dates' => [
                'date_start' => $this->date->copy()->addDay()->toISOString(),
                'date_end' => $this->date->copy()->addDays(3)->toISOString(),
            ],
            'quantity' => 1,
            'rate' => null,
        ];
    }

    protected function assertSearchUntouched(): void
    {
        $this->assertSame($this->seeded, session(BookingSession::SEARCH));
    }

    public function test_availability_results_never_save_the_search()
    {
        $results = Livewire::test(AvailabilityResults::class, ['entry' => $this->entry->id()])
            ->assertSet('data.rate', null)
            ->assertSet('data.customer', ['adults' => 2]);

        $this->assertSearchUntouched();

        $results->dispatch('availability-search-updated', $this->anotherSearch())->assertHasNoErrors();

        $this->assertSearchUntouched();

        // checkout() sets the rate the results resolved before it books.
        $results->call('checkout')->assertHasNoErrors()->assertSet('data.rate', (string) $this->rateA->id);

        $this->assertSearchUntouched();

        Livewire::test(AvailabilityResults::class, ['entry' => $this->entry->id(), 'rates' => true])
            ->assertSet('data.rate', 'any')
            ->call('checkoutRate', (string) $this->rateB->id)
            ->assertHasNoErrors()
            ->assertSet('data.rate', (string) $this->rateB->id);

        $this->assertSearchUntouched();
    }

    public function test_availability_multi_results_never_save_the_search()
    {
        $multi = Livewire::test(AvailabilityMultiResults::class, ['entry' => $this->entry->id()])
            ->assertSet('data.rate', null);

        $this->assertSearchUntouched();

        $multi->dispatch('availability-search-updated', $this->anotherSearch())->assertHasNoErrors();

        $this->assertSearchUntouched();

        $multi->call('updateRateQuantity', $this->rateA->id, 1)
            ->call('addSelections')
            ->call('checkout')
            ->assertHasNoErrors();

        $this->assertSearchUntouched();
    }

    public function test_availability_list_never_saves_the_search()
    {
        $list = Livewire::test(AvailabilityList::class, ['entry' => $this->entry->id()])
            ->assertSet('data.rate', null);

        $this->assertSearchUntouched();

        $list->dispatch('availability-search-updated', $this->anotherSearch())
            ->call('selectDate', $this->date->toDateString(), (string) $this->rateB->id)
            ->assertDispatched('availability-date-selected');

        $this->assertSearchUntouched();
    }

    public function test_availability_collection_saves_the_search_only_when_a_visitor_selects()
    {
        $this->makeStatamicItemWithAvailability(collection: 'pages', available: 5, price: 50, rateSlug: 'rate-a');

        $collection = Livewire::test(AvailabilityCollection::class, ['collection' => 'pages', 'rates' => true, 'paginate' => 1])
            ->assertSet('data.rate', null);

        $this->assertSearchUntouched();

        $collection->dispatch('availability-search-updated', $this->anotherSearch())
            ->call('nextPage')
            ->assertHasNoErrors();

        $this->assertSearchUntouched();

        // The detail page takes the chosen rate from the session (AvailabilityCollectionTest).
        $collection->call('select', $this->entry->id(), $this->rateB->id)
            ->assertRedirect($this->entry->url());

        $this->assertSame((string) $this->rateB->id, session(BookingSession::SEARCH)['rate']);
        $this->assertSame($this->anotherSearch()['dates'], session(BookingSession::SEARCH)['dates']);
    }
}
