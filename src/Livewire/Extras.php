<?php

namespace Reach\StatamicResrv\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Livewire\Traits\HandlesExtrasQueries;
use Reach\StatamicResrv\Livewire\Traits\HandlesStatamicQueries;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\AddonQuote;
use Reach\StatamicResrv\Support\BookingSession;

class Extras extends Component
{
    use HandlesExtrasQueries,
        HandlesStatamicQueries;

    public string $view = 'extras';

    public EnabledExtras $enabledExtras;

    #[Locked]
    public Collection $extraConditions;

    #[Locked]
    public Reservation $reservation;

    #[Locked]
    public AvailabilityData $data;

    #[Locked]
    public ?string $entryId = null;

    #[Locked]
    public $filter = false;

    /**
     * Opt-in flag for the multi-cart pricing path. Multi-results pages set
     * this to true so the Extras component aggregates prices/conditions across
     * the in-progress cart selections instead of the live search payload.
     * Standard availability-results pages must leave it false, otherwise an
     * unrelated cart for the same entry would hijack their pricing.
     */
    #[Locked]
    public bool $useMultiSelections = false;

    #[Reactive]
    public ?array $errors = null;

    /**
     * The rate the parent results component resolved for the current search (see
     * AvailabilityResults::effectiveRateId()). A rates-disabled search carries no rate, but the
     * booking will, and add-on prices depend on it (units_per_addon, relative extras). Set at
     * mount by the results view and refreshed by the 'availability-results-updated' event, so a
     * customised view that omits it still converges. Ignored when pricing a reservation or a
     * multi-results cart, which carry their own rate ids.
     */
    #[Locked]
    public ?int $effectiveRateId = null;

    /**
     * The Livewire id of the results component that rendered this child, set by the results view.
     * The child follows only that component's 'availability-results-updated' events. Without it, as
     * from a results view published before v6.7.0, it follows any results component of its entry.
     */
    #[Locked]
    public ?string $resultsId = null;

    public function mount()
    {
        if (! isset($this->reservation) && ! $this->entryId) {
            throw new \Exception('Entry ID is required when reservation is not provided');
        }

        $this->extraConditions = collect([
            'hide' => collect(),
            'required' => collect(),
        ]);

        $this->enabledExtras->extras = collect(app(BookingSession::class)->extras($this->addonOwner()));

        if ($this->enabledExtras->extras->isNotEmpty()) {
            // The stored prices belong to the page the selection was made on (another search,
            // a cart, or a reservation). Keep the selection but re-derive the prices for the
            // current context before broadcasting them.
            if ($this->canPriceSelection()) {
                $this->repriceSelection();
            }
            $this->dispatchExtrasUpdated();
        }

        $this->updateExtraConditions();
    }

    /** Extras owns the selection: it saves it for its entry after every request. */
    public function dehydrate(): void
    {
        // A cart panel's Extras still runs in the request that empties the cart: its #[Reactive]
        // prop bundles it with the parent's clearSelections() or removeSelection(), which forgot
        // the add-ons. Saving its selection then would bring them back.
        if ($this->useMultiSelections && $this->getMultiSelectionsFromSession() === null) {
            return;
        }

        app(BookingSession::class)->putExtras($this->addonOwner(), $this->enabledExtras->extras);
    }

    #[Computed]
    public function extras(): Collection
    {
        $extras = $this->addonQuote()->extras();

        $this->loadConditionsAsCollection($extras);

        $this->handleExtrasConditions($extras);

        if (is_string($this->filter)) {
            $extrasToShow = explode('|', $this->filter);

            return $extras->filter(function ($extra) use ($extrasToShow) {
                return in_array($extra->id, $extrasToShow);
            });
        }

        return $extras;
    }

    #[Computed]
    public function frontendExtras(): Collection
    {
        return $this->extras->groupBy('category_id')
            ->sortBy('order')
            ->map(function ($items) {
                return $this->createExtraCategoryObject($items);
            })
            ->reject(function ($category) {
                return $category->published == false;
            })
            ->sortBy('order')
            ->values();
    }

    #[Computed]
    public function hiddenExtras(): Collection
    {
        return $this->extraConditions->get('hide');
    }

