<?php

namespace Reach\StatamicResrv\Livewire\Attributes;

use Attribute;
use Illuminate\Support\Facades\Session;
use Livewire\Attribute as LivewireAttribute;
use Livewire\Form;

/**
 * Persists a Livewire Form property in the session as a plain array so it works
 * with Laravel 13's `session.serialization = 'json'` default (and with legacy
 * `php` sessions) without storing PHP objects or synthetic wrappers in the session.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class SessionForm extends LivewireAttribute
{
    public function __construct(
        protected string $key,
    ) {}

    public function mount($params): void
    {
        if (! Session::exists($this->key)) {
            return;
        }

        $form = $this->getValue();

        if ($form instanceof Form) {
            $form->fill(Session::get($this->key));
        }
    }

    public function dehydrate($context): void
    {
        $form = $this->getValue();

        if (! $form instanceof Form) {
            return;
        }

        $value = method_exists($form, 'toSessionArray')
            ? $form->toSessionArray()
            : $form->toArray();

        Session::put($this->key, $value);
    }
}
