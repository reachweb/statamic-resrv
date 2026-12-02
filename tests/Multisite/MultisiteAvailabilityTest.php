<?php

namespace Reach\StatamicResrv\Tests\Multisite;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra as ResrvExtra;
use Reach\StatamicResrv\Models\FixedPricing;
use Reach\StatamicResrv\Models\Option;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Scopes\ResrvSearch;
use Reach\StatamicResrv\Tags\Resrv as ResrvTag;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Fields\Field;
use Statamic\Tags\Collection\Collection as CollectionTag;

class MultisiteAvailabilityTest extends TestCase
{
    use CreatesEntries;

    protected $date;

    protected $originEntry;

    protected $localizedEntry;

    protected function setUp(): void
    {
        parent::setUp();

        // Configure multisite with English (default) and Greek
        Site::setSites([
            'en' => [
                'name' => 'English',
                'url' => 'http://localhost/',
                'locale' => 'en_US',
                'lang' => 'en',
            ],
            'el' => [
                'name' => 'Greek',
                'url' => 'http://localhost/el/',
                'locale' => 'el_GR',
                'lang' => 'el',
            ],
        ]);

        Site::setCurrent('en');

        $this->date = now()->add(1, 'day')->setTime(12, 0, 0);
    }

    protected function createMultisiteEntry(): void
    {
        // Create the collection with multisite enabled
        $collection = Collection::make('rooms')
            ->routes('/{slug}')
            ->sites(['en', 'el'])
            ->save();

        $this->makeBlueprint($collection);

        // Create the origin entry (English)
        $this->originEntry = Entry::make()
            ->collection('rooms')
            ->locale('en')
            ->slug('test-room')
            ->data([
                'title' => 'Test Room',
                'resrv_availability' => Str::random(6),
            ]);

        $this->originEntry->save();

        // Create the localized entry (Greek) - this will have a different ID
        $this->localizedEntry = $this->originEntry->makeLocalization('el');
        $this->localizedEntry->slug('test-room-el');
        $this->localizedEntry->data([
            'title' => 'Δοκιμαστικό Δωμάτιο',
            'resrv_availability' => $this->originEntry->get('resrv_availability'),
        ]);
        $this->localizedEntry->save();

        // Create a rate for the origin entry
        $rate = Rate::factory()->create([
            'collection' => 'rooms',
            'slug' => 'default',
            'title' => 'Default',
        ]);

        // Create availability records using the ORIGIN entry ID (this is how the system stores data)
        $this->createAvailabilityForEntry($this->originEntry, 100, 1, $rate->id, 4);
    }

