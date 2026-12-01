<?php

namespace Reach\StatamicResrv\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Reach\StatamicResrv\Exceptions\AvailabilityException;
use Reach\StatamicResrv\Exceptions\CutoffException;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Livewire\Forms\EnabledOptions;
use Reach\StatamicResrv\Models\Availability;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Traits\HandlesMultisiteIds;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Support\Traits\Hookable;

/**
 * One rate across several entries, such as a cruise across the boats that sail it. For the
 * search it lists every entry with its price and status (available, booked or not offered); the
 * visitor picks an available entry, adds extras and options, and books that entry with the rate
 * through the normal checkout.
 *
 * The rate, the entries and the rows are locked, and the choice is checked on the server: only an
 * entry the search found available under the rate can be booked, which rules out entries outside
 * the list and entries the rate doesn't apply to.
 */
class AvailabilityRateResults extends Component
{
    use HandlesMultisiteIds,
        Hookable,
        Traits\HandlesAvailabilityQueries,
        Traits\HandlesCutoffValidation,
        Traits\HandlesReservationQueries,
        Traits\HandlesStatamicQueries;

    public string $view = 'availability-rate-results';

    #[Locked]
    public int $rateId;

    /** @var list<string> Default-site ids of the entries to list, in order. */
    #[Locked]
    public array $entryIds = [];

    /** @var array<string, array{status: string, price: ?string, original_price: ?string, payment: ?string}> */
    #[Locked]
    public array $rows = [];

    /** The entry the visitor chose. Only selectEntry() sets it. */
    #[Locked]
    public ?string $entryId = null;

    #[Locked]
    public $showExtras = false;

    #[Locked]
    public $showOptions = false;

    /** The visitor's search with this component's rate. Only search bars save the search. */
    public AvailabilityData $data;

    /** The Extras child's selection, for the price summary; the child owns it. */
    public EnabledExtras $enabledExtras;

    /** The Options child's selection, for the price summary; the child owns it. */
    public EnabledOptions $enabledOptions;

    /** The chosen entry's availability, in the shape the reservation methods read. */
    protected Collection $availability;

    /**
     * @param  int|string  $rate  The rate's id, or its slug in the entries' collection.
     * @param  mixed  $entries  Entry ids, as an array or a comma-separated list, or an Entries field.
     *                          Every published entry the rate applies to when omitted.
     */
    public function mount(int|string $rate, mixed $entries = null): void
    {
        $this->entryIds = $this->entryIdsFromParameter($entries);

        $this->rateId = (int) $this->resolveRate($rate)->id;

        if ($entries === null) {
            $this->entryIds = $this->entriesTheRateAppliesTo();
        }

        $this->enabledExtras->extras = collect();
        $this->enabledOptions->options = collect();

        if ($search = app(BookingSession::class)->search()) {
            $this->availabilitySearchChanged($search);
        }

        $this->runHooks('init');
    }

    /** The listed entries in the current site, keyed by their default-site id. */
    #[Computed]
    public function entries(): Collection
    {
        return collect($this->entryIds)->mapWithKeys(function (string $id) {
            $entry = Entry::find($id);

            return [$id => $entry?->in(Site::current()->handle()) ?? $entry];
        })->filter();
    }

    #[On('availability-search-updated')]
    public function availabilitySearchChanged($data): void
    {
        $this->resetErrorBag();
        $this->rows = [];

        $this->data->fill($data);
        // The search books this component's rate, and the extras and options price under it.
        $this->data->rate = (string) $this->rateId;

        try {
            $this->data->validate();
            $this->runHooks('availability-search-updated', $this->data);

            $this->rows = app(Availability::class)->getRateAvailabilityForEntries($this->data->toResrvArray(), $this->entryIds);
        } catch (\Exception $exception) {
            $this->entryId = null;
            $this->dispatch('availability-results-updated', rateId: $this->rateId, resultsId: $this->getId());
            $this->addError('availability', $exception->getMessage());

            return;
        }

        // Keep the visitor's choice while the new search can still book it.
        if ($this->entryId && ! $this->canBook($this->entryId)) {
            $this->entryId = null;
        }

        $this->runHooks('availability-results-updated', $this->rows);

        $this->dispatchResultsUpdated();
    }

