<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Illuminate\Support\Arr;
use Livewire\Features\SupportEvents\SupportEvents;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityList;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Options;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra as ResrvExtra;
use Reach\StatamicResrv\Models\Option;
use Reach\StatamicResrv\Models\OptionValue;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint;

/**
 * Pre-checkout add-ons (Extras/Options rendered inside AvailabilityResults) under
 * Rate::units_per_addon. A results page with rates disabled (the default) searches without a
 * rate, but the availability engine still books a concrete rate; the add-on components must
 * price against THAT rate, otherwise a divisor rate shows/stores the undivided price and the
 * checkout rejects the booking as price drift.
 *
 * Fixture: a 'cabins' entry whose only rate, 'single', has units_per_addon = 2 with its own
 * 100/night rows (today..today+3). Port taxes are a fixed 27.50 extra; the option value is a
 * fixed 30. Every search spans 2 nights (tomorrow → +2) at quantity 2, so the divided add-on
 * price is 27.50 / 30.00 and the undivided one 55.00 / 60.00. A 'double' rate without a divisor
 * (own 100/night rows) is added only by the rate-switch tests.
 */
class AvailabilityResultsUnitsPerAddonTest extends TestCase
{
    use CreatesEntries;

    public $date;

    public $entry;

    public $single;

    public $portTaxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->date = now()->addDay()->setTime(12, 0, 0);

        $this->entry = $this->makeStatamicItemWithAvailability(
            collection: 'cabins',
            available: 5,
            price: 100,
            rateSlug: 'single',
            title: 'Cruise cabin',
        );

        $this->single = Rate::where('collection', 'cabins')->where('slug', 'single')->firstOrFail();
        $this->single->update(['units_per_addon' => 2]);

        $this->portTaxes = ResrvExtra::factory()->fixed()->create([
            'name' => 'Port taxes',
            'slug' => 'port-taxes',
            'price' => '27.50',
        ]);

