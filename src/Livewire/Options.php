<?php

namespace Reach\StatamicResrv\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledOptions;
use Reach\StatamicResrv\Livewire\Traits\HandlesOptionsQueries;
use Reach\StatamicResrv\Livewire\Traits\HandlesStatamicQueries;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\AddonQuote;
use Reach\StatamicResrv\Support\BookingSession;

class Options extends Component
{
    use HandlesOptionsQueries,
        HandlesStatamicQueries;

    public string $view = 'options';

    public EnabledOptions $enabledOptions;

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
     * this to true so the Options component aggregates prices across the
     * in-progress cart selections instead of the live search payload.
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
     * booking will, and option value prices depend on it (units_per_addon). Set at mount by the
     * results view and refreshed by the 'availability-results-updated' event, so a customised
     * view that omits it still converges. Ignored when pricing a reservation or a multi-results
     * cart, which carry their own rate ids.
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

        $this->enabledOptions->options = collect(app(BookingSession::class)->options($this->addonOwner()));

        if ($this->enabledOptions->options->isNotEmpty()) {
            // The stored prices belong to the page the selection was made on (another search,
            // a cart, or a reservation). Keep the selection but re-derive the prices for the
            // current context before broadcasting them.
            if ($this->canPriceSelection()) {
                $this->enabledOptions->options = $this->addonQuote()->price([], $this->enabledOptions->options)['options'];
            }
            $this->dispatchOptionsUpdated();
        }
    }

    /** Options owns the selection: it saves it for its entry after every request. */
    public function dehydrate(): void
    {
        // A cart panel's Options still runs in the request that empties the cart: its #[Reactive]
        // prop bundles it with the parent's clearSelections() or removeSelection(), which forgot
        // the add-ons. Saving its selection then would bring them back.
        if ($this->useMultiSelections && $this->getMultiSelectionsFromSessionForOptions() === null) {
            return;
        }

        app(BookingSession::class)->putOptions($this->addonOwner(), $this->enabledOptions->options);
    }

    #[Computed]
    public function options(): Collection
    {
        $options = $this->addonQuote()->options();

        if (is_string($this->filter)) {
            $optionsToShow = explode('|', $this->filter);

            return $options->filter(function ($option) use ($optionsToShow) {
                return in_array($option->id, $optionsToShow);
            });
        }

        return $options;
    }

    public function selectOption($optionId, $valueId)
    {
        $optionId = (int) $optionId;
        $valueId = (int) $valueId;

        $option = $this->options->firstWhere('id', $optionId);

        // selectOption is a public, client-callable action — ignore ids not in the available list
        if (! $option) {
            return;
        }

        $value = $option->values->firstWhere('id', $valueId);

        if (! $value) {
            return;
        }

        // Create option data
        $option = [
            'id' => $optionId,
            'value' => $valueId,
            'price' => $value->price->format(),
            'optionName' => $option->name,
            'valueName' => $value->name,
        ];

        // Save the option with its ID as the key
        $this->enabledOptions->options->put($optionId, $option);

        $this->dispatchOptionsUpdated();
    }

    public function dispatchOptionsUpdated()
    {
        $this->dispatch('options-updated', $this->enabledOptions->options);
    }

    public function isOptionValueSelected($optionId, $valueId)
    {
        return $this->enabledOptions->options->has((int) $optionId) &&
            $this->enabledOptions->options->get((int) $optionId)['value'] === (int) $valueId;
    }

    /**
     * Whether the current context can price the selection. A reservation and a cart carry their
     * own dates; a search needs some: pricing a dateless one (the calendar's clear button, a
     * page rendered before any search) would show and save per-day values at 0.00 (duration 0).
     * The checkout re-prices the selection for the booking, so it never books that amount.
     */
    protected function canPriceSelection(): bool
    {
        return isset($this->reservation)
            || $this->getMultiSelectionsFromSessionForOptions() !== null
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

        if (! is_array($search) || ! $fromOwnResults || isset($this->reservation) || $this->getMultiSelectionsFromSessionForOptions() !== null) {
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

        unset($this->options);

        // Keep the last derived prices when the new search cannot be priced (see
        // canPriceSelection()); the next real search re-prices them.
        if (! $this->canPriceSelection()) {
            return;
        }

        // The selection stores a price; re-derive it for the new search (dates, quantity, rate)
        // and broadcast it, or the parent's totals and the checkout keep the stale amount.
        $this->repriceSelection();
    }

    protected function repriceSelection(): void
    {
        if ($this->enabledOptions->options->count() === 0) {
            return;
        }

        // A row the entry can't book keeps its price: the checkout rejects it.
        $this->enabledOptions->options = $this->addonQuote()->price([], $this->enabledOptions->options)['options'];
        $this->dispatchOptionsUpdated();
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

        return new AddonQuote($this->entryId, $this->getMultiSelectionsFromSessionForOptions() ?? [$this->searchDataForPricing()]);
    }

    /**
     * The search payload option values are priced with: the search data, with the resolved rate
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
        // The cart's selections changed, so any aggregated option prices computed
        // from them are now stale. Force a recompute on next render.
        unset($this->options);

        $this->repriceSelection();
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
