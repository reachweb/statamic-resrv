<?php

namespace Reach\StatamicResrv\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Facades\Price;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Livewire\Forms\EnabledOptions;
use Reach\StatamicResrv\Support\AddonQuote;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Traits\HandlesMultisiteIds;
use Statamic\Entries\Entry;
use Statamic\Support\Traits\Hookable;

class AvailabilityMultiResults extends Component
{
    use HandlesMultisiteIds,
        Hookable,
        Traits\HandlesAvailabilityQueries,
        Traits\HandlesCutoffValidation,
        Traits\HandlesPricing,
        Traits\HandlesReservationQueries,
        Traits\HandlesStatamicQueries;

    public string $view = 'availability-multi-results';

    #[Locked]
    public string $entryId;

    #[Locked]
    public Collection $availability;

    public AvailabilityData $data;

    #[Locked]
    public bool $rates = true;

    #[Locked]
    public $showExtras = false;

    #[Locked]
    public $showOptions = false;

    /** The Extras child's selection, for the price summary; the child owns it. */
    public EnabledExtras $enabledExtras;

    /** The Options child's selection, for the price summary; the child owns it. */
    public EnabledOptions $enabledOptions;

    /**
     * Developer-supplied rate options that bypass resolution from the Rate model.
     * MUST be an id-keyed map [rate_id => label]; a bare list breaks the auto-select
     * in AvailabilityData::reconcileRate() (a list renders option value="0").
     *
     * @var array<int|string, string>
     */
    #[Locked]
    public array $overrideRates = [];

    /** @var array<string, int> Map of rate_id => quantity for current date range */
    public array $rateQuantities = [];

    /** @var array<int, array{date_start: string, date_end: string, rate_id: int, quantity: int, price: string, rate_label: string}> */
    public array $selections = [];

    /**
     * The session key that names the entry owning the cart.
     *
     * @deprecated Kept for code that reads the key through this class; use BookingSession::CART_OWNER,
     *             or BookingSession::cart() to read the cart for an entry.
     */
    public const CART_OWNER_SESSION_KEY = BookingSession::CART_OWNER;

    public function mount(string $entry): void
    {
        $this->entryId = $this->getDefaultSiteEntry($entry)->id();
        $this->availability = collect();

        $session = app(BookingSession::class);

        // Session-backed selections/extras/options are scoped to the entry
        // that owns the cart. Wipe stale cart and add-on state when the
        // persisted cart belongs to a *different* entry, or to none at all
        // (because the previous cart was already converted into a reservation
        // by checkout(), which leaves resrv-extras/resrv-options behind for
        // the Checkout component, and the visitor never reached the checkout
        // complete page that forgets them). No Extras/Options child renders
        // without a cart to do it.
        $this->selections = $session->cart($this->entryId);
        if (empty($this->selections)) {
            $session->forgetCart();
            $session->forgetAddons();
        }

        $this->enabledExtras->extras = collect($session->extras($this->entryId));
        $this->enabledOptions->options = collect($session->options($this->entryId));

        // The selection was priced on the page it was made on, and may hold an extra no line's
        // rate offers. Price it for the cart now: without the Extras panel (showExtras off) nothing
        // else would before the visitor changes the cart.
        $this->priceExtras();

        // A cart saved before the quantity cap, or before the maximum was lowered, can hold a
        // line that can never be booked.
        $this->dropUnbookableSelections();

        if ($search = $session->search()) {
            $this->availabilitySearchChanged($search);
        }

        $this->runHooks('init');
    }

    #[Computed]
    public function entry(): ?Entry
    {
        return $this->getEntry($this->entryId);
    }

    #[Computed]
    public function entryRates(): array
    {
        return $this->computeEntryRates($this->entryId);
    }

