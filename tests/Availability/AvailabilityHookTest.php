<?php

namespace Reach\StatamicResrv\Tests\Availabilty;

use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Antlers;
use Statamic\Tags\Collection\Collection;

class AvailabilityHookTest extends TestCase
{
    use CreatesEntries;

    public $date;

    public $entries;

    public $collectionTag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = now()->add(1, 'day')->setTime(12, 0, 0);
        $this->entries = $this->createEntries();

        $this->collectionTag = (new Collection)
            ->setParser(Antlers::parser())
            ->setContext([]);
    }

    public function test_that_it_passes_availability_data_to_the_entries()
    {
        $this->setTagParameters(['collection' => 'pages', 'query_scope' => 'resrv_search', 'resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
        ]]);

        $returnedEntries = $this->collectionTag->index();

        $this->assertCount(3, $returnedEntries);

        $this->assertArrayHasKey('live_availability', $returnedEntries->first()->toArray());
    }

    public function test_that_it_passes_availability_data_to_all_entries()
    {
        $this->setTagParameters(['collection' => 'pages', 'query_scope' => 'resrv_search', 'resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
        ]]);

        $returnedEntries = $this->collectionTag->index();

        $this->assertCount(3, $returnedEntries);

        // Verify ALL entries have live_availability set, not just the first one
        // This ensures the hook correctly attaches data to each entry in the collection
        foreach ($returnedEntries as $entry) {
            $this->assertArrayHasKey('live_availability', $entry->toArray());
            $this->assertArrayHasKey('price', $entry->get('live_availability'));
        }
    }

    public function test_live_availability_carries_the_rate_label()
    {
        $entry = $this->makeStatamicItemWithAvailability(collection: 'rooms', rateSlug: 'standard');
        $baseRate = Rate::forEntry($entry->id())->first();
        $baseRate->update(['title' => 'Standard Room']);

        // A shared rate is listed off its base rate's availability rows, so it must not take the
        // base rate's title.
        $sharedRate = Rate::factory()->shared()->create([
            'collection' => 'rooms',
            'base_rate_id' => $baseRate->id,
            'slug' => 'non-refundable',
            'title' => 'Non-refundable',
        ]);

        $this->setTagParameters(['collection' => 'rooms', 'query_scope' => 'resrv_search', 'resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
        ]]);

        $returnedEntries = $this->collectionTag->index();

        $this->assertCount(1, $returnedEntries);
        $this->assertEquals(
            [$baseRate->id => 'Standard Room', $sharedRate->id => 'Non-refundable'],
            collect($returnedEntries->first()->get('live_availability'))->pluck('rateLabel', 'rate_id')->all()
        );
    }

    private function setTagParameters($parameters)
    {
        $this->collectionTag->setParameters($parameters);
    }
}
