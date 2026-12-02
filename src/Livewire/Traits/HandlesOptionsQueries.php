<?php

namespace Reach\StatamicResrv\Livewire\Traits;

use Reach\StatamicResrv\Livewire\AvailabilityMultiResults;
use Reach\StatamicResrv\Support\BookingSession;

trait HandlesOptionsQueries
{
    /**
     * Multi-cart selections are stored in a shared session key. They are only
     * relevant when the parent component explicitly opts in via
     * $useMultiSelections (i.e., it is the multi-results page), AND the cart
     * actually belongs to this component's entry. Without these guards, an
     * in-progress cart for entry A would hijack the standard
     * availability-results page for entry A — see Options::options() — and a
     * stale cart from entry A would leak into pages for unrelated entries in
     * the same session.
     *
     * @return ?array<int, array{date_start: string, date_end: string, quantity: int, rate_id: int}>
     */
    protected function getMultiSelectionsFromSessionForOptions(): ?array
    {
        if (! $this->useMultiSelections || ! $this->entryId) {
            return null;
        }

        return AvailabilityMultiResults::bookableSelections(app(BookingSession::class)->cart($this->entryId)) ?: null;
    }
}