    #[Computed]
    public function requiredExtras(): Collection
    {
        return $this->extraConditions->get('required');
    }

    public function toggleExtra($extraId)
    {
        $extraId = (int) $extraId;

        $isSelected = $this->isExtraSelected($extraId);

        if ($isSelected) {
            $this->enabledExtras->extras->forget($extraId);
        } else {
            $extra = $this->extras->firstWhere('id', $extraId);

            // toggleExtra is a public, client-callable action — ignore ids not in the available list
            if (! $extra) {
                return;
            }

            $this->enabledExtras->extras->put($extraId, [
                'id' => $extraId,
                'price' => $extra->price->format(),
                'name' => $extra->override_label ?? $extra->name,
                'quantity' => 1,
            ]);
        }

        $this->updateExtraConditions();

        $this->dispatchExtrasUpdated();
    }

    public function updateExtraQuantity($extraId, $quantity)
    {
        $extraId = (int) $extraId;
        $quantity = (int) $quantity;

        // If the extra is not selected, return
        if (! $this->isExtraSelected($extraId)) {
            return;
        }

        $extra = $this->enabledExtras->extras->get($extraId);
        $originalExtra = $this->extras->firstWhere('id', $extraId);

        if ($quantity > 0 && $originalExtra->quantityError($quantity) === null) {
            // A line total belongs to the quantity it was priced for (EnabledExtras::lineTotal()).
            $extra['quantity'] = $quantity;
            unset($extra['total']);

            if ($this->canPriceSelection()) {
                $extra = $this->addonQuote()->price([$extra])['extras']->first();
            }

            $this->enabledExtras->extras->put($extraId, $extra);
        }

        $this->dispatchExtrasUpdated();
    }

    public function dispatchExtrasUpdated()
    {
        $this->dispatch('extras-updated', $this->enabledExtras->extras);
    }

    public function isExtraSelected($extraId)
    {
        return $this->enabledExtras->extras->has((int) $extraId);
    }

    public function getExtraQuantity($extraId)
    {
        $extra = $this->enabledExtras->extras->get((int) $extraId);

        return $extra ? $extra['quantity'] : 1;
    }

    public function updateExtraConditions()
    {
        $this->handleExtrasConditions($this->extras);
    }

    #[On('extra-conditions-changed')]
    public function handleExtrasConditionChange($old)
    {
        // Disable any enabled extras that got hidden
        if ($this->hiddenExtras->count() > 0) {
            $this->hiddenExtras->each(function ($extraId) {
                if ($this->isExtraSelected($extraId)) {
                    $this->toggleExtra($extraId);
                }
            });
        }

        $oldRequired = collect($old['required']);

        if ($this->conditionsHaveChanged($this->requiredExtras, $oldRequired)) {
            // Enable new required extras
            $this->requiredExtras->each(function ($extraId) {
                if (! $this->isExtraSelected($extraId)) {
                    $this->toggleExtra($extraId);
                }
            });
            // Disable old required extras
            $oldRequired->each(function ($extraId) {
                if ($this->isExtraSelected($extraId) && ! $this->requiredExtras->contains($extraId)) {
                    $this->toggleExtra($extraId);
                }
            });
        }
    }

    /** The checkout's coupon changed, and with it the reservation's extra prices. */
    #[On('extras-coupon-changed')]
    public function updateOnChange(): void
    {
        // Clear the cache
        unset($this->extras);
        unset($this->frontendExtras);

        // A reservation prices from its own dates, so a coupon change on the checkout page always
        // re-prices. Anywhere else, keep the last derived prices when the search cannot be priced
        // (see canPriceSelection()).
        if (! $this->canPriceSelection()) {
            return;
        }

        if ($this->enabledExtras->extras->count() !== 0) {
            $this->repriceSelection();
            $this->dispatchExtrasUpdated();
        }
    }

