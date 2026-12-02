<?php

namespace Reach\StatamicResrv\Tests\Browser;

use Laravel\Dusk\Browser;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Extra;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Statamic\Facades\Entry;

/**
 * An extra picked next to the results belongs to the visitor until they book: it survives a
 * reload, and a results page that renders no Extras component (the all-rates listing) leaves it
 * alone, so the checkout books it, priced for the rate actually booked.
 *
 * Fixture: the two-rate `multi` entry with a relative extra (half the stay's price). Over two
 * nights the `default` rate costs 100 (extra 50.00) and the `children` rate, set to 30 a night
 * here, 60 (extra 30.00).
 */
class AddonSelectionTest extends BrowserTestCase
{
    public function test_a_selected_extra_survives_a_reload_and_is_booked_at_the_booked_rates_price(): void
    {
        $entry = Entry::query()->where('collection', 'pages')->where('slug', 'multi')->first();
        $default = Rate::where('collection', 'pages')->where('slug', 'default')->firstOrFail();
        $children = Rate::where('collection', 'pages')->where('slug', 'children')->firstOrFail();

        Availability::where('statamic_id', $entry->id())->where('rate_id', $children->id)->update(['price' => 30]);

        $extra = Extra::factory()->relative()->create(['name' => 'Late checkout', 'slug' => 'late-checkout']);
        ResrvEntry::whereItemId($entry->id())->extras()->attach($extra->id);

        $start = today()->addDays(5)->toDateString();
        $end = today()->addDays(7)->toDateString();

        $this->browse(function (Browser $browser) use ($default, $children, $extra, $start, $end) {
            // 1. Search two nights under the default rate; the results render the Extras component.
            $browser->visit('/__t/results-addons/multi')
                ->waitFor('#availability-search-rate')
                ->select('#availability-search-rate', (string) $default->id)
                ->waitUsing(5, 100, fn () => $browser->value('#availability-search-rate') === (string) $default->id);

            $browser->script(<<<JS
                const c = window.Livewire.all().find(x => x.name === 'availability-search');
                window.Livewire.find(c.id).set('data.dates', { date_start: '$start', date_end: '$end' });
            JS);

            $browser->waitForText('Late checkout');

            $this->assertStringContainsString('50.00', $this->extraRow($browser), 'The extra is priced for the default rate.');

            // 2. Pick it. The results total includes it once the Extras component has told the
            //    results component, a round trip after it saved the selection.
            $browser->script('Array.from(document.querySelectorAll("label")).find(l => l.textContent.includes("Late checkout")).click();');
            $browser->waitForText('150.00');

            // 3. A reload restores it.
            $browser->refresh()->waitForText('Late checkout');

            $this->assertTrue($this->extraIsChecked($browser), 'The extra is still selected after a reload.');
            $browser->waitForText('150.00');

            // 4. "Any rate" shows the all-rates listing, which renders no Extras component, and a
            //    reload mounts that listing afresh.
            $browser->select('#availability-search-rate', 'any')
                ->waitFor('[wire\\:click^="checkoutRate"]')
                ->refresh()
                ->waitFor('[wire\\:click^="checkoutRate"]')
                ->assertDontSee('Late checkout');

            // 5. Book the children rate from its card.
            $browser->click("[wire\\:click=\"checkoutRate('{$children->id}')\"]")
                ->waitForLocation('/checkout')
                ->waitFor('[wire\\:click="handleFirstStep()"]')
                ->waitForText('Late checkout');

            $this->assertTrue($this->extraIsChecked($browser), 'The checkout restores the extra picked next to the results.');
            $this->assertStringContainsString('30.00', $this->extraRow($browser), 'The checkout prices the extra for the booked rate.');

            // The Extras component hands its selection to the checkout a round trip after it renders.
            $browser->waitUsing(5, 100, fn () => in_array((string) $extra->id, $browser->script(<<<'JS'
                const c = window.Livewire.all().find(x => x.name === 'checkout');
                return Object.keys(window.Livewire.find(c.id).get('enabledExtras.extras') || {});
            JS)[0], true));

            $browser->click('[wire\\:click="handleFirstStep()"]')
                ->waitFor('#first_name', 10);
        });

        $reservation = Reservation::latest('id')->firstOrFail();

        $this->assertSame((int) $children->id, (int) $reservation->rate_id);
        $this->assertDatabaseHas('resrv_reservation_extra', [
            'reservation_id' => $reservation->id,
            'extra_id' => $extra->id,
            'quantity' => 1,
            'price' => '30.00',
        ]);
        $this->assertSame('90.00', $reservation->fresh()->total->format());
    }

    private function extraRow(Browser $browser): string
    {
        return $browser->script('return Array.from(document.querySelectorAll("label")).find(l => l.textContent.includes("Late checkout")).closest("[wire\\\\:key^=extra-]").textContent;')[0];
    }

    private function extraIsChecked(Browser $browser): bool
    {
        return $browser->script('return Array.from(document.querySelectorAll("label")).find(l => l.textContent.includes("Late checkout")).querySelector("input").checked;')[0];
    }
}
