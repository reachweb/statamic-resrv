<?php

namespace Reach\StatamicResrv\Livewire\Traits;

use Illuminate\Support\Collection;
use Reach\StatamicResrv\Exceptions\CheckoutEntryNotFound;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Rate;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Query\Builder as QueryBuilder;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

trait HandlesStatamicQueries
{
    public function getRatesForEntry(string $entryId): Collection
    {
        return Rate::forEntry($entryId)
            ->published()
            ->orderBy('order')
            ->get();
    }

    protected function resolveEntryRates(string $entryId): array
    {
        if (Site::hasMultiple()) {
            $entry = Entry::find($entryId);
            if ($entry?->hasOrigin()) {
                $entryId = $entry->origin()->id();
            }
        }

        return $this->getRatesForEntry($entryId)
            ->mapWithKeys(fn ($rate) => [$rate->id => $rate->titleFor()])
            ->toArray();
    }

    protected function computeEntryRates(?string $entryId): array
    {
        if (! $this->rates) {
            return [];
        }

        if ($this->overrideRates) {
            return $this->overrideRates;
        }

        if (! $entryId) {
            return [];
        }

        return $this->resolveEntryRates($entryId);
    }

    /**
     * The default-site ids of an `entries` parameter: ids as an array or a comma-separated list, or
     * an Entries field's value, which Antlers passes as a query builder, or as the entry's augmented
     * array when the field holds one entry.
     *
     * @return list<string>
     */
    protected function entryIdsFromParameter(mixed $entries): array
    {
        if ($entries instanceof QueryBuilder) {
            $entries = $entries->get();
        }

        if (is_string($entries)) {
            $entries = explode(',', $entries);
        } elseif ($entries instanceof EntryContract || (is_array($entries) && isset($entries['id']))) {
            $entries = [$entries];
        }

        return collect($entries)
            ->map(fn ($entry) => trim((string) match (true) {
                $entry instanceof EntryContract => $entry->id(),
                is_array($entry) => $entry['id'] ?? '',
                default => $entry,
            }))
            ->filter()
            ->map(fn (string $id) => $this->getDefaultSiteEntry($id)->id())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The rate a `rate` parameter names: its id, or its slug in the collection of $entryIds (in
     * any collection when there are none).
     *
     * @param  list<string>  $entryIds
     */
    protected function resolveRate(int|string $rate, array $entryIds = []): Rate
    {
        if (is_int($rate) || ctype_digit($rate)) {
            return Rate::findOrFail((int) $rate);
        }

        $collections = ResrvEntry::whereIn('item_id', $entryIds)->distinct()->pluck('collection');

        $matches = Rate::where('slug', $rate)
            ->when($collections->isNotEmpty(), fn ($query) => $query->whereIn('collection', $collections))
            ->get();

        if ($matches->count() !== 1) {
            throw new \InvalidArgumentException("Found {$matches->count()} rates with the slug \"{$rate}\". Pass the rate's id, or entries from its collection.");
        }

        return $matches->first();
    }

    public function getCheckoutEntry()
    {
        return $this->findEntryOrFail(config('resrv-config.checkout_entry'));
    }

    public function getCheckoutCompleteEntry()
    {
        return $this->findEntryOrFail(config('resrv-config.checkout_completed_entry'));
    }

    protected function findEntryOrFail(string $entryId)
    {
        $entry = Entry::find($entryId);

        if (! $entry) {
            throw new CheckoutEntryNotFound;
        }

        return $this->getLocalizedEntry($entry) ?? $entry;
    }

    public function getLocalizedEntry($entry)
    {
        $localizedEntry = $entry->in(Site::current()->handle());

        if ($localizedEntry && $this->isSafe($localizedEntry)) {
            return $localizedEntry;
        }

        return null;
    }

    public function getEntry($id)
    {
        return Entry::find($id);
    }

    public function isSafe($content)
    {
        return $content->published()
            && ! $content->private()
            && $content->url();
    }
}
