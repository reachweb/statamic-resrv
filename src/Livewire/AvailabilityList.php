<?php

namespace Reach\StatamicResrv\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Reach\StatamicResrv\Livewire\Attributes\SessionForm;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Traits\HandlesMultisiteIds;
use Statamic\Entries\Entry;
use Statamic\Support\Traits\Hookable;

class AvailabilityList extends Component
{
    use HandlesMultisiteIds,
        Hookable,
        Traits\HandlesAvailabilityQueries,
        Traits\HandlesStatamicQueries;

    public string $view = 'availability-list';

    #[Locked]
    public string $entryId;

    #[SessionForm('resrv-search')]
    public AvailabilityData $data;

    #[Locked]
    public bool $rates = false;

    /**
     * Developer-supplied rate options that bypass resolution from the Rate model.
     * MUST be an id-keyed map [rate_id => label]; a bare list breaks the auto-select
     * in AvailabilityData::reconcileRate() (a list renders option value="0").
     *
     * @var array<int|string, string>
     */
    #[Locked]
    public array $overrideRates = [];

    #[Locked]
    public bool $groupByDate = false;

    #[Locked]
    public Collection $availableDates;

    public function mount(string $entry)
    {
        $this->entryId = $this->getDefaultSiteEntry($entry)->id();
        $this->availableDates = collect();

        // Use the date-first view when groupByDate is enabled
        if ($this->groupByDate && $this->view === 'availability-list') {
            $this->view = 'availability-list-by-date';
        }

        if ($search = app(BookingSession::class)->search()) {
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

        $this->availableDates = collect();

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

        $this->getAvailableDates();

        $this->runHooks('availability-results-updated', $this->availableDates);

        $this->dispatch('availability-results-updated');
    }

    protected function getAvailableDates(): void
    {
        $this->availableDates = collect($this->queryAvailableDatesFromDate());
    }

    public function selectDate(string $date, ?string $rateId = null): void
    {
        $this->dispatch('availability-date-selected', [
            'date' => $date,
            'rate_id' => $rateId,
        ]);
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
