<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Livewire\Livewire;
use Reach\StatamicResrv\Enums\AddonBlocker;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Livewire\AvailabilityRateResults;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Models\ChildReservation;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\ExtraCondition;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\AddonQuote;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesCruises;
use Reach\StatamicResrv\Tests\TestCase;

/**
 * An extra limited to some rates, such as snorkel gear offered only on the full-day cruise. The
 * condition decides where the extra is listed, and the server refuses it where it's hidden.
 */
class ExtraRateConditionTest extends TestCase
{
    use CreatesCruises;

    protected Extra $extra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->createCruiseFleet();
        $this->createCheckoutEntry();

        // 4.65 a day: 4.65 for a one-day cruise.
        $this->extra = Extra::factory()->create(['name' => 'Snorkel gear']);
        foreach ($this->boats as $boat) {
            ResrvEntry::whereItemId($boat->id())->extras()->attach($this->extra->id);
        }
    }

    protected function condition(string $operation, array $cruises): void
    {
        ExtraCondition::create([
            'extra_id' => $this->extra->id,
            'conditions' => [[
                'operation' => $operation,
                'type' => 'rate',
                'value' => collect($cruises)->map(fn (string $cruise) => $this->cruises[$cruise]->id)->all(),
            ]],
        ]);
    }

    protected function stay(string $cruise, int $day = 1): array
    {
        return $this->trip($day, $cruise);
    }

    /**
     * The Extras component next to the results of a search for $cruise. A search without a rate
     * of its own books the rate the results resolved, as on a page without a rate selector.
     */
    protected function extrasFor(string $cruise, bool $searchHasRate = true)
    {
        $data = new AvailabilityData(Livewire::new(Extras::class), 'data');
        $data->fill(['dates' => array_intersect_key($this->trip(1), array_flip(['date_start', 'date_end'])), 'quantity' => 1, 'rate' => $searchHasRate ? (string) $this->cruises[$cruise]->id : null]);

        return Livewire::test(Extras::class, [
            'entryId' => $this->boats['aegean']->id(),
            'data' => $data,
            'effectiveRateId' => $this->cruises[$cruise]->id,
        ]);
    }

    /**
     * Book the aegean on $cruise with the extra in the visitor's selection, and open the checkout.
     * The aegean's Extras saved it, as on another cruise's page that offers it: the selection
     * belongs to the boat, so it comes along to this booking.
     */
    protected function bookWithTheExtra(string $cruise, Extra ...$others)
    {
        $this->carry($this->extra, ...$others);
        $this->book($cruise);

        return Livewire::test(Checkout::class, ['enableExtrasStep' => false]);
    }

    /** A selection the aegean's Extras saved on another cruise's page, at that page's price. */
    protected function carry(Extra ...$extras): void
    {
        app(BookingSession::class)->putExtras($this->boats['aegean']->id(), collect($extras)->mapWithKeys(fn (Extra $extra) => [
            $extra->id => ['id' => $extra->id, 'quantity' => 1, 'price' => '1.00', 'name' => $extra->name],
        ]));
    }

    /** The extra ids of the aegean's selection in the session. */
    protected function carried(): array
    {
        return array_keys(app(BookingSession::class)->extras($this->boats['aegean']->id()));
    }

    /** Pick the aegean on the results for $cruise and go to the checkout, which creates the reservation. */
    protected function book(string $cruise): void
    {
        $trip = $this->trip(1);

        Livewire::test(AvailabilityRateResults::class, ['rate' => $this->cruises[$cruise]->id, 'entries' => [$this->boats['aegean']->id()]])
            ->dispatch('availability-search-updated', ['dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']], 'quantity' => 1])
            ->call('selectEntry', $this->boats['aegean']->id())
            ->call('checkout')
            ->assertHasNoErrors();
    }

    /** An extra no condition limits, offered on every cruise. */
    protected function towels(): Extra
    {
        $towels = Extra::factory()->create(['id' => 2, 'name' => 'Towels', 'slug' => 'towels']);
        ResrvEntry::whereItemId($this->boats['aegean']->id())->extras()->attach($towels->id);

        return $towels;
    }

    public function test_an_extra_shown_on_a_rate_is_listed_and_charged_on_it()
    {
        $this->condition('show', ['full-day']);

        foreach ([true, false] as $searchHasRate) {
            $extras = $this->extrasFor('full-day', $searchHasRate);
            $this->assertSame([$this->extra->id], $extras->instance()->extras->pluck('id')->all());
            $this->assertNotContains((int) $this->extra->id, $extras->instance()->hiddenExtras->all());
        }

        $this->bookWithTheExtra('full-day')->assertHasNoErrors()->assertSet('step', 2);

        $reservation = Reservation::sole();
        $this->assertSame([$this->extra->id], $reservation->extras()->pluck('resrv_extras.id')->all());
        $this->assertSame('504.65', $reservation->total->format());
    }

    /**
     * The visitor picked the extra on the full-day cruise, then opened the sunset for the same boat.
     * The sunset doesn't list it, so it can't be unticked there: it's dropped from the selection,
     * which the sunset's totals and the next page then go without. An extra the sunset offers stays.
     */
    public function test_a_carried_extra_a_rate_hides_is_dropped_on_mount()
    {
        $this->condition('show', ['full-day']);
        $towels = $this->towels();
        $this->carry($this->extra, $towels);

        $extras = $this->extrasFor('sunset')
            ->assertDispatched('extras-updated', fn ($name, $params) => array_keys($params[0]) === [(int) $towels->id]);

        $this->assertSame([(int) $towels->id], $extras->instance()->enabledExtras->extras->keys()->all());
        $this->assertSame('4.65', $extras->instance()->enabledExtras->extras->get($towels->id)['price']);
        $this->assertSame([(int) $towels->id], $this->carried());
    }

    public function test_a_carried_extra_a_rate_hides_is_dropped_when_the_results_change_rate()
    {
        $this->condition('show', ['full-day']);
        $towels = $this->towels();
        $this->carry($this->extra, $towels);

        $extras = $this->extrasFor('full-day');
        $this->assertSame([(int) $this->extra->id, (int) $towels->id], $extras->instance()->enabledExtras->extras->keys()->all());

        $trip = $this->trip(1);
        $extras->dispatch('availability-results-updated',
            rateId: $this->cruises['sunset']->id,
            entryId: $this->boats['aegean']->id(),
            search: ['dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']], 'quantity' => 1, 'rate' => (string) $this->cruises['sunset']->id],
        )->assertDispatched('extras-updated', fn ($name, $params) => array_keys($params[0]) === [(int) $towels->id]);

        $this->assertSame([(int) $towels->id], $extras->instance()->enabledExtras->extras->keys()->all());
        $this->assertSame([(int) $towels->id], $this->carried());
    }

    /**
     * A customised results view may not pass the rate it resolved, so the Extras next to a search
     * without a rate mount before they know it. The selection waits for the results to send it.
     */
    public function test_a_carried_extra_is_kept_until_the_results_resolve_the_rate()
    {
        $this->condition('show', ['full-day']);
        $this->carry($this->extra);

        $trip = $this->trip(1);
        $search = ['dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']], 'quantity' => 1, 'rate' => null];
        $data = new AvailabilityData(Livewire::new(Extras::class), 'data');
        $data->fill($search);

        $extras = Livewire::test(Extras::class, ['entryId' => $this->boats['aegean']->id(), 'data' => $data]);
        $this->assertSame([(int) $this->extra->id], $this->carried());

        $extras->dispatch('availability-results-updated', rateId: $this->cruises['full-day']->id, entryId: $this->boats['aegean']->id(), search: $search);
        $this->assertSame('4.65', $extras->instance()->enabledExtras->extras->get($this->extra->id)['price']);
        $this->assertSame([(int) $this->extra->id], $this->carried());

        $extras->dispatch('availability-results-updated', rateId: $this->cruises['sunset']->id, entryId: $this->boats['aegean']->id(), search: $search);
        $this->assertSame([], $this->carried());
    }

    /** A cart line for the cart page, at its price on the aegean. */
    protected function cartLine(string $cruise, int $day = 1): array
    {
        return $this->trip($day, $cruise) + ['price' => $this->cruisePrices[$cruise].'.00', 'rate_label' => $this->cruises[$cruise]->title];
    }

    /** The cart's Extras, which price the selection for the cart's lines. */
    protected function cartExtras()
    {
        return Livewire::test(Extras::class, [
            'entryId' => $this->boats['aegean']->id(),
            'data' => new AvailabilityData(Livewire::new(Extras::class), 'data'),
            'useMultiSelections' => true,
        ]);
    }

    /** A cart of sunsets totals without the carried extra as soon as it loads, with or without its Extras. */
    public function test_the_cart_leaves_out_a_carried_extra_no_line_offers()
    {
        $this->condition('show', ['full-day']);
        $towels = $this->towels();
        $this->carry($this->extra, $towels);
        app(BookingSession::class)->putCart($this->boats['aegean']->id(), [$this->cartLine('sunset')]);

        $cart = Livewire::test(AvailabilityMultiResults::class, ['entry' => $this->boats['aegean']->id()]);

        $this->assertSame([(int) $towels->id], $cart->instance()->enabledExtras->extras->keys()->all());
        $this->assertSame('204.65', $cart->instance()->totalPrice());
    }

    public function test_the_cart_drops_a_carried_extra_when_its_last_line_offering_it_is_removed()
    {
        $this->condition('show', ['full-day']);
        $this->carry($this->extra);
        app(BookingSession::class)->putCart($this->boats['aegean']->id(), [$this->cartLine('full-day'), $this->cartLine('sunset', 2)]);

        $cart = Livewire::test(AvailabilityMultiResults::class, ['entry' => $this->boats['aegean']->id()]);
        $extras = $this->cartExtras();
        $this->assertSame('704.65', $cart->instance()->totalPrice());
        $this->assertSame([(int) $this->extra->id], $this->carried());

        $cart->call('removeSelection', 0);
        $this->assertSame('200.00', $cart->instance()->totalPrice());

        $extras->dispatch('multi-selections-updated')
            ->assertDispatched('extras-updated', fn ($name, $params) => $params[0] === []);
        $this->assertSame([], $this->carried());
    }

    /** The checkout books the sunset without the carried extra, and with the one the sunset offers. */
    public function test_the_checkout_drops_a_carried_extra_the_rate_hides()
    {
        $this->condition('show', ['full-day']);
        $towels = $this->towels();

        $this->bookWithTheExtra('sunset', $towels)->assertHasNoErrors()->assertSet('step', 2);

        $reservation = Reservation::sole();
        $this->assertSame([$towels->id], $reservation->extras()->pluck('resrv_extras.id')->all());
        $this->assertSame('204.65', $reservation->total->format());
        $this->assertSame([(int) $towels->id], $this->carried());
    }

    /** With the extras step on, the checkout's Extras drops it from the selection it shows and sends. */
    public function test_the_checkout_extras_step_drops_a_carried_extra_the_rate_hides()
    {
        $this->condition('show', ['full-day']);
        $towels = $this->towels();
        $this->carry($this->extra, $towels);
        $this->book('sunset');

        Livewire::test(Extras::class, ['reservation' => Reservation::sole()])
            ->assertDispatched('extras-updated', fn ($name, $params) => array_keys($params[0]) === [(int) $towels->id]);

        $this->assertSame([(int) $towels->id], $this->carried());
    }

    /** Asking for the extra on the sunset is refused: the list ignores it, and so does the checkout. */
    public function test_an_extra_a_rate_hides_is_refused_when_requested()
    {
        $this->condition('show', ['full-day']);

        $this->extrasFor('sunset')->call('toggleExtra', $this->extra->id)->assertNotDispatched('extras-updated');
        $this->assertSame([], $this->carried());

        $this->book('sunset');

        // A crafted request books it anyway: the checkout refuses it and charges nothing for it.
        $checkout = Livewire::test(Checkout::class)
            ->dispatch('extras-updated', [$this->extra->id => ['id' => $this->extra->id, 'quantity' => 1, 'price' => '4.65', 'name' => $this->extra->name]])
            ->call('handleFirstStep')
            ->assertSet('step', 1);

        $error = 'The extra "Snorkel gear" is not available for this rate.';
        $this->assertSame([$error], $checkout->errors()->get('extras'));
        $this->assertSame(0, Reservation::sole()->extras()->count());

        // The sunset lists no extras, and the error still shows.
        Livewire::test(Extras::class, ['reservation' => Reservation::sole(), 'errors' => [$error]])->assertSee($error);
    }

    public function test_an_extra_hidden_on_a_rate_is_refused_on_it_and_charged_on_another()
    {
        $this->condition('hidden', ['sunset']);

        $this->assertCount(0, $this->extrasFor('sunset')->instance()->extras);
        $this->assertCount(1, $this->extrasFor('full-day')->instance()->extras);

        $blockers = (new AddonQuote($this->boats['aegean']->id(), [$this->stay('sunset')]))
            ->price([['id' => $this->extra->id, 'quantity' => 1]])['blockers'];
        $this->assertSame([AddonBlocker::ExtraHiddenForRate], array_column($blockers, 'reason'));

        $priced = (new AddonQuote($this->boats['aegean']->id(), [$this->stay('full-day')]))
            ->price([['id' => $this->extra->id, 'quantity' => 1]]);
        $this->assertSame([], $priced['blockers']);
        $this->assertSame('4.65', $priced['extras_total']->format());
    }

    public function test_an_extra_required_on_a_rate_is_required_only_on_it()
    {
        $this->condition('required', ['full-day']);

        $this->assertContains((int) $this->extra->id, $this->extrasFor('full-day')->instance()->requiredExtras->all());
        $this->assertNotContains((int) $this->extra->id, $this->extrasFor('sunset')->instance()->requiredExtras->all());

        $missing = fn (string $cruise) => (new AddonQuote($this->boats['aegean']->id(), [$this->stay($cruise)]))
            ->missingRequiredExtras(collect(), collect())
            ->keys()
            ->all();

        $this->assertSame([(int) $this->extra->id], $missing('full-day'));
        $this->assertSame([], $missing('sunset'));
    }

    public function test_stays_on_several_rates_charge_the_extra_only_where_it_is_shown()
    {
        $this->condition('show', ['full-day']);

        $quote = new AddonQuote($this->boats['aegean']->id(), [$this->stay('full-day', 1), $this->stay('sunset', 2), $this->stay('full-day', 3)]);

        $priced = $quote->price([['id' => $this->extra->id, 'quantity' => 1]]);
        $this->assertSame([], $priced['blockers']);
        $this->assertSame('9.30', $priced['extras_total']->format());
        $this->assertSame('9.30', $quote->extras()->firstWhere('id', $this->extra->id)->price->format());
    }

    /**
     * A cart booked the extra on its full-day stay only. Re-pricing it after a condition edit that
     * leaves no stay offering it, as a coupon does, keeps the saved line instead of charging it for
     * every stay; with the rules unchanged it is priced again for the stays that offer it.
     */
    public function test_re_pricing_keeps_the_line_of_an_extra_no_stay_offers_any_more()
    {
        $this->condition('show', ['full-day']);

        $parent = Reservation::factory()->create(['item_id' => $this->boats['aegean']->id(), 'type' => 'parent']);
        foreach ([['full-day', 1], ['sunset', 2]] as [$cruise, $day]) {
            ChildReservation::factory()->withRate($this->cruises[$cruise]->id)->create(['reservation_id' => $parent->id] + array_intersect_key($this->stay($cruise, $day), array_flip(['date_start', 'date_end'])));
        }

        $line = fn () => $parent->extras()->sole()->pivot->only(['price', 'total']);

        // Rules unchanged: the line is priced again for the full-day stay, which offers it.
        $parent->extras()->attach($this->extra->id, ['quantity' => 1, 'price' => '1.00', 'total' => '1.00']);
        $parent->repriceBookedExtras();
        $this->assertSame(['price' => '4.65', 'total' => '4.65'], $line());

        ExtraCondition::where('extra_id', $this->extra->id)->delete();
        $this->condition('show', ['morning-cruise']);
        $parent->repriceBookedExtras();

        $this->assertSame(['price' => '4.65', 'total' => '4.65'], $line());
        $this->assertSame('4.65', $parent->bookedAddonsTotal()->format());
    }

    public function test_a_rate_condition_on_another_rate_leaves_other_extras_alone()
    {
        $this->condition('show', ['full-day']);
        $other = $this->towels();

        $this->assertSame([$other->id], $this->extrasFor('sunset')->instance()->extras->pluck('id')->all());
    }
}
