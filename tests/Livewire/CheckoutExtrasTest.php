<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Reach\StatamicResrv\Data\ReservationData;
use Reach\StatamicResrv\Events\CouponUpdated;
use Reach\StatamicResrv\Events\ReservationCreated;
use Reach\StatamicResrv\Exceptions\CouponNotFoundException;
use Reach\StatamicResrv\Exceptions\ExtrasException;
use Reach\StatamicResrv\Exceptions\OptionsException;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Models\ChildReservation;
use Reach\StatamicResrv\Models\Customer;
use Reach\StatamicResrv\Models\DynamicPricing;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra as ResrvExtra;
use Reach\StatamicResrv\Models\ExtraCategory;
use Reach\StatamicResrv\Models\ExtraCondition;
use Reach\StatamicResrv\Models\Option;
use Reach\StatamicResrv\Models\OptionValue;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\AddonQuote;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tags\ResrvCheckoutRedirect;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Blueprint;

class CheckoutExtrasTest extends TestCase
{
    use CreatesEntries;

    public $date;

    public $entries;

    public $reservation;

    public $extras;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = now()->add(1, 'day')->setTime(12, 0, 0);
        $this->entries = $this->createEntries();
        $this->travelTo(today()->setHour(12));
        // Override the price here because we are getting it from availability
        $this->reservation = Reservation::factory()->create([
            'price' => '100.00',
            'payment' => '100.00',
            'item_id' => $this->entries->first()->id(),
        ]);

        $extra = ResrvExtra::factory()->create();

        $entry = ResrvEntry::whereItemId($this->entries->first()->id);

        $entry->extras()->attach($extra->id);

