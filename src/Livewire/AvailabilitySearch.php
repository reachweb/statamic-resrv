<?php

namespace Reach\StatamicResrv\Livewire;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Livewire\Attributes\SessionForm;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Models\Availability;

class AvailabilitySearch extends Component
{
    use Traits\HandlesAvailabilityQueries, Traits\HandlesQueryStringSeeding, Traits\HandlesStatamicQueries;

    public string $view = 'availability-search';

    #[SessionForm('resrv-search')]
    public AvailabilityData $data;

    #[Locked]
    public string $calendar = 'single';

    #[Locked]
    public bool $live = true;

    #[Locked]
    public bool $rates = false;

    #[Locked]
    public ?string $ratesBlueprint = null;

    #[Locked]
    public bool $anyRate = false;

    #[Locked]
    public bool $enableQuantity = false;

    #[Locked]
    public ?string $redirectTo = null;

    #[Locked]
    public ?string $entry = null;

    #[Locked]
    public bool $showAvailabilityOnCalendar = false;

    /**
     * With `rate`, the calendar shows that rate across these entries. Takes entry ids as an array
     * or a comma-separated list, or an Entries field; holds their default-site ids after mount.
     *
     * @var list<string>
     */
    #[Locked]
    public mixed $entries = [];

    /** The rate the calendar shows across `entries`: its id or slug, and its id after mount when there are entries. */
    #[Locked]
    public int|string|null $rate = null;

    #[Locked]
    public array $calendarRules = [];

    /**
     * Developer-supplied rate options that bypass resolution from the Rate model.
     * MUST be an id-keyed map [rate_id => label]; a bare list breaks the auto-select
     * in AvailabilityData::reconcileRate() (a list renders option value="0").
     *
     * @var array<int|string, string>
     */
    #[Locked]
    public array $overrideRates = [];

    public function mount(): void
    {
        $this->entries = $this->entryIdsFromParameter($this->entries);

        // Without entries there is no collection to find a slug in, and the calendar shows nothing.
        if ($this->entries !== [] && $this->rate !== null && $this->rate !== '') {
            $this->rate = (int) $this->resolveRate($this->rate, $this->entries)->id;
        }

        // A search without enableQuantity books one unit, even when its view renders a quantity
        // control of its own. The quantity lives in the shared 'resrv-search' session, so a guest's
        // pick on another page's quantity search would otherwise price and book this page's results.
        // Siblings rendered after this search read the reset from the session. A search with
        // enableQuantity rendered earlier in this request (a page template renders before its
        // layout) owns the page's quantity, so it is kept and the results agree with its control.
        // It runs before the URL seed, so a seeded dispatch and its validity check never see the
        // carried value either.
        if ($this->enableQuantity) {
            request()->attributes->set('resrv-quantity-search-mounted', true);
        } elseif (! request()->attributes->get('resrv-quantity-search-mounted')) {
            $this->data->quantity = 1;
        }

        $this->seedFromQueryString();

        $this->reconcileRateForContext();
    }

    #[Computed]
    public function entryRates(): array
    {
        return $this->computeEntryRates($this->entry);
    }

    #[Computed]
    public function maxQuantity(): int
    {
        return config('resrv-config.maximum_quantity');
    }

    public function availabilityCalendar(): array
    {
        if (! $this->showAvailabilityOnCalendar) {
            return [];
        }

        if ($this->entries) {
            if (! $this->rate) {
                throw new AvailabilityException(__('You need to provide a rate to show the availability of several entries on the calendar.'));
            }

            return app(Availability::class)->getAvailabilityCalendarForEntries($this->entries, $this->rate);
        }

        // Only the calendar of several entries takes a rate: an empty Entries field leaves nothing to show.
        if ($this->rate && ! $this->entry) {
            return [];
        }

        return $this->getAvailabilityCalendar();
    }

    public function updatedData(): void
    {
        if ($this->live && $this->validateDatesAreSet()) {
            $this->search();
        }
    }

    public function search(?bool $withoutValidation = false): void
    {
        if (! $withoutValidation) {
            $this->data->validate();
        }

        $this->dispatchSearch();

        if ($this->redirectTo && ! $this->live) {
            redirect($this->redirectTo);
        }
    }

    protected function dispatchSearch(): void
    {
        $this->reconcileRateForContext();

        if (! $this->data->rate && $this->anyRate) {
            $this->data->rate = 'any';
        }

        $this->dispatch('availability-search-updated', $this->data);
    }

    public function submit(): void
    {
        $this->search();
    }

    public function validateDatesAreSet(): bool
    {
        if (! $this->data->hasDates() && ! $this->anyRate) {
            $this->addError('data.dates.date_start', 'Availability search requires date information to be provided.');
        }

        return $this->data->hasDates();
    }

    public function clearDates(): void
    {
        // Keep the customer data: the Guests control reads it only on load, so the page
        // would keep showing guest counts the server no longer has.
        $this->data->reset('dates', 'quantity', 'rate');
        // Apparently validation errors don't reset with the above
        $this->resetValidation();
        // Re-heal / auto-select after the reset wiped the rate, before dispatch.
        $this->reconcileRateForContext();

        $this->dispatch('availability-search-updated', $this->data);

        if (! $this->live) {
            $this->dispatch('availability-results-updated');
        }
    }

    /**
     * Heal only when we can judge the rate: an entry-scoped search validates/auto-selects
     * against that entry's rates; a rates-disabled search clears any carried value. A
     * context-less rate search bar (entry === null, rates === true) cannot judge, so it
     * leaves the value for the receiving List/Collection/Results to reconcile — and must NOT
     * drop a rate just set by availabilityDateSelected() from a sibling date grid.
     */
    protected function reconcileRateForContext(): void
    {
        if ($this->entry || ! $this->rates) {
            $this->data->reconcileRate($this->entryRates, $this->rates);
        }
    }

    #[On('availability-date-selected')]
    public function availabilityDateSelected(array $data): void
    {
        if (! isset($data['date']) || ! is_string($data['date'])) {
            return;
        }

        try {
            $dateStart = Carbon::parse($data['date']);
        } catch (InvalidFormatException $e) {
            return;
        }

        $minimumPeriod = max(1, config('resrv-config.minimum_reservation_period_in_days', 1));

        $this->data->dates['date_start'] = $dateStart->toDateString();
        $this->data->dates['date_end'] = $dateStart->copy()->addDays($minimumPeriod)->toDateString();

        if (isset($data['rate_id'])) {
            $this->data->rate = $data['rate_id'];
        }

        $this->search();
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