    /** Choose the entry to book. Refused unless the search found it available under the rate. */
    public function selectEntry(string $entry): void
    {
        $this->resetErrorBag(['entry', 'availability', 'cutoff']);

        $entryId = Entry::find($entry) ? $this->getDefaultSiteEntry($entry)->id() : null;

        if (! $entryId || ! $this->canBook($entryId)) {
            $this->addError('entry', __('statamic-resrv::frontend.entryNotAvailable'));

            return;
        }

        if ($entryId !== $this->entryId) {
            // Extras and options belong to an entry: the new entry's Extras and Options children
            // ignore a selection saved for another, and save their own over it.
            $this->enabledExtras->extras = collect();
            $this->enabledOptions->options = collect();
        }

        $this->entryId = $entryId;

        $this->dispatch('availability-entry-selected', entryId: $entryId, rateId: $this->rateId);
    }

    public function checkout(): void
    {
        // Only selectEntry() sets the locked entryId, and a search that can't book it clears it.
        if (! $this->entryId) {
            $this->addError('entry', __('statamic-resrv::frontend.selectAnEntry'));

            return;
        }

        // Whatever rate the search carries now, the booking is for this component's rate, at the
        // price the visitor was shown; validateAvailabilityAndPrice() refuses it if that changed.
        // The checkout prices the extras and options the children saved for the entry under it.
        $this->data->rate = (string) $this->rateId;
        $row = $this->rows[$this->entryId];
        $this->availability = collect([
            'data' => ['price' => $row['price'], 'payment' => $row['payment'], 'rate_id' => $this->rateId],
            'message' => ['status' => true],
        ]);

        try {
            $this->validateCutoffRules();
            $this->validateAvailabilityAndPrice();
            $this->createReservation();

            $this->redirect($this->getCheckoutEntry()->url());
        } catch (CutoffException $exception) {
            $this->addError('cutoff', $exception->getMessage());
        } catch (AvailabilityException $exception) {
            $this->addError('availability', $exception->getMessage());
        }
    }

    #[On('extras-updated')]
    public function updateExtras($extras): void
    {
        $this->enabledExtras->extras = collect($extras);
    }

    #[On('options-updated')]
    public function updateOptions($options): void
    {
        $this->enabledOptions->options = collect($options);
    }

    /**
     * Tell the chosen entry's Extras and Options children the search as this component reconciled
     * it and the rate it books, so they price under that rate. The event reaches the whole page,
     * so it names this component (see Extras::$resultsId).
     */
    protected function dispatchResultsUpdated(): void
    {
        $this->dispatch('availability-results-updated', entryId: $this->entryId, resultsId: $this->getId(), rateId: $this->rateId, search: $this->data->toArray());
    }

    /**
     * Whether the search found the entry available under the rate. The rows hold only the listed
     * entries, and an entry the rate doesn't apply to is never available, so this refuses both.
     */
    protected function canBook(string $entryId): bool
    {
        return ($this->rows[$entryId]['status'] ?? null) === 'available';
    }

    protected function resolveRate(int|string $rate): Rate
    {
        if (is_int($rate) || ctype_digit($rate)) {
            return Rate::findOrFail((int) $rate);
        }

        $collections = ResrvEntry::whereIn('item_id', $this->entryIds)->distinct()->pluck('collection');

        $matches = Rate::where('slug', $rate)
            ->when($collections->isNotEmpty(), fn ($query) => $query->whereIn('collection', $collections))
            ->get();

        if ($matches->count() !== 1) {
            throw new \InvalidArgumentException("The availability-rate-results component found {$matches->count()} rates with the slug \"{$rate}\". Pass the rate's id, or entries from its collection.");
        }

        return $matches->first();
    }

    /** @return list<string> The enabled entries of the rate's collection that it applies to. */
    protected function entriesTheRateAppliesTo(): array
    {
        $rate = Rate::with('entries')->findOrFail($this->rateId);

        return ResrvEntry::where('collection', $rate->collection)
            ->where('enabled', true)
            ->orderBy('title')
            ->pluck('item_id')
            ->filter(fn (string $id) => $rate->appliesToEntry($id) && Entry::find($id)?->published())
            ->values()
            ->all();
    }

    public function render()
    {
        return view('statamic-resrv::livewire.'.$this->view);
    }
}