    /**
     * Whether the current context can price the selection. A reservation and a cart carry their
     * own dates; a search needs some: pricing a dateless one (the calendar's clear button, a
     * page rendered before any search) would show and save per-day extras at 0.00 (duration 0).
     * The checkout re-prices the selection for the booking, so it never books that amount.
     */
    protected function canPriceSelection(): bool
    {
        return isset($this->reservation)
            || $this->getMultiSelectionsFromSession() !== null
            || $this->data->hasDates();
    }

    /**
     * The results component that rendered this child searched: it sends the search as it reconciled
     * it for this entry and the rate that search will book. Price with those, not the search bar's
     * copy in the session, which may still carry a rate the results dropped. Re-price the list and
     * the selection when either changed. Ignored: dispatches without a search (lists, collections,
     * multi-results, search bars), and those from any other results component on the page, even one
     * for this entry such as a nearby-dates list (see $resultsId). A search without a resolved rate
     * keeps the last one.
     */
    #[On('availability-results-updated')]
    public function updateEffectiveRate($rateId = null, $search = null, $entryId = null, $resultsId = null): void
    {
        $fromOwnResults = $this->resultsId !== null ? $resultsId === $this->resultsId : $entryId === $this->entryId;

        if (! is_array($search) || ! $fromOwnResults || isset($this->reservation) || $this->getMultiSelectionsFromSession() !== null) {
            return;
        }

        $current = [$this->data->toArray(), $this->effectiveRateId];

        $this->data->reset();
        $this->data->fill($search);

        if (is_numeric($rateId)) {
            $this->effectiveRateId = (int) $rateId;
        }

        if ([$this->data->toArray(), $this->effectiveRateId] == $current) {
            return;
        }

        unset($this->extras);
        unset($this->frontendExtras);

        // Keep the last derived prices when the new search cannot be priced (see
        // canPriceSelection()); the next real search re-prices them.
        if (! $this->canPriceSelection()) {
            return;
        }

        if ($this->enabledExtras->extras->count() !== 0) {
            $this->repriceSelection();
            $this->dispatchExtrasUpdated();
        }
    }

    /** The entry the selection belongs to: the reservation's on the checkout page, else the results page's. */
    protected function addonOwner(): string
    {
        return $this->reservation->item_id ?? $this->entryId;
    }

    /** Prices for the reservation, else the multi-results cart, else the search. */
    protected function addonQuote(): AddonQuote
    {
        if (isset($this->reservation)) {
            return AddonQuote::forReservation($this->reservation);
        }

        return new AddonQuote($this->entryId, $this->getMultiSelectionsFromSession() ?? [$this->searchDataForPricing()]);
    }

    /**
     * Price the selection for the current context, which may have changed the rate under it. An
     * extra this rate hides isn't listed, so it's dropped: dehydrate() then saves the selection
     * without it. Any other row the entry can't book keeps its price: the checkout rejects it.
     */
    protected function repriceSelection(): void
    {
        $quote = $this->addonQuote();
        $extras = $this->enabledExtras->extras;

        // Without a rate every extra a rate condition shows counts as hidden. A search's rate can
        // still be unresolved here, as from a customised results view that doesn't pass it: keep
        // the selection until 'availability-results-updated' brings the rate.
        if (collect($quote->stays)->every(fn (array $stay) => is_numeric($stay['rate_id']))) {
            $extras = $quote->withoutHiddenExtras($extras);
        }

        $this->enabledExtras->extras = $quote->price($extras)['extras'];
    }

    /**
     * The search payload extras are priced with: the search data, with the resolved rate
     * standing in when the search carries none ('any' or null).
     */
    protected function searchDataForPricing(): array
    {
        $data = $this->data->toResrvArray();

        if (! is_numeric($data['rate_id'] ?? null) && $this->effectiveRateId) {
            $data['rate_id'] = $this->effectiveRateId;
        }

        return $data;
    }

    #[On('multi-selections-updated')]
    public function refreshOnSelectionsUpdate(): void
    {
        // The cart's selections changed, so any aggregated extra prices/conditions
        // computed from them are now stale. Force a recompute on next render.
        unset($this->extras);
        unset($this->frontendExtras);

        $this->updateExtraConditions();

        if ($this->enabledExtras->extras->count() !== 0) {
            $this->repriceSelection();
            $this->dispatchExtrasUpdated();
        }
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