    #[On('availability-search-updated')]
    public function availabilitySearchChanged($data): void
    {
        // Start every search with a clean error bag. Validating the form only clears its own
        // data.* errors (Livewire 4.4.8+), so an earlier search or checkout error would otherwise
        // show next to the new results.
        $this->resetErrorBag();

        $this->availability = collect();
        $this->rateQuantities = [];

        $this->data->fill($data);
        $this->data->reconcileRate($this->entryRates, $this->rates);

        try {
            $this->data->validate();
            $this->runHooks('availability-search-updated', $this->data);
        } catch (\Exception $exception) {
            $this->dispatch('availability-results-updated');
            $this->addError('availability', $exception->getMessage());

            return;
        }

        $this->loadAvailability();

        $this->runHooks('availability-results-updated', $this->availability);

        $this->dispatch('availability-results-updated');
    }

    public function loadAvailability(): void
    {
        try {
            $this->validateCutoffRules();
        } catch (\Exception $exception) {
            $this->dispatch('availability-results-updated');
            $this->addError('cutoff', $exception->getMessage());

            return;
        }

        // Always query at quantity=1 so the cart UI shows per-unit prices.
        // The user picks per-rate quantities afterwards via updateRateQuantity(),
        // and validateMultiAvailabilityAndPrice() re-validates with the real totals.
        $this->availability = collect($this->queryAvailabilityForAllRates(quantityOverride: 1));
    }

    public function updateRateQuantity(int $rateId, int $quantity): void
    {
        $this->rateQuantities[$rateId] = min(max(0, $quantity), (int) config('resrv-config.maximum_quantity'));
    }

    public function addSelections(): void
    {
        if (! $this->data->hasDates()) {
            $this->addError('availability', __('Please select dates first.'));

            return;
        }

        // rateQuantities is public, so a quantity can arrive without updateRateQuantity()'s cap.
        // A line over the maximum can never be booked, and the cart's Extras throw pricing it.
        $maxQuantity = config('resrv-config.maximum_quantity');
        if (collect($this->rateQuantities)->contains(fn ($quantity) => $quantity > $maxQuantity)) {
            $this->addError('availability', __('You cannot reserve these many in one reservation.'));

            return;
        }

        $added = false;

        foreach ($this->rateQuantities as $rateId => $quantity) {
            if ($quantity <= 0) {
                continue;
            }

            $rateData = $this->availability->get($rateId);

            if (! $rateData || data_get($rateData, 'message.status') !== true) {
                continue;
            }

            $this->selections[] = [
                'date_start' => $this->data->dates['date_start'],
                'date_end' => $this->data->dates['date_end'],
                'rate_id' => $rateId,
                'quantity' => $quantity,
                'price' => data_get($rateData, 'data.price'),
                'rate_label' => $this->entryRates[$rateId] ?? 'Rate',
            ];

            $added = true;
        }

        if (! $added) {
            $this->addError('availability', __('Please select at least one rate with a quantity.'));

            return;
        }

        $this->rateQuantities = [];
        // Saved at once, so the Extras/Options children this request renders price for the new cart.
        app(BookingSession::class)->putCart($this->entryId, $this->selections);
        $this->recalculateAddonPricing();
        $this->dispatch('multi-selections-updated');
    }

    /** selections is public, so the client can write a line updateRateQuantity() never allowed. */
    public function updatedSelections(): void
    {
        $this->dropUnbookableSelections();
    }

    /**
     * The cart lines whose quantity is between 1 and the maximum quantity. Pricing a line above
     * the maximum throws (the cart's Extras and Options render it), and checkout() rejects it.
     *
     * @param  array<int, array{quantity: mixed}>  $selections
     * @return array<int, array{quantity: mixed}>
     */
    public static function bookableSelections(array $selections): array
    {
        $maxQuantity = (int) config('resrv-config.maximum_quantity');

        return array_values(array_filter(
            $selections,
            fn ($selection) => is_numeric($selection['quantity'] ?? null)
                && $selection['quantity'] >= 1
                && $selection['quantity'] <= $maxQuantity
        ));
    }

    protected function dropUnbookableSelections(): void
    {
        $bookable = self::bookableSelections($this->selections);

        if (count($bookable) === count($this->selections)) {
            return;
        }

        $this->selections = $bookable;

        if (empty($this->selections)) {
            app(BookingSession::class)->forgetCart();
            app(BookingSession::class)->forgetAddons();
        } else {
            app(BookingSession::class)->putCart($this->entryId, $this->selections);
        }

        $this->recalculateAddonPricing();
    }

