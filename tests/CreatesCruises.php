<?php

namespace Reach\StatamicResrv\Tests;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\RatePrice;
use Reach\StatamicResrv\Models\Reservation;
use Statamic\Entries\Entry;

/**
 * A boat charter: boats are the entries, and each boat sails in three time blocks a day. Every
 * block is an unpublished base rate with one unit a day per boat. Each cruise is a published,
 * shared rate with its own price per boat and day, drawing from the blocks it spans: the full
 * day from morning and afternoon, the two morning cruises from morning, the sunset from evening.
 */
trait CreatesCruises
{
    use CreatesEntries;

    /** @var Collection<string, Entry> */
    protected Collection $boats;

    /** @var array<string, Rate> morning, afternoon, evening */
    protected array $blocks = [];

    /** @var array<string, Rate> full-day, morning-cruise, snorkel-morning, afternoon-cruise, sunset */
    protected array $cruises = [];

    /** The price of each cruise per boat and day: the Ionian costs 10 more than the Aegean. */
    protected array $cruisePrices = [
        'full-day' => 500,
        'morning-cruise' => 300,
        'snorkel-morning' => 320,
        'afternoon-cruise' => 280,
        'sunset' => 200,
    ];

    protected function createCruiseFleet(int $days = 10): void
    {
        $this->boats = collect(['aegean' => 'Aegean', 'ionian' => 'Ionian'])
            ->map(fn (string $title) => $this->makeBoat($title));

        foreach (['morning', 'afternoon', 'evening'] as $order => $slug) {
            $this->blocks[$slug] = Rate::factory()->create([
                'collection' => 'boats',
                'slug' => $slug,
                'title' => ucfirst($slug),
                'published' => false,
                'order' => $order + 1,
            ]);

            foreach ($this->boats as $boat) {
                $this->createAvailabilityForEntry($boat, 0, 1, $this->blocks[$slug]->id, $days, from: today());
            }
        }

        $spans = [
            'full-day' => ['morning', 'afternoon'],
            'morning-cruise' => ['morning'],
            'snorkel-morning' => ['morning'],
            'afternoon-cruise' => ['afternoon'],
            'sunset' => ['evening'],
        ];

        foreach ($spans as $slug => $blocks) {
            $cruise = Rate::factory()->shared()->create([
                'collection' => 'boats',
                'slug' => $slug,
                'title' => Str::headline($slug),
                'base_rate_id' => $this->blocks[$blocks[0]]->id,
                'require_price_override' => true,
                'order' => count($this->cruises) + 10,
            ]);

            $cruise->additionalBaseRates()->sync(
                collect(array_slice($blocks, 1))->map(fn ($block) => $this->blocks[$block]->id)->all()
            );

            $this->cruises[$slug] = $cruise;

            foreach ($this->boats->values() as $index => $boat) {
                for ($day = 0; $day < $days; $day++) {
                    RatePrice::create([
                        'rate_id' => $cruise->id,
                        'statamic_id' => $boat->id(),
                        'date' => today()->addDays($day)->toDateString(),
                        'price' => $this->cruisePrices[$slug] + ($index * 10),
                    ]);
                }
            }
        }
    }

    protected function makeBoat(string $title): Entry
    {
        $entry = Entry::make()
            ->collection($this->findOrCreateCollection('boats'))
            ->slug(Str::slug($title))
            ->data(['title' => $title, 'resrv_availability' => fake()->uuid()]);

        $entry->save();

        return $entry;
    }

    /** A one-day trip on $day days from today: date_end is the next day. */
    protected function trip(int $day = 1, ?string $cruise = null, int $quantity = 1): array
    {
        return [
            'date_start' => today()->addDays($day)->toDateString(),
            'date_end' => today()->addDays($day + 1)->toDateString(),
            'quantity' => $quantity,
            'rate_id' => $cruise ? $this->cruises[$cruise]->id : null,
        ];
    }

    /** Book a cruise the way a checkout does: a reservation, then the stock taken from every block. */
    protected function bookCruise(string $boat, string $cruise, int $day = 1): Reservation
    {
        $trip = $this->trip($day, $cruise);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->boats[$boat]->id(),
            'rate_id' => $trip['rate_id'],
            'date_start' => $trip['date_start'],
            'date_end' => $trip['date_end'],
            'quantity' => 1,
        ]);

        app(Availability::class)->decrementAvailability(
            date_start: $trip['date_start'],
            date_end: $trip['date_end'],
            quantity: 1,
            statamic_id: $this->boats[$boat]->id(),
            reservationId: $reservation->id,
            rateId: $trip['rate_id'],
        );

        return $reservation;
    }
}
