<?php

namespace Reach\StatamicResrv\Tests\Caching;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Reach\StatamicResrv\Livewire\AvailabilityResults;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Checkout;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Livewire\Options;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\Option;
use Reach\StatamicResrv\Models\OptionValue;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Blueprint;

/**
 * Ensures sites keeping the pre-Laravel 13 settings (`session.serialization = 'php'`
 * and `cache.serializable_classes = true`) continue working identically, including
 * reading legacy object-shaped session entries during a rolling deploy.
 */
class LegacySerializationDefaultsTest extends TestCase
{
    use CreatesEntries;

    protected $date;

    protected function sessionPath(): string
    {
        return sys_get_temp_dir().'/resrv-legacy-sessions-'.getmypid();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('session.driver', 'file');
        $app['config']->set('session.files', $this->sessionPath());
        $app['config']->set('session.serialization', 'php');
        // setUp() travels to noon, but the session file keeps the real time as its mtime, which
        // the file handler compares with now() minus the lifetime. A day covers any real time.
        $app['config']->set('session.lifetime', 60 * 24);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array.serialize', true);
        $app['config']->set('cache.serializable_classes', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        File::ensureDirectoryExists($this->sessionPath());
        File::cleanDirectory($this->sessionPath());

        Cache::flush();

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

    protected function roundTripSession(): void
    {
        $store = app('session')->driver();
        $id = $store->getId();
        $store->save();

        $store->flush();
        $store->setId($id);
        $store->start();
    }

    public function test_full_flow_works_with_php_sessions_and_serializable_classes_enabled(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);

        $extra = Extra::factory()->create([
            'name' => 'Late Checkout',
            'price' => '15.00',
            'price_type' => 'fixed',
        ]);
        ResrvEntry::whereItemId($entry->id())->extras()->attach($extra->id);

        $option = Option::factory()
            ->notRequired()
            ->has(OptionValue::factory()->fixed()->state(['name' => 'Breakfast', 'price' => '20.00']), 'values')
            ->create(['item_id' => $entry->id(), 'name' => 'Board']);
        $optionValue = $option->values->first();

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        Livewire::test(AvailabilitySearch::class, ['entry' => $entry->id()])
            ->set('data.dates', ['date_start' => $dateStart, 'date_end' => $dateEnd])
            ->set('data.customer', ['adults' => 2])
            ->call('search')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $results = Livewire::test(AvailabilityResults::class, [
            'entry' => $entry->id(),
            'showExtras' => true,
            'showOptions' => true,
        ])->assertHasNoErrors();

        $this->roundTripSession();

        Livewire::test(Extras::class, ['entryId' => $entry->id(), 'data' => $results->get('data')])
            ->call('toggleExtra', $extra->id)
            ->assertHasNoErrors();

        Livewire::test(Options::class, ['entryId' => $entry->id(), 'data' => $results->get('data')])
            ->call('selectOption', $option->id, $optionValue->id)
            ->assertHasNoErrors();

        $this->roundTripSession();

        $storedExtras = session('resrv-extras')['extras'];
        $storedOptions = session('resrv-options')['options'];

        $results
            ->dispatch('extras-updated', $storedExtras)
            ->dispatch('options-updated', $storedOptions)
            ->call('checkout')
            ->assertHasNoErrors();

        $this->roundTripSession();

        $reservation = Reservation::firstOrFail();

        $checkout = Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertTrue($checkout->get('enabledExtras.extras')->has($extra->id));
        $this->assertTrue($checkout->get('enabledOptions.options')->has($option->id));
        $this->assertSame('235.00', $reservation->fresh()->total->format());
    }

    public function test_components_accept_legacy_object_shaped_session_payloads(): void
    {
        $entry = $this->makeStatamicItemWithAvailability(price: 100, available: 5);

        $extra = Extra::factory()->create([
            'name' => 'Wi-Fi',
            'price' => '10.00',
            'price_type' => 'fixed',
        ]);
        ResrvEntry::whereItemId($entry->id())->extras()->attach($extra->id);

        $dateStart = $this->date->toDateString();
        $dateEnd = $this->date->copy()->addDays(2)->toDateString();

        // A visitor session written before upgrading: Livewire's #[Session] stored the form
        // objects themselves, each holding the component that wrote it.
        $search = new AvailabilityData(new AvailabilitySearch, 'data');
        $search->dates = ['date_start' => $dateStart, 'date_end' => $dateEnd];
        $search->customer = ['adults' => 2];

        $extras = new EnabledExtras(new Extras, 'enabledExtras');
        $extras->extras = collect([
            (int) $extra->id => [
                'id' => (int) $extra->id,
                'price' => '10.00',
                'name' => 'Wi-Fi',
                'quantity' => 1,
            ],
        ]);

        session(['resrv-search' => $search, 'resrv-extras' => $extras]);

        $this->roundTripSession();

        $this->assertInstanceOf(AvailabilityData::class, session('resrv-search'));
        $this->assertSame([
            'dates' => ['date_start' => $dateStart, 'date_end' => $dateEnd],
            'quantity' => 1,
            'rate' => null,
            'customer' => ['adults' => 2],
        ], app(BookingSession::class)->search());

        Livewire::test(AvailabilityResults::class, ['entry' => $entry->id()])
            ->assertHasNoErrors()
            ->assertSet('data.dates.date_start', $dateStart)
            ->assertSet('data.customer.adults', 2);

        // Results only read the search; a search bar's dehydrate rewrites it as a plain array.
        Livewire::test(AvailabilitySearch::class, ['entry' => $entry->id()])
            ->assertSet('data.customer.adults', 2);

        $this->assertIsArray(session('resrv-search'));
        $this->assertSame(2, session('resrv-search')['customer']['adults']);

        // Checkout reads the legacy object-shaped resrv-extras cleanly.
        $reservation = Reservation::factory()->create([
            'item_id' => $entry->id(),
            'date_start' => $dateStart,
            'date_end' => $dateEnd,
            'price' => '200.00',
            'payment' => '200.00',
        ]);
        session(['resrv_reservation' => $reservation->id, 'resrv-extras' => $extras]);
        $this->roundTripSession();

        $this->assertInstanceOf(EnabledExtras::class, session('resrv-extras'));

        Livewire::test(Checkout::class, ['enableExtrasStep' => false])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $this->assertSame('210.00', $reservation->fresh()->total->format());
    }
}
