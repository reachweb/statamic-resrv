<?php

namespace Reach\StatamicResrv\Livewire\Forms;

use Illuminate\Support\Collection;
use Livewire\Attributes\Validate;
use Livewire\Form;

class EnabledOptions extends Form
{
    #[Validate]
    public Collection $options;

    public function boot(): void
    {
        if (! isset($this->options)) {
            $this->options = collect();
        }
    }

    public function fill($values)
    {
        if (is_array($values) && is_array($values['options'] ?? null)) {
            $values['options'] = collect($values['options']);
        }

        parent::fill($values);
    }

    public function toSessionArray(): array
    {
        return [
            'options' => isset($this->options) ? $this->options->toArray() : [],
        ];
    }

    public function optionsToSync(): Collection
    {
        $this->validate();

        return $this->options->mapWithKeys(function ($option) {
            return [
                $option['id'] => ['value' => $option['value']],
            ];
        });
    }

    public function rules(): array
    {
        return [
            'options' => 'nullable|array',
            'options.*.id' => [
                'required',
                'integer',
            ],
            'options.*.price' => [
                'required',
                'numeric',
            ],
            'options.*.value' => [
                'required',
                'integer',
            ],
            'options.*.optionName' => [
                'required',
                'string',
            ],
            'options.*.valueName' => [
                'required',
                'string',
            ],
        ];
    }
}
