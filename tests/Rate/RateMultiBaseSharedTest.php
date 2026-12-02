<?php

namespace Reach\StatamicResrv\Tests\Rate;

use Livewire\Livewire;
use Reach\StatamicResrv\Enums\ReservationStatus;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\ManualReservationCreator;
use Reach\StatamicResrv\Tests\CreatesCruises;
use Reach\StatamicResrv\Tests\TestCase;

/**
 * A shared rate can draw from several base rates: a boat's cruise takes one unit from every time
 * block it spans, and a day is bookable only while every one of those blocks has stock.
 */
class RateMultiBaseSharedTest extends TestCase
{
    use CreatesCruises;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->createCruiseFleet();
    }

    protected function bookable(string $boat, string $cruise, int $day = 1): bool
    {
        $result = app(Availability::class)->getAvailabilityForEntry($this->trip($day, $cruise), $this->boats[$boat]->id());

        return data_get($result, 'message.status') === true;
    }

    protected function blockLeft(string $boat, string $block, int $day = 1): int
    {
        return Availability::where('statamic_id', $this->boats[$boat]->id())
            ->where('rate_id', $this->blocks[$block]->id)
            ->whereDate('date', today()->addDays($day)->toDateString())
            ->value('available');
    }

    public function test_a_full_day_takes_the_morning_and_the_afternoon_and_blocks_their_cruises()
    {
        $this->assertTrue($this->bookable('aegean', 'full-day'));

        $this->bookCruise('aegean', 'full-day');

        $this->assertSame(0, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(0, $this->blockLeft('aegean', 'afternoon'));
        $this->assertSame(1, $this->blockLeft('aegean', 'evening'));

        $this->assertFalse($this->bookable('aegean', 'full-day'));
        $this->assertFalse($this->bookable('aegean', 'morning-cruise'));
        $this->assertFalse($this->bookable('aegean', 'snorkel-morning'));
        $this->assertFalse($this->bookable('aegean', 'afternoon-cruise'));
        $this->assertTrue($this->bookable('aegean', 'sunset'));
    }

    public function test_a_morning_half_day_leaves_the_afternoon_and_the_sunset_bookable()
    {
        $this->bookCruise('aegean', 'morning-cruise');

        $this->assertTrue($this->bookable('aegean', 'afternoon-cruise'));
        $this->assertTrue($this->bookable('aegean', 'sunset'));
        // The full day needs the morning too.
        $this->assertFalse($this->bookable('aegean', 'full-day'));

        $this->bookCruise('aegean', 'afternoon-cruise');
        $this->bookCruise('aegean', 'sunset');

        $this->assertSame(0, $this->blockLeft('aegean', 'evening'));
    }

    public function test_two_morning_cruises_on_one_boat_cannot_both_be_booked()
    {
        $this->bookCruise('aegean', 'morning-cruise');

        $this->assertFalse($this->bookable('aegean', 'snorkel-morning'));

        $this->expectException(AvailabilityException::class);

        $this->bookCruise('aegean', 'snorkel-morning');
    }

    public function test_a_checkout_that_loses_the_race_for_a_block_takes_nothing()
    {
        // Both checkouts were shown the day as free before either booked.
        $this->assertTrue($this->bookable('aegean', 'afternoon-cruise'));
        $this->assertTrue($this->bookable('aegean', 'full-day'));

        $this->bookCruise('aegean', 'afternoon-cruise');

        try {
            $this->bookCruise('aegean', 'full-day');
            $this->fail('The full day was booked without its afternoon.');
        } catch (AvailabilityException) {
            //
        }

        // The full day's morning was not taken: its decrement runs in one transaction.
        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(0, $this->blockLeft('aegean', 'afternoon'));
        $this->assertEmpty(Availability::where('rate_id', $this->blocks['morning']->id)->whereNotNull('pending')->get()
            ->filter(fn ($row) => ! empty($row->pending)));
    }

    public function test_a_booking_whose_block_has_no_row_for_the_day_takes_nothing()
    {
        // The afternoon row disappears between the availability check and the checkout's lock.
        Availability::where('statamic_id', $this->boats['aegean']->id())
            ->where('rate_id', $this->blocks['afternoon']->id)
            ->whereDate('date', today()->addDay()->toDateString())
            ->delete();

        try {
            $this->bookCruise('aegean', 'full-day');
            $this->fail('The full day was booked without an afternoon row.');
        } catch (AvailabilityException) {
            //
        }

        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertEmpty(Availability::where('rate_id', $this->blocks['morning']->id)->whereNotNull('pending')->get()
            ->filter(fn ($row) => ! empty($row->pending)));
    }

    public function test_each_block_records_the_booking_as_pending()
    {
        $reservation = $this->bookCruise('aegean', 'full-day');

        foreach (['morning', 'afternoon'] as $block) {
            $row = Availability::where('statamic_id', $this->boats['aegean']->id())
                ->where('rate_id', $this->blocks[$block]->id)
                ->whereDate('date', today()->addDay()->toDateString())
                ->first();

            $this->assertSame(['r'.$reservation->id], $row->pending);
        }
    }

    public function test_releasing_a_full_day_restores_every_block()
    {
        $reservation = $this->bookCruise('aegean', 'full-day');
        $this->assertSame(0, $this->blockLeft('aegean', 'afternoon'));

        $reservation->expire();

        $this->assertSame(ReservationStatus::EXPIRED->value, $reservation->fresh()->status);
        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(1, $this->blockLeft('aegean', 'afternoon'));
        $this->assertTrue($this->bookable('aegean', 'morning-cruise'));
        $this->assertTrue($this->bookable('aegean', 'full-day'));

        $cancelled = $this->bookCruise('aegean', 'full-day');

        app(Availability::class)->incrementAvailability(
            date_start: $cancelled->date_start,
            date_end: $cancelled->date_end,
            quantity: 1,
            statamic_id: $cancelled->item_id,
            reservationId: $cancelled->id,
            rateId: $cancelled->rate_id,
        );

        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(1, $this->blockLeft('aegean', 'afternoon'));
    }

    public function test_releasing_a_full_day_restores_the_blocks_it_took_after_its_blocks_are_edited()
    {
        $reservation = $this->bookCruise('aegean', 'full-day');

        // The full day now draws from the evening alone.
        $this->cruises['full-day']->update(['base_rate_id' => $this->blocks['evening']->id]);
        $this->cruises['full-day']->additionalBaseRates()->sync([]);

        $reservation->expire();

        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(1, $this->blockLeft('aegean', 'afternoon'));
        $this->assertSame(1, $this->blockLeft('aegean', 'evening'));
        $this->assertEmpty(Availability::where('statamic_id', $this->boats['aegean']->id())->get()
            ->filter(fn ($row) => ! empty($row->pending)));
    }

    public function test_a_legacy_bare_id_hold_is_released_only_from_the_current_blocks()
    {
        $reservation = $this->bookCruise('aegean', 'full-day');

        // Holds written before keys were namespaced carry the bare reservation id, which another
        // sequence can share, so it is trusted only on the blocks the full day still draws from.
        Availability::where('statamic_id', $this->boats['aegean']->id())
            ->whereIn('rate_id', [$this->blocks['morning']->id, $this->blocks['afternoon']->id])
            ->whereDate('date', today()->addDay()->toDateString())
            ->update(['pending' => json_encode([$reservation->id])]);
        $this->cruises['full-day']->additionalBaseRates()->sync([]);

        $reservation->expire();

        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(0, $this->blockLeft('aegean', 'afternoon'));
        $this->assertSame([$reservation->id], Availability::where('statamic_id', $this->boats['aegean']->id())
            ->where('rate_id', $this->blocks['afternoon']->id)
            ->whereDate('date', today()->addDay()->toDateString())
            ->value('pending'));
    }

    public function test_other_boats_and_other_days_are_untouched()
    {
        $this->bookCruise('aegean', 'full-day');

        $this->assertTrue($this->bookable('ionian', 'full-day'));
        $this->assertTrue($this->bookable('ionian', 'morning-cruise'));
        $this->assertTrue($this->bookable('aegean', 'full-day', day: 2));
        $this->assertTrue($this->bookable('aegean', 'morning-cruise', day: 2));
        $this->assertSame(1, $this->blockLeft('ionian', 'morning'));
        $this->assertSame(1, $this->blockLeft('aegean', 'morning', day: 2));
    }

    public function test_searching_one_cruise_across_the_boats_uses_the_combined_rule()
    {
        // The afternoon is the full day's second block, not the one its base_rate_id names.
        $this->bookCruise('aegean', 'afternoon-cruise');

        $result = app(Availability::class)->getAvailable($this->trip(1, 'full-day'), $this->boats->map->id()->values()->all());

        $this->assertSame([$this->boats['ionian']->id()], $result['data']->keys()->all());
        $this->assertSame('510.00', $result['data'][$this->boats['ionian']->id()]->first()['price']);

        $morning = app(Availability::class)->getAvailable($this->trip(1, 'morning-cruise'), $this->boats->map->id()->values()->all());

        $this->assertCount(2, $morning['data']);
    }

    public function test_browsing_every_cruise_lists_only_what_each_boat_can_still_sail()
    {
        $this->bookCruise('aegean', 'afternoon-cruise');

        $result = app(Availability::class)->getAvailable($this->trip(1), $this->boats->map->id()->values()->all());

        $rateSlugs = fn (string $boat) => $result['data'][$this->boats[$boat]->id()]
            ->map(fn ($row) => Rate::find($row['rate_id'])->slug)->sort()->values()->all();

        // The blocks are unpublished, so they are never listed themselves.
        $this->assertSame(['morning-cruise', 'snorkel-morning', 'sunset'], $rateSlugs('aegean'));
        $this->assertSame(['afternoon-cruise', 'full-day', 'morning-cruise', 'snorkel-morning', 'sunset'], $rateSlugs('ionian'));
    }

    public function test_one_boat_with_every_rate_lists_only_the_cruises_it_can_still_sail()
    {
        $this->bookCruise('aegean', 'afternoon-cruise');

        $result = app(Availability::class)->getAvailabilityForEntry(['rate_id' => 'any'] + $this->trip(1), $this->boats['aegean']->id());

        $rateIds = collect($result['data'])->pluck('rate_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $this->assertSame(
            collect(['morning-cruise', 'snorkel-morning', 'sunset'])->map(fn ($slug) => (int) $this->cruises[$slug]->id)->sort()->values()->all(),
            $rateIds,
        );
    }

    public function test_the_calendar_shows_a_day_unavailable_when_any_block_of_the_cruise_is_taken()
    {
        $this->bookCruise('aegean', 'afternoon-cruise');

        $calendar = app(Availability::class)->getAvailabilityCalendar($this->boats['aegean']->id(), (string) $this->cruises['full-day']->id);

        $this->assertArrayNotHasKey(today()->addDay()->toDateString(), $calendar);
        $this->assertSame('500.00', $calendar[today()->addDays(2)->toDateString()]['price']);

        // Without a rate, the day keeps the cruises it can still sail.
        $browse = app(Availability::class)->getAvailabilityCalendar($this->boats['aegean']->id(), null);
        $this->assertSame('200.00', $browse[today()->addDay()->toDateString()]['price']);
        $this->assertSame((int) $this->cruises['sunset']->id, (int) $browse[today()->addDay()->toDateString()]['rate_id']);
    }

    public function test_the_list_of_available_days_skips_days_a_block_is_taken()
    {
        $this->bookCruise('aegean', 'afternoon-cruise', day: 2);

        $dates = app(Availability::class)->getAvailableDatesFromDate(
            $this->boats['aegean']->id(),
            today()->addDay()->toDateString(),
            rateId: $this->cruises['full-day']->id,
        );

        $fullDayDates = array_keys($dates[$this->cruises['full-day']->id]);
        $this->assertContains(today()->addDay()->toDateString(), $fullDayDates);
        $this->assertNotContains(today()->addDays(2)->toDateString(), $fullDayDates);

        $all = app(Availability::class)->getAvailableDatesFromDate(
            $this->boats['aegean']->id(),
            today()->addDay()->toDateString(),
            showAllRates: true,
        );

        $this->assertNotContains(today()->addDays(2)->toDateString(), array_keys($all[$this->cruises['full-day']->id]));
        $this->assertContains(today()->addDays(2)->toDateString(), array_keys($all[$this->cruises['morning-cruise']->id]));
        $this->assertNotContains(today()->addDays(2)->toDateString(), array_keys($all[$this->cruises['afternoon-cruise']->id]));
        $this->assertArrayNotHasKey($this->blocks['morning']->id, $all);
    }

    public function test_a_cart_cannot_hold_two_cruises_that_share_a_block()
    {
        $this->createCheckoutEntry();

        $trip = $this->trip(1);

        Livewire::test(AvailabilityMultiResults::class, ['entry' => $this->boats['aegean']->id()])
            ->dispatch('availability-search-updated', ['dates' => ['date_start' => $trip['date_start'], 'date_end' => $trip['date_end']], 'quantity' => 1, 'rate' => 'any'])
            ->call('updateRateQuantity', $this->cruises['afternoon-cruise']->id, 1)
            ->call('updateRateQuantity', $this->cruises['full-day']->id, 1)
            ->call('addSelections')
            ->call('checkout')
            ->assertHasErrors('availability');

        $this->assertSame(0, Reservation::count());
        $this->assertSame(1, $this->blockLeft('aegean', 'morning'));
        $this->assertSame(1, $this->blockLeft('aegean', 'afternoon'));
    }

    public function test_a_manual_reservation_quote_counts_the_scarcest_block()
    {
        $quote = fn () => app(ManualReservationCreator::class)->quote(
            ['item_id' => $this->boats['aegean']->id(), 'payment_mode' => 'standard'] + $this->trip(1, 'full-day')
        )['availability'];

        // Say the boat could sail three morning and two afternoon trips that day.
        foreach (['morning' => 3, 'afternoon' => 2] as $block => $available) {
            Availability::where('statamic_id', $this->boats['aegean']->id())
                ->where('rate_id', $this->blocks[$block]->id)
                ->whereDate('date', today()->addDay()->toDateString())
                ->update(['available' => $available]);
        }

        $this->assertSame(['status' => true, 'available' => 2], array_intersect_key($quote(), ['status' => 1, 'available' => 1]));

        $this->bookCruise('aegean', 'afternoon-cruise');
        $this->bookCruise('aegean', 'afternoon-cruise');

        $this->assertSame(['status' => false, 'available' => 0], array_intersect_key($quote(), ['status' => 1, 'available' => 1]));
    }

    public function test_base_rates_can_stay_unpublished_while_their_cruises_sell()
    {
        // A search for a block itself finds nothing: only its cruises are sold.
        $this->assertTrue($this->bookable('aegean', 'morning-cruise'));
        $block = app(Availability::class)->getAvailabilityForEntry(
            ['rate_id' => $this->blocks['morning']->id] + $this->trip(1),
            $this->boats['aegean']->id(),
        );
        $this->assertFalse(data_get($block, 'message.status'));

        $this->assertNotContains(
            $this->blocks['morning']->id,
            Rate::forEntry($this->boats['aegean']->id())->published()->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_a_rate_reports_every_rate_it_takes_inventory_from()
    {
        $this->assertSame(
            [(int) $this->blocks['morning']->id, (int) $this->blocks['afternoon']->id],
            $this->cruises['full-day']->inventoryRateIds(),
        );
        $this->assertSame([(int) $this->blocks['evening']->id], $this->cruises['sunset']->inventoryRateIds());
        $this->assertSame([(int) $this->blocks['morning']->id], $this->blocks['morning']->inventoryRateIds());
    }
}
