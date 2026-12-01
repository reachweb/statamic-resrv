<?php

namespace Reach\StatamicResrv\Tests\Unit;

use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Livewire\Extras;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

class BookingSessionTest extends TestCase
{
    protected function bookingSession(): BookingSession
    {
        return app(BookingSession::class);
    }

    public function test_search_is_empty_when_the_visitor_has_not_searched()
    {
        $this->assertSame([], $this->bookingSession()->search());
    }

    public function test_search_returns_the_stored_array()
    {
        $search = [
            'dates' => ['date_start' => '2026-12-02', 'date_end' => '2026-12-04'],
            'quantity' => 2,
            'rate' => '5',
            'customer' => ['adults' => 2],
        ];

        session([BookingSession::SEARCH => $search]);

        $this->assertSame($search, $this->bookingSession()->search());
    }

    // v6.6.0 and earlier stored the form object itself, through Livewire's #[Session].
    public function test_search_reads_the_form_object_v6_6_stored_as_an_array()
    {
        $form = new AvailabilityData(new AvailabilitySearch, 'data');
        $form->dates = ['date_start' => '2026-12-02', 'date_end' => '2026-12-04'];
        $form->quantity = 3;
        $form->rate = 'any';
        $form->customer = ['adults' => 2];

        session([BookingSession::SEARCH => $form]);

        $this->assertSame([
            'dates' => ['date_start' => '2026-12-02', 'date_end' => '2026-12-04'],
            'quantity' => 3,
            'rate' => 'any',
            'customer' => ['adults' => 2],
        ], $this->bookingSession()->search());
    }

    public function test_an_add_on_selection_is_read_only_by_the_entry_that_owns_it()
    {
        $extra = ['id' => 7, 'price' => '10.00', 'name' => 'Wifi', 'quantity' => 1];
        $option = ['id' => 3, 'value' => 9, 'price' => '30.00', 'optionName' => 'Board', 'valueName' => 'Breakfast'];

        session([
            BookingSession::EXTRAS => ['entry' => 'entry-a', 'extras' => [7 => $extra]],
            BookingSession::OPTIONS => ['entry' => 'entry-a', 'options' => [3 => $option]],
        ]);

        $this->assertSame([7 => $extra], $this->bookingSession()->extras('entry-a'));
        $this->assertSame([3 => $option], $this->bookingSession()->options('entry-a'));

        $this->assertSame([], $this->bookingSession()->extras('entry-b'));
        $this->assertSame([], $this->bookingSession()->options('entry-b'));
    }

    // Visitors mid-checkout during the deploy keep their add-ons: v6.6.0 and earlier stored the
    // selection without an owner, as an array or as the form object.
    public function test_an_add_on_selection_without_an_owner_belongs_to_any_entry()
    {
        $extra = ['id' => 7, 'price' => '10.00', 'name' => 'Wifi', 'quantity' => 1];
        $option = ['id' => 3, 'value' => 9, 'price' => '30.00', 'optionName' => 'Board', 'valueName' => 'Breakfast'];

        $form = new EnabledExtras(new Extras, 'enabledExtras');
        $form->extras = collect([7 => $extra]);

        session([
            BookingSession::EXTRAS => $form,
            BookingSession::OPTIONS => ['options' => [3 => $option]],
        ]);

        $this->assertSame([7 => $extra], $this->bookingSession()->extras('entry-b'));
        $this->assertSame([3 => $option], $this->bookingSession()->options('entry-b'));
    }

    public function test_the_cart_is_read_only_by_the_entry_that_owns_it()
    {
        $selections = [['date_start' => '2026-12-02', 'date_end' => '2026-12-04', 'rate_id' => 5, 'quantity' => 1, 'price' => '100.00', 'rate_label' => 'Standard']];

        session([BookingSession::CART => $selections]);

        $this->assertSame([], $this->bookingSession()->cart('entry-a'));

        session([BookingSession::CART_OWNER => 'entry-a']);

        $this->assertSame($selections, $this->bookingSession()->cart('entry-a'));
        $this->assertSame([], $this->bookingSession()->cart('entry-b'));
    }

    // A localized page and the checkout (which books the default-site id) read the same state.
    public function test_a_localized_entry_reads_the_state_of_its_default_site_entry()
    {
        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'el' => ['name' => 'Greek', 'url' => 'http://localhost/el/', 'locale' => 'el_GR'],
        ]);

        Collection::make('rooms')->routes('/{slug}')->sites(['en', 'el'])->save();

        $origin = Entry::make()->collection('rooms')->locale('en')->slug('room')->data(['title' => 'Room']);
        $origin->save();
        $localized = $origin->makeLocalization('el')->slug('room-el')->data(['title' => 'Δωμάτιο']);
        $localized->save();

        $extra = ['id' => 7, 'price' => '10.00', 'name' => 'Wifi', 'quantity' => 1];
        $selections = [['date_start' => '2026-12-02', 'date_end' => '2026-12-04', 'rate_id' => 5, 'quantity' => 1, 'price' => '100.00', 'rate_label' => 'Standard']];

        session([
            BookingSession::EXTRAS => ['entry' => $origin->id(), 'extras' => [7 => $extra]],
            BookingSession::CART => $selections,
            BookingSession::CART_OWNER => $origin->id(),
        ]);

        $this->assertSame([7 => $extra], $this->bookingSession()->extras($localized->id()));
        $this->assertSame($selections, $this->bookingSession()->cart($localized->id()));
    }
}
