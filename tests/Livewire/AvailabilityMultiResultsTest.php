<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Reach\StatamicResrv\Events\ReservationCreated;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Exceptions\ReservationException;
use Reach\StatamicResrv\Facades\Price as PriceFacade;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Options;
use Reach\StatamicResrv\Livewire\Traits\HandlesExtrasQueries;
use Reach\StatamicResrv\Livewire\Traits\HandlesOptionsQueries;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\ChildReservation;
use Reach\StatamicResrv\Models\DynamicPricing;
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

class AvailabilityMultiResultsTest extends TestCase
{
    use CreatesEntries;

    public $date;

    public $advancedEntries;

    public $entries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = now()->add(1, 'day')->setTime(12, 0, 0);
        $this->entries = $this->createEntries();
        $this->advancedEntries = $this->createAdvancedEntries();
        $this->travelTo(today()->setHour(12));
    }

    protected function getEntryAndRates(): array
    {
        $entryId = $this->advancedEntries->first()->id();
        $rates = Rate::forEntry($entryId)->get();

        return [$entryId, $rates];
    }

    protected function createMultiRateEntry(int $available = 5): array
    {
        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'multi',
            available: $available,
            price: 50,
            rateSlug: 'adults',
        );

        $childrenRate = Rate::factory()->create([
            'collection' => 'multi',
            'slug' => 'children',
            'title' => 'Children',
        ]);

        $this->createAvailabilityForEntry($entry, 30, $available, $childrenRate->id, 4);

        $adultsRate = Rate::forEntry($entry->id())->where('slug', 'adults')->first();

        return [$entry->id(), $adultsRate, $childrenRate];
    }

    protected function searchPayload(?string $dateStart = null, ?string $dateEnd = null): array
    {
        return [
            'dates' => [
                'date_start' => $dateStart ?? $this->date->toISOString(),
                'date_end' => $dateEnd ?? $this->date->copy()->add(2, 'day')->toISOString(),
            ],
            'quantity' => 1,
            'rate' => 'any',
        ];
    }

    public function test_renders_successfully()
    {
        [$entryId] = $this->getEntryAndRates();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->assertViewIs('statamic-resrv::livewire.availability-multi-results')
            ->assertStatus(200);
    }

    public function test_shows_rates_with_quantity_pickers()
    {
        [$entryId, $rates] = $this->getEntryAndRates();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        $availability = $component->viewData('availability');

        $this->assertTrue($availability->isNotEmpty());
        $this->assertTrue($availability->has($rates->first()->id));
    }

    public function test_can_update_rate_quantity()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 2)
            ->assertSet("rateQuantities.{$rateId}", 2);
    }

    public function test_quantity_cannot_go_below_zero()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, -5)
            ->assertSet("rateQuantities.{$rateId}", 0);
    }

    public function test_quantity_cannot_go_above_the_maximum()
    {
        Config::set('resrv-config.maximum_quantity', 3);

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 10);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2);

        $this->assertFalse($this->increaseButtonIsDisabled($component->html(), $adultsRate->id));

        $component->call('updateRateQuantity', $adultsRate->id, 5)
            ->assertSet("rateQuantities.{$adultsRate->id}", 3);

        $this->assertTrue($this->increaseButtonIsDisabled($component->html(), $adultsRate->id));
    }

    public function test_add_selections_rejects_a_rate_quantity_above_the_maximum()
    {
        Config::set('resrv-config.maximum_quantity', 3);

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 10);

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // rateQuantities is public, so the client can send a quantity past updateRateQuantity().
        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->set("rateQuantities.{$adultsRate->id}", 4)
            ->call('addSelections')
            ->assertHasErrors('availability')
            ->assertSet('selections', []);

        // The cart's Extras price every line; one over the maximum made them throw while rendering.
        Livewire::test(Extras::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->assertOk();
    }

    public function test_a_saved_cart_line_above_the_maximum_is_dropped()
    {
        Config::set('resrv-config.maximum_quantity', 3);

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry(available: 10);

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // A cart saved before the cap, or before the maximum was lowered.
        $line = [
            'date_start' => $this->date->toISOString(),
            'date_end' => $this->date->copy()->add(2, 'day')->toISOString(),
            'price' => '100.00',
        ];
        session([
            'resrv-multi-selections' => [
                [...$line, 'rate_id' => $adultsRate->id, 'quantity' => 4, 'rate_label' => 'Adults'],
                [...$line, 'rate_id' => $childrenRate->id, 'quantity' => 1, 'rate_label' => 'Children'],
            ],
            AvailabilityMultiResults::CART_OWNER_SESSION_KEY => $entryId,
        ]);

        // The page's Extras mount before the results save their cleaned cart, so they read the
        // session as it was: both must leave the line out.
        Livewire::test(Extras::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->assertOk();

        $selections = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->get('selections');

        $this->assertSame([$childrenRate->id], array_column($selections, 'rate_id'));
    }

    public function test_a_cart_line_the_client_raises_above_the_maximum_is_dropped()
    {
        Config::set('resrv-config.maximum_quantity', 3);

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 10);

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->set('selections.0.quantity', 40)
            ->assertSet('selections', []);

        $this->assertEmpty(session('resrv-multi-selections'));
        $this->assertNull(session(AvailabilityMultiResults::CART_OWNER_SESSION_KEY));

        Livewire::test(Extras::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->assertOk();
    }

    protected function increaseButtonIsDisabled(string $html, int $rateId): bool
    {
        preg_match('/<button[^>]*dusk="multi-rate-increase-'.$rateId.'"[^>]*>/s', $html, $button);

        // The attribute, not the disabled: utility classes.
        return (bool) preg_match('/\sdisabled(?=[\s=>])/', $button[0]);
    }

    public function test_add_selections_creates_cart_items()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 2)
            ->call('addSelections');

        $selections = $component->get('selections');
        $this->assertCount(1, $selections);
        $this->assertEquals($rateId, $selections[0]['rate_id']);
        $this->assertEquals(2, $selections[0]['quantity']);
        $this->assertNotEmpty($selections[0]['price']);
    }

    public function test_add_selections_resets_rate_quantities()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 2)
            ->call('addSelections')
            ->assertSet('rateQuantities', []);
    }

    public function test_add_selections_errors_without_quantities()
    {
        [$entryId] = $this->getEntryAndRates();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('addSelections')
            ->assertHasErrors('availability');
    }

    public function test_remove_selection()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 1)
            ->call('addSelections');

        $this->assertCount(1, $component->get('selections'));

        $component->call('removeSelection', 0);

        $this->assertCount(0, $component->get('selections'));
    }

    public function test_clear_selections()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 1)
            ->call('addSelections')
            ->call('clearSelections')
            ->assertSet('selections', []);
    }

    public function test_total_price_computed_correctly()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 2)
            ->call('addSelections');

        $selections = $component->get('selections');
        $unitPrice = $selections[0]['price'];

        // Price per rate for 2 days at 50/day = 100, quantity 2 = total should be 200
        $this->assertEquals('200.00', $component->totalPrice);
    }

    public function test_line_total_multiplies_per_unit_price_by_quantity()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 3)
            ->call('addSelections');

        $selection = $component->get('selections')[0];

        // Per-unit price is captured at quantity=1 (e.g. 2 days at 50/day = 100.00),
        // so the displayed line should show 100.00 * 3 = 300.00 to match totalPrice.
        $this->assertEquals('300.00', $component->instance()->lineTotal($selection));
        $this->assertEquals('300.00', $component->totalPrice);
    }

    public function test_line_total_ignores_quantity_when_configured()
    {
        Config::set('resrv-config.ignore_quantity_for_prices', true);

        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 3)
            ->call('addSelections');

        $selection = $component->get('selections')[0];

        // With ignore_quantity_for_prices, the line should equal the per-unit price.
        $this->assertEquals($selection['price'], $component->instance()->lineTotal($selection));
    }

    public function test_multi_rate_same_dates_checkout()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        $component
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('updateRateQuantity', $childrenRate->id, 2)
            ->call('addSelections');

        $selections = $component->get('selections');
        $this->assertCount(2, $selections);

        $component->call('checkout');

        // Parent reservation should exist
        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
            'quantity' => 4,
        ]);

        $this->assertDatabaseCount('resrv_child_reservations', 2);

        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $adultsRate->id,
            'quantity' => 2,
        ]);

        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $childrenRate->id,
            'quantity' => 2,
        ]);
    }

    public function test_multi_checkout_snapshots_each_child_policy_and_the_strictest_on_the_parent()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $adultsRate->update(['cancellation_policy' => 'non_refundable']);
        $childrenRate->update(['cancellation_policy' => 'free_cancellation', 'free_cancellation_period' => 1]);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        // Each rate row advertises its policy before the customer adds it to the cart.
        // The children rate's 1-day window before tomorrow's check-in is still open until the end of today.
        $component->assertSee(trans('statamic-resrv::frontend.nonRefundable'));
        $component->assertSee(trans('statamic-resrv::frontend.freeCancellationUntilDate', [
            'date' => today()->format('D d M Y'),
        ]));

        $component
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('updateRateQuantity', $childrenRate->id, 2)
            ->call('addSelections');

        $component->call('checkout');

        // Each child freezes its own rate's terms.
        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $adultsRate->id,
            'cancellation_policy' => 'non_refundable',
            'free_cancellation_period' => null,
        ]);

        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $childrenRate->id,
            'cancellation_policy' => 'free_cancellation',
            'free_cancellation_period' => 1,
        ]);

        // The parent (which gates the single payment) gets the strictest policy.
        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
            'cancellation_policy' => 'non_refundable',
        ]);
    }

    public function test_multi_date_cart_snapshots_the_earliest_deadline_and_keeps_the_deposit()
    {
        Config::set('resrv-config.payment', 'percent');
        Config::set('resrv-config.percent_amount', '20');
        Config::set('resrv-config.full_payment_after_free_cancellation', true);

        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        // Check-in +1 with a 0-day period (deadline +1) and check-in +2 with a 1-day period
        // (deadline +1): both windows are still open, so the deposit must survive checkout.
        $adultsRate->update(['cancellation_policy' => 'free_cancellation', 'free_cancellation_period' => 0]);
        $childrenRate->update(['cancellation_policy' => 'free_cancellation', 'free_cancellation_period' => 1]);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        $component->call('updateRateQuantity', $adultsRate->id, 1)->call('addSelections');

        // Second search with a later check-in — the cart now mixes start dates.
        $component->dispatch('availability-search-updated', $this->searchPayload(
            $this->date->copy()->add(1, 'day')->toISOString(),
            $this->date->copy()->add(3, 'day')->toISOString(),
        ));

        $component->call('updateRateQuantity', $childrenRate->id, 1)->call('addSelections');

        $component->call('checkout');

        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $adultsRate->id,
            'cancellation_policy' => 'free_cancellation',
            'free_cancellation_period' => 0,
        ]);

        $this->assertDatabaseHas('resrv_child_reservations', [
            'rate_id' => $childrenRate->id,
            'cancellation_policy' => 'free_cancellation',
            'free_cancellation_period' => 1,
        ]);

        // The parent stores the earliest deadline (+1) relative to its own check-in (+1) —
        // 0 days, NOT the largest child period (1), which would close a window that is open.
        $parent = Reservation::where('type', 'parent')->where('item_id', $entryId)->first();
        $this->assertEquals('free_cancellation', $parent->cancellation_policy);
        $this->assertSame(0, $parent->free_cancellation_period);
        $this->assertEquals(
            trans('statamic-resrv::frontend.freeCancellationUntilDate', ['date' => today()->addDay()->format('D d M Y')]),
            $parent->cancellationPolicyLabel()
        );

        // Adults 50 x 2 days + children 30 x 2 days = 160; the 20% deposit must survive
        // the first checkout step because every deadline is still in the future.
        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $parent->id,
            'price' => '160',
            'payment' => '32',
            'total' => '160',
        ]);
    }

    public function test_multi_checkout_rolls_back_parent_and_children_when_a_side_effect_fails()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        $component
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('updateRateQuantity', $childrenRate->id, 2)
            ->call('addSelections');

        // Simulate a child decrement failing partway through the ReservationCreated chain.
        Event::listen(ReservationCreated::class, function () {
            throw new AvailabilityException(__('Not enough availability for this rate.'));
        });

        $component->call('checkout')
            ->assertHasErrors('availability');

        // Neither the parent nor any child rows may survive, and stock must not be left
        // partially decremented.
        $this->assertDatabaseCount('resrv_reservations', 0);
        $this->assertDatabaseCount('resrv_child_reservations', 0);
        $this->assertDatabaseHas('resrv_availabilities', [
            'statamic_id' => $entryId,
            'rate_id' => $adultsRate->id,
            'date' => $this->date->startOfDay(),
            'available' => 5,
        ]);
        $this->assertDatabaseHas('resrv_availabilities', [
            'statamic_id' => $entryId,
            'rate_id' => $childrenRate->id,
            'date' => $this->date->startOfDay(),
            'available' => 5,
        ]);
    }

    public function test_multi_date_checkout()
    {
        $this->createCheckoutEntry();

        // Create an entry with enough availability for multiple date ranges
        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'multidate',
            available: 5,
            rateSlug: 'standard',
            customAvailability: [
                'dates' => [
                    today(),
                    today()->addDay(),
                    today()->addDays(2),
                    today()->addDays(3),
                    today()->addDays(4),
                    today()->addDays(5),
                    today()->addDays(6),
                    today()->addDays(7),
                ],
                'price' => 50,
                'available' => 5,
            ]
        );

        $entryId = $entry->id();
        $rateId = Rate::forEntry($entryId)->first()->id;

        // First date range: day 1-3
        $dateStart1 = $this->date->toISOString();
        $dateEnd1 = $this->date->copy()->add(2, 'day')->toISOString();

        // Second date range: day 5-7
        $dateStart2 = $this->date->copy()->add(4, 'day')->toISOString();
        $dateEnd2 = $this->date->copy()->add(6, 'day')->toISOString();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Search first dates and add
        $component
            ->dispatch('availability-search-updated', $this->searchPayload($dateStart1, $dateEnd1))
            ->call('updateRateQuantity', $rateId, 1)
            ->call('addSelections');

        $this->assertCount(1, $component->get('selections'));

        // Search second dates and add
        $component
            ->dispatch('availability-search-updated', $this->searchPayload($dateStart2, $dateEnd2))
            ->call('updateRateQuantity', $rateId, 1)
            ->call('addSelections');

        $this->assertCount(2, $component->get('selections'));

        $component->call('checkout');

        // Parent reservation with overall date span
        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
            'quantity' => 2,
        ]);

        // Two child reservations with different date ranges
        $this->assertDatabaseCount('resrv_child_reservations', 2);
    }

    public function test_availability_decremented_per_child()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 5);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 3)
            ->call('addSelections')
            ->call('checkout');

        // Availability should be decremented by 3
        $availabilities = Availability::where('statamic_id', $entryId)
            ->where('rate_id', $adultsRate->id)
            ->whereBetween('date', [today()->addDay(), today()->addDays(2)])
            ->get();

        foreach ($availabilities as $avail) {
            $this->assertEquals(2, $avail->available);
        }
    }

    public function test_multi_rate_checkout_decrements_each_rate_by_its_own_quantity()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry(available: 5);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('updateRateQuantity', $childrenRate->id, 3)
            ->call('addSelections')
            ->call('checkout');

        // The parent must decrement each rate by its own child quantity (decreaseMultiple),
        // not the whole cart total against every rate (the normal-reservation branch).
        $this->assertDatabaseHas('resrv_availabilities', [
            'statamic_id' => $entryId,
            'rate_id' => $adultsRate->id,
            'date' => $this->date->startOfDay(),
            'available' => 3,
        ]);
        $this->assertDatabaseHas('resrv_availabilities', [
            'statamic_id' => $entryId,
            'rate_id' => $childrenRate->id,
            'date' => $this->date->startOfDay(),
            'available' => 2,
        ]);
    }

    public function test_checkout_errors_without_selections()
    {
        [$entryId] = $this->getEntryAndRates();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('checkout')
            ->assertHasErrors('availability');
    }

    public function test_checkout_clears_selections_on_success()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->call('checkout');

        $this->assertEmpty($component->get('selections'));
    }

    public function test_checkout_redirects_to_checkout_page()
    {
        $checkoutPage = $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->call('checkout')
            ->assertRedirect($checkoutPage->url());
    }

    public function test_child_reservations_store_price()
    {
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('checkout');

        $child = ChildReservation::where('rate_id', $adultsRate->id)->first();
        $this->assertNotNull($child->price);
        // 2 days at 50/day * quantity 2 = 200.00
        $this->assertEquals('200.00', $child->price);
    }

    public function test_parent_reservation_price_is_total_of_children()
    {
        $this->createCheckoutEntry();

        // Adults: 50/day, Children: 30/day
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload());

        // Adults: 2 days * 50/day * qty 1 = 100
        // Children: 2 days * 30/day * qty 2 = 120
        $component
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 2)
            ->call('addSelections')
            ->call('checkout');

        $reservation = Reservation::where('type', 'parent')->first();
        $this->assertEquals('220.00', $reservation->price->format());
    }

    public function test_search_resets_rate_quantities()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 3)
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->assertSet('rateQuantities', []);
    }

    public function test_multiple_add_selections_accumulate()
    {
        [$entryId, $rates] = $this->getEntryAndRates();
        $rateId = $rates->first()->id;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $rateId, 1)
            ->call('addSelections')
            ->call('updateRateQuantity', $rateId, 2)
            ->call('addSelections');

        $this->assertCount(2, $component->get('selections'));
    }

    public function test_overlapping_cart_lines_aggregate_for_availability_check()
    {
        $this->createCheckoutEntry();

        // Create entry with availability of 4
        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 4);

        // Add two selections of 3 each for the same rate+dates.
        // Each passes individually (3 <= 4) but combined (6 > 4) should fail.
        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 3)
            ->call('addSelections')
            ->call('updateRateQuantity', $adultsRate->id, 3)
            ->call('addSelections');

        $this->assertCount(2, $component->get('selections'));

        // Checkout should fail because aggregated quantity (6) > available (4)
        $component->call('checkout')
            ->assertHasErrors('availability');

        $this->assertDatabaseMissing('resrv_reservations', ['item_id' => $entryId]);
    }

    public function test_overlapping_cart_lines_pass_when_within_availability()
    {
        $this->createCheckoutEntry();

        // Create entry with availability of 5
        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 5);

        // Add two selections of 2 each (combined = 4, within limit of 5)
        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        $component->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    public function test_duplicate_same_rate_date_selections_with_divergent_prices_are_rejected()
    {
        $this->createCheckoutEntry();
        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 4);

        // Two selections of the same rate+dates — legitimate duplicates always share a price.
        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $selections = $component->get('selections');
        $this->assertCount(2, $selections);

        // Tamper the second duplicate's per-unit price below the first (selections is public,
        // not #[Locked], so a crafted request can do this). The aggregation collapses to the
        // first member's price, so the guard must reject the divergent group up front.
        $selections[1]['price'] = '1.00';
        $component->set('selections', $selections);

        $component->call('checkout')->assertHasErrors('availability');

        // Rejected at the pre-flight check: no reservation is created at all.
        $this->assertDatabaseMissing('resrv_reservations', ['item_id' => $entryId]);
    }

    public function test_search_quantity_does_not_inflate_per_rate_prices()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        // Simulate a search with quantity=3 (from shared search state)
        $payload = $this->searchPayload();
        $payload['quantity'] = 3;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $payload);

        // The availability prices should be per-unit (quantity=1),
        // not multiplied by the search quantity
        $availability = $component->get('availability');
        $adultsData = $availability->get($adultsRate->id);

        // 2 days at 50/day = 100.00 per unit (NOT 300.00 for qty 3)
        $this->assertEquals('100.00', data_get($adultsData, 'data.price'));
    }

    public function test_search_does_not_mutate_session_quantity()
    {
        [$entryId] = $this->createMultiRateEntry();

        $payload = $this->searchPayload();
        $payload['quantity'] = 3;

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $payload);

        // After getAvailability, the session data.quantity must still be 3
        $this->assertEquals(3, $component->get('data.quantity'));
    }

    public function test_max_quantity_enforced_on_parent_total()
    {
        Config::set('resrv-config.maximum_quantity', 3);

        [$entryId] = $this->createMultiRateEntry(available: 10);

        // Create parent reservation directly with total qty 4
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $entryId,
            'quantity' => 4,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Two children: qty 2 each = total 4, exceeds max of 3
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'quantity' => 2,
        ]);
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'quantity' => 2,
        ]);

        $this->expectException(ReservationException::class);
        $reservation->validateReservation(
            array_merge(
                ['date_start' => $reservation->date_start, 'date_end' => $reservation->date_end, 'quantity' => 4, 'rate_id' => null],
                ['payment' => $reservation->payment, 'price' => $reservation->price, 'total' => $reservation->price]
            ),
            $reservation->item_id,
            checkExtras: false,
            checkOptions: false,
        );
    }

    // --- Bug 1: ignore_quantity_for_prices ---

    public function test_total_price_ignores_quantity_when_configured()
    {
        Config::set('resrv-config.ignore_quantity_for_prices', true);

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        // 2 days at 50/day = 100.00 per unit; with ignore_quantity, total stays 100 (not 200)
        $this->assertEquals('100.00', $component->totalPrice);
    }

    public function test_child_reservation_price_ignores_quantity_when_configured()
    {
        Config::set('resrv-config.ignore_quantity_for_prices', true);
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('checkout');

        $child = ChildReservation::where('rate_id', $adultsRate->id)->first();
        // Per-unit price preserved (not multiplied by quantity)
        $this->assertEquals('100.00', $child->price);
    }

    public function test_parent_price_ignores_quantity_when_configured()
    {
        Config::set('resrv-config.ignore_quantity_for_prices', true);
        $this->createCheckoutEntry();

        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('updateRateQuantity', $childrenRate->id, 3)
            ->call('addSelections')
            ->call('checkout');

        $reservation = Reservation::where('type', 'parent')->first();
        // Adults: 2 days * 50/day = 100, Children: 2 days * 30/day = 60 (quantities ignored for pricing)
        $this->assertEquals('160.00', $reservation->price->format());
    }

    // --- Bug 2: extras/options aggregated across selections ---

    public function test_extras_child_component_displays_aggregated_prices_for_selections()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // Build the multi-results cart, which persists selections to session.
        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections');

        // Now mount Extras the same way the multi-results blade does — with
        // useMultiSelections=true so the component opts into the cart pricing
        // path. Since selections exist in session, the displayed available
        // extras should reflect aggregated pricing across the whole cart, not
        // just the most recent search.
        $extrasComponent = Livewire::test(Extras::class, [
            'entryId' => $entryId,
            'useMultiSelections' => true,
        ]);

        // Per-day extra at 4.65/day. 2 selections × 2 days = 4 days × 4.65 = 18.60
        $this->assertEquals('18.60', $extrasComponent->get('extras')->first()->price);
    }

    public function test_options_child_component_displays_aggregated_prices_for_selections()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections');

        // Mount Options as the multi-results blade does — with
        // useMultiSelections=true so the component opts into the cart pricing
        // path. Selections in session should drive aggregated value pricing
        // for available options.
        $optionsComponent = Livewire::test(Options::class, [
            'entryId' => $entryId,
            'useMultiSelections' => true,
        ]);

        $option = $optionsComponent->get('options')->first();
        // OptionValue at 22.75/day perday. 2 selections × 2 days each × 22.75 = 91.00
        $this->assertEquals('91.00', $option->values->first()->price->format());
    }

    public function test_extras_price_aggregated_across_selections()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections');

        // Dispatch extras-updated (simulating the Extras child component)
        $component->dispatch('extras-updated', [[
            'id' => $extra->id,
            'price' => '9.30', // initial single-search price (will be recalculated)
            'name' => $extra->name,
            'quantity' => 1,
        ]]);

        $extras = $component->get('enabledExtras.extras');
        // Extra is 4.65/day perday. 2 selections × 2 days each × 4.65 = 18.60
        $this->assertEquals('18.60', $extras->first()['price']);
    }

    public function test_extras_dynamic_pricing_is_applied_per_selection_not_compounded()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create(); // 4.65/day perday
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // Fixed -2 per-unit decrease when reservation_duration >= 2 (the extra() factory state).
        $dynamic = DynamicPricing::factory()->extra()->create();
        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $dynamic->id,
            'dynamic_pricing_assignment_id' => $extra->id,
            'dynamic_pricing_assignment_type' => ResrvExtra::class,
        ]);
        Cache::flush();

        // Two selections over identical 2-day dates. Each: (4.65 - 2)/day × 2 days = 5.30.
        $price = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections')
            ->dispatch('extras-updated', [[
                'id' => $extra->id,
                'price' => '0',
                'name' => $extra->name,
                'quantity' => 1,
            ]])
            ->get('enabledExtras.extras')->first()['price'];

        // 2 × 5.30 = 10.60. Not 18.60 (proves dynamic pricing fired), and not 6.60 — which
        // is what selection 2 would cost if priceForDates()'s price mutation leaked from
        // selection 1 (5.30 + (2.65 - 2)/day × 2 days = 5.30 + 1.30).
        $this->assertEquals('10.60', $price);
    }

    public function test_extras_price_recalculated_on_remove_selection()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections');

        $component->dispatch('extras-updated', [[
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]);

        $this->assertEquals('18.60', $component->get('enabledExtras.extras')->first()['price']);

        // Remove one selection — price should drop to one selection's worth
        $component->call('removeSelection', 0);

        $this->assertEquals('9.30', $component->get('enabledExtras.extras')->first()['price']);
    }

    public function test_options_price_aggregated_across_selections()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);

        $value = $option->values->first();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections');

        // Dispatch options-updated (simulating the Options child component)
        $component->dispatch('options-updated', [[
            'id' => $option->id,
            'value' => $value->id,
            'price' => '45.50', // initial single-search price (will be recalculated)
            'optionName' => $option->name,
            'valueName' => $value->name,
        ]]);

        $options = $component->get('enabledOptions.options');
        // OptionValue is 22.75/day perday. 2 selections × 2 days each × 22.75 = 91.00
        $this->assertEquals('91.00', $options->first()['price']);
    }

    /**
     * A selected extra deleted in the CP while it sits in the cart keeps its stored price when the
     * cart changes, as AddonQuote::price() leaves a row it can't book; the checkout then rejects it
     * with an explicit extras error instead of the re-pricing fataling on the missing model.
     */
    public function test_reprice_keeps_the_stored_price_of_an_extra_deleted_after_selection()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $live = ResrvExtra::factory()->create();
        $gone = ResrvExtra::factory()->fixed()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach([$live->id, $gone->id]);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections')
            ->dispatch('extras-updated', [
                ['id' => $live->id, 'price' => '9.30', 'name' => $live->name, 'quantity' => 1],
                ['id' => $gone->id, 'price' => '25.00', 'name' => $gone->name, 'quantity' => 1],
            ]);

        $extras = $component->get('enabledExtras.extras')->keyBy('id');
        $this->assertEquals('18.60', $extras->get($live->id)['price']);
        $this->assertEquals('50.00', $extras->get($gone->id)['price']);

        $gone->delete();

        $component->call('removeSelection', 0)->assertHasNoErrors();

        $extras = $component->get('enabledExtras.extras')->keyBy('id');
        $this->assertEquals('9.30', $extras->get($live->id)['price']);
        $this->assertEquals('50.00', $extras->get($gone->id)['price']);
    }

    /**
     * Same for an option value deleted while it sits in the cart.
     */
    public function test_reprice_keeps_the_stored_price_of_an_option_value_deleted_after_selection()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        $liveOption = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);
        $goneOption = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed(), 'values')
            ->create(['item_id' => $entryId]);

        $liveValue = $liveOption->values->first();
        $goneValue = $goneOption->values->first();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections')
            ->dispatch('options-updated', [
                ['id' => $liveOption->id, 'value' => $liveValue->id, 'price' => '45.50', 'optionName' => $liveOption->name, 'valueName' => $liveValue->name],
                ['id' => $goneOption->id, 'value' => $goneValue->id, 'price' => '30.00', 'optionName' => $goneOption->name, 'valueName' => $goneValue->name],
            ]);

        $options = $component->get('enabledOptions.options')->keyBy('id');
        $this->assertEquals('91.00', $options->get($liveOption->id)['price']);
        $this->assertEquals('60.00', $options->get($goneOption->id)['price']);

        $goneValue->delete();

        $component->call('removeSelection', 0)->assertHasNoErrors();

        $options = $component->get('enabledOptions.options')->keyBy('id');
        $this->assertEquals('45.50', $options->get($liveOption->id)['price']);
        $this->assertEquals('60.00', $options->get($goneOption->id)['price']);
    }

    // --- Bug 3: totalPrice includes extras/options ---

    public function test_total_price_includes_extras()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        // Reservation subtotal: 2 days * 50/day * qty 1 = 100.00
        $this->assertEquals('100.00', $component->totalPrice);

        $component->dispatch('extras-updated', [[
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]);

        // Extra: 4.65/day * 2 days = 9.30 for 1 selection
        // Total: 100.00 + 9.30 = 109.30
        $this->assertEquals('109.30', $component->totalPrice);
    }

    // A dynamic-pricing minimum clamps the line, not each unit: the cart carries the clamped line, as
    // the checkout charges it, rather than the unit price × quantity.
    public function test_total_price_carries_the_clamped_line_of_an_extra_with_a_quantity()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->fixed()->create(); // 25, up to 3 units
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // A minimum of 100 for stays of 2 nights or more.
        $dynamic = DynamicPricing::factory()->extra()->create(['amount_operation' => 'minimum', 'amount' => '100']);
        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $dynamic->id,
            'dynamic_pricing_assignment_id' => $extra->id,
            'dynamic_pricing_assignment_type' => ResrvExtra::class,
        ]);
        Cache::flush();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->dispatch('extras-updated', [[
                'id' => $extra->id,
                'price' => '100.00',
                'name' => $extra->name,
                'quantity' => 3,
            ]]);

        // 100 for the stay + 100 for the three units (75 raised to the minimum), not 100 + 100 × 3.
        $this->assertEquals('200.00', $component->totalPrice);
    }

    // The checkout shares the extras session key, and its lines carry a 'total' priced for its
    // reservation. The cart re-prices per unit, so the total must not outlive that.
    public function test_total_price_drops_a_line_total_the_cart_has_repriced()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections')
            ->dispatch('extras-updated', [[
                'id' => $extra->id,
                'price' => '9.30',
                'total' => '500.00',
                'name' => $extra->name,
                'quantity' => 2,
            ]]);

        // 100.00 for the stay + 9.30 × 2
        $this->assertEquals('118.60', $component->totalPrice);
    }

    public function test_total_price_includes_options()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);

        $value = $option->values->first();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $this->assertEquals('100.00', $component->totalPrice);

        $component->dispatch('options-updated', [[
            'id' => $option->id,
            'value' => $value->id,
            'price' => '45.50',
            'optionName' => $option->name,
            'valueName' => $value->name,
        ]]);

        // Option: 22.75/day * 2 days = 45.50 for 1 selection
        // Total: 100.00 + 45.50 = 145.50
        $this->assertEquals('145.50', $component->totalPrice);
    }

    // --- Fix 1: Clear addon state when selections are empty ---

    public function test_clear_selections_resets_extras_and_options()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);

        $value = $option->values->first();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $component->dispatch('extras-updated', [[
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]);

        $component->dispatch('options-updated', [[
            'id' => $option->id,
            'value' => $value->id,
            'price' => '45.50',
            'optionName' => $option->name,
            'valueName' => $value->name,
        ]]);

        $this->assertTrue($component->get('enabledExtras.extras')->isNotEmpty());
        $this->assertTrue($component->get('enabledOptions.options')->isNotEmpty());

        $component->call('clearSelections');

        $this->assertTrue($component->get('enabledExtras.extras')->isEmpty());
        $this->assertTrue($component->get('enabledOptions.options')->isEmpty());
    }

    public function test_remove_last_selection_resets_extras_and_options()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $component->dispatch('extras-updated', [[
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]);

        $this->assertTrue($component->get('enabledExtras.extras')->isNotEmpty());

        $component->call('removeSelection', 0);

        $this->assertTrue($component->get('enabledExtras.extras')->isEmpty());
    }

    public static function cartEmptyingCalls(): array
    {
        return [
            'clear the cart' => ['clearSelections', []],
            'remove its last line' => ['removeSelection', [0]],
        ];
    }

    /**
     * The browser sends the cart panel's Extras and Options in the same request as the action
     * that empties the cart, because their #[Reactive] prop binds them to it. The add-ons they
     * saved must stay forgotten, or the next cart line starts with them selected.
     */
    #[DataProvider('cartEmptyingCalls')]
    public function test_emptying_the_cart_forgets_the_addons_its_panel_saved(string $method, array $params)
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);

        $parent = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId, 'showExtras' => true, 'showOptions' => true])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        // The visitor picks an extra and an option in the cart panel, each in its own request.
        [$extras] = $this->postLivewireUpdate([$this->snapshotOf($parent->html(), 'extras'), 'toggleExtra', [$extra->id]]);
        [$options] = $this->postLivewireUpdate([$this->snapshotOf($parent->html(), 'options'), 'selectOption', [$option->id, $option->values->first()->id]]);

        $session = app(BookingSession::class);
        $this->assertNotEmpty($session->extras($entryId));
        $this->assertNotEmpty($session->options($entryId));

        $this->postLivewireUpdate(
            [$parent->snapshot, $method, $params],
            [json_decode($extras['snapshot'], true), '$commit', []],
            [json_decode($options['snapshot'], true), '$commit', []],
        );

        $this->assertSame([], $session->cart($entryId));
        $this->assertSame([], $session->extras($entryId));
        $this->assertSame([], $session->options($entryId));
    }

    protected function snapshotOf(string $html, string $component): array
    {
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="'.$component.'"/', $html, $match));

        return json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true);
    }

    /** Post one Livewire update request, as the browser bundles it: [snapshot, method, params] per component. */
    protected function postLivewireUpdate(array ...$commits): array
    {
        app('livewire')->flushState();

        $response = $this->withoutMiddleware()
            ->withHeaders(['X-Livewire' => 'true'])
            ->post(app('livewire')->getUpdateUri(), ['components' => array_map(fn ($commit) => [
                'snapshot' => json_encode($commit[0]),
                'updates' => [],
                'calls' => [['method' => $commit[1], 'params' => $commit[2], 'metadata' => []]],
            ], $commits)])
            ->assertOk();

        app('livewire')->flushState();

        return $response->json('components');
    }

    // --- Fix 2: Reject total quantity exceeding maximum_quantity ---

    public function test_checkout_rejects_total_quantity_exceeding_maximum()
    {
        Config::set('resrv-config.maximum_quantity', 3);
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 10);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        // Total qty = 4, exceeds max of 3
        $component->call('checkout')
            ->assertHasErrors('availability');

        $this->assertDatabaseMissing('resrv_reservations', ['item_id' => $entryId]);
    }

    public function test_checkout_allows_total_quantity_at_maximum()
    {
        Config::set('resrv-config.maximum_quantity', 4);
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry(available: 10);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    // --- Fix 3: Cross-validate overlapping date ranges ---

    protected function createMultiRateEntryWithDays(int $days, int $available = 5): array
    {
        $dates = collect(range(0, $days - 1))->map(fn ($i) => today()->addDays($i))->all();

        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'multi-extended',
            available: $available,
            price: 50,
            rateSlug: 'adults',
            customAvailability: ['dates' => $dates],
        );

        $adultsRate = Rate::forEntry($entry->id())->where('slug', 'adults')->first();

        return [$entry->id(), $adultsRate];
    }

    public function test_overlapping_date_ranges_reject_when_cumulative_exceeds_availability()
    {
        $this->createCheckoutEntry();

        // 8 days of availability, 3 units per day
        [$entryId, $adultsRate] = $this->createMultiRateEntryWithDays(days: 8, available: 3);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Line A: day 0-4, qty 2 (covers days 0,1,2,3)
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->toISOString(),
            dateEnd: today()->addDays(4)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        // Line B: day 2-6, qty 2 (covers days 2,3,4,5)
        // Overlap on days 2,3 → cumulative demand = 4, exceeds available = 3
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->addDays(2)->toISOString(),
            dateEnd: today()->addDays(6)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        $this->assertCount(2, $component->get('selections'));

        $component->call('checkout')
            ->assertHasErrors('availability');

        $this->assertDatabaseMissing('resrv_reservations', ['item_id' => $entryId]);
    }

    public function test_overlapping_date_ranges_pass_when_cumulative_within_availability()
    {
        $this->createCheckoutEntry();

        // 8 days of availability, 5 units per day
        [$entryId, $adultsRate] = $this->createMultiRateEntryWithDays(days: 8, available: 5);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Line A: day 0-4, qty 2
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->toISOString(),
            dateEnd: today()->addDays(4)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        // Line B: day 2-6, qty 2
        // Overlap days 2,3 → cumulative = 4, within available = 5
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->addDays(2)->toISOString(),
            dateEnd: today()->addDays(6)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        $component->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    public function test_non_overlapping_date_ranges_pass_independently()
    {
        $this->createCheckoutEntry();

        // 8 days, 3 units per day
        [$entryId, $adultsRate] = $this->createMultiRateEntryWithDays(days: 8, available: 3);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Line A: day 0-2, qty 3 (uses full capacity)
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->toISOString(),
            dateEnd: today()->addDays(2)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 3)
            ->call('addSelections');

        // Line B: day 4-6, qty 3 (no overlap with A)
        $component->dispatch('availability-search-updated', $this->searchPayload(
            dateStart: today()->addDays(4)->toISOString(),
            dateEnd: today()->addDays(6)->toISOString(),
        ))
            ->call('updateRateQuantity', $adultsRate->id, 3)
            ->call('addSelections');

        $component->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    protected function createSharedRateEntry(int $poolSize = 3): array
    {
        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'shared-pool',
            available: $poolSize,
            price: 50,
            rateSlug: 'base-rate',
        );

        $baseRate = Rate::forEntry($entry->id())->where('slug', 'base-rate')->first();

        $sharedAdults = Rate::factory()->shared()->create([
            'collection' => 'shared-pool',
            'slug' => 'shared-adults',
            'title' => 'Shared Adults',
            'base_rate_id' => $baseRate->id,
            'max_available' => $poolSize,
        ]);

        $sharedChildren = Rate::factory()->shared()->create([
            'collection' => 'shared-pool',
            'slug' => 'shared-children',
            'title' => 'Shared Children',
            'base_rate_id' => $baseRate->id,
            'max_available' => $poolSize,
        ]);

        return [$entry->id(), $baseRate, $sharedAdults, $sharedChildren];
    }

    public function test_shared_rates_aggregate_demand_across_base_pool()
    {
        $this->createCheckoutEntry();
        [$entryId, $baseRate, $sharedAdults, $sharedChildren] = $this->createSharedRateEntry(3);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Add adults=2 for days 1-3
        $component->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $sharedAdults->id, 2)
            ->call('addSelections');

        // Add children=2 for same days — combined demand (4) exceeds pool (3)
        $component->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $sharedChildren->id, 2)
            ->call('addSelections');

        // Checkout should fail because combined demand (4) > pool (3)
        $component->call('checkout')
            ->assertHasErrors('availability');
    }

    public function test_shared_rates_pass_when_combined_demand_within_pool()
    {
        $this->createCheckoutEntry();
        [$entryId, $baseRate, $sharedAdults, $sharedChildren] = $this->createSharedRateEntry(5);

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        // Add adults=2 for days 1-3
        $component->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $sharedAdults->id, 2)
            ->call('addSelections');

        // Add children=2 for same days — combined demand (4) within pool (5)
        $component->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $sharedChildren->id, 2)
            ->call('addSelections');

        $component->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    public function test_selections_cleared_when_mounting_new_entry()
    {
        [$entryIdA, $adultsRateA, $childrenRateA] = $this->createMultiRateEntry();

        // Mount on entry A and add a selection
        $componentA = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryIdA])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRateA->id, 1)
            ->call('addSelections');

        $this->assertNotEmpty($componentA->get('selections'));

        // Use a different entry (from advancedEntries, different collection) to avoid slug conflicts
        $entryIdB = $this->advancedEntries->first()->id();

        // Mount on entry B — selections should be cleared
        $componentB = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryIdB]);

        $this->assertEmpty($componentB->get('selections'));
    }

    /**
     * Regression: refreshing the same entry must NOT wipe the in-progress cart.
     * The selections (and any selected extras/options) are session-backed and
     * should be restored when re-mounting the same entry.
     */
    public function test_selections_preserved_when_remounting_same_entry()
    {
        [$entryId, $adultsRate, $childrenRate] = $this->createMultiRateEntry();

        // Mount, add a selection — this persists the cart in the session and
        // marks the cart owner.
        $componentA = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections');

        $this->assertCount(1, $componentA->get('selections'));
        $this->assertEquals(2, $componentA->get('selections.0.quantity'));

        // Re-mount the SAME entry (simulates a page refresh). The cart should
        // be restored from session, not wiped.
        $componentB = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        $this->assertCount(1, $componentB->get('selections'));
        $this->assertEquals($adultsRate->id, $componentB->get('selections.0.rate_id'));
        $this->assertEquals(2, $componentB->get('selections.0.quantity'));

        // Removing a line from a two-line cart saves the line that is left.
        $componentB->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $childrenRate->id, 1)
            ->call('addSelections')
            ->assertCount('selections', 2)
            ->call('removeSelection', 0);

        $componentC = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        $this->assertCount(1, $componentC->get('selections'));
        $this->assertEquals($childrenRate->id, $componentC->get('selections.0.rate_id'));
    }

    public function test_checkout_preserves_session_addons_for_checkout_to_consume()
    {
        // When AvailabilityMultiResults converts the cart into a reservation,
        // it must NOT immediately wipe resrv-extras / resrv-options from the
        // session. Checkout (specifically when enableExtrasStep === false)
        // hydrates its own enabledExtras/enabledOptions from those keys and
        // copies them onto the reservation; clearing them here would silently
        // drop the user's add-ons before they are charged for them.
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);
        $value = $option->values->first();

        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        // The Extras and Options children own the selection and save it to the session.
        Livewire::test(Extras::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->call('toggleExtra', $extra->id);
        Livewire::test(Options::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->call('selectOption', $option->id, $value->id);

        $component->call('checkout');

        // The cart itself is consumed: selections are emptied and the cart
        // owner is forgotten so the next visit starts a fresh cart.
        $this->assertEmpty($component->get('selections'));
        $this->assertNull(session(AvailabilityMultiResults::CART_OWNER_SESSION_KEY));

        // But the session-backed add-ons survive past checkout() so the
        // Checkout component can copy them onto the reservation.
        $this->assertArrayHasKey($extra->id, app(BookingSession::class)->extras($entryId));
        $this->assertArrayHasKey($option->id, app(BookingSession::class)->options($entryId));
    }

    public function test_checkout_reprices_stale_session_extras_instead_of_throwing_drift()
    {
        // The Extras child saves the prices it derived for the page the selection was made on,
        // which need not be the booking's. Checkout must therefore re-price the session-carried
        // extras against the actual reservation instead of trusting them — otherwise
        // validateTotal() throws ReservationDriftException on mount and the customer dead-ends.
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        // Cart line at quantity 2: the per-day extra re-prices to 4.65 × 2 days × qty 2 = 18.60
        $component = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->dispatch('extras-updated', [[
                'id' => $extra->id,
                'price' => '9.30',
                'name' => $extra->name,
                'quantity' => 1,
            ]]);

        $this->assertEquals('18.60', $component->get('enabledExtras.extras')->first()['price']);

        $component->call('checkout');

        // A stale selection: the extra priced at the search quantity (1), not the cart's (2).
        session([BookingSession::EXTRAS => ['entry' => $entryId, 'extras' => [$extra->id => [
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]]]);

        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false]);

        $checkout->assertHasNoErrors('reservation')
            ->assertSet('step', 2);

        $this->assertEquals('18.60', $checkout->get('enabledExtras.extras')->first()['price']);

        $parent = Reservation::where('type', 'parent')->first();
        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $parent->id,
            'total' => PriceFacade::create($parent->price)->add(PriceFacade::create('18.60'))->format(),
        ]);
    }

    public function test_extras_component_reprices_stale_session_extras_on_mount()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->dispatch('extras-updated', [[
                'id' => $extra->id,
                'price' => '9.30',
                'name' => $extra->name,
                'quantity' => 1,
            ]]);

        // Plant a stale selection in the session (price computed at quantity 1).
        session([BookingSession::EXTRAS => ['entry' => $entryId, 'extras' => [$extra->id => [
            'id' => $extra->id,
            'price' => '9.30',
            'name' => $extra->name,
            'quantity' => 1,
        ]]]]);

        // Mounting the Extras child must re-derive the enabled prices for the current cart
        // (4.65 × 2 days × qty 2 = 18.60) instead of trusting the session snapshot.
        $extrasComponent = Livewire::test(Extras::class, [
            'entryId' => $entryId,
            'useMultiSelections' => true,
        ]);

        $this->assertEquals('18.60', $extrasComponent->get('enabledExtras.extras')->first()['price']);
        $extrasComponent->assertDispatched('extras-updated');
    }

    public function test_extras_component_reprices_enabled_extras_when_selections_change()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $parent = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $extrasComponent = Livewire::test(Extras::class, [
            'entryId' => $entryId,
            'useMultiSelections' => true,
        ])->call('toggleExtra', $extra->id);

        $this->assertEquals('9.30', $extrasComponent->get('enabledExtras.extras')->first()['price']);

        // The cart changes in the parent component: a second quantity-1 line doubles the
        // aggregated extra price. The child's multi-selections-updated listener must
        // re-price its own enabled extras, not re-broadcast the stale 9.30.
        $parent->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $extrasComponent->dispatch('multi-selections-updated');

        $this->assertEquals('18.60', $extrasComponent->get('enabledExtras.extras')->first()['price']);
    }

    /**
     * Adding the first selection renders the cart's Extras child in the same request. It must
     * price the extras for that cart (4.65 a night × 2 nights × 2 units = 18.60), not for the
     * search (9.30), so the cart has to be in the session before the child renders.
     */
    public function test_extras_rendered_with_the_first_selection_are_priced_for_the_cart()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId, 'showExtras' => true])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->assertDontSeeHtml('wire:name="extras"')
            ->call('updateRateQuantity', $adultsRate->id, 2)
            ->call('addSelections')
            ->assertSeeHtml('wire:name="extras"')
            ->assertSee('18.60')
            ->assertDontSee('9.30');
    }

    public function test_options_component_reprices_its_selection_when_selections_change()
    {
        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory(), 'values')
            ->create(['item_id' => $entryId]);
        $value = $option->values->first();

        $parent = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $options = Livewire::test(Options::class, [
            'entryId' => $entryId,
            'useMultiSelections' => true,
        ])->call('selectOption', $option->id, $value->id);

        // 22.75 a night for two nights.
        $this->assertEquals('45.50', $options->get('enabledOptions.options')->get($option->id)['price']);

        // A second quantity-1 line over the same nights doubles it. The child prices the
        // selection the checkout books, so it re-prices instead of keeping 45.50.
        $parent->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        $options->dispatch('multi-selections-updated')
            ->assertDispatched('options-updated');

        $this->assertEquals('91.00', $options->get('enabledOptions.options')->get($option->id)['price']);
        $this->assertEquals('91.00', app(BookingSession::class)->options($entryId)[$option->id]['price']);
    }

    public function test_next_multi_results_visit_clears_stale_session_addons()
    {
        // After checkout() preserves the session add-ons for Checkout to
        // consume, the next time the user visits a multi-results page the
        // mount() should sweep the stale state away — the cart owner is gone,
        // so its add-ons no longer apply to the new visit.
        $this->createCheckoutEntry();

        [$entryId, $adultsRate] = $this->createMultiRateEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        $cart = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRate->id, 1)
            ->call('addSelections');

        Livewire::test(Extras::class, ['entryId' => $entryId, 'useMultiSelections' => true])
            ->call('toggleExtra', $extra->id);

        $cart->call('checkout');

        // Sanity: session add-ons survived checkout() (covered by the previous test).
        $this->assertNotEmpty(app(BookingSession::class)->extras($entryId));

        // Now simulate the user revisiting the multi-results page. mount()
        // sees no cart owner and wipes the stale session state: no Extras or
        // Options child renders without a cart to do it.
        $next = Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId]);

        $this->assertEmpty($next->get('selections'));
        $this->assertTrue($next->get('enabledExtras.extras')->isEmpty());
        $this->assertTrue($next->get('enabledOptions.options')->isEmpty());
        $this->assertNull(session(BookingSession::EXTRAS));
        $this->assertNull(session(BookingSession::OPTIONS));
    }

    public function test_extras_ignore_multi_selections_for_unrelated_entry()
    {
        // Build an in-progress multi cart on entry A. This stamps the cart
        // owner session key with A's id. Entry B is a *different* entry
        // (different collection) that the user might visit afterwards via a
        // regular AvailabilityResults page.
        [$entryIdA, $adultsRateA] = $this->createMultiRateEntry();
        $entryIdB = $this->advancedEntries->first()->id();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($entryIdB)->extras()->attach($extra->id);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryIdA])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRateA->id, 1)
            ->call('addSelections');

        // Sanity check: the multi cart and its owner are still in session.
        $this->assertEquals($entryIdA, session(AvailabilityMultiResults::CART_OWNER_SESSION_KEY));
        $this->assertNotEmpty(session('resrv-multi-selections'));

        // Spin up an instance of the trait via an anonymous component to call
        // getMultiSelectionsFromSession directly. The integration path
        // (mounting Extras with a typed AvailabilityData prop) is awkward to
        // exercise from a Livewire test, but the guard itself is a thin
        // session-key check whose behaviour is fully captured here.
        // The anonymous component opts into the multi-cart pricing path
        // ($useMultiSelections = true), mirroring the way the multi-results
        // blade renders the real Extras component.
        $component = new class
        {
            use HandlesExtrasQueries;

            public ?string $entryId = null;

            public bool $useMultiSelections = true;

            public function callGetMultiSelections(): ?array
            {
                return $this->getMultiSelectionsFromSession();
            }
        };

        $component->entryId = $entryIdB;
        $this->assertNull($component->callGetMultiSelections(), 'Stale multi cart for entry A must not leak into entry B');

        $component->entryId = $entryIdA;
        $this->assertNotNull($component->callGetMultiSelections(), 'Cart owner entry A must still see its own selections');

        // Standard availability-results flow: $useMultiSelections defaults to
        // false on the Extras component. Even when the cart owner matches,
        // the Extras component must NOT consult the multi cart, otherwise an
        // in-progress cart for entry A would hijack the regular search
        // pricing on the same entry.
        $component->useMultiSelections = false;
        $component->entryId = $entryIdA;
        $this->assertNull($component->callGetMultiSelections(), 'Standard search flow must opt out of cart selections');
    }

    public function test_options_ignore_multi_selections_for_unrelated_entry()
    {
        [$entryIdA, $adultsRateA] = $this->createMultiRateEntry();
        $entryIdB = $this->advancedEntries->first()->id();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryIdA])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $adultsRateA->id, 1)
            ->call('addSelections');

        $this->assertEquals($entryIdA, session(AvailabilityMultiResults::CART_OWNER_SESSION_KEY));

        $component = new class
        {
            use HandlesOptionsQueries;

            public ?string $entryId = null;

            public bool $useMultiSelections = true;

            public function callGetMultiSelections(): ?array
            {
                return $this->getMultiSelectionsFromSessionForOptions();
            }
        };

        $component->entryId = $entryIdB;
        $this->assertNull($component->callGetMultiSelections(), 'Stale multi cart for entry A must not leak into entry B');

        $component->entryId = $entryIdA;
        $this->assertNotNull($component->callGetMultiSelections(), 'Cart owner entry A must still see its own selections');

        // Standard availability-results flow: $useMultiSelections defaults to
        // false on the Options component. Even when the cart owner matches,
        // it must NOT consult the multi cart, otherwise an in-progress cart
        // for entry A would hijack the regular search pricing on the same
        // entry.
        $component->useMultiSelections = false;
        $component->entryId = $entryIdA;
        $this->assertNull($component->callGetMultiSelections(), 'Standard search flow must opt out of cart selections');
    }

    public function test_shared_rates_validate_each_rate_against_its_own_max_available()
    {
        $this->createCheckoutEntry();

        // Two shared siblings on the same base, with different max_available
        // values. Without per-rate validation, the cart's outcome would depend
        // on which sibling Eloquent returns first.
        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'mixed-caps-pool',
            available: 100,
            price: 50,
            rateSlug: 'base-mixed',
        );
        $entryId = $entry->id();
        $baseRate = Rate::forEntry($entryId)->where('slug', 'base-mixed')->first();

        $smallCapRate = Rate::factory()->shared()->create([
            'collection' => 'mixed-caps-pool',
            'slug' => 'small-cap',
            'title' => 'Small Cap',
            'base_rate_id' => $baseRate->id,
            'max_available' => 2,
        ]);

        $largeCapRate = Rate::factory()->shared()->create([
            'collection' => 'mixed-caps-pool',
            'slug' => 'large-cap',
            'title' => 'Large Cap',
            'base_rate_id' => $baseRate->id,
            'max_available' => 10,
        ]);

        // Booking 4 of the LARGE-cap rate should succeed (4 ≤ 10) even though
        // the small sibling caps at 2. The previous arbitrary-sibling code
        // could reject this depending on iteration order.
        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $largeCapRate->id, 4)
            ->call('addSelections')
            ->call('checkout');

        $this->assertDatabaseHas('resrv_reservations', [
            'item_id' => $entryId,
            'type' => 'parent',
        ]);
    }

    public function test_shared_rates_reject_when_single_rate_exceeds_its_own_cap()
    {
        $this->createCheckoutEntry();

        $entry = $this->makeStatamicItemWithAvailability(
            collection: 'over-cap-pool',
            available: 100,
            price: 50,
            rateSlug: 'base-overcap',
        );
        $entryId = $entry->id();
        $baseRate = Rate::forEntry($entryId)->where('slug', 'base-overcap')->first();

        $cappedRate = Rate::factory()->shared()->create([
            'collection' => 'over-cap-pool',
            'slug' => 'capped',
            'title' => 'Capped',
            'base_rate_id' => $baseRate->id,
            'max_available' => 2,
        ]);

        // Demand 3 of a rate capped at 2 — must fail regardless of any sibling.
        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('updateRateQuantity', $cappedRate->id, 3)
            ->call('addSelections')
            ->call('checkout')
            ->assertHasErrors('availability');

        $this->assertDatabaseMissing('resrv_reservations', ['item_id' => $entryId]);
    }

    public function test_valid_search_clears_the_error_recorded_on_mount_from_an_empty_session_search()
    {
        [$entryId, $rates] = $this->getEntryAndRates();

        // The search bar renders first and writes its still-empty form to the shared session,
        // so mounting the results validates it and records an 'availability' error.
        Livewire::test(AvailabilitySearch::class)->assertSessionHas('resrv-search');

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->assertHasErrors('availability')
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->assertHasNoErrors()
            ->assertViewHas('availability.'.$rates->first()->id.'.data.price');
    }

    public function test_new_search_clears_a_stale_select_a_rate_error()
    {
        [$entryId] = $this->getEntryAndRates();

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $entryId])
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->call('checkout')
            ->assertHasErrors('availability')
            ->assertSee('Please select at least one rate.')
            ->dispatch('availability-search-updated', $this->searchPayload())
            ->assertHasNoErrors()
            ->assertDontSee('Please select at least one rate.');
    }
}