    public function removeSelection(int $index): void
    {
        unset($this->selections[$index]);
        $this->selections = array_values($this->selections);

        if (empty($this->selections)) {
            app(BookingSession::class)->forgetCart();
            app(BookingSession::class)->forgetAddons();
        } else {
            app(BookingSession::class)->putCart($this->entryId, $this->selections);
        }

        $this->recalculateAddonPricing();
        $this->dispatch('multi-selections-updated');
    }

    public function clearSelections(): void
    {
        $this->selections = [];
        app(BookingSession::class)->forgetCart();
        app(BookingSession::class)->forgetAddons();
        $this->recalculateAddonPricing();
        $this->dispatch('multi-selections-updated');
    }

    #[Computed]
    public function totalPrice(): string
    {
        if (empty($this->selections)) {
            return '0.00';
        }

        $total = Price::create(0);

        foreach ($this->selections as $selection) {
            $total->add(Price::create($this->lineTotal($selection)));
        }

        $total->add($this->calculateExtraTotals());
        $total->add($this->calculateOptionTotals());

        return $total->format();
    }

    /**
     * Compute the displayed line total for a single cart selection. Selections
     * store per-unit prices (queried at quantity=1), so we multiply here unless
     * the project has opted out of quantity-based pricing.
     *
     * @param  array{price: string, quantity: int}  $selection
     */
    public function lineTotal(array $selection): string
    {
        $price = Price::create($selection['price']);

        if ($selection['quantity'] > 1 && ! config('resrv-config.ignore_quantity_for_prices', false)) {
            $price->multiply((string) $selection['quantity']);
        }

        return $price->format();
    }

    #[Computed]
    public function totalQuantity(): int
    {
        return array_sum(array_column($this->selections, 'quantity'));
    }

    public function checkout(): void
    {
        if (empty($this->selections)) {
            $this->addError('availability', __('Please select at least one rate.'));

            return;
        }

        try {
            $selections = collect($this->selections);
            $this->validateMultiAvailabilityAndPrice($selections);
            $this->createMultiReservation($selections);

            // The cart has been converted to a reservation. Drop the
            // selections + cart owner so the next multi-results visit starts
            // empty, but leave resrv-extras/resrv-options in session so the
            // Checkout component (specifically when enableExtrasStep === false)
            // can copy them onto the reservation. The checkout complete page
            // forgets them once the booking is placed, and mount() of the next
            // visit to any multi-results page wipes them too, since it finds
            // no cart.
            $this->selections = [];
            app(BookingSession::class)->forgetCart();

            $this->redirect($this->getCheckoutEntry()->url());
        } catch (AvailabilityException $exception) {
            $this->addError('availability', $exception->getMessage());
        }
    }

    #[On('extras-updated')]
    public function updateExtras($extras): void
    {
        $this->enabledExtras->extras = collect($extras);
        $this->priceExtras();
    }

    #[On('options-updated')]
    public function updateOptions($options): void
    {
        $this->enabledOptions->options = collect($options);
        $this->priceOptions();
    }

    protected function recalculateAddonPricing(): void
    {
        if (empty($this->selections)) {
            $this->enabledExtras->extras = collect();
            $this->enabledOptions->options = collect();

            return;
        }

        $this->priceExtras();
        $this->priceOptions();
    }

    /**
     * Price the selected extras for every stay in the cart. An extra no stay's rate offers is left
     * out, as the cart's Extras drops it. Any other selection the entry can no longer book keeps
     * its stored price; the checkout rejects it with an explicit error.
     */
    protected function priceExtras(): void
    {
        if (! empty($this->selections)) {
            $quote = new AddonQuote($this->entryId, $this->selections);
            $this->enabledExtras->extras = $quote->price($quote->withoutHiddenExtras($this->enabledExtras->extras))['extras'];
        }
    }

    /** The same for the selected options. */
    protected function priceOptions(): void
    {
        if (! empty($this->selections)) {
            $this->enabledOptions->options = (new AddonQuote($this->entryId, $this->selections))->price([], $this->enabledOptions->options)['options'];
        }
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