    protected function makeBlueprint($collection): void
    {
        $blueprint = Blueprint::make()->setContents([
            'sections' => [
                'main' => [
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                                'display' => 'Title',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'text',
                                'display' => 'Slug',
                            ],
                        ],
                        [
                            'handle' => 'resrv_availability',
                            'field' => [
                                'type' => 'resrv_availability',
                                'display' => 'Resrv Availability',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $blueprint->setHandle($collection->handle())->setNamespace('collections.'.$collection->handle())->save();
    }

    #[Test]
    public function it_confirms_origin_and_localized_entries_have_different_ids()
    {
        $this->createMultisiteEntry();

        $this->assertNotEquals(
            $this->originEntry->id(),
            $this->localizedEntry->id(),
            'Origin and localized entries should have different IDs'
        );

        $this->assertTrue(
            $this->localizedEntry->hasOrigin(),
            'Localized entry should have an origin'
        );

        $this->assertEquals(
            $this->originEntry->id(),
            $this->localizedEntry->origin()->id(),
            'Localized entry origin should match the origin entry'
        );
    }

    #[Test]
    public function availability_is_stored_with_origin_entry_id()
    {
        $this->createMultisiteEntry();

        // Verify availability is stored with origin ID
        $availabilityCount = Availability::where('statamic_id', $this->originEntry->id())->count();
        $this->assertEquals(4, $availabilityCount);

        // Verify NO availability is stored with localized ID
        $localizedAvailabilityCount = Availability::where('statamic_id', $this->localizedEntry->id())->count();
        $this->assertEquals(0, $localizedAvailabilityCount);
    }

    #[Test]
    public function availability_results_component_resolves_localized_id_to_origin()
    {
        $this->createMultisiteEntry();

        // Switch to Greek site
        Site::setCurrent('el');

        // Mount the component with the LOCALIZED entry ID
        $component = Livewire::test(AvailabilityResults::class, ['entry' => $this->localizedEntry->id()])
            ->assertSet('entryId', $this->originEntry->id());

        // The entryId should be resolved to the ORIGIN entry ID
        $this->assertEquals(
            $this->originEntry->id(),
            $component->get('entryId'),
            'Component should resolve localized entry ID to origin entry ID'
        );
    }

    #[Test]
    public function availability_results_component_finds_availability_when_using_localized_entry()
    {
        $this->createMultisiteEntry();

        // Switch to Greek site
        Site::setCurrent('el');

        // Mount the component with the LOCALIZED entry ID and search for availability
        Livewire::test(AvailabilityResults::class, ['entry' => $this->localizedEntry->id()])
            ->dispatch('availability-search-updated', [
                'dates' => [
                    'date_start' => $this->date->toISOString(),
                    'date_end' => $this->date->copy()->add(1, 'day')->toISOString(),
                ],
                'quantity' => 1,
                'rate' => null,
            ])
            ->assertHasNoErrors()
            ->assertSet('availability.data.price', '100.00');
    }

    // The results page, its Extras and the checkout must name the entry the same way on every site,
    // or a selection made on the Greek page is lost on reload and missing from the booking.
    #[Test]
    public function an_extra_picked_on_a_localized_results_page_stays_selected_and_is_booked()
    {
        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');
        $this->createMultisiteEntry();
        $this->createCheckoutEntry();

        $extra = ResrvExtra::factory()->create();
        ResrvEntry::whereItemId($this->originEntry->id())->extras()->attach($extra->id);

        Site::setCurrent('el');

        $results = Livewire::test(AvailabilityResults::class, ['entry' => $this->localizedEntry->id(), 'showExtras' => true])
            ->dispatch('availability-search-updated', [
                'dates' => [
                    'date_start' => $this->date->toISOString(),
                    'date_end' => $this->date->copy()->add(1, 'day')->toISOString(),
                ],
                'quantity' => 1,
                'rate' => null,
            ])
            ->assertHasNoErrors();

        // The Extras the Greek page renders, with the entry id its view hands it.
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="extras"/', $results->html(), $match));
        $child = ['entryId' => json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true)['data']['entryId'], 'data' => $results->get('data')];

        Livewire::test(Extras::class, $child)->call('toggleExtra', $extra->id);

        // Reloaded, the page still shows it selected.
        $this->assertTrue(Livewire::test(Extras::class, $child)->instance()->isExtraSelected($extra->id));

        $results->call('checkout')->assertHasNoErrors();
        $reservation = Reservation::latest('id')->first();

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertDatabaseHas('resrv_reservation_extra', ['reservation_id' => $reservation->id, 'extra_id' => $extra->id]);
    }

    #[Test]
    public function availability_results_component_finds_availability_when_using_origin_entry()
    {
        $this->createMultisiteEntry();

        // Stay on English site (default)
        Site::setCurrent('en');

        // Mount the component with the ORIGIN entry ID
        Livewire::test(AvailabilityResults::class, ['entry' => $this->originEntry->id()])
            ->dispatch('availability-search-updated', [
                'dates' => [
                    'date_start' => $this->date->toISOString(),
                    'date_end' => $this->date->copy()->add(1, 'day')->toISOString(),
                ],
                'quantity' => 1,
                'rate' => null,
            ])
            ->assertHasNoErrors()
            ->assertSet('availability.data.price', '100.00');
    }

    #[Test]
    public function resrv_search_scope_filters_localized_entries_correctly()
    {
        $this->createMultisiteEntry();

        // Create another entry without availability for contrast
        $noAvailabilityEntry = Entry::make()
            ->collection('rooms')
            ->locale('en')
            ->slug('no-availability-room')
            ->data([
                'title' => 'No Availability Room',
                'resrv_availability' => Str::random(6),
            ]);
        $noAvailabilityEntry->save();

        // Create its localization
        $noAvailabilityLocalized = $noAvailabilityEntry->makeLocalization('el');
        $noAvailabilityLocalized->slug('no-availability-room-el');
        $noAvailabilityLocalized->data([
            'title' => 'Δωμάτιο χωρίς διαθεσιμότητα',
            'resrv_availability' => $noAvailabilityEntry->get('resrv_availability'),
        ]);
        $noAvailabilityLocalized->save();

        // Switch to Greek site
        Site::setCurrent('el');

        // Query localized entries (Greek)
        $query = Entry::query()
            ->where('collection', 'rooms')
            ->where('site', 'el');

        $beforeScope = $query->get()->pluck('id')->all();

        // Should have 2 localized entries
        $this->assertCount(2, $beforeScope);
        $this->assertContains($this->localizedEntry->id(), $beforeScope);
        $this->assertContains($noAvailabilityLocalized->id(), $beforeScope);

        // Apply the ResrvSearch scope
        $values = ['resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
        ]];

        (new ResrvSearch)->apply($query, $values);

        $afterScope = $query->get()->pluck('id')->all();

        // After scope: only the localized entry with availability should remain
        // This is the key test - the scope should correctly map origin IDs back to localized IDs
        $this->assertCount(1, $afterScope);
        $this->assertContains($this->localizedEntry->id(), $afterScope);
        $this->assertNotContains($noAvailabilityLocalized->id(), $afterScope);
    }

    #[Test]
    public function resrv_search_scope_works_on_default_site_with_origin_entries()
    {
        $this->createMultisiteEntry();

        // Create another entry without availability
        $noAvailabilityEntry = Entry::make()
            ->collection('rooms')
            ->locale('en')
            ->slug('no-availability-room')
            ->data([
                'title' => 'No Availability Room',
                'resrv_availability' => Str::random(6),
            ]);
        $noAvailabilityEntry->save();

        // Stay on English site (default)
        Site::setCurrent('en');

        // Query origin entries (English)
        $query = Entry::query()
            ->where('collection', 'rooms')
            ->where('site', 'en');

        $beforeScope = $query->get()->pluck('id')->all();

        $this->assertCount(2, $beforeScope);
        $this->assertContains($this->originEntry->id(), $beforeScope);
        $this->assertContains($noAvailabilityEntry->id(), $beforeScope);

        // Apply the ResrvSearch scope
        $values = ['resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
        ]];

        (new ResrvSearch)->apply($query, $values);

        $afterScope = $query->get()->pluck('id')->all();

        // After scope: only the entry with availability should remain
        $this->assertCount(1, $afterScope);
        $this->assertContains($this->originEntry->id(), $afterScope);
        $this->assertNotContains($noAvailabilityEntry->id(), $afterScope);
    }

    #[Test]
    public function resrv_search_scope_handles_quantity_on_multisite()
    {
        $this->createMultisiteEntry();

        // Create an entry with 2 available
        $twoAvailableEntry = Entry::make()
            ->collection('rooms')
            ->locale('en')
            ->slug('two-available-room')
            ->data([
                'title' => 'Two Available Room',
                'resrv_availability' => Str::random(6),
            ]);
        $twoAvailableEntry->save();

        $twoAvailableLocalized = $twoAvailableEntry->makeLocalization('el');
        $twoAvailableLocalized->slug('two-available-room-el');
        $twoAvailableLocalized->data([
            'title' => 'Δωμάτιο με δύο διαθέσιμα',
            'resrv_availability' => $twoAvailableEntry->get('resrv_availability'),
        ]);
        $twoAvailableLocalized->save();

        // Create a rate for the two-available entry (reuse existing rate from same collection)
        $twoAvailableRate = Rate::where('collection', 'rooms')
            ->where('slug', 'default')
            ->first();

        // Create availability with 2 available using ORIGIN ID
        $this->createAvailabilityForEntry($twoAvailableEntry, 150, 2, $twoAvailableRate->id, 4);

        // Switch to Greek site
        Site::setCurrent('el');

        // Query for quantity 2
        $query = Entry::query()
            ->where('collection', 'rooms')
            ->where('site', 'el');

        $values = ['resrv_search:resrv_availability' => [
            'dates' => [
                'date_start' => $this->date,
                'date_end' => $this->date->copy()->add(1, 'day'),
            ],
            'quantity' => 2,
        ]];

        (new ResrvSearch)->apply($query, $values);

        $afterScope = $query->get()->pluck('id')->all();

        // Only the entry with 2 available should be returned
        $this->assertCount(1, $afterScope);
        $this->assertContains($twoAvailableLocalized->id(), $afterScope);
        $this->assertNotContains($this->localizedEntry->id(), $afterScope);
    }

    #[Test]
    public function availability_hooks_attach_live_availability_to_localized_entries()
    {
        $this->createMultisiteEntry();

        // Switch to Greek site
        Site::setCurrent('el');

        // Use the collection tag with resrv_search scope
        $collectionTag = (new CollectionTag)
            ->setParser(Antlers::parser())
            ->setContext([]);

        $collectionTag->setParameters([
            'collection' => 'rooms',
            'site' => 'el',
            'query_scope' => 'resrv_search',
            'resrv_search:resrv_availability' => [
                'dates' => [
                    'date_start' => $this->date,
                    'date_end' => $this->date->copy()->add(1, 'day'),
                ],
            ],
        ]);

        $returnedEntries = $collectionTag->index();

        // Should return the localized entry
        $this->assertCount(1, $returnedEntries);
        $this->assertEquals($this->localizedEntry->id(), $returnedEntries->first()->id());

        // The live_availability should be attached to the localized entry
        // This is the key assertion: the hook should correctly map origin IDs to localized entries
        $this->assertArrayHasKey('live_availability', $returnedEntries->first()->toArray());
        $this->assertEquals('100.00', $returnedEntries->first()->get('live_availability')['price']);
    }

    #[Test]
    public function availability_hooks_attach_live_availability_to_origin_entries()
    {
        $this->createMultisiteEntry();

        // Stay on English site (default)
        Site::setCurrent('en');

        // Use the collection tag with resrv_search scope
        $collectionTag = (new CollectionTag)
            ->setParser(Antlers::parser())
            ->setContext([]);

        $collectionTag->setParameters([
            'collection' => 'rooms',
            'site' => 'en',
            'query_scope' => 'resrv_search',
            'resrv_search:resrv_availability' => [
                'dates' => [
                    'date_start' => $this->date,
                    'date_end' => $this->date->copy()->add(1, 'day'),
                ],
            ],
        ]);

        $returnedEntries = $collectionTag->index();

        // Should return the origin entry
        $this->assertCount(1, $returnedEntries);
        $this->assertEquals($this->originEntry->id(), $returnedEntries->first()->id());

        // The live_availability should be attached to the origin entry
        $this->assertArrayHasKey('live_availability', $returnedEntries->first()->toArray());
        $this->assertEquals('100.00', $returnedEntries->first()->get('live_availability')['price']);
    }

    #[Test]
    public function cutoff_tag_reads_the_origin_rules_for_a_localized_entry()
    {
        $this->createMultisiteEntry();

        Config::set('resrv-config.enable_cutoff_rules', true);
        $resrvEntry = ResrvEntry::whereItemId($this->originEntry->id());
        $resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
            ],
        ];
        $resrvEntry->save();

