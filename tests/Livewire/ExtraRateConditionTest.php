<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Livewire\Livewire;
use Reach\StatamicResrv\Enums\AddonBlocker;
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
    protected function bookWithTheExtra(string $cruise)
    {
        $trip = $this->trip(1);

        app(BookingSession::class)->putExtras($this->boats['aegean']->id(), collect([
            $this->extra->id => ['id' => $this->extra->id, 'quantity' => 1, 'price' => '4.65', 'name' => $this->extra->name],
        ]));

        Livewire::test(AvailabilityRateResults::class, ['rate' => $this->cruises[$cruise]->id, 'entries' => [$this->boats['aegean']->id()]])
            ->dispatch('availability-search-updated', ['dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']], 'quantity' => 1])
            ->call('selectEntry', $this->boats['aegean']->id())
            ->call('checkout')
            ->assertHasNoErrors();

        return Livewire::test(Checkout::class, ['enableExtrasStep' => false]);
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

    public function test_an_extra_shown_on_a_rate_is_hidden_and_refused_on_another()
    {
        $this->condition('show', ['full-day']);

        $this->assertCount(0, $this->extrasFor('sunset')->instance()->extras);

        // A crafted request books it anyway: the checkout refuses it and charges nothing for it.
        $checkout = $this->bookWithTheExtra('sunset')->assertSet('step', 1);

        $this->assertSame(['The extra "Snorkel gear" is not available for this rate.'], $checkout->errors()->get('extras'));
        $this->assertSame(0, Reservation::sole()->extras()->count());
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
        $other = Extra::factory()->create(['id' => 2, 'name' => 'Towels', 'slug' => 'towels']);
        ResrvEntry::whereItemId($this->boats['aegean']->id())->extras()->attach($other->id);

        $this->assertSame([$other->id], $this->extrasFor('sunset')->instance()->extras->pluck('id')->all());
    }
}
