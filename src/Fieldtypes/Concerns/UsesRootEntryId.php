<?php

namespace Reach\StatamicResrv\Fieldtypes\Concerns;

use Statamic\Contracts\Entries\Entry as EntryContract;

trait UsesRootEntryId
{
    /**
     * The id Resrv stores the field's entry data under. Resrv entries, extras, options, cutoff
     * rules and fixed pricing belong to the default-site entry, so a localization reads its root's.
     */
    protected function rootEntryId(): ?string
    {
        $parent = $this->field?->parent();

        return $parent instanceof EntryContract ? $parent->root()->id() : $parent?->id();
    }
}
