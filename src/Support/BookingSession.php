<?php

namespace Reach\StatamicResrv\Support;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Session;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * The frontend booking state Resrv keeps in the visitor's session. Every read of these keys goes
 * through this class, so it is the one place that knows their shapes, including the form objects
 * Livewire's #[Session] stored in v6.6.0 and earlier. The one exception is the search bars'
 * #[SessionForm('resrv-search')], which restores and saves their own form under SEARCH.
 */
final class BookingSession
{
    public const SEARCH = 'resrv-search';

    public const EXTRAS = 'resrv-extras';

    public const OPTIONS = 'resrv-options';

    public const CART = 'resrv-multi-selections';

    public const CART_OWNER = 'resrv-multi-cart-entry';

    /** Each entry's owner, from owner(). The container keeps one instance per request. */
    private array $owners = [];

    /**
     * The visitor's last search: ['dates' => [...], 'quantity' => int, 'rate' => ..., 'customer' => [...]],
     * or [] when there is none.
     */
    public function search(): array
    {
        $search = Session::get(self::SEARCH);

        if ($search instanceof Arrayable) {
            return $search->toArray();
        }

        return is_array($search) ? $search : [];
    }

    public function putSearch(AvailabilityData $search): void
    {
        Session::put(self::SEARCH, $search->toArray());
    }

    public function forgetSearch(): void
    {
        Session::forget(self::SEARCH);
    }

    /** The selected extras, keyed by extra id; [] when another entry owns the selection. */
    public function extras(string $entryId): array
    {
        return $this->addons(self::EXTRAS, 'extras', $entryId);
    }

    public function putExtras(string $entryId, Collection $extras): void
    {
        Session::put(self::EXTRAS, ['entry' => $this->owner($entryId), 'extras' => $extras->toArray()]);
    }

    /** The selected options, keyed by option id; [] when another entry owns the selection. */
    public function options(string $entryId): array
    {
        return $this->addons(self::OPTIONS, 'options', $entryId);
    }

    public function putOptions(string $entryId, Collection $options): void
    {
        Session::put(self::OPTIONS, ['entry' => $this->owner($entryId), 'options' => $options->toArray()]);
    }

    public function forgetAddons(): void
    {
        Session::forget([self::EXTRAS, self::OPTIONS]);
    }

    /** The multi-results cart's selections; [] unless $entryId owns the cart. */
    public function cart(string $entryId): array
    {
        if (Session::get(self::CART_OWNER) !== $this->owner($entryId)) {
            return [];
        }

        return (array) Session::get(self::CART, []);
    }

    /** Save the cart together with the entry that owns it. */
    public function putCart(string $entryId, array $selections): void
    {
        Session::put([
            self::CART => array_values($selections),
            self::CART_OWNER => $this->owner($entryId),
        ]);
    }

    public function forgetCart(): void
    {
        Session::forget([self::CART, self::CART_OWNER]);
    }

    /**
     * A selection names the entry that owns it. One without an owner (an array or a form object
     * written by v6.6.0 or earlier) belongs to whichever entry reads it.
     */
    private function addons(string $key, string $field, string $entryId): array
    {
        $stored = Session::get($key);

        if (! is_array($stored) && ! $stored instanceof Arrayable) {
            return [];
        }

        $owner = data_get($stored, 'entry');

        if ($owner !== null && $owner !== $this->owner($entryId)) {
            return [];
        }

        return collect(data_get($stored, $field) ?? [])->all();
    }

    /** Entries own session state by their default-site id, which every site's page agrees on. */
    private function owner(string $entryId): string
    {
        if (! Site::hasMultiple()) {
            return $entryId;
        }

        if (! isset($this->owners[$entryId])) {
            $entry = Entry::find($entryId);

            $this->owners[$entryId] = $entry?->hasOrigin() ? $entry->origin()->id() : $entryId;
        }

        return $this->owners[$entryId];
    }
}