        $this->extras = AddonQuote::forReservation($this->reservation)->extras();
    }

    // Test that extras are correctly loaded for the Reservation
    public function test_it_loads_the_extras_for_the_entry_and_reservation()
    {
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $component->assertSee('This is an extra');

        $this->assertEquals('This is an extra', $component->extras->first()->name);
        $this->assertEquals('9.30', $component->extras->first()->price);
    }

    // toggleExtra is a public client-callable action; an id not in the available list must be
    // ignored rather than dereferencing null and throwing a 500.
    public function test_toggle_extra_ignores_unknown_id_without_erroring()
    {
        Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', 99999)
            ->assertHasNoErrors()
            ->assertNotDispatched('extras-updated');
    }

    // Conditions for every available extra must load in a single batched query, not one (plus a
    // redundant find()) per extra. With 5 condition-bearing extras the old code issued 1 + 2*5
    // queries against the conditions table; the fix issues exactly one.
    public function test_extras_conditions_load_without_n_plus_1_queries()
    {
        $entry = ResrvEntry::whereItemId($this->entries->first()->id);

        foreach (range(1, 5) as $i) {
            $extra = ResrvExtra::factory()->create([
                'id' => 100 + $i,
                'slug' => 'condition-extra-'.$i,
            ]);
            $entry->extras()->attach($extra->id);
            ExtraCondition::factory()->requiredAlways()->create(['extra_id' => $extra->id]);
        }

        DB::enableQueryLog();

        Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $conditionQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => str_contains($query['query'], 'resrv_extra_conditions'))
            ->count();

        DB::disableQueryLog();

        $this->assertEquals(1, $conditionQueries);
    }

    // Test that extra categories are correctly loaded for the Reservation
    public function test_it_loads_the_extra_categories_for_the_entry_and_reservation()
    {
        $extraCategory = ExtraCategory::factory()->create();
        $extra = ResrvExtra::factory()->withCategory()->create();

        $entry = ResrvEntry::whereItemId($this->entries->first()->id);

        $entry->extras()->attach($extra->id);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $this->assertCount(2, $component->frontendExtras);

        // Test categorized extra
        $this->assertEquals('This is an extra category', $component->frontendExtras[0]->name);

        // Test categorized extra's child extra
        $this->assertEquals('This extra belongs to a category', $component->frontendExtras[0]->extras[0]->name);
        $this->assertEquals('9.30', $component->frontendExtras[0]->extras[0]->price);

        // Test uncategorized section
        $this->assertNull($component->frontendExtras[1]->id);
        $this->assertEquals('Uncategorized', $component->frontendExtras[1]->name);
        $this->assertEquals(9999, $component->frontendExtras[1]->order);
    }

    // Test that extras prices are correctly calculated when Reservation quantity is greater than 1
    public function test_loads_extras_for_the_reservation_with_extra_quantity()
    {
        $extraQuantityReservation = Reservation::factory()->create([
            'item_id' => $this->entries->first()->id(),
            'quantity' => 2,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $extraQuantityReservation]);

        $this->assertEquals('18.60', $component->extras->first()->price);
    }

    // Test that extras prices remain the same when ignore_quantity_for_prices config is set to true
    public function test_loads_extras_for_the_reservation_with_extra_quantity_but_same_price_if_configured()
    {
        Config::set('resrv-config.ignore_quantity_for_prices', true);

        $extraQuantityReservation = Reservation::factory()->create([
            'item_id' => $this->entries->first()->id(),
            'quantity' => 2,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $extraQuantityReservation]);

        $this->assertEquals('9.30', $component->extras->first()->price);
    }

    // Test that selected extras are correctly displayed in the pricing table and final price
    public function test_loads_if_extra_is_selected_we_see_it_in_the_pricing_table_and_the_final_price()
    {
        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$this->extras->first()->id => [
                'id' => $this->extras->first()->id,
                'quantity' => 1,
                'price' => $this->extras->first()->price->format(),
                'name' => $this->extras->first()->name,
            ]])
            ->assertSee('€ 9.3')
            ->assertSee('109.30');
    }

    // The checkout-complete page asks a customer whose payment failed to try again, so going back
    // must resume the checkout, coupon changes included.
    public function test_the_checkout_resumes_after_a_failed_payment()
    {
        $this->reservation->update(['payment_gateway' => 'fake', 'payment_id' => 'pi_failed']);
        Livewire::test(AvailabilitySearch::class)->set('data.dates', [
            'date_start' => $this->date,
            'date_end' => $this->date->copy()->addDay(),
        ]);
        session(['resrv_reservation' => $this->reservation->id]);

        $this->app->instance('request', Request::create('/checkout-completed', 'GET', ['resrv_gateway' => 'fake', 'status' => 'error']));
        $this->assertSame('failed', (new ResrvCheckoutRedirect)->index()['status']);

        Livewire::test(Checkout::class)->assertSet('reservationError', false);
        $this->assertSame('pi_failed', $this->reservation->fresh()->payment_id, 'The payment step resumes or voids the failed payment');

        Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->dispatch('extras-coupon-changed')
            ->assertOk();
    }

    // Test that extras relative to a checkout form item are correctly calculated
    public function test_gets_correct_price_for_custom_price_extra()
    {
        $reservation = Reservation::factory()->for(Customer::factory()->withGuests(3))->create([
            'item_id' => $this->entries->first()->id(),
        ]);

        session(['resrv_reservation' => $reservation->id]);

        $extra = ResrvExtra::factory()->custom()->create();

        $entry = ResrvEntry::whereItemId($this->entries->first()->id);

        $entry->extras()->attach($extra->id);

        $component = Livewire::test(Extras::class, ['reservation' => $reservation]);

        $this->assertEquals('30.00', $component->extras[1]->price);
    }

    // The validation price (calculatePrice) must apply the selected extra quantity for every price
    // type, including custom, so it matches the frontend total (price × quantity) and does not throw
    // a spurious ReservationDriftException when a custom extra allows quantity > 1.
    public function test_custom_extra_calculate_price_applies_selected_quantity()
    {
        $extra = ResrvExtra::factory()->custom()->create();

        $data = [
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(4)->toIso8601String(),
            'quantity' => 1,
            'item_id' => $this->entries->first()->id(),
            'customer' => collect(['adults' => 3]),
        ];

        // Custom extra: price 10 × 3 adults = 30 per unit, × selected quantity 2 = 60.
        $this->assertEquals('60.00', $extra->calculatePrice($data, 2)->format());
    }

    // Test that relative price extras are correctly calculated based on the Reservation price
    public function test_gets_correct_price_for_relative_price_extra()
    {
        $reservation = Reservation::factory()->for(Customer::factory()->withGuests(3))->create([
            'item_id' => $this->entries->first()->id(),
        ]);

        $extra = ResrvExtra::factory()->relative()->create();

        $entry = ResrvEntry::whereItemId($this->entries->first()->id);

        $entry->extras()->attach($extra->id);

        $this->travelTo(today()->subDay()->setHour(12));

        $component = Livewire::test(Extras::class, ['reservation' => $reservation]);

        $this->assertEquals('50.00', $component->extras[1]->price);
    }

    // Test that it handles required extras
    public function test_it_handles_required_extra()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        ExtraCondition::factory()->requiredAlways()->create([
            'extra_id' => $extra->id,
        ]);

        session(['resrv_reservation' => $this->reservation->id]);

        // Test with no extras (should fail)
        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasErrors('extras');

        // Test with the required extra
        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $this->reservation->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // An unpublished extra can't be shown or selected by the customer, so the server-side
    // required-extras gate must not keep blocking checkout for it.
    public function test_it_does_not_require_an_unpublished_extra()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        ExtraCondition::factory()->requiredAlways()->create([
            'extra_id' => $extra->id,
        ]);

        ResrvExtra::whereKey($extra->id)->update(['published' => false]);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);
    }

    // The mirror case: an extra selected BEFORE it was unpublished is a stale session selection.
    // Checkout must reject it exactly like a deleted one — validation checks the flags the
    // selectable list filters on (published AND not trashed), not just "not trashed".
    public function test_it_rejects_a_selected_extra_that_was_unpublished_after_selection()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        session(['resrv_reservation' => $this->reservation->id]);

        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]]);

        ResrvExtra::whereKey($extra->id)->update(['published' => false]);

        $component->call('handleFirstStep')
            ->assertHasErrors('extras')
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // An extra detached from the entry after selection (CP "disassociate", or a selection carried
    // over from another entry's page — the 'resrv-extras' session key is never cleared) is not in
    // this entry's list any more and must be rejected at checkout.
    public function test_it_rejects_a_selected_extra_that_was_detached_after_selection()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        session(['resrv_reservation' => $this->reservation->id]);

        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]]);

        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->detach($extra->id);

        $component->call('handleFirstStep')
            ->assertHasErrors('extras')
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // A selection belongs to the entry it was made for. Another entry's results page and checkout
    // start without it, even when that entry offers the same extra.
    public function test_a_selection_made_for_another_entry_is_ignored_by_extras_and_the_checkout()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $entryB = $this->entries->get('two-available');
        $extraId = $this->extras->first()->id;

        ResrvEntry::whereItemId($entryB->id())->extras()->attach($extraId);

        // Picked on the first entry's checkout page.
        Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', $extraId);

        $this->assertArrayHasKey($extraId, app(BookingSession::class)->extras($this->entries->first()->id()));

        $reservation = Reservation::factory()->create([
            'price' => '100.00',
            'payment' => '100.00',
            'item_id' => $entryB->id(),
        ]);

        session(['resrv_reservation' => $reservation->id]);

        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertTrue($checkout->get('enabledExtras.extras')->isEmpty());
        $this->assertEquals('100.00', $reservation->fresh()->total->format());
        $this->assertDatabaseMissing('resrv_reservation_extra', ['reservation_id' => $reservation->id]);

        $results = Livewire::test(AvailabilityResults::class, ['entry' => $entryB->id()])
            ->dispatch('availability-search-updated', [
                'dates' => [
                    'date_start' => $this->date->toISOString(),
                    'date_end' => $this->date->copy()->addDays(2)->toISOString(),
                ],
                'quantity' => 1,
                'rate' => null,
            ])
            ->assertHasNoErrors();

        $extras = Livewire::test(Extras::class, ['entryId' => $entryB->id(), 'data' => $results->get('data')])
            ->assertNotDispatched('extras-updated');

        $this->assertNotNull($extras->extras->firstWhere('id', $extraId));
        $this->assertFalse($extras->instance()->isExtraSelected($extraId));
    }

    // A session written by v6.6.0 or earlier does not say which entry a selection was made for,
    // so during the upgrade one can still reach another entry's checkout with the extras step
    // disabled. Checkout re-prices the session extras on mount, before the validation that rejects
    // them. A custom-priced extra of another entry finds no custom field in this reservation's
    // customer data, so re-pricing it must not throw out of mount() — the selection has to reach
    // the validation and get its extras error.
    public function test_it_rejects_a_custom_extra_carried_over_from_another_entry_when_the_extras_step_is_disabled()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = ResrvExtra::factory()->custom()->create();

        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->attach($extra->id);

        // Selected on the first entry, where the customer data has the custom field...
        $selectedOn = Reservation::factory()->for(Customer::factory()->withGuests(3))->create([
            'item_id' => $this->entries->first()->id(),
        ]);

        Livewire::test(Extras::class, ['reservation' => $selectedOn])
            ->call('toggleExtra', $extra->id);

        $this->assertEquals($extra->id, collect(session('resrv-extras')['extras'])->first()['id']);

        // ...in a session that predates the entry the selection records...
        session(['resrv-extras' => ['extras' => session('resrv-extras')['extras']]]);

        // ...then another entry is booked, whose customer data does not have it.
        $reservation = Reservation::factory()->create([
            'price' => '100.00',
            'payment' => '100.00',
            'item_id' => $this->entries->get('two-available')->id(),
        ]);

        session(['resrv_reservation' => $reservation->id]);

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasErrors('extras')
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // The Extras step lists a custom-priced extra at ×1 while the customer data lacks its field, but
    // the booking can't be priced: it gets an extras error, as in the CP, instead of a server error.
    public function test_it_rejects_a_custom_extra_whose_customer_field_is_missing()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = ResrvExtra::factory()->custom()->create();
        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->attach($extra->id);

        $extras = Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', $extra->id);

        $this->assertEquals('10.00', $extras->get('enabledExtras.extras')->get($extra->id)['price']);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', $extras->get('enabledExtras.extras')->all())
            ->call('handleFirstStep')
            ->assertHasErrors(['extras' => 'The extra "'.$extra->name.'" is not available for this reservation.'])
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', ['reservation_id' => $this->reservation->id]);
    }

    // A custom extra multiplies by a guest count from the visitor's search, which a forged request
    // can make negative. Multiplying by it would lower the total, and the checkout's own re-pricing
    // would agree with it: show the extra at one unit's price and reject it at checkout instead.
    public function test_a_custom_extra_never_multiplies_by_a_negative_customer_value()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $entryId = $this->entries->first()->id();
        $extra = ResrvExtra::factory()->custom()->create(); // 10 × adults
        ResrvEntry::whereItemId($entryId)->extras()->attach($extra->id);

        session([BookingSession::SEARCH => [
            'dates' => ['date_start' => $this->date->toISOString(), 'date_end' => $this->date->copy()->addDays(2)->toISOString()],
            'quantity' => 1,
            'rate' => null,
            'customer' => ['adults' => -5],
        ]]);

        $results = Livewire::test(AvailabilityResults::class, ['entry' => $entryId])->assertHasNoErrors();

        Livewire::test(Extras::class, ['entryId' => $entryId, 'data' => $results->get('data')])
            ->call('toggleExtra', $extra->id)
            ->assertSet('enabledExtras.extras.'.$extra->id.'.price', '10.00');

        // The reservation keeps the search's guests as its customer data.
        $reservation = Reservation::factory()->for(Customer::factory()->withGuests(-5))->create([
            'price' => '100.00',
            'payment' => '100.00',
            'item_id' => $entryId,
        ]);

        session(['resrv_reservation' => $reservation->id]);

        // The checkout page's Extras re-prices the selection made next to the results for the reservation.
        $extras = Livewire::test(Extras::class, ['reservation' => $reservation])
            ->assertSet('enabledExtras.extras.'.$extra->id.'.price', '10.00');

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', $extras->get('enabledExtras.extras')->all())
            ->call('handleFirstStep')
            ->assertHasErrors(['extras' => 'The extra "'.$extra->name.'" is not available for this reservation.'])
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', ['reservation_id' => $reservation->id]);
    }

    // An extra whose category was unpublished after selection disappears from the list and must be
    // rejected at checkout exactly like an unpublished extra.
    public function test_it_rejects_a_selected_extra_whose_category_was_unpublished_after_selection()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $category = ExtraCategory::factory()->create();
        $extra = $this->extras->first();
        ResrvExtra::whereKey($extra->id)->update(['category_id' => $category->id]);

        session(['resrv_reservation' => $this->reservation->id]);

        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]]);

        $category->update(['published' => false]);

        $component->call('handleFirstStep')
            ->assertHasErrors('extras')
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // The checkout and the CP price add-ons through one service, but each words what blocks booking.
    // The customer sees the checkout's strings, which sites have translated, not the CP's.
    public function test_an_add_on_that_cannot_be_booked_shows_the_checkouts_message_not_the_cps()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();
        $option = Option::factory()->notRequired()->has(OptionValue::factory()->fixed(), 'values')
            ->create(['item_id' => $this->entries->first()->id()]);
        $value = $option->values->first();

        session(['resrv_reservation' => $this->reservation->id]);

        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]]);

        ResrvExtra::whereKey($extra->id)->update(['published' => false]);

        $component->call('handleFirstStep')->assertSet('step', 1);
        $this->assertSame([__('The selected extra is not available anymore.')], $component->errors()->get('extras'));

        $component->dispatch('extras-updated', [])
            ->dispatch('options-updated', [$option->id => [
                'id' => $option->id,
                'value' => $value->id,
                'price' => $value->price->format(),
                'optionName' => $option->name,
                'valueName' => $value->name,
            ]]);

        $value->update(['published' => false]);

        $component->call('handleFirstStep')->assertSet('step', 1);
        $this->assertSame([__('The selected option value is not valid.')], $component->errors()->get('options'));
    }

    // The unpublished-category filter used to live only in frontendExtras() (render), while
    // toggleExtra() — a client-callable action — checked the unfiltered list, so a hidden extra
    // could still be selected server-side. Extra::scopeSelectable() now hides it from both.
    public function test_it_does_not_list_or_select_an_extra_in_an_unpublished_category()
    {
        $category = ExtraCategory::factory()->create(['published' => false]);
        $extra = $this->extras->first();
        ResrvExtra::whereKey($extra->id)->update(['category_id' => $category->id]);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $this->assertNull($component->extras->firstWhere('id', $extra->id));
        $this->assertCount(0, $component->frontendExtras);

        $component->call('toggleExtra', $extra->id)
            ->assertHasNoErrors()
            ->assertNotDispatched('extras-updated');
    }

    // An extra in a published category stays listed and selectable (the NOT EXISTS predicate must
    // only bite on a live, unpublished category).
    public function test_it_lists_and_selects_an_extra_in_a_published_category()
    {
        $category = ExtraCategory::factory()->create();
        $extra = $this->extras->first();
        ResrvExtra::whereKey($extra->id)->update(['category_id' => $category->id]);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $this->assertNotNull($component->extras->firstWhere('id', $extra->id));
        $this->assertCount(1, $component->frontendExtras);

        $component->call('toggleExtra', $extra->id)
            ->assertDispatched('extras-updated');
    }

    // A required extra in an unpublished category can't be selected either, so the required-extras
    // gate (Extra::scopeEntriesWithConditions) must skip it instead of blocking checkout forever.
    public function test_it_does_not_require_an_extra_in_an_unpublished_category()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $category = ExtraCategory::factory()->create(['published' => false]);
        $extra = $this->extras->first();

        ExtraCondition::factory()->requiredAlways()->create([
            'extra_id' => $extra->id,
        ]);

        ResrvExtra::whereKey($extra->id)->update(['category_id' => $category->id]);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);
    }

    // A soft-deleted extra likewise can't be selected; the gate must skip it instead of blocking.
    public function test_it_does_not_require_a_soft_deleted_extra()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        ExtraCondition::factory()->requiredAlways()->create([
            'extra_id' => $extra->id,
        ]);

        ResrvExtra::destroy($extra->id);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);
    }

    // Negative quantity must be rejected server-side (would undercharge); errors surface under enabledExtras.extras.*.
    public function test_it_rejects_a_negative_extra_quantity()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => -1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasErrors(['enabledExtras.extras.'.$extra->id.'.quantity'])
            ->assertSet('step', 1);

        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $this->reservation->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    public function test_it_rejects_a_zero_extra_quantity()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 0,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasErrors(['enabledExtras.extras.'.$extra->id.'.quantity'])
            ->assertSet('step', 1);
    }

    public function test_it_rejects_an_extra_quantity_above_the_maximum()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        // Factory default maximum is 3.
        $extra = $this->extras->first();
        $this->assertSame(3, $extra->maximum);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 4,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasErrors(['enabledExtras.extras.'.$extra->id.'.quantity'])
            ->assertSet('step', 1);
    }

    // Payload price is per-unit; the component multiplies by quantity for the backend drift check.
    public function test_it_accepts_an_extra_quantity_within_the_maximum()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 3,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['enabledExtras.extras.'.$extra->id.'.quantity'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 3,
        ]);
    }

    // A dynamic-pricing minimum clamps the unit price (priceForDates: max(25, 100) = 100) and the
    // line (calculatePrice: max(25 × 3, 100) = 100) separately. Validation charges the line, so the
    // checkout must show and submit 100 for the three units — 100 × 3 drifted on every attempt.
    public function test_a_clamped_extra_with_a_quantity_shows_and_charges_the_clamped_line()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->attachFixedExtraWithDynamicPricing('minimum', '100');

        $extras = Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 3);

        $this->assertEquals('100.00', $extras->extras->firstWhere('id', $extra->id)->price->format());

        session(['resrv_reservation' => $this->reservation->id]);

        $checkout = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', $extras->instance()->enabledExtras->extras->all())
            ->assertSee('200.00')
            ->assertDontSee('400.00')
            ->assertDontSee('€ 300');

        // The extra's own line in the sidebar: the first amount after its "(x3)".
        $this->assertMatchesRegularExpression('/\(x3\)[^€]*€ 100\.00/', $checkout->html());

        $checkout->call('handleFirstStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertEquals('200.00', $this->reservation->fresh()->total->format());

        // Snapshotted like the CP does: the listed unit price and the charged line.
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 3,
            'price' => '100.00',
            'total' => '100.00',
        ]);
        $this->assertSame('100.00', $this->reservation->fresh()->extras()->first()->priceFromPivot());
    }

    // The same selection carried in the session (picked next to the results, so priced per unit
    // only) when the extras step is disabled: the checkout re-prices it and must charge the line.
    public function test_a_clamped_extra_carried_in_the_session_is_charged_its_line_when_the_extras_step_is_disabled()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->attachFixedExtraWithDynamicPricing('minimum', '100');

        session([
            'resrv_reservation' => $this->reservation->id,
            'resrv-extras' => ['extras' => collect([$extra->id => [
                'id' => $extra->id,
                'price' => '100.00',
                'name' => $extra->name,
                'quantity' => 3,
            ]])],
        ]);

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertEquals('200.00', $this->reservation->fresh()->total->format());
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 3,
            'price' => '100.00',
            'total' => '100.00',
        ]);
    }

    // Picked next to the results, before a reservation exists, the selection carries the clamped
    // line too, so the results total agrees with what the checkout will charge.
    public function test_a_clamped_extra_with_a_quantity_shows_the_clamped_line_next_to_the_results()
    {
        $extra = $this->attachFixedExtraWithDynamicPricing('minimum', '100');

        $results = Livewire::test(AvailabilityResults::class, ['entry' => $this->entries->first()->id()])
            ->dispatch('availability-search-updated', [
                'dates' => [
                    'date_start' => $this->date->toISOString(),
                    'date_end' => $this->date->copy()->addDays(2)->toISOString(),
                ],
                'quantity' => 1,
                'rate' => null,
            ])
            ->assertHasNoErrors();

        $extras = Livewire::test(Extras::class, ['entryId' => $this->entries->first()->id(), 'data' => $results->get('data')])
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 3);

        // 100 for the two nights and 100 for the three units, not 100 × 3.
        $results->dispatch('extras-updated', $extras->get('enabledExtras.extras')->all())
            ->assertSee('200.00')
            ->assertDontSee('400.00');
    }

    // Back to one unit, the line is the unit price again: a maximum binds the 3-unit line (60, not
    // 75) but not the single unit (25), so a total kept from the larger quantity would overcharge.
    public function test_lowering_a_clamped_extra_back_to_one_unit_charges_the_unit_price()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->attachFixedExtraWithDynamicPricing('maximum', '60');

        $extras = Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 3)
            ->call('updateExtraQuantity', $extra->id, 1);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', $extras->instance()->enabledExtras->extras->all())
            ->call('handleFirstStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertEquals('125.00', $this->reservation->fresh()->total->format());
    }

    // The pivot records what each line cost, so it is written from the server's prices: a payload
    // whose lines still add up to the right total cannot store its own price or total there.
    public function test_the_extras_pivot_records_the_server_prices_not_the_client_payload()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $first = $this->extras->first();
        $second = ResrvExtra::factory()->create(['id' => 2, 'slug' => 'second-extra', 'name' => 'Second extra']);
        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->attach($second->id);

        session(['resrv_reservation' => $this->reservation->id]);

        // Both extras cost 9.30 on this reservation; the payload moves the whole 18.60 onto one line.
        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [
                $first->id => ['id' => $first->id, 'quantity' => 1, 'price' => '-999.00', 'total' => '18.60', 'name' => $first->name],
                $second->id => ['id' => $second->id, 'quantity' => 1, 'price' => '123456.00', 'total' => '0', 'name' => $second->name],
            ])
            ->call('handleFirstStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertEquals('118.60', $this->reservation->fresh()->total->format());

        foreach ([$first->id, $second->id] as $id) {
            $this->assertDatabaseHas('resrv_reservation_extra', [
                'reservation_id' => $this->reservation->id,
                'extra_id' => $id,
                'price' => '9.30',
                'total' => '9.30',
            ]);
        }
    }

    private function attachFixedExtraWithDynamicPricing(string $operation, string $amount): ResrvExtra
    {
        // Fixed 25; the dynamic pricing applies to the 2-night reservation (duration >= 2).
        $extra = ResrvExtra::factory()->fixed()->create();
        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->attach($extra->id);

        $dynamic = DynamicPricing::factory()->extra()->create([
            'amount_type' => 'fixed',
            'amount_operation' => $operation,
            'amount' => $amount,
        ]);
        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $dynamic->id,
            'dynamic_pricing_assignment_id' => $extra->id,
            'dynamic_pricing_assignment_type' => 'Reach\StatamicResrv\Models\Extra',
        ]);
        Cache::flush();

        return $extra;
    }

    // allow_multiple false caps the extra at one unit, as the CP does (it carries no maximum, so
    // the maximum check alone accepts any quantity). The client-callable action must ignore it...
    public function test_update_extra_quantity_ignores_a_quantity_above_one_for_an_extra_that_does_not_allow_multiple()
    {
        $extra = $this->extras->first();
        ResrvExtra::whereKey($extra->id)->update(['allow_multiple' => false, 'maximum' => null]);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation])
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 2);

        $this->assertSame(1, $component->instance()->getExtraQuantity($extra->id));
    }

    // ...and the checkout must refuse such a payload instead of booking it.
    public function test_it_rejects_a_quantity_above_one_for_an_extra_that_does_not_allow_multiple()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $extra = $this->extras->first();
        ResrvExtra::whereKey($extra->id)->update(['allow_multiple' => false, 'maximum' => null]);

        session(['resrv_reservation' => $this->reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 2,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasErrors(['enabledExtras.extras.'.$extra->id.'.quantity'])
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);
    }

    // Test that it handles extras that are required when a specific other extra is selected
    public function test_it_handles_extra_that_is_required_when_another_is_selected()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $item = $this->entries->first();

        $extra = $this->extras->first();
        $extra2 = ResrvExtra::factory()->fixed()->create();

        $entry = ResrvEntry::whereItemId($item->id());

        $entry->extras()->attach($extra2->id);

        ExtraCondition::factory()->requiredExtraSelected()->create([
            'extra_id' => $extra2->id,
        ]);

        session(['resrv_reservation' => $this->reservation->id]);

        // Test with only the first extra (should fail because extra2 is required when extra1 is selected)
        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra->id => [
                'id' => $extra->id,
                'quantity' => 1,
                'price' => $extra->price->format(),
                'name' => $extra->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasErrors(['extras']);

        // Test with required extra (should pass)
        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [
                $extra->id => [
                    'id' => $extra->id,
                    'quantity' => 1,
                    'price' => $extra->price->format(),
                    'name' => $extra->name,
                ],
                $extra2->id => [
                    'id' => $extra2->id,
                    'quantity' => 1,
                    'price' => $extra2->price->format(),
                    'name' => $extra2->name,
                ],
            ])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $this->reservation->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra->id,
        ]);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra2->id,
        ]);
    }

    // Test that it handles extras that are required when a specific other extra is selected
    public function test_it_handles_extra_that_is_required_when_another_is_not_selected()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $item = $this->entries->first();

        $extra = $this->extras->first();
        $extra2 = ResrvExtra::factory()->fixed()->create();

        $entry = ResrvEntry::whereItemId($item->id());

        $entry->extras()->attach($extra2->id);

        ExtraCondition::factory()->requiredExtraNotSelected()->create([
            'extra_id' => $extra2->id,
        ]);

        session(['resrv_reservation' => $this->reservation->id]);

        // Test without enabled extras (should fail because extra2 is required when extra1 is NOT selected)
        $component = Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasErrors(['extras']);

        // Test with required extra since extra 1 is not selected (should pass)
        $component = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$extra2->id => [
                'id' => $extra2->id,
                'quantity' => 1,
                'price' => $extra2->price->format(),
                'name' => $extra2->name,
            ]])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['reservation'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservations', [
            'id' => $this->reservation->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $extra2->id,
        ]);
    }

    // Test that it generates extras conditions correctly
    public function test_it_loads_extras_conditions_collection()
    {
        $extra = $this->extras->first();

        ExtraCondition::factory()->hideReservationDates()->create([
            'extra_id' => $extra->id,
        ]);

        ExtraCondition::factory()->requiredReservationDates()->create([
            'extra_id' => $extra->id,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $this->assertTrue($component->extraConditions->get('hide')->contains($extra->id));
        $this->assertTrue($component->extraConditions->get('required')->contains($extra->id));
    }

    // Test that it changes the extra conditions array when an extra is selected
    public function test_it_changes_extras_conditions_on_selected_extra()
    {
        $item = $this->entries->first();

        $extra = $this->extras->first();

        $extra2 = ResrvExtra::factory()->fixed()->create();

        $entry = ResrvEntry::whereItemId($item->id());

        $entry->extras()->attach($extra2->id);

        ExtraCondition::factory()->showExtraSelected()->create([
            'extra_id' => $extra2->id,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        $this->assertTrue($component->extraConditions->get('hide')->contains($extra2->id));

        $component->call('toggleExtra', $extra->id)->assertDispatched('extra-conditions-changed');

        $this->assertFalse($component->extraConditions->get('hide')->contains($extra2->id));
    }

    // Test when an extra becomes required when any extra from a category is selected
    public function test_it_handles_extra_that_is_required_when_category_extra_is_selected()
    {
        $item = $this->entries->first();

        // Create a category
        $extraCategory = ExtraCategory::factory()->create([
            'name' => 'Test Category',
        ]);

        // Create extras in the category
        $categoryExtra = ResrvExtra::factory()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $extraCategory->id,
        ]);

        // Create an extra with conditions
        $conditionalExtra = ResrvExtra::factory()->create([
            'id' => 11,
            'name' => 'Conditional Extra',
        ]);

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($categoryExtra->id);
        $entry->extras()->attach($conditionalExtra->id);

        // Create condition: conditional_extra is required when any extra from category is selected
        ExtraCondition::factory()->create([
            'extra_id' => $conditionalExtra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        // Test with no extras selected
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        // Conditional extra should not be required initially
        $this->assertFalse($component->extraConditions->get('required')->contains($conditionalExtra->id));

        // Now select a category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The conditional extra should now be required
        $this->assertTrue($component->extraConditions->get('required')->contains($conditionalExtra->id));
    }

    // Test when an extra becomes required when no extra from a category is selected
    public function test_it_handles_extra_that_is_required_when_no_category_extra_is_selected()
    {
        $item = $this->entries->first();

        // Create a category
        $extraCategory = ExtraCategory::factory()->create([
            'name' => 'Test Category',
        ]);

        // Create extras in the category
        $categoryExtra = ResrvExtra::factory()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $extraCategory->id,
        ]);

        // Create an extra with conditions
        $conditionalExtra = ResrvExtra::factory()->create([
            'id' => 11,
            'name' => 'Conditional Extra',
        ]);

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($categoryExtra->id);
        $entry->extras()->attach($conditionalExtra->id);

        // Create condition: conditional_extra is required when no extra from category is selected
        ExtraCondition::factory()->create([
            'extra_id' => $conditionalExtra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'no_extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        // Test with no selected extras
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        // Check that conditional extra is in required extras
        $this->assertTrue($component->extraConditions->get('required')->contains($conditionalExtra->id));

        // Now select a category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The conditional extra should no longer be required
        $this->assertFalse($component->extraConditions->get('required')->contains($conditionalExtra->id));
    }

    // The checkout validates the selection as id/quantity rows, not the plain ids the extras step
    // evaluates, so the category conditions must be enforced on that shape too.
    public function test_checkout_requires_an_extra_when_a_category_extra_is_selected()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        [$categoryExtra, $conditionalExtra] = $this->extrasWithCategoryCondition('extra_in_category_selected');

        session(['resrv_reservation' => $this->reservation->id]);

        // Nothing from the category is selected: the conditional extra is not required.
        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);

        // A category extra without the conditional one is refused.
        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$categoryExtra->id => $this->selectedExtra($categoryExtra)])
            ->call('handleFirstStep')
            ->assertHasErrors(['extras'])
            ->assertSet('step', 1);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $categoryExtra->id,
        ]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [
                $categoryExtra->id => $this->selectedExtra($categoryExtra),
                $conditionalExtra->id => $this->selectedExtra($conditionalExtra),
            ])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $categoryExtra->id,
        ]);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $conditionalExtra->id,
        ]);
    }

    public function test_checkout_requires_an_extra_unless_a_category_extra_is_selected()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        [$categoryExtra, $conditionalExtra] = $this->extrasWithCategoryCondition('no_extra_in_category_selected');

        session(['resrv_reservation' => $this->reservation->id]);

        // Nothing from the category is selected, so the conditional extra is required.
        Livewire::test(Checkout::class)
            ->call('handleFirstStep')
            ->assertHasErrors(['extras'])
            ->assertSet('step', 1);

        // An extra outside the category does not lift the requirement.
        $otherExtra = $this->extras->first();

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$otherExtra->id => $this->selectedExtra($otherExtra)])
            ->call('handleFirstStep')
            ->assertHasErrors(['extras'])
            ->assertSet('step', 1);

        // An extra from the category does.
        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$categoryExtra->id => $this->selectedExtra($categoryExtra)])
            ->call('handleFirstStep')
            ->assertHasNoErrors(['extras'])
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $categoryExtra->id,
        ]);

        $this->assertDatabaseMissing('resrv_reservation_extra', [
            'reservation_id' => $this->reservation->id,
            'extra_id' => $conditionalExtra->id,
        ]);
    }

    /**
     * An extra in a category and one made required by a condition on that category, both attached
     * to the reservation's entry.
     *
     * @return array{0: ResrvExtra, 1: ResrvExtra}
     */
    private function extrasWithCategoryCondition(string $type): array
    {
        $category = ExtraCategory::factory()->create(['name' => 'Test Category']);

        // Fixed prices, so a selected row's price is the extra's own and the totals check passes.
        $categoryExtra = ResrvExtra::factory()->fixed()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $category->id,
        ]);

        $conditionalExtra = ResrvExtra::factory()->fixed()->create([
            'id' => 11,
            'name' => 'Conditional Extra',
        ]);

        ResrvEntry::whereItemId($this->entries->first()->id())->extras()->attach([$categoryExtra->id, $conditionalExtra->id]);

        ExtraCondition::factory()->create([
            'extra_id' => $conditionalExtra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => $type,
                'value' => $category->id,
            ]],
        ]);

        return [$categoryExtra, $conditionalExtra];
    }

    private function selectedExtra(ResrvExtra $extra): array
    {
        return [
            'id' => $extra->id,
            'quantity' => 1,
            'price' => $extra->price->format(),
            'name' => $extra->name,
        ];
    }

    // Test that an extra can be hidden when an extra from a category is selected
    public function test_it_handles_hidden_extra_when_category_extra_is_selected()
    {
        $item = $this->entries->first();

        // Create a category
        $extraCategory = ExtraCategory::factory()->create([
            'name' => 'Test Category',
        ]);

        // Create extras in the category
        $categoryExtra = ResrvExtra::factory()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $extraCategory->id,
        ]);

        // Create an extra that will be hidden
        $hiddenExtra = ResrvExtra::factory()->create([
            'id' => 11,
            'name' => 'Hidden Extra',
        ]);

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($categoryExtra->id);
        $entry->extras()->attach($hiddenExtra->id);

        // Create condition: hidden_extra is hidden when any extra from category is selected
        ExtraCondition::factory()->create([
            'extra_id' => $hiddenExtra->id,
            'conditions' => [[
                'operation' => 'hidden',
                'type' => 'extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        // Test with no extras selected
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        // Hidden extra should not be in hidden extras initially
        $this->assertFalse($component->extraConditions->get('hide')->contains($hiddenExtra->id));

        // Now select a category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The hidden extra should now be hidden
        $this->assertTrue($component->extraConditions->get('hide')->contains($hiddenExtra->id));
    }

    // Test that an extra is shown when an extra from a category is selected
    public function test_it_handles_extra_that_is_shown_when_category_extra_is_selected()
    {
        $item = $this->entries->first();

        // Create a category
        $extraCategory = ExtraCategory::factory()->create([
            'name' => 'Test Category',
        ]);

        // Create extras in the category
        $categoryExtra = ResrvExtra::factory()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $extraCategory->id,
        ]);

        // Create an extra that will be shown conditionally
        $conditionalExtra = ResrvExtra::factory()->create([
            'id' => 11,
            'name' => 'Conditional Extra',
        ]);

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($categoryExtra->id);
        $entry->extras()->attach($conditionalExtra->id);

        // Create condition: conditional_extra is shown when any extra from category is selected
        ExtraCondition::factory()->create([
            'extra_id' => $conditionalExtra->id,
            'conditions' => [[
                'operation' => 'show',
                'type' => 'extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        // Test with no extras selected
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        // Conditional extra should be hidden initially
        $this->assertTrue($component->extraConditions->get('hide')->contains($conditionalExtra->id));

        // Now select a category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The conditional extra should now be shown (no longer in hidden extras)
        $this->assertFalse($component->extraConditions->get('hide')->contains($conditionalExtra->id));
    }

    // Test that an extra can be hidden when NO extra from a category is selected
    public function test_it_handles_hidden_extra_when_no_category_extra_is_selected()
    {
        $item = $this->entries->first();

        // Create a category
        $extraCategory = ExtraCategory::factory()->create([
            'name' => 'Test Category',
        ]);

        // Create extras in the category
        $categoryExtra = ResrvExtra::factory()->create([
            'id' => 10,
            'name' => 'Category Extra',
            'category_id' => $extraCategory->id,
        ]);

        // Create an extra that will be conditionally hidden
        $conditionalExtra = ResrvExtra::factory()->create([
            'id' => 11,
            'name' => 'Conditional Extra',
        ]);

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($categoryExtra->id);
        $entry->extras()->attach($conditionalExtra->id);

        // Create condition: conditional_extra is hidden when NO extra from category is selected
        ExtraCondition::factory()->create([
            'extra_id' => $conditionalExtra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'no_extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        // Test with no extras selected
        $component = Livewire::test(Extras::class, ['reservation' => $this->reservation]);

        // Conditional extra should be required initially when no category extra is selected
        $this->assertTrue($component->extraConditions->get('required')->contains($conditionalExtra->id));

        // Now select a category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The conditional extra should no longer be required
        $this->assertFalse($component->extraConditions->get('required')->contains($conditionalExtra->id));

        // Now unselect the category extra
        $component->call('toggleExtra', $categoryExtra->id);

        // The conditional extra should be required again
        $this->assertTrue($component->extraConditions->get('required')->contains($conditionalExtra->id));
    }

    public function test_parent_extra_charges_sum_per_child_dates()
    {
        $item = $this->entries->first();

        // Per-day extra at 4.65/day (default factory)
        $extra = $this->extras->first();

        // Parent spanning day 0 - day 5 (5 days), but children are non-contiguous
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: 2 days, qty 1
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: 1 day, qty 1
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(4)->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Attach extra (qty 1) to the reservation
        $reservation->extras()->sync([$extra->id => ['quantity' => 1, 'price' => '0']]);

        // Per-child calculation:
        // Child 1: 4.65 * 1 qty * 2 days = 9.30
        // Child 2: 4.65 * 1 qty * 1 day  = 4.65
        // Total: 13.95
        // NOT: 4.65 * 2 qty * 5 days = 46.50 (parent collapsed dates)
        $this->assertEquals('13.95', $reservation->extraCharges()->format());
    }

    public function test_parent_extra_charges_handles_soft_deleted_extras()
    {
        $item = $this->entries->first();

        // Per-day extra at 4.65/day (default factory)
        $extra = $this->extras->first();

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
            'price' => '100.00',
            'payment' => '100.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        $reservation->extras()->sync([$extra->id => ['quantity' => 1, 'price' => '0']]);

        // Soft-delete the extra after the reservation is created — historical
        // reservations must still be priceable.
        $extra->delete();

        // Should not throw — Extra::withTrashed() finds the deleted extra.
        // 4.65/day * 1 qty * 2 days = 9.30
        $this->assertEquals('9.30', $reservation->extraCharges()->format());
    }

    public function test_parent_extra_charges_with_fixed_type()
    {
        $item = $this->entries->first();

        $extra = ResrvExtra::factory()->fixed()->create();

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($extra->id);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 3,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 2,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(4)->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 1,
        ]);

        $reservation->extras()->sync([$extra->id => ['quantity' => 1, 'price' => '0']]);

        // Fixed extra at 25.00, qty 1 selected:
        // Child 1: 25 * 1 * qty_mult(2) = 50
        // Child 2: 25 * 1 * qty_mult(1) = 25
        // Total: 75
        // NOT: 25 * 1 * qty_mult(3) = 75 (coincidentally same for fixed, but via correct path)
        $this->assertEquals('75.00', $reservation->extraCharges()->format());
    }

    public function test_coupon_valid_for_child_dates_applies_to_parent()
    {
        $item = $this->entries->first();

        // Parent spans day 0 - day 10, but children are non-contiguous
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: day 0 - day 2
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: day 8 - day 10
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(8)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Coupon valid only for days 0-3 (covers child 1)
        $coupon = DynamicPricing::factory()->withCoupon()->create([
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(3)->toIso8601String(),
            'date_include' => 'all',
        ]);

        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $coupon->id,
            'dynamic_pricing_assignment_id' => $item->id(),
            'dynamic_pricing_assignment_type' => 'Reach\StatamicResrv\Models\Availability',
        ]);

        Cache::flush();
        session(['resrv_coupon' => '20OFF']);

        // Should succeed: child 1 (day 0-2) is within coupon range (day 0-3)
        $result = DynamicPricing::searchForCoupon('20OFF', $reservation->id);
        $this->assertNotNull($result);
    }

    public function test_coupon_outside_all_child_dates_is_rejected()
    {
        $item = $this->entries->first();

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: day 0 - day 2
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: day 8 - day 10
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(8)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Coupon valid only for days 4-6 (gap between children — no child covers this)
        $coupon = DynamicPricing::factory()->withCoupon()->create([
            'date_start' => today()->addDays(4)->toIso8601String(),
            'date_end' => today()->addDays(6)->toIso8601String(),
            'date_include' => 'all',
        ]);

        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $coupon->id,
            'dynamic_pricing_assignment_id' => $item->id(),
            'dynamic_pricing_assignment_type' => 'Reach\StatamicResrv\Models\Availability',
        ]);

        Cache::flush();
        session(['resrv_coupon' => '20OFF']);

        $this->expectException(CouponNotFoundException::class);
        DynamicPricing::searchForCoupon('20OFF', $reservation->id);
    }

    public function test_coupon_removal_does_not_crash_when_pivot_row_missing()
    {
        $item = $this->entries->first();

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(8)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        $coupon = DynamicPricing::factory()->withCoupon()->create([
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(3)->toIso8601String(),
            'date_include' => 'all',
        ]);

        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $coupon->id,
            'dynamic_pricing_assignment_id' => $item->id(),
            'dynamic_pricing_assignment_type' => 'Reach\StatamicResrv\Models\Availability',
        ]);

        Cache::flush();
        session(['resrv_coupon' => '20OFF']);

        // Coupon is NOT in the pivot table — removal should not crash
        CouponUpdated::dispatch($reservation, '20OFF', true);

        $this->assertDatabaseMissing('resrv_reservation_dynamic_pricing', [
            'reservation_id' => $reservation->id,
        ]);
    }

    public function test_dynamic_pricing_attached_per_child_for_parent_reservation()
    {
        $item = $this->makeStatamicItemWithAvailability(
            available: 2,
            price: 50,
            customAvailability: [
                'dates' => collect(range(0, 11))->map(fn ($i) => today()->addDays($i))->all(),
            ],
        );

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(8)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Coupon valid only for days 0-3 (covers child 1 but not parent envelope 0-10)
        $coupon = DynamicPricing::factory()->withCoupon()->create([
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(3)->toIso8601String(),
            'date_include' => 'all',
        ]);

        DB::table('resrv_dynamic_pricing_assignments')->insert([
            'dynamic_pricing_id' => $coupon->id,
            'dynamic_pricing_assignment_id' => $item->id(),
            'dynamic_pricing_assignment_type' => 'Reach\StatamicResrv\Models\Availability',
        ]);

        Cache::flush();
        session(['resrv_coupon' => '20OFF']);

        // Per-child evaluation should find the coupon via child 1's dates
        ReservationCreated::dispatch($reservation, new ReservationData(coupon: '20OFF'));

        $this->assertDatabaseHas('resrv_reservation_dynamic_pricing', [
            'reservation_id' => $reservation->id,
            'dynamic_pricing_id' => $coupon->id,
        ]);
    }

    public function test_parent_extra_duration_condition_does_not_use_envelope()
    {
        $item = $this->entries->first();

        $extra = $this->extras->first();

        // Condition: required when duration >= 7 days
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'reservation_duration',
                'comparison' => '>=',
                'value' => '7',
            ]],
        ]);

        // Parent envelope spans 20 days, but each child is only 2 days
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(20)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(18)->toIso8601String(),
            'date_end' => today()->addDays(20)->toIso8601String(),
            'quantity' => 1,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $reservation]);

        // Neither child is >= 7 days, so the extra should NOT be required
        $this->assertFalse($component->extraConditions->get('required')->contains($extra->id));
    }

    public function test_parent_extra_required_when_any_child_matches_duration()
    {
        $item = $this->entries->first();

        $extra = $this->extras->first();

        // Condition: required when duration >= 3 days
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'reservation_duration',
                'comparison' => '>=',
                'value' => '3',
            ]],
        ]);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: 4 days (matches >= 3)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(4)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: 1 day (does not match >= 3)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(9)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $reservation]);

        // Child 1 matches, so the extra should be required
        $this->assertTrue($component->extraConditions->get('required')->contains($extra->id));
    }

    public function test_parent_extra_hidden_only_when_all_children_match()
    {
        $item = $this->entries->first();

        $extra = $this->extras->first();

        // Condition: hidden when dates in range (covers only child 1's dates)
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'hidden',
                'type' => 'reservation_dates',
                'date_start' => today()->toIso8601String(),
                'date_end' => today()->addDays(5)->toIso8601String(),
            ]],
        ]);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(20)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: day 0-2 (within hide range day 0-5)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: day 18-20 (outside hide range)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(18)->toIso8601String(),
            'date_end' => today()->addDays(20)->toIso8601String(),
            'quantity' => 1,
        ]);

        $component = Livewire::test(Extras::class, ['reservation' => $reservation]);

        // Child 2 is outside the hide range, so the extra should NOT be hidden
        $this->assertFalse($component->extraConditions->get('hide')->contains($extra->id));
    }

    public function test_parent_validates_required_extras_per_child_not_envelope()
    {
        // Create entry with 20 days of availability to cover all child dates
        $item = $this->makeStatamicItemWithAvailability(
            available: 2,
            price: 50,
            customAvailability: [
                'dates' => collect(range(0, 19))->map(fn ($i) => today()->addDays($i))->all(),
            ],
        );

        $extra = $this->extras->first();
        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($extra->id);

        // Condition: required when duration >= 7
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'reservation_duration',
                'comparison' => '>=',
                'value' => '7',
            ]],
        ]);

        // Parent envelope is 10 days, but each child is only 2 days
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(8)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        $data = [
            'date_start' => $reservation->date_start,
            'date_end' => $reservation->date_end,
            'quantity' => $reservation->quantity,
            'rate_id' => $reservation->rate_id,
            'payment' => $reservation->payment,
            'price' => $reservation->price,
            'total' => $reservation->price,
            'extras' => collect(),
            'options' => collect(),
            'customer' => collect(),
        ];

        // Neither child is >= 7 days, so validation should pass without the extra
        $result = $reservation->validateReservation($data, $item->id(), checkOptions: false);
        $this->assertTrue($result);
    }

    public function test_parent_validation_requires_extra_when_any_child_triggers()
    {
        $item = $this->makeStatamicItemWithAvailability(
            available: 2,
            price: 50,
            customAvailability: [
                'dates' => collect(range(0, 19))->map(fn ($i) => today()->addDays($i))->all(),
            ],
        );

        $extra = $this->extras->first();
        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($extra->id);

        // Condition: required when duration >= 3
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'reservation_duration',
                'comparison' => '>=',
                'value' => '3',
            ]],
        ]);

        // Child 1: 4 days @ 50/day = 200, Child 2: 1 day @ 50/day = 50, Total = 250
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '250.00',
            'payment' => '250.00',
        ]);

        // Child 1: 4 days (triggers >= 3)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(4)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: 1 day (does not trigger)
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(9)->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 1,
        ]);

        $data = [
            'date_start' => $reservation->date_start,
            'date_end' => $reservation->date_end,
            'quantity' => $reservation->quantity,
            'rate_id' => $reservation->rate_id,
            'payment' => $reservation->payment,
            'price' => $reservation->price,
            'total' => $reservation->price,
            'extras' => collect(),
            'options' => collect(),
            'customer' => collect(),
        ];

        // Child 1 triggers it — validation should fail without the extra
        $this->expectException(ExtrasException::class);
        $reservation->validateReservation($data, $item->id(), checkOptions: false);
    }

    public function test_parent_custom_extra_uses_customer_data_not_session()
    {
        $item = $this->entries->first();

        $customer = Customer::factory()->withGuests(3)->create();

        $extra = ResrvExtra::factory()->custom()->create();

        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($extra->id);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(4)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
            'customer_id' => $customer->id,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(2)->toIso8601String(),
            'date_end' => today()->addDays(4)->toIso8601String(),
            'quantity' => 1,
        ]);

        $reservation->extras()->sync([$extra->id => ['quantity' => 1, 'price' => '0']]);

        // Custom extra with price=10, customer guests=3
        // Per child: 10 * 3 = 30, two children → 60
        // NOT: 10 * 1 (session fallback) * 2 = 20
        $charges = $reservation->extraCharges();
        $this->assertEquals('60.00', $charges->format());
    }

    // The same for a single stay: the multiplier is the reservation's customer data, which the checkout
    // charged, not what a later search left in the session.
    public function test_custom_extra_uses_customer_data_not_session()
    {
        $reservation = Reservation::factory()->for(Customer::factory()->withGuests(3))->create([
            'item_id' => $this->entries->first()->id(),
        ]);

        $extra = ResrvExtra::factory()->custom()->create();
        ResrvEntry::whereItemId($this->entries->first()->id)->extras()->attach($extra->id);
        $reservation->extras()->sync([$extra->id => ['quantity' => 1, 'price' => '30.00']]);

        session(['resrv-search' => (object) ['customer' => ['adults' => 5]]]);

        // 10 × 3 adults, not 10 × the session's 5.
        $this->assertEquals('30.00', $reservation->extraCharges()->format());
    }

    // A selected quantity above one makes the Extras component price the line itself. For a parent
    // booking it must use what validation charges: each child's stay with the customer's guests.
    public function test_parent_checkout_charges_a_custom_extra_quantity_by_the_customers_guests()
    {
        $this->travelTo(today()->setHour(12));
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $item = $this->makeStatamicItemWithAvailability(
            available: 2,
            price: 50,
            customAvailability: ['dates' => collect(range(0, 6))->map(fn ($i) => today()->addDays($i))->all()],
        );

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
            'customer_id' => Customer::factory()->withGuests(3)->create()->id,
        ]);

        foreach ([[0, 2], [3, 5]] as [$start, $end]) {
            ChildReservation::factory()->create([
                'reservation_id' => $reservation->id,
                'date_start' => today()->addDays($start)->toIso8601String(),
                'date_end' => today()->addDays($end)->toIso8601String(),
                'quantity' => 1,
            ]);
        }

        $extra = ResrvExtra::factory()->custom()->create();
        ResrvEntry::whereItemId($item->id())->extras()->attach($extra->id);

        $extras = Livewire::test(Extras::class, ['reservation' => $reservation->fresh()])
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 2);

        session(['resrv_reservation' => $reservation->id]);

        Livewire::test(Checkout::class)
            ->dispatch('extras-updated', $extras->instance()->enabledExtras->extras->all())
            ->call('handleFirstStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        // 10 per adult × 3 adults × 2 units, for each of the two children; 200 for the stays.
        $this->assertEquals('320.00', $reservation->fresh()->total->format());
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 2,
            'total' => '120.00',
        ]);
    }

    public function test_category_membership_lookup_is_memoized_across_children()
    {
        $item = $this->entries->first();

        $extraCategory = ExtraCategory::factory()->create(['name' => 'Test Category']);
        ResrvExtra::factory()->create(['id' => 20, 'category_id' => $extraCategory->id]);

        // The entry's extra carries a category-membership condition, evaluated once per child.
        ExtraCondition::factory()->create([
            'extra_id' => $this->extras->first()->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'no_extra_in_category_selected',
                'value' => $extraCategory->id,
            ]],
        ]);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 3,
            'price' => '300.00',
            'payment' => '300.00',
        ]);

        foreach ([[0, 2], [4, 6], [8, 10]] as [$start, $end]) {
            ChildReservation::factory()->create([
                'reservation_id' => $reservation->id,
                'date_start' => today()->addDays($start)->toIso8601String(),
                'date_end' => today()->addDays($end)->toIso8601String(),
                'quantity' => 1,
            ]);
        }

        DB::enableQueryLog();

        Livewire::test(Extras::class, ['reservation' => $reservation]);

        // Three children, but the published-extras-per-category lookup must run once, not per child.
        // Match its own where clause: the selectable-list query also references category_id (the
        // unpublished-category NOT EXISTS subquery) and must not count here.
        $categoryQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => str_contains($query['query'], 'where "category_id" = ?'));

        $this->assertCount(1, $categoryQueries);
    }

    public function test_parent_perday_option_does_not_compound_across_children()
    {
        $item = $this->entries->first();

        // Default OptionValueFactory: perday at 22.75/day. Quantity stays at 1 so
        // OptionValue::calculatePrice() exercises the bare ->price->multiply($duration) path.
        $option = Option::factory()->create(['item_id' => $item->id()]);
        $value = OptionValue::factory()->create(['option_id' => $option->id]);

        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 2,
            'price' => '200.00',
            'payment' => '200.00',
        ]);

        // Child 1: 2 days
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
        ]);

        // Child 2: 1 day
        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(4)->toIso8601String(),
            'date_end' => today()->addDays(5)->toIso8601String(),
            'quantity' => 1,
        ]);

        $reservation->options()->attach($option->id, ['value' => $value->id]);

        // Expected: 22.75 * 2 + 22.75 * 1 = 68.25
        // Compounded bug (option/value re-used across children): 22.75 * 2 then 45.50 * 1 = 91.00
        $this->assertEquals('68.25', $reservation->extraCharges()->format());
    }

    public function test_extra_charges_prices_a_soft_deleted_option_value()
    {
        $item = $this->entries->first();

        // Default OptionValueFactory: perday at 22.75/day.
        $option = Option::factory()->create(['item_id' => $item->id()]);
        $value = OptionValue::factory()->create(['option_id' => $option->id]);

        $reservation = Reservation::factory()->create([
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
            'price' => '100.00',
            'payment' => '100.00',
        ]);

        $reservation->options()->attach($option->id, ['value' => $value->id]);

        // Baseline with the value live: 22.75/day * 2 days = 45.50.
        $this->assertEquals('45.50', $reservation->extraCharges()->format());

        // Soft-delete the value after the reservation is created — historical reservations
        // must still be priceable (mirrors the soft-deleted Extra path).
        $value->delete();

        // Should not throw, and must price using the trashed value.
        $this->assertEquals('45.50', $reservation->extraCharges()->format());
    }

    public function test_extra_charges_rejects_an_option_value_that_does_not_exist()
    {
        $item = $this->entries->first();

        $option = Option::factory()->create(['item_id' => $item->id()]);

        $reservation = Reservation::factory()->create([
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(2)->toIso8601String(),
            'quantity' => 1,
            'price' => '100.00',
            'payment' => '100.00',
        ]);

        // A value id that never belonged to this option (e.g. a tampered payload) must fail
        // rather than silently price as free, even with withTrashed().
        $reservation->options()->attach($option->id, ['value' => 99999]);

        $this->expectException(OptionsException::class);

        $reservation->extraCharges();
    }

    public function test_parent_required_extras_error_uses_real_extra_ids()
    {
        $item = $this->makeStatamicItemWithAvailability(
            available: 2,
            price: 50,
            customAvailability: [
                'dates' => collect(range(0, 19))->map(fn ($i) => today()->addDays($i))->all(),
            ],
        );

        // Fresh extra with an explicit non-trivial id (ExtraFactory defaults id=1,
        // which would clash with setUp()'s extra). A distinctive id makes the
        // assertion strict: "ID 0" / "ID 1" in the message would only appear if
        // the merge bug renumbered keys positionally.
        $extra = ResrvExtra::factory()->create(['id' => 5]);
        $entry = ResrvEntry::whereItemId($item->id());
        $entry->extras()->attach($extra->id);

        // Required when duration >= 2 — both children below trigger it.
        ExtraCondition::factory()->create([
            'extra_id' => $extra->id,
            'conditions' => [[
                'operation' => 'required',
                'type' => 'reservation_duration',
                'comparison' => '>=',
                'value' => '2',
            ]],
        ]);

        // 3 + 3 days @ 50/day = 300
        $reservation = Reservation::factory()->create([
            'type' => 'parent',
            'item_id' => $item->id(),
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(10)->toIso8601String(),
            'quantity' => 2,
            'price' => '300.00',
            'payment' => '300.00',
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->toIso8601String(),
            'date_end' => today()->addDays(3)->toIso8601String(),
            'quantity' => 1,
        ]);

        ChildReservation::factory()->create([
            'reservation_id' => $reservation->id,
            'date_start' => today()->addDays(5)->toIso8601String(),
            'date_end' => today()->addDays(8)->toIso8601String(),
            'quantity' => 1,
        ]);

        $data = [
            'date_start' => $reservation->date_start,
            'date_end' => $reservation->date_end,
            'quantity' => $reservation->quantity,
            'rate_id' => $reservation->rate_id,
            'payment' => $reservation->payment,
            'price' => $reservation->price,
            'total' => $reservation->price,
            'extras' => collect(),
            'options' => collect(),
            'customer' => collect(),
        ];

        try {
            $reservation->validateReservation($data, $item->id(), checkOptions: false);
            $this->fail('Expected ExtrasException for missing required extra.');
        } catch (ExtrasException $e) {
            $message = $e->getMessage();

            // The real extra id (e.g. "ID 2") must appear; the buggy merge() path
            // would emit "ID 0" / "ID 1" instead (positional indices after array_merge
            // renumbered the integer keys).
            $this->assertStringContainsString('ID '.$extra->id.' ', $message);
            $this->assertEquals(
                1,
                substr_count($message, 'ID '),
                'Expected exactly one extra-id segment after dedup, got: '.$message,
            );
        }
    }
}