        Site::setCurrent('el');

        // A localized page passes its own id from the context, not the origin's.
        $tag = (new ResrvTag)
            ->setParser(Antlers::parser())
            ->setContext(['id' => $this->localizedEntry->id()]);
        $tag->setParameters([]);

        $result = $tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('13:00', $result['cutoff_time']);
    }

    #[Test]
    public function fixed_pricing_augments_the_origin_packages_on_a_localized_entry()
    {
        $this->createMultisiteEntry();

        FixedPricing::create(['statamic_id' => $this->originEntry->id(), 'days' => 3, 'price' => 250]);

        $field = (new Field('resrv_fixed_pricing', ['type' => 'resrv_fixed_pricing']))
            ->setParent($this->localizedEntry);

        $packages = $field->fieldtype()->augment(null);

        $this->assertCount(1, $packages);
        $this->assertEquals(3, $packages[0]['days']);
        $this->assertEquals('250.00', $packages[0]['price']);
    }

    #[Test]
    public function extras_augment_the_origin_extras_on_a_localized_entry()
    {
        $this->createMultisiteEntry();

        $extra = ResrvExtra::factory()->create(['slug' => 'breakfast']);
        ResrvEntry::whereItemId($this->originEntry->id())->extras()->attach($extra->id);

        $origin = $this->augment('resrv_extras', $this->originEntry);

        $this->assertSame(['breakfast'], array_keys($origin));
        $this->assertSame($origin, $this->augment('resrv_extras', $this->localizedEntry));
    }

    #[Test]
    public function options_augment_the_origin_options_on_a_localized_entry()
    {
        $this->createMultisiteEntry();

        Option::factory()->create(['item_id' => $this->originEntry->id(), 'slug' => 'transfer']);

        $origin = $this->augment('resrv_options', $this->originEntry);

        $this->assertSame(['transfer'], array_keys($origin));
        $this->assertSame($origin, $this->augment('resrv_options', $this->localizedEntry));
    }

    #[Test]
    public function cutoff_augments_the_origin_rules_on_a_localized_entry()
    {
        $this->createMultisiteEntry();

        Config::set('resrv-config.enable_cutoff_rules', true);
        $rules = ['enable_cutoff' => true, 'default_starting_time' => '16:00', 'default_cutoff_hours' => 3];
        $resrvEntry = ResrvEntry::whereItemId($this->originEntry->id());
        $resrvEntry->options = ['cutoff_rules' => $rules];
        $resrvEntry->save();

        $origin = $this->augment('resrv_cutoff', $this->originEntry, $rules);

        $this->assertSame($rules, $origin);
        $this->assertSame($origin, $this->augment('resrv_cutoff', $this->localizedEntry, $rules));
    }

    protected function augment(string $fieldtype, $entry, $value = null)
    {
        return (new Field($fieldtype, ['type' => $fieldtype]))
            ->setParent($entry)
            ->fieldtype()
            ->augment($value);
    }
}
