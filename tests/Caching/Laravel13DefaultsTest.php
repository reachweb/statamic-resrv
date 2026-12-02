<?php

namespace Reach\StatamicResrv\Tests\Caching;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityCollection;
use Reach\StatamicResrv\Livewire\AvailabilityControl;
use Reach\StatamicResrv\Livewire\AvailabilityList;
use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\CheckoutForm;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Options;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\ExtraCategory;
use Reach\StatamicResrv\Models\Option;
use Reach\StatamicResrv\Models\OptionValue;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Scopes\ResrvSearch;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Entry;

/**
 * End-to-end Livewire coverage under Laravel 13's default session and cache settings:
 * - `session.driver = 'file'` with `session.serialization = 'json'`
 * - serializing cache store with `cache.serializable_classes = false`
 *
 * The default test suite uses the in-memory `array` session and non-serializing `array`
 * cache stores, both of which hide JSON session round-trips and `__PHP_Incomplete_Class`
 * cache reads.
 */
class Laravel13DefaultsTest extends TestCase
{
    use CreatesEntries;

    protected $date;

    /** @var array<int, string> */
    protected array $cacheKeysWritten = [];

    protected function sessionPath(): string
    {
        return sys_get_temp_dir().'/resrv-l13-sessions-'.getmypid();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('session.driver', 'file');
        $app['config']->set('session.files', $this->sessionPath());
        $app['config']->set('session.serialization', 'json');
        // setUp() travels to noon, but the session file keeps the real time as its mtime, which
        // the file handler compares with now() minus the lifetime. A day covers any real time.
        $app['config']->set('session.lifetime', 60 * 24);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array.serialize', true);
        $app['config']->set('cache.serializable_classes', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        File::ensureDirectoryExists($this->sessionPath());
        File::cleanDirectory($this->sessionPath());

        Cache::flush();

        Event::listen(KeyWritten::class, fn (KeyWritten $event) => $this->cacheKeysWritten[] = $event->key);

        $this->date = now()->addDay()->setTime(12, 0, 0);
        $this->travelTo(today()->setHour(12));

        Blueprint::setDirectory(__DIR__.'/../../resources/blueprints');

        $checkoutEntry = $this->makeStatamicWithoutResrvAvailabilityField(['title' => 'Checkout']);
        $checkoutCompleteEntry = $this->makeStatamicWithoutResrvAvailabilityField(['title' => 'Checkout Complete']);

        config([
            'resrv-config.checkout_entry' => $checkoutEntry->id(),
            'resrv-config.checkout_completed_entry' => $checkoutCompleteEntry->id(),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sessionPath());

        parent::tearDown();
    }

    /**
     * No Livewire computed property is persisted to the cache: with serializable_classes = false,
     * cached models, entries and collections come back as __PHP_Incomplete_Class.
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->assertSame([], preg_grep('/^lw_computed\./', $this->cacheKeysWritten), 'Livewire persisted a computed property to the cache.');
    }

    /**
     * Flush the session to disk via Laravel's JSON serializer and reload it into memory,
     * mimicking the next HTTP / Livewire request on a real file-backed session.
     */
    protected function roundTripSession(): void
    {
        $store = app('session')->driver();
        $id = $store->getId();
        $store->save();

        $store->flush();
        $store->setId($id);
        $store->start();
    }

    public function test_environment_uses_json_file_sessions_and_hardened_cache(): void
    {
        session(['probe_obj' => (object) ['foo' => 'bar']]);
        $this->roundTripSession();

        // JSON serialization turns objects into plain associative arrays on reload.
        $this->assertSame(['foo' => 'bar'], session('probe_obj'));

        // Hardened cache returns non-allowlisted Eloquent models as __PHP_Incomplete_Class.
        $extra = Extra::factory()->create();
        Cache::put('probe_extra', $extra, 60);

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::get('probe_extra'));
    }

    public function test_search_results_extras_toggle_and_checkout_flow_under_laravel_13_defaults(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);

        $category = ExtraCategory::factory()->create(['published' => true]);
        $extra = Extra::factory()->create([
            'name' => 'Snorkel Gear',
            'price' => '15.00',
            'price_type' => 'fixed',
            'category_id' => $category->id,
        ]);
        $customExtra = Extra::factory()->custom()->create([
            'name' => 'Per-Adult Transfer',
            'override_label' => null,
            'price' => '10.00',
            'category_id' => $category->id,
        ]);

        ResrvEntry::whereItemId($entry->id())->extras()->attach([$extra->id, $customExtra->id]);

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        // 1. Visitor searches via AvailabilitySearch with dates + customer guest count.
        Livewire::test(AvailabilitySearch::class, ['entry' => $entry->id()])
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->set('data.customer', ['adults' => 2])
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $storedSearch = session('resrv-search');
        $this->assertIsArray($storedSearch);
        $this->assertSame(['date_start' => $dateStart, 'date_end' => $dateEnd], $storedSearch['dates']);
        $this->assertSame(['adults' => 2], $storedSearch['customer']);

        // 2. Results page mounts from JSON session, renders with extras enabled.
        $results = Livewire::test(AvailabilityResults::class, [
            'entry' => $entry->id(),
            'showExtras' => true,
        ])
            ->assertHasNoErrors()
            ->assertSet('data.dates.date_start', $dateStart);

        $this->roundTripSession();

        // 3. Extras component mounts (just like availability-results.blade.php passes :data="$this->data"),
        //    then handles toggleExtra and the results event on subsequent requests (warm cache + JSON session).
        $extras = Livewire::test(Extras::class, [
            'entryId' => $entry->id(),
            'data' => $results->get('data'),
        ])
            ->assertSee('Snorkel Gear')
            ->assertSee('Per-Adult Transfer')
            ->call('toggleExtra', $extra->id)
            ->assertHasNoErrors();

        $this->assertTrue($extras->instance()->isExtraSelected($extra->id));
        $this->assertSame('20.00', $extras->instance()->extras->firstWhere('id', $customExtra->id)->price->format());

        // The results component hands Extras its search with the 'availability-results-updated' event.
        $this->roundTripSession();
        $extras->dispatch('availability-results-updated', entryId: $entry->id(), search: $results->get('data')->toArray())->assertHasNoErrors();

        $this->roundTripSession();

        $storedExtras = session('resrv-extras');
        $this->assertIsArray($storedExtras);
        $this->assertArrayHasKey('extras', $storedExtras);
        $this->assertSame((int) $extra->id, $storedExtras['extras'][$extra->id]['id']);
        // The selection names its entry, so the checkout for this entry reads it back.
        $this->assertSame($entry->id(), $storedExtras['entry']);
        $this->assertArrayHasKey($extra->id, app(BookingSession::class)->extras($entry->id()));

        // 4. Parent results receives extras-updated and proceeds to checkout.
        $results->dispatch('extras-updated', $storedExtras['extras'])
            ->call('checkout')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $reservation = Reservation::firstOrFail();
        $this->assertSame($reservation->id, session('resrv_reservation'));

        // 5. Checkout with enableExtrasStep=false initializes extras from the JSON session.
        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertTrue($checkout->get('enabledExtras.extras')->has($extra->id));
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 1,
            'price' => '15.00',
        ]);
        $this->assertSame('215.00', $reservation->fresh()->total->format());

        // 6. CheckoutForm renders and submits cleanly under hardened cache.
        Livewire::test(CheckoutForm::class, ['reservation' => $reservation->fresh()])
            ->set('form', [
                'email' => 'guest@example.com',
                'repeat_email' => 'guest@example.com',
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'phone' => '1234567890',
            ])
            ->call('submit')
            ->assertHasNoErrors();
    }

    public function test_search_results_options_select_and_checkout_flow_under_laravel_13_defaults(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed()->state(['name' => 'Sea View', 'price' => '25.00']), 'values')
            ->create(['item_id' => $entry->id(), 'name' => 'Cabin View']);
        $optionValue = $option->values->first();

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        Livewire::test(AvailabilitySearch::class, ['entry' => $entry->id()])
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $results = Livewire::test(AvailabilityResults::class, [
            'entry' => $entry->id(),
            'showOptions' => true,
        ])
            ->assertHasNoErrors();

        $this->roundTripSession();

        $options = Livewire::test(Options::class, [
            'entryId' => $entry->id(),
            'data' => $results->get('data'),
        ])
            ->assertSee('Cabin View')
            ->assertSee('Sea View')
            ->call('selectOption', $option->id, $optionValue->id)
            ->assertHasNoErrors();

        $this->assertTrue($options->instance()->isOptionValueSelected($option->id, $optionValue->id));

        // The results component hands Options its search with the 'availability-results-updated' event.
        $this->roundTripSession();
        $options->dispatch('availability-results-updated', entryId: $entry->id(), search: $results->get('data')->toArray())->assertHasNoErrors();

        $this->roundTripSession();

        $storedOptions = session('resrv-options');
        $this->assertIsArray($storedOptions);
        $this->assertArrayHasKey('options', $storedOptions);
        $this->assertSame($optionValue->id, $storedOptions['options'][$option->id]['value']);
        $this->assertSame($entry->id(), $storedOptions['entry']);
        $this->assertArrayHasKey($option->id, app(BookingSession::class)->options($entry->id()));

        $results->dispatch('options-updated', $storedOptions['options'])
            ->call('checkout')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $reservation = Reservation::firstOrFail();

        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertTrue($checkout->get('enabledOptions.options')->has($option->id));
        $this->assertDatabaseHas('resrv_reservation_option', [
            'reservation_id' => $reservation->id,
            'option_id' => $option->id,
            'value' => $optionValue->id,
        ]);
        $this->assertSame('225.00', $reservation->fresh()->total->format());
    }

    public function test_availability_collection_list_control_and_search_scope_under_laravel_13_defaults(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 80, available: 3, collection: 'rooms');

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        // 1. Search and persist to JSON file session.
        Livewire::test(AvailabilitySearch::class)
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->set('data.customer', ['adults' => 2])
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        // 2. AvailabilityCollection restores search from JSON session and lists the entry.
        $collection = Livewire::test(AvailabilityCollection::class, ['collection' => 'rooms'])
            ->assertHasNoErrors();

        $this->assertCount(1, $collection->instance()->rows);
        $this->assertSame($entry->id(), $collection->instance()->rows->first()['id']);

        $this->roundTripSession();

        // 3. AvailabilityList restores search from JSON session.
        $list = Livewire::test(AvailabilityList::class, ['entry' => $entry->id()])
            ->assertHasNoErrors();

        $this->assertNotEmpty($list->get('availableDates'));

        $this->roundTripSession();

        // 4. AvailabilityControl loads from JSON session, updates, and persists back.
        Livewire::test(AvailabilityControl::class)
            ->assertSet('data.dates.date_start', $dateStart)
            ->assertSet('data.customer.adults', 2)
            ->set('data.customer', ['adults' => 3])
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('availability-search-updated');

        $this->roundTripSession();

        $this->assertSame(['adults' => 3], session('resrv-search')['customer']);

        // 5. ResrvSearch query scope accepts the plain array from session('resrv-search').
        $query = Entry::query()->where('collection', 'rooms');
        (new ResrvSearch)->apply($query, ['resrv_search:resrv_availability' => session('resrv-search')]);
        $matchedIds = $query->get()->map->id()->all();
        $this->assertSame([$entry->id()], $matchedIds);
    }

    public function test_multi_results_flow_with_extras_and_options_under_laravel_13_defaults(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5, collection: 'cabins', rateSlug: 'standard');
        $rateA = Rate::forEntry($entry->id())->first();
        $rateB = $this->createRateForEntry($entry, ['slug' => 'deluxe', 'title' => 'Deluxe']);
        $this->createAvailabilityForEntry($entry, 150, 5, $rateB->id, 10);

        $extra = Extra::factory()->create([
            'name' => 'Port Fee',
            'price' => '12.00',
            'price_type' => 'fixed',
        ]);
        ResrvEntry::whereItemId($entry->id())->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed()->state(['name' => 'Upper Deck', 'price' => '30.00']), 'values')
            ->create(['item_id' => $entry->id(), 'name' => 'Deck']);
        $optionValue = $option->values->first();

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        // 1. Search persisted to JSON session.
        Livewire::test(AvailabilitySearch::class, ['entry' => $entry->id(), 'rates' => true])
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        // 2. Multi-results adds two selections into resrv-multi-selections.
        Livewire::test(AvailabilityMultiResults::class, [
            'entry' => $entry->id(),
            'showExtras' => true,
            'showOptions' => true,
        ])
            ->assertHasNoErrors()
            ->call('updateRateQuantity', $rateA->id, 1)
            ->call('updateRateQuantity', $rateB->id, 1)
            ->call('addSelections')
            ->assertHasNoErrors();

        $this->roundTripSession();

        // 3. Extras + Options children select add-ons for the multi-cart (pricing the cart from the session).
        Livewire::test(Extras::class, [
            'entryId' => $entry->id(),
            'useMultiSelections' => true,
        ])
            ->call('toggleExtra', $extra->id)
            ->assertHasNoErrors();

        $this->roundTripSession();

        Livewire::test(Options::class, [
            'entryId' => $entry->id(),
            'useMultiSelections' => true,
        ])
            ->call('selectOption', $option->id, $optionValue->id)
            ->assertHasNoErrors();

        $this->roundTripSession();

        // 4. Reload multi-results from JSON session (restoring search, selections, extras, options) and checkout.
        Livewire::test(AvailabilityMultiResults::class, [
            'entry' => $entry->id(),
            'showExtras' => true,
            'showOptions' => true,
        ])
            ->assertHasNoErrors()
            ->assertCount('selections', 2)
            ->call('checkout')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $parent = Reservation::where('type', 'parent')->firstOrFail();
        $this->assertSame($parent->id, session('resrv_reservation'));

        // 5. Checkout picks up both extras and options from JSON session.
        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertTrue($checkout->get('enabledExtras.extras')->has($extra->id));
        $this->assertTrue($checkout->get('enabledOptions.options')->has($option->id));
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $parent->id,
            'extra_id' => $extra->id,
        ]);
        $this->assertDatabaseHas('resrv_reservation_option', [
            'reservation_id' => $parent->id,
            'option_id' => $option->id,
            'value' => $optionValue->id,
        ]);
    }

    public function test_extras_and_options_for_a_reservation_work_under_hardened_cache(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);
        $category = ExtraCategory::factory()->create(['published' => true]);
        $extra = Extra::factory()->create([
            'name' => 'Kayak Rental',
            'price' => '20.00',
            'price_type' => 'fixed',
            'category_id' => $category->id,
        ]);
        ResrvEntry::whereItemId($entry->id())->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed()->state(['name' => 'Balcony', 'price' => '40.00']), 'values')
            ->create(['item_id' => $entry->id(), 'name' => 'Suite Type']);
        $optionValue = $option->values->first();

        $reservation = Reservation::factory()->create([
            'item_id' => $entry->id(),
            'price' => '100.00',
            'payment' => '100.00',
        ]);

        // Mount renders the add-on lists and the actions read them again on the next request;
        // assertPostConditions() fails if either was persisted to the cache.
        Livewire::test(Extras::class, ['reservation' => $reservation])
            ->assertSee('Kayak Rental')
            ->call('toggleExtra', $extra->id)
            ->call('updateExtraQuantity', $extra->id, 2)
            ->assertHasNoErrors();

        Livewire::test(Options::class, ['reservation' => $reservation])
            ->assertSee('Suite Type')
            ->call('selectOption', $option->id, $optionValue->id)
            ->assertHasNoErrors();
    }

    public function test_subclasses_inherit_session_form_persistence_under_laravel_13_defaults(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);
        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        $customSearch = new class extends AvailabilitySearch
        {
            public function setGuests(int $adults): void
            {
                $this->data->customer['adults'] = $adults;
            }
        };

        $customResults = new class extends AvailabilityResults {};

        Livewire::test($customSearch::class, ['entry' => $entry->id()])
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->call('setGuests', 3)
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $this->assertSame(3, session('resrv-search')['customer']['adults']);

        Livewire::test($customResults::class, ['entry' => $entry->id()])
            ->assertHasNoErrors()
            ->assertSet('data.dates.date_start', $dateStart)
            ->assertSet('data.customer.adults', 3);
    }
}
