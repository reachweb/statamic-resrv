<?php

namespace Reach\StatamicResrv\Tests\Livewire;

use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\RatePrice;
use Reach\StatamicResrv\Tests\CreatesCruises;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Entries\Entry;
use Statamic\Fields\Field;
use Statamic\Fields\Value;

/**
 * The search calendar of a cruise page: one rate across the boats that sail it. A day is
 * available when any boat can take the cruise, at the lowest price among the free boats.
 */
class AvailabilityCalendarForEntriesTest extends TestCase
{
    use CreatesCruises;

    protected Entry $cyclades;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setHour(12));
        $this->createCruiseFleet();

        // A third boat with the same time blocks, which doesn't sail the full day.
        $this->cyclades = $this->makeBoat('Cyclades');
        foreach ($this->blocks as $block) {
            $this->createAvailabilityForEntry($this->cyclades, 0, 1, $block->id, 10, from: today());
        }

        $this->cruises['full-day']->update(['apply_to_all' => false]);
        $this->cruises['full-day']->entries()->sync([$this->boats['aegean']->id(), $this->boats['ionian']->id()]);
    }

    protected function calendar(int|string $rate = 'full-day', ?array $entries = null): array
    {
        return Livewire::test(AvailabilitySearch::class, [
            'entries' => $entries ?? [$this->boats['aegean']->id(), $this->boats['ionian']->id()],
            'rate' => $rate,
            'showAvailabilityOnCalendar' => true,
        ])->call('availabilityCalendar')->effects['returns'][0];
    }

    /** Each day's status and price, keyed by its offset from today; null for a day not listed. */
    protected function days(array $calendar, array $days): array
    {
        return collect($days)->mapWithKeys(function (int $day) use ($calendar) {
            $info = $calendar[today()->addDays($day)->toDateString()] ?? null;

            return [$day => $info ? [$info['status'], $info['price'] === null ? null : (string) $info['price']] : null];
        })->all();
    }

    protected function removePrice(string $boat, int $day, string $cruise = 'full-day'): void
    {
        RatePrice::where('rate_id', $this->cruises[$cruise]->id)
            ->where('statamic_id', $this->boats[$boat]->id())
            ->whereDate('date', today()->addDays($day)->toDateString())
            ->delete();
    }

    public function test_a_day_is_available_at_the_lowest_price_among_the_free_entries()
    {
        // Day 1: the aegean sails the full day, so only the ionian is left.
        $this->bookCruise('aegean', 'full-day', 1);
        // Day 2: a morning cruise takes the aegean's morning, and an afternoon cruise the
        // ionian's afternoon; neither boat has both blocks left for a full day.
        $this->bookCruise('aegean', 'morning-cruise', 2);
        $this->bookCruise('ionian', 'afternoon-cruise', 2);
        // Day 3: another cruise takes the aegean's morning, so the ionian sails at its own price.
        $this->bookCruise('aegean', 'snorkel-morning', 3);
        // Day 4: the sunset takes the evening, which the full day doesn't use.
        $this->bookCruise('aegean', 'sunset', 4);

        $this->assertSame([
            0 => ['available', '500.00'],
            1 => ['available', '510.00'],
            2 => ['booked', null],
            3 => ['available', '510.00'],
            4 => ['available', '500.00'],
        ], $this->days($this->calendar(), [0, 1, 2, 3, 4]));
    }

    public function test_a_day_no_entry_has_a_price_for_is_unavailable_not_booked()
    {
        // Day 4: neither boat has a price.
        $this->removePrice('aegean', 4);
        $this->removePrice('ionian', 4);
        // Day 5: only the ionian has a price, and it is booked.
        $this->removePrice('aegean', 5);
        $this->bookCruise('ionian', 'full-day', 5);
        // Day 6: only the ionian has a price, and it is free.
        $this->removePrice('aegean', 6);
        // Days 8 and 9 are past the end of the season, though they have prices.
        $this->cruises['full-day']->update(['date_end' => today()->addDays(7)->toDateString()]);

        $this->assertSame([
            4 => null,
            5 => ['booked', null],
            6 => ['available', '510.00'],
            7 => ['available', '500.00'],
            8 => null,
            9 => null,
        ], $this->days($this->calendar(), [4, 5, 6, 7, 8, 9]));
    }

    public function test_a_day_the_rate_reached_its_cap_on_is_booked()
    {
        // One full day a day across the fleet: once the aegean sails it, the ionian can't.
        $this->cruises['full-day']->update(['max_available' => 1]);
        $this->bookCruise('aegean', 'full-day', 7);

        $this->assertSame(
            [6 => ['available', '500.00'], 7 => ['booked', null]],
            $this->days($this->calendar(), [6, 7]),
        );
    }

    public function test_the_units_free_on_a_day_stop_at_what_the_rate_cap_leaves()
    {
        // The aegean has two units of each block it sails the full day from, the ionian one.
        Availability::where('statamic_id', $this->boats['aegean']->id())
            ->whereIn('rate_id', [$this->blocks['morning']->id, $this->blocks['afternoon']->id])
            ->update(['available' => 2]);
        $this->cruises['full-day']->update(['max_available' => 2]);
        $this->bookCruise('aegean', 'full-day', 1);

        $available = fn (array $calendar, int $day) => $calendar[today()->addDays($day)->toDateString()]['available'];
        $calendar = $this->calendar();

        // Three units free: the cap admits two on an open day, and one on a day it has one booked.
        $this->assertSame(2, $available($calendar, 0));
        $this->assertSame(1, $available($calendar, 1));

        // With no cap, every free unit counts.
        $this->cruises['full-day']->update(['max_available' => null]);
        $this->assertSame(3, $available($this->calendar(), 0));
        $this->assertSame(2, $available($this->calendar(), 1));
    }

    public function test_only_the_listed_entries_the_rate_applies_to_count()
    {
        // The full day doesn't apply to the cyclades: its cheaper price never shows.
        foreach (range(0, 9) as $day) {
            RatePrice::create([
                'rate_id' => $this->cruises['full-day']->id,
                'statamic_id' => $this->cyclades->id(),
                'date' => today()->addDays($day)->toDateString(),
                'price' => 100,
            ]);
        }
        $this->bookCruise('aegean', 'full-day', 1);
        $this->bookCruise('ionian', 'full-day', 1);

        $all = [$this->boats['aegean']->id(), $this->boats['ionian']->id(), $this->cyclades->id()];

        $this->assertSame(
            [0 => ['available', '500.00'], 1 => ['booked', null]],
            $this->days($this->calendar($this->cruises['full-day']->id, $all), [0, 1]),
        );

        // A list without the aegean shows the ionian's price, though the aegean is cheaper.
        $this->assertSame(
            [0 => ['available', '510.00']],
            $this->days($this->calendar(entries: [$this->boats['ionian']->id()]), [0]),
        );
    }

    public function test_the_entries_and_the_rate_cannot_be_set_from_the_browser()
    {
        $search = Livewire::test(AvailabilitySearch::class, [
            'entries' => [$this->boats['aegean']->id()],
            'rate' => 'full-day',
            'showAvailabilityOnCalendar' => true,
        ]);

        $this->assertSame([$this->boats['aegean']->id()], $search->get('entries'));
        $this->assertSame((int) $this->cruises['full-day']->id, $search->get('rate'));

        foreach (['entries' => [$this->cyclades->id()], 'rate' => $this->cruises['sunset']->id] as $property => $forged) {
            try {
                $search->set($property, $forged);
                $this->fail("{$property} was set from the browser.");
            } catch (CannotUpdateLockedPropertyException) {
            }
        }
    }

    public function test_a_disabled_entry_neither_frees_a_day_nor_sets_its_price()
    {
        ResrvEntry::whereItemId($this->boats['aegean']->id())->update(['enabled' => false]);
        Cache::forget('resrv_disabled_entry_ids');
        // Day 1: the ionian is taken, and the cheaper aegean is disabled.
        $this->bookCruise('ionian', 'full-day', 1);

        $calendar = $this->calendar();

        $this->assertSame(
            [0 => ['available', '510.00'], 1 => ['booked', null]],
            $this->days($calendar, [0, 1]),
        );
        $this->assertSame($this->boats['ionian']->id(), $calendar[today()->toDateString()]['statamic_id']);
    }

    public function test_a_rate_with_no_entries_shows_an_empty_calendar()
    {
        // Another collection has a full day too, so the slug alone names no single rate.
        Rate::factory()->create(['collection' => 'pages', 'slug' => 'full-day']);
        // An Entries field with nothing picked: an empty query builder, or null with max_items 1.
        $boats = new Value([], 'boats', (new Field('boats', ['type' => 'entries']))->fieldtype());
        $boat = new Value(null, 'boat', (new Field('boat', ['type' => 'entries', 'max_items' => 1]))->fieldtype());

        foreach ([$this->cruises['full-day']->id, 'full-day'] as $rate) {
            foreach ([[], '', $boats->value(), $boat->value()] as $entries) {
                $this->assertSame([], Livewire::test(AvailabilitySearch::class, [
                    'entries' => $entries,
                    'rate' => $rate,
                    'showAvailabilityOnCalendar' => true,
                ])->call('availabilityCalendar')->effects['returns'][0]);
            }
        }
    }

    public function test_the_entries_need_a_rate()
    {
        $this->expectException(AvailabilityException::class);

        Livewire::test(AvailabilitySearch::class, [
            'entries' => [$this->boats['aegean']->id()],
            'showAvailabilityOnCalendar' => true,
        ])->call('availabilityCalendar');
    }
}