        ResrvEntry::whereItemId($this->entry->id())->extras()->attach($this->portTaxes->id);
    }

    protected function addDoubleRate(int $price = 100): Rate
    {
        $double = Rate::factory()->create([
            'collection' => 'cabins',
            'slug' => 'double',
            'title' => 'Double',
        ]);

        $this->createAvailabilityForEntry($this->entry, $price, 5, $double->id, 4);

        return $double;
    }

    protected function createWifiExtra(): ResrvExtra
    {
        $wifi = ResrvExtra::factory()->create([
            'id' => 9,
            'name' => 'Wifi',
            'slug' => 'wifi',
            'price' => '10',
            'price_type' => 'perday',
        ]);

        ResrvEntry::whereItemId($this->entry->id())->extras()->attach($wifi->id);

        return $wifi;
    }

    /**
     * What the stock calendar's clear button does: AvailabilitySearch::clearDates() resets the
     * form and broadcasts the now dateless search, which the results component rejects.
     */
    protected function clearSearch(Testable $results): void
    {
        $bar = Livewire::test(AvailabilitySearch::class, ['entry' => $this->entry->id()])
            ->call('clearDates')
            ->assertSet('data.dates', []);

        $this->relay($bar, 'availability-search-updated', $results)
            ->assertHasErrors('availability')
            ->assertSet('data.dates', []);
    }

    protected function createFixedOption(): array
    {
        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed(), 'values')
            ->create(['item_id' => $this->entry->id()]);

        return [$option, $option->values->first()];
    }

    protected function createPerdayOption(): array
    {
        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $this->entry->id()]);

        return [$option, $option->values->first()];
    }

    protected function searchPayload(int $quantity = 2, int $nights = 2, $rate = null): array
    {
        return [
            'dates' => [
                'date_start' => $this->date->toISOString(),
                'date_end' => $this->date->copy()->add($nights, 'day')->toISOString(),
            ],
            'quantity' => $quantity,
            'rate' => $rate,
        ];
    }

    /**
     * Run a search through the results component, as a search bar's event does. The component
     * reconciles it for this entry and hands it to its children: as `:data` when it renders them
     * (extrasChild(), optionsChild()) and with the 'availability-results-updated' event
     * (relayResults()).
     */
    protected function search(array $payload, array $params = []): Testable
    {
        return Livewire::test(AvailabilityResults::class, array_merge(['entry' => $this->entry->id()], $params))
            ->dispatch('availability-search-updated', $payload)
            ->assertHasNoErrors();
    }

    /** The search form the results component passes its children as `:data`. */
    protected function searchForm(Testable $results): AvailabilityData
    {
        $form = new AvailabilityData(new Extras, 'data');
        $form->fill($results->get('data')->toArray());

        return $form;
    }

    protected function extrasChild(Testable $results, array $params = []): Testable
    {
        return Livewire::test(Extras::class, array_merge([
            'entryId' => $this->entry->id(),
            'data' => $this->searchForm($results),
        ], $params));
    }

    protected function optionsChild(Testable $results, array $params = []): Testable
    {
        return Livewire::test(Options::class, array_merge([
            'entryId' => $this->entry->id(),
            'data' => $this->searchForm($results),
        ], $params));
    }

    /** The props the results view hands the $component child it rendered. */
    protected function renderedChildProps(Testable $results, string $component): array
    {
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="'.$component.'"/', $results->html(), $match));

        return json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true)['data'];
    }

    /** Deliver the last $event $from dispatched to $to, as the browser does: only when $to listens for it. */
    protected function relay(Testable $from, string $event, Testable $to): Testable
    {
        $dispatch = collect($from->effects['dispatches'] ?? [])->last(fn ($dispatch) => $dispatch['name'] === $event);

        $this->assertNotNull($dispatch, "Expected the component to dispatch [{$event}].");

        if (! in_array($event, SupportEvents::getListenerEventNames($to->instance()))) {
            return $to;
        }

        return $to->dispatch($event, ...$dispatch['params']);
    }

    /** Deliver the results component's last search outcome to a child. */
    protected function relayResults(Testable $results, Testable $child): Testable
    {
        return $this->relay($results, 'availability-results-updated', $child);
    }

    protected function portTaxesPrice(Testable $extras): string
    {
        return $extras->extras->firstWhere('id', $this->portTaxes->id)->price->format();
    }

    protected function valuePrice(Testable $options, Option $option, OptionValue $value): string
    {
        return $options->options->firstWhere('id', $option->id)->values->firstWhere('id', $value->id)->price->format();
    }

    // --- Results page ---

    /**
     * Rates disabled, quantity 2: the engine books the 'single' rate, so the add-ons rendered
     * next to the results are divided (27.50 / 30.00), not per berth (55.00 / 60.00), and the
     * results event tells the children which rate was booked.
     */
    public function test_results_page_prices_pre_checkout_add_ons_under_the_rate_it_will_book()
    {
        $this->createFixedOption();

        $this->search($this->searchPayload(), ['showExtras' => true, 'showOptions' => true])
            ->assertViewHas('availability.data.rate_id', $this->single->id)
            ->assertDispatched('availability-results-updated', rateId: (int) $this->single->id)
            ->assertSee('27.50')
            ->assertDontSee('55.00')
            ->assertSee('30.00')
            ->assertDontSee('60.00');
    }

    // --- Extras child ---

    public function test_extras_child_prices_under_the_resolved_rate_it_is_mounted_with()
    {
        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id]);

        $this->assertEquals('27.50', $this->portTaxesPrice($extras));

        $extras->call('toggleExtra', $this->portTaxes->id)
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
        $this->assertEquals('27.50', collect(session('resrv-extras')['extras'])->first()['price']);
    }

    /**
     * A customised results view that does not pass the resolved rate still converges: the
     * results event carries it, and the child re-prices its list and its selection.
     */
    public function test_extras_child_without_the_resolved_rate_is_corrected_by_the_results_event()
    {
        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results);

        $this->assertEquals('55.00', $this->portTaxesPrice($extras));

        $extras->call('toggleExtra', $this->portTaxes->id);

        $this->assertEquals('55.00', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);

        $this->relayResults($results, $extras)
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $this->portTaxesPrice($extras));
        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
        $this->assertEquals('27.50', collect(session('resrv-extras')['extras'])->first()['price']);
    }

    public function test_extras_child_ignores_results_events_that_do_not_change_its_rate()
    {
        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $this->portTaxes->id);

        $this->relayResults($results, $extras)
            ->assertNotDispatched('extras-updated');

        $extras->dispatch('availability-results-updated')
            ->assertNotDispatched('extras-updated');

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
    }

    /**
     * A search bar without an entry can't judge a rate, so it keeps one from another collection
     * and saves it to the session. The results component drops it (rates are disabled here) and
     * books the 'single' rate. The child must price with the search the results component sends:
     * the bar's copy would price port taxes under the foreign rate, which has no divisor (55.00).
     */
    public function test_extras_child_prices_with_the_search_the_results_component_reconciled()
    {
        $foreign = Rate::factory()->create(['collection' => 'rooms', 'slug' => 'foreign', 'title' => 'Foreign']);

        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $this->portTaxes->id);

        $bar = Livewire::test(AvailabilitySearch::class, ['rates' => true, 'enableQuantity' => true])
            ->set('data.rate', (string) $foreign->id)
            ->set('data.dates', $this->searchPayload(nights: 3)['dates'])
            ->assertHasNoErrors();

        $this->assertEquals($foreign->id, session('resrv-search')['rate']);

        // The bar's search reaches the child and the results component in the same request.
        $this->relay($bar, 'availability-search-updated', $extras);
        $this->relay($bar, 'availability-search-updated', $results)
            ->assertHasNoErrors()
            ->assertSet('data.rate', null);

        $this->relayResults($results, $extras)
            ->assertSet('data.rate', null)
            ->assertSet('data.dates', $this->searchPayload(nights: 3)['dates'])
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $this->portTaxesPrice($extras));
        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
    }

    /**
     * Lists, collections, multi-results and search bars dispatch the results event without a
     * search. The children on the same page keep the search they price with.
     */
    public function test_children_ignore_results_events_without_a_search()
    {
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $this->portTaxes->id);
        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $option->id, $value->id);

        $list = Livewire::test(AvailabilityList::class, ['entry' => $this->entry->id()])
            ->dispatch('availability-search-updated', $this->searchPayload(quantity: 1, nights: 3))
            ->assertDispatched('availability-results-updated');

        foreach ([$extras, $options] as $child) {
            $this->relay($list, 'availability-results-updated', $child)
                ->assertHasNoErrors()
                ->assertSet('data.dates', $this->searchPayload()['dates'])
                ->assertSet('data.quantity', 2)
                ->assertSet('effectiveRateId', $this->single->id)
                ->assertNotDispatched('extras-updated')
                ->assertNotDispatched('options-updated');
        }

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    /**
     * The results event reaches the whole page. With another entry's results on it, the children
     * keep the search their own results component sent, not the other entry's search and rate.
     */
    public function test_children_ignore_another_entrys_results()
    {
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $this->portTaxes->id);
        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $option->id, $value->id);

        $other = $this->makeStatamicItemWithAvailability(available: 5, price: 50);

        $otherResults = Livewire::test(AvailabilityResults::class, ['entry' => $other->id()])
            ->dispatch('availability-search-updated', $this->searchPayload(quantity: 1, nights: 3))
            ->assertHasNoErrors()
            ->assertDispatched('availability-results-updated');

        foreach ([$extras, $options] as $child) {
            $this->relayResults($otherResults, $child)
                ->assertHasNoErrors()
                ->assertSet('data.dates', $this->searchPayload()['dates'])
                ->assertSet('data.quantity', 2)
                ->assertSet('effectiveRateId', $this->single->id)
                ->assertNotDispatched('extras-updated')
                ->assertNotDispatched('options-updated');
        }

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    /**
     * A page with two results components for one entry: the main results with rates, and a
     * nearby-dates list (extraDays) without. Both answer a search with the results event for the
     * entry, the nearby one last in page order, with no rate in its search and the first rate as
     * the one it books. The main results' Extras must follow only the main results.
     */
    public function test_extras_child_follows_only_the_results_component_that_rendered_it()
    {
        $double = $this->addDoubleRate(price: 80);

        $relative = ResrvExtra::factory()->relative()->create(['price' => '0.05']); // 5% of the stay
        ResrvEntry::whereItemId($this->entry->id())->extras()->attach($relative->id);

        $main = $this->search($this->searchPayload(quantity: 1, rate: $this->single->id), ['rates' => true, 'showExtras' => true]);
        $nearby = $this->search($this->searchPayload(quantity: 1, rate: $this->single->id), ['extraDays' => 2]);

        $extras = $this->extrasChild($main, Arr::only($this->renderedChildProps($main, 'extras'), ['effectiveRateId', 'resultsId']))
            ->call('toggleExtra', $relative->id);

        // 5% of 2 nights at 100 under the 'single' rate.
        $this->assertEquals('10.00', $extras->get('enabledExtras.extras')->get($relative->id)['price']);

        // The visitor switches the search to the 'double' rate; both components answer it.
        $switched = $this->searchPayload(quantity: 1, rate: $double->id);
        $main->dispatch('availability-search-updated', $switched)->assertHasNoErrors();
        $nearby->dispatch('availability-search-updated', $switched)->assertHasNoErrors()->assertSet('data.rate', null);
        $this->assertSame((int) $this->single->id, $nearby->instance()->effectiveRateId());

        $this->relayResults($main, $extras)->assertDispatched('extras-updated');
        $this->relayResults($nearby, $extras)
            ->assertSet('data.rate', $double->id)
            ->assertSet('effectiveRateId', $double->id)
            ->assertNotDispatched('extras-updated');

        // 5% of 2 nights at 80 under the 'double' rate.
        $this->assertEquals('8.00', $extras->extras->firstWhere('id', $relative->id)->price->format());
        $this->assertEquals('8.00', $extras->get('enabledExtras.extras')->get($relative->id)['price']);
    }

    /** The same page as above, for the main results' Options. */
    public function test_options_child_follows_only_the_results_component_that_rendered_it()
    {
        $double = $this->addDoubleRate();
        [$option, $value] = $this->createFixedOption();

        $main = $this->search($this->searchPayload(rate: $this->single->id), ['rates' => true, 'showOptions' => true]);
        $nearby = $this->search($this->searchPayload(rate: $this->single->id), ['extraDays' => 2]);

        $options = $this->optionsChild($main, Arr::only($this->renderedChildProps($main, 'options'), ['effectiveRateId', 'resultsId']))
            ->call('selectOption', $option->id, $value->id);

        // 30 for 2 berths, which the 'single' rate counts as one unit.
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);

        $switched = $this->searchPayload(rate: $double->id);
        $main->dispatch('availability-search-updated', $switched)->assertHasNoErrors();
        $nearby->dispatch('availability-search-updated', $switched)->assertHasNoErrors()->assertSet('data.rate', null);
        $this->assertSame((int) $this->single->id, $nearby->instance()->effectiveRateId());

        $this->relayResults($main, $options)->assertDispatched('options-updated');
        $this->relayResults($nearby, $options)
            ->assertSet('data.rate', $double->id)
            ->assertSet('effectiveRateId', $double->id)
            ->assertNotDispatched('options-updated');

        // 30 for each of the 2 berths under the 'double' rate, which has no divisor.
        $this->assertEquals('60.00', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    /**
     * A new search (dates change) re-prices under the rate the child already resolved, so a
     * per-day extra at 10/day goes 20 → 30 for 2 → 3 nights instead of 40 → 60.
     */
    public function test_extras_child_keeps_the_resolved_rate_when_the_search_changes()
    {
        $wifi = $this->createWifiExtra();

        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $wifi->id);

        $this->assertEquals('20.00', $extras->get('enabledExtras.extras')->get($wifi->id)['price']);

        $results->dispatch('availability-search-updated', $this->searchPayload(nights: 3));

        $this->relayResults($results, $extras)
            ->assertDispatched('extras-updated');

        $this->assertEquals('30.00', $extras->extras->firstWhere('id', $wifi->id)->price->format());
        $this->assertEquals('30.00', $extras->get('enabledExtras.extras')->get($wifi->id)['price']);
    }

    /**
     * Clearing the calendar broadcasts a dateless search. Pricing against it would store a
     * per-day extra at 0.00 (duration 0) in the session; the selection must keep its last price
     * until a real search arrives.
     */
    public function test_extras_child_keeps_its_prices_when_the_search_is_cleared()
    {
        $wifi = $this->createWifiExtra();

        $results = $this->search($this->searchPayload());

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $wifi->id);

        $this->assertEquals('20.00', $extras->get('enabledExtras.extras')->get($wifi->id)['price']);

        $this->clearSearch($results);

        $this->relayResults($results, $extras)
            ->assertSet('data.dates', [])
            ->assertNotDispatched('extras-updated');

        $this->assertEquals('20.00', $extras->get('enabledExtras.extras')->get($wifi->id)['price']);
        $this->assertEquals('20.00', collect(session('resrv-extras')['extras'])->get($wifi->id)['price']);
    }

    /**
     * A selection carried in the session but absent from this instance's (filtered) list keeps
     * its stored price instead of fataling on a missing extra; the checkout re-validates it.
     */
    public function test_extras_child_keeps_the_stored_price_of_a_selection_outside_its_list()
    {
        $wifi = $this->createWifiExtra();

        $results = $this->search($this->searchPayload());

        $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $wifi->id);

        // A second instance that only lists port taxes inherits the wifi selection from session.
        $filtered = $this->extrasChild($results, ['effectiveRateId' => $this->single->id, 'filter' => (string) $this->portTaxes->id]);

        $this->assertNull($filtered->extras->firstWhere('id', $wifi->id));

        // A new search the selection's price does not depend on.
        $results->dispatch('availability-search-updated', $this->searchPayload() + ['customer' => ['adults' => 2]]);

        $this->relayResults($results, $filtered)
            ->assertHasNoErrors()
            ->assertDispatched('extras-updated');

        $this->assertEquals('20.00', $filtered->get('enabledExtras.extras')->get($wifi->id)['price']);
    }

    public function test_extras_child_ignores_the_results_event_when_pricing_a_reservation()
    {
        $reservation = Reservation::factory()->withRate($this->single->id)->create([
            'item_id' => $this->entry->id(),
            'quantity' => 2,
            'price' => '400.00',
            'payment' => '400.00',
        ]);

        $extras = Livewire::test(Extras::class, ['reservation' => $reservation])
            ->call('toggleExtra', $this->portTaxes->id);

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);

        $extras->dispatch('availability-results-updated', entryId: $this->entry->id(), rateId: 999, search: $this->searchPayload(nights: 3))
            ->assertNotDispatched('extras-updated')
            ->assertSet('effectiveRateId', null);

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
    }

    public function test_extras_child_ignores_the_results_event_when_pricing_a_cart()
    {
        session([
            AvailabilityMultiResults::CART_OWNER_SESSION_KEY => $this->entry->id(),
            'resrv-multi-selections' => [[
                'date_start' => $this->date->toISOString(),
                'date_end' => $this->date->copy()->add(2, 'day')->toISOString(),
                'rate_id' => $this->single->id,
                'quantity' => 2,
                'price' => '200.00',
                'rate_label' => 'Single',
            ]],
        ]);

        $extras = Livewire::test(Extras::class, ['entryId' => $this->entry->id(), 'useMultiSelections' => true])
            ->call('toggleExtra', $this->portTaxes->id);

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);

        $extras->dispatch('availability-results-updated', entryId: $this->entry->id(), rateId: 999, search: $this->searchPayload(nights: 3))
            ->assertNotDispatched('extras-updated')
            ->assertSet('effectiveRateId', null);
    }

    // --- Options child ---

    public function test_options_child_prices_under_the_resolved_rate_it_is_mounted_with()
    {
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id]);

        $this->assertEquals('30.00', $this->valuePrice($options, $option, $value));

        $options->call('selectOption', $option->id, $value->id)
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('30.00', collect(session('resrv-options')['options'])->first()['price']);
    }

    public function test_options_child_without_the_resolved_rate_is_corrected_by_the_results_event()
    {
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        $options = $this->optionsChild($results);

        $this->assertEquals('60.00', $this->valuePrice($options, $option, $value));

        $options->call('selectOption', $option->id, $value->id);

        $this->relayResults($results, $options)
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $this->valuePrice($options, $option, $value));
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('30.00', collect(session('resrv-options')['options'])->first()['price']);
    }

    /**
     * Rates enabled: a fixed 30 value selected under 'double' at quantity 2 (60.00) must follow
     * the customer to 'single' (divisor 2 → 30.00). Only the available list used to refresh;
     * the selection kept 60.00 and no updated selection reached the results component.
     */
    public function test_options_child_reprices_its_selection_when_the_rate_changes()
    {
        $double = $this->addDoubleRate();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload(rate: $double->id), ['rates' => true]);

        $options = $this->optionsChild($results, ['effectiveRateId' => $double->id])
            ->call('selectOption', $option->id, $value->id);

        $this->assertEquals('60.00', $options->get('enabledOptions.options')->get($option->id)['price']);

        $results->dispatch('availability-search-updated', $this->searchPayload(rate: $this->single->id));

        $this->relayResults($results, $options)
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $this->valuePrice($options, $option, $value));
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('30.00', collect(session('resrv-options')['options'])->first()['price']);
    }

    /**
     * The same staleness without any divisor involved: a per-day value (22.75/day) selected for
     * 2 nights at quantity 1 must re-price to 3 nights when the dates change.
     */
    public function test_options_child_reprices_its_selection_when_the_dates_change()
    {
        [$option, $value] = $this->createPerdayOption();

        $results = $this->search($this->searchPayload(quantity: 1));

        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $option->id, $value->id);

        $this->assertEquals('45.50', $options->get('enabledOptions.options')->get($option->id)['price']);

        $results->dispatch('availability-search-updated', $this->searchPayload(quantity: 1, nights: 3));

        $this->relayResults($results, $options)
            ->assertDispatched('options-updated');

        $this->assertEquals('68.25', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    public function test_options_child_does_not_dispatch_when_nothing_is_selected()
    {
        $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id]);

        $results->dispatch('availability-search-updated', $this->searchPayload(nights: 3));

        $this->relayResults($results, $options)
            ->assertNotDispatched('options-updated');
    }

    /**
     * The Options twin of the cleared-search guard: a per-day value selected for 2 nights must
     * not be re-priced (to 0.00) against the dateless search the calendar's clear button sends.
     */
    public function test_options_child_keeps_its_prices_when_the_search_is_cleared()
    {
        [$option, $value] = $this->createPerdayOption();

        $results = $this->search($this->searchPayload(quantity: 1));

        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $option->id, $value->id);

        $this->assertEquals('45.50', $options->get('enabledOptions.options')->get($option->id)['price']);

        $this->clearSearch($results);

        $this->relayResults($results, $options)
            ->assertSet('data.dates', [])
            ->assertNotDispatched('options-updated');

        $this->assertEquals('45.50', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('45.50', collect(session('resrv-options')['options'])->get($option->id)['price']);
    }

    public function test_options_child_keeps_the_stored_price_of_a_selection_outside_its_list()
    {
        [$fixedOption, $fixedValue] = $this->createFixedOption();
        [$perdayOption] = $this->createPerdayOption();

        $results = $this->search($this->searchPayload());

        $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $fixedOption->id, $fixedValue->id);

        // A second instance that only lists the per-day option inherits the fixed selection.
        $filtered = $this->optionsChild($results, ['effectiveRateId' => $this->single->id, 'filter' => (string) $perdayOption->id]);

        $this->assertNull($filtered->options->firstWhere('id', $fixedOption->id));

        // A new search the selection's price does not depend on.
        $results->dispatch('availability-search-updated', $this->searchPayload() + ['customer' => ['adults' => 2]]);

        $this->relayResults($results, $filtered)
            ->assertHasNoErrors()
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $filtered->get('enabledOptions.options')->get($fixedOption->id)['price']);
    }

    // --- Checkout hand-off ---

    /**
     * The reviewer's scenario end to end: add-ons picked next to the results (rates disabled,
     * quantity 2) are carried into a checkout without an extras step. The reservation books the
     * 'single' rate, so the server prices port taxes at 27.50 and the value at 30.00, which the
     * children already saved.
     */
    public function test_checkout_without_extras_step_accepts_add_ons_picked_next_to_the_results()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload(), ['showExtras' => true, 'showOptions' => true]);

        $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->call('toggleExtra', $this->portTaxes->id);
        $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->call('selectOption', $option->id, $value->id);

        // In the browser the children's events reach the results component, which shows the
        // selection in its price summary; the checkout reads the one the children saved.
        $extrasPayload = session('resrv-extras')['extras'];
        $optionsPayload = session('resrv-options')['options'];

        $results->dispatch('extras-updated', $extrasPayload)
            ->dispatch('options-updated', $optionsPayload)
            ->call('checkout')
            ->assertHasNoErrors('availability');

        $this->assertEquals('27.50', collect(session('resrv-extras')['extras'])->first()['price']);
        $this->assertEquals('30.00', collect(session('resrv-options')['options'])->first()['price']);

        $reservation = Reservation::where('item_id', $this->entry->id())->firstOrFail();

        $this->assertEquals($this->single->id, $reservation->rate_id);
        $this->assertEquals(2, $reservation->quantity);
        $this->assertEquals('400.00', $reservation->price->format());

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors(['reservation', 'extras', 'options'])
            ->assertSet('step', 2);

        $fresh = $reservation->fresh();

        // 400 cabin + 27.50 port taxes + 30 option
        $this->assertEquals('457.50', $fresh->total->format());
        $this->assertEquals('57.50', $fresh->extraCharges()->format());

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $this->portTaxes->id,
            'quantity' => 1,
            'price' => '27.50',
        ]);
        $this->assertDatabaseHas('resrv_reservation_option', [
            'reservation_id' => $reservation->id,
            'option_id' => $option->id,
            'value' => $value->id,
        ]);
    }

    /**
     * A results page without a bookable result renders no Extras or Options child, so nothing
     * there may touch the visitor's selection: the checkout without an extras step still books
     * it, re-priced for the reservation.
     */
    public function test_a_results_page_without_a_bookable_result_keeps_the_selection_for_the_checkout()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload());

        // Picked before the results resolved the rate, so priced per berth.
        $this->extrasChild($results)->call('toggleExtra', $this->portTaxes->id);
        $this->optionsChild($results)->call('selectOption', $option->id, $value->id);

        $this->assertEquals('55.00', app(BookingSession::class)->extras($this->entry->id())[$this->portTaxes->id]['price']);
        $this->assertEquals('60.00', app(BookingSession::class)->options($this->entry->id())[$option->id]['price']);

        // A search bar saves dates the cabin has no availability for (its rows end at today+3).
        session(['resrv-search' => [
            'dates' => [
                'date_start' => $this->date->copy()->addDays(10)->toISOString(),
                'date_end' => $this->date->copy()->addDays(12)->toISOString(),
            ],
            'quantity' => 2,
            'rate' => null,
        ]]);

        Livewire::test(AvailabilityResults::class, ['entry' => $this->entry->id(), 'showExtras' => true, 'showOptions' => true])
            ->assertDontSeeHtml('wire:name="extras"')
            ->assertDontSeeHtml('wire:name="options"');

        $this->assertArrayHasKey($this->portTaxes->id, app(BookingSession::class)->extras($this->entry->id()));
        $this->assertArrayHasKey($option->id, app(BookingSession::class)->options($this->entry->id()));

        // Back on the bookable search, the visitor books.
        $results->call('checkout')->assertHasNoErrors('availability');

        $reservation = Reservation::where('item_id', $this->entry->id())->firstOrFail();

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors(['reservation', 'extras', 'options'])
            ->assertSet('step', 2);

        $this->assertEquals('457.50', $reservation->fresh()->total->format());
        $this->assertBookedAddons($reservation, $option, $value);
    }

    // --- Restored selections ---

    /**
     * A remount in the middle of a rate switch: add-ons picked under the 'double' rate (no
     * divisor: 55.00 / 60.00), then "Any rate" (the all-rates listing renders no children), then
     * the 'single' rate. The children are mounted afresh and restore the selection from the
     * session with the prices of the previous rate; they must re-derive them before broadcasting,
     * or the list says 27.50 while the selection (and the checkout) keeps 55.00.
     */
    public function test_extras_child_reprices_a_restored_selection_at_mount()
    {
        $double = $this->addDoubleRate();

        $results = $this->search($this->searchPayload(rate: $double->id), ['rates' => true]);
        $this->extrasChild($results, ['effectiveRateId' => $double->id])->call('toggleExtra', $this->portTaxes->id);

        $extrasPayload = session('resrv-extras')['extras'];

        $this->assertEquals('55.00', $extrasPayload[$this->portTaxes->id]['price']);

        // The results component shows the selection (replayed here as the browser would); the
        // session keeps the child's prices across the two rate switches.
        $results->dispatch('extras-updated', $extrasPayload)
            ->dispatch('availability-search-updated', $this->searchPayload(rate: 'any'))
            ->dispatch('availability-search-updated', $this->searchPayload(rate: $this->single->id))
            ->assertHasNoErrors();

        $this->assertEquals('55.00', collect(session('resrv-extras')['extras'])->get($this->portTaxes->id)['price']);

        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $this->portTaxesPrice($extras));
        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
        // The child saves the prices it re-derived.
        $this->assertEquals('27.50', collect(session('resrv-extras')['extras'])->get($this->portTaxes->id)['price']);

        // Mounted with the rate it prices under, the results event has nothing left to correct.
        $this->relayResults($results, $extras)
            ->assertNotDispatched('extras-updated');

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
    }

    public function test_options_child_reprices_a_restored_selection_at_mount()
    {
        $double = $this->addDoubleRate();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload(rate: $double->id), ['rates' => true]);
        $this->optionsChild($results, ['effectiveRateId' => $double->id])->call('selectOption', $option->id, $value->id);

        $optionsPayload = session('resrv-options')['options'];

        $this->assertEquals('60.00', $optionsPayload[$option->id]['price']);

        $results->dispatch('options-updated', $optionsPayload)
            ->dispatch('availability-search-updated', $this->searchPayload(rate: 'any'))
            ->dispatch('availability-search-updated', $this->searchPayload(rate: $this->single->id))
            ->assertHasNoErrors();

        $this->assertEquals('60.00', collect(session('resrv-options')['options'])->get($option->id)['price']);

        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $this->valuePrice($options, $option, $value));
        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('30.00', collect(session('resrv-options')['options'])->get($option->id)['price']);

        $this->relayResults($results, $options)
            ->assertNotDispatched('options-updated');

        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    /**
     * A customised results view that omits the resolved rate still converges after a remount:
     * mount re-prices under the search rate (none here, so per berth), and the results event
     * then corrects the list and the selection.
     */
    public function test_extras_child_mounted_without_the_resolved_rate_reprices_on_the_results_event()
    {
        $results = $this->search($this->searchPayload());
        $this->extrasChild($results, ['effectiveRateId' => $this->single->id])->call('toggleExtra', $this->portTaxes->id);

        $extras = $this->extrasChild($results)->assertDispatched('extras-updated');

        $this->assertEquals('55.00', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);

        $this->relayResults($results, $extras)
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);
    }

    /**
     * A child mounted while the search has no dates (a page rendered before any search, the
     * calendar's clear button) restores the selection but cannot price it: it must broadcast the
     * stored amounts, not per-day add-ons at 0.00.
     */
    public function test_children_keep_a_restored_selection_price_when_mounted_without_dates()
    {
        $wifi = $this->createWifiExtra();
        [$option, $value] = $this->createPerdayOption();

        $results = $this->search($this->searchPayload());
        $extras = $this->extrasChild($results, ['effectiveRateId' => $this->single->id])->call('toggleExtra', $wifi->id);
        $options = $this->optionsChild($results, ['effectiveRateId' => $this->single->id])->call('selectOption', $option->id, $value->id);

        // The results component keeps a copy of the selection for its price summary.
        $this->relay($extras, 'extras-updated', $results);
        $this->relay($options, 'options-updated', $results);

        $this->clearSearch($results);

        $extras = $this->extrasChild($results)->assertDispatched('extras-updated');

        $this->assertEquals('20.00', $extras->get('enabledExtras.extras')->get($wifi->id)['price']);
        $this->assertEquals('20.00', collect(session('resrv-extras')['extras'])->get($wifi->id)['price']);

        $options = $this->optionsChild($results)->assertDispatched('options-updated');

        $this->assertEquals('45.50', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('45.50', collect(session('resrv-options')['options'])->get($option->id)['price']);
    }

    /**
     * The checkout page (extras step enabled) mounts the children with the reservation. A
     * selection restored from the results page is re-priced under the reservation, here booked
     * with the 'single' rate after being picked under 'double'.
     */
    public function test_children_reprice_a_restored_selection_under_the_reservation_at_checkout()
    {
        $double = $this->addDoubleRate();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload(rate: $double->id), ['rates' => true]);
        $this->extrasChild($results, ['effectiveRateId' => $double->id])->call('toggleExtra', $this->portTaxes->id);
        $this->optionsChild($results, ['effectiveRateId' => $double->id])->call('selectOption', $option->id, $value->id);

        $this->assertEquals('55.00', collect(session('resrv-extras')['extras'])->get($this->portTaxes->id)['price']);
        $this->assertEquals('60.00', collect(session('resrv-options')['options'])->get($option->id)['price']);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'rate_id' => $this->single->id,
            'quantity' => 2,
            'date_start' => $this->date->toIso8601String(),
            'date_end' => $this->date->copy()->addDays(2)->toIso8601String(),
            'price' => '400.00',
            'payment' => '400.00',
        ]);

        $extras = Livewire::test(Extras::class, ['reservation' => $reservation])
            ->assertDispatched('extras-updated');

        $this->assertEquals('27.50', $extras->get('enabledExtras.extras')->get($this->portTaxes->id)['price']);

        $options = Livewire::test(Options::class, ['reservation' => $reservation])
            ->assertDispatched('options-updated');

        $this->assertEquals('30.00', $options->get('enabledOptions.options')->get($option->id)['price']);
    }

    // --- Booking from a rate card ---

    /**
     * Add-ons picked under the 'double' rate, then "Any rate" and the 'single' rate card's book
     * button. checkoutRate() books straight from the all-rates listing, where no child is
     * rendered to re-price the selection, so the session still holds the 'double' prices; the
     * checkout re-prices them under the rate being booked.
     */
    public function test_rate_card_checkout_reprices_the_selected_add_ons_under_the_booked_rate()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();
        $double = $this->addDoubleRate();
        [$option, $value] = $this->createFixedOption();

        $results = $this->search($this->searchPayload(rate: $double->id), [
            'rates' => true,
            'showExtras' => true,
            'showOptions' => true,
        ]);

        $this->extrasChild($results, ['effectiveRateId' => $double->id])->call('toggleExtra', $this->portTaxes->id);
        $this->optionsChild($results, ['effectiveRateId' => $double->id])->call('selectOption', $option->id, $value->id);

        $extrasPayload = session('resrv-extras')['extras'];
        $optionsPayload = session('resrv-options')['options'];

        $this->assertEquals('55.00', $extrasPayload[$this->portTaxes->id]['price']);
        $this->assertEquals('60.00', $optionsPayload[$option->id]['price']);

        $results->dispatch('extras-updated', $extrasPayload)
            ->dispatch('options-updated', $optionsPayload)
            ->dispatch('availability-search-updated', $this->searchPayload(rate: 'any'))
            ->assertHasNoErrors();

        // The all-rates listing renders neither child (a previously rendered one would come back
        // as a stub carrying wire:name), so nothing but the checkout can re-price the selection.
        $this->assertEmpty(data_get($results->snapshot, 'memo.children'));
        $results->assertDontSeeHtml('wire:name="extras"')
            ->assertDontSeeHtml('wire:name="options"')
            ->call('checkoutRate', (string) $this->single->id)
            ->assertHasNoErrors('availability');

        $reservation = Reservation::where('item_id', $this->entry->id())->firstOrFail();

        $this->assertEquals($this->single->id, $reservation->rate_id);
        $this->assertEquals('400.00', $reservation->price->format());

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors(['reservation', 'extras', 'options'])
            ->assertSet('step', 2);

        $this->assertEquals('457.50', $reservation->fresh()->total->format());
        $this->assertBookedAddons($reservation, $option, $value);
    }

    /**
     * The checkout re-prices whatever selection the session holds, so stored amounts that do not
     * belong to the booking (planted here as if priced per berth) are corrected before the
     * reservation's add-on lines are written.
     */
    public function test_checkout_reprices_a_stale_selection_before_booking()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();
        [$option, $value] = $this->createFixedOption();

        session([
            'resrv-extras' => ['entry' => $this->entry->id(), 'extras' => [
                $this->portTaxes->id => ['id' => $this->portTaxes->id, 'price' => '55.00', 'name' => 'Port taxes', 'quantity' => 1],
            ]],
            'resrv-options' => ['entry' => $this->entry->id(), 'options' => [
                $option->id => ['id' => $option->id, 'value' => $value->id, 'price' => '60.00', 'optionName' => $option->name, 'valueName' => $value->name],
            ]],
        ]);

        $this->search($this->searchPayload())
            ->call('checkout')
            ->assertHasNoErrors('availability');

        $reservation = Reservation::where('item_id', $this->entry->id())->firstOrFail();

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors(['reservation', 'extras', 'options'])
            ->assertSet('step', 2);

        $this->assertEquals('457.50', $reservation->fresh()->total->format());
        $this->assertBookedAddons($reservation, $option, $value);
    }

    /** Port taxes at 27.50 and the fixed option value at 30.00: the 'single' rate's prices at quantity 2. */
    protected function assertBookedAddons(Reservation $reservation, Option $option, OptionValue $value): void
    {
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $this->portTaxes->id,
            'quantity' => 1,
            'price' => '27.50',
        ]);
        $this->assertDatabaseHas('resrv_reservation_option', [
            'reservation_id' => $reservation->id,
            'option_id' => $option->id,
            'value' => $value->id,
        ]);
        $this->assertEquals('57.50', $reservation->fresh()->extraCharges()->format());
    }

    /**
     * A selection whose extra no longer exists (deleted in the CP after it was picked) reaches the
     * checkout page with its stored price, which rejects it with an extras error instead of
     * pricing it as free or failing on a missing model.
     */
    public function test_checkout_keeps_the_stored_price_of_a_selection_it_cannot_reprice()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();
        $gone = $this->createWifiExtra();

        $results = $this->search($this->searchPayload());

        $this->extrasChild($results, ['effectiveRateId' => $this->single->id])->call('toggleExtra', $gone->id);

        $gone->delete();

        $results->dispatch('extras-updated', session('resrv-extras')['extras'])
            ->call('checkout')
            ->assertHasNoErrors('availability');

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasErrors('extras')
            ->assertSet('step', 1);
    }

    /**
     * A tampered quantity with add-ons selected ends as the inline availability error, not an
     * exception.
     */
    public function test_checkout_reports_an_out_of_range_quantity_as_an_availability_error()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createCheckoutEntry();

        $this->search($this->searchPayload())
            ->dispatch('extras-updated', [
                $this->portTaxes->id => ['id' => $this->portTaxes->id, 'price' => '27.50', 'name' => 'Port taxes', 'quantity' => 1],
            ])
            ->set('data.quantity', 0)
            ->call('checkout')
            ->assertHasErrors('availability');

        $this->assertDatabaseCount('resrv_reservations', 0);
    }
}
