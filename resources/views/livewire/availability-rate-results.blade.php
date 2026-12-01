<div class="relative">
    @if (! $data->hasDates())
    <div class="flex flex-col py-4">
        <dt class="text-lg font-medium">{{ trans('statamic-resrv::frontend.pleaseSelectDates') }}</dt>
    </div>
    @elseif (! empty($rows))
    <div class="grid grid-cols-1 gap-2 mt-4" role="list">
        @foreach ($this->entries as $id => $entry)
            @php($row = $rows[$id] ?? null)
            @continue(! $row)
            <div
                class="flex flex-wrap items-center justify-between gap-3 p-3 rounded-lg border {{ $entryId === $id ? 'border-blue-600 bg-blue-50' : 'border-gray-300 bg-gray-50' }}"
                role="listitem"
                wire:key="rate-results-{{ $id }}"
            >
                <div class="flex flex-col">
                    <span class="font-bold">{{ $entry->get('title') }}</span>
                    <span class="text-sm text-gray-500">
                        @if ($row['status'] === 'available')
                            {{ trans('statamic-resrv::frontend.entryAvailable') }}
                        @elseif ($row['status'] === 'booked')
                            {{ trans('statamic-resrv::frontend.entryBooked') }}
                        @else
                            {{ trans('statamic-resrv::frontend.entryNotOffered') }}
                        @endif
                    </span>
                </div>
                <div class="flex items-center gap-3">
                    @if ($row['price'] !== null)
                    <span class="font-medium {{ $row['status'] === 'available' ? '' : 'text-gray-400 line-through' }}">
                        @if ($row['original_price'])
                        <span class="text-sm text-gray-400 line-through">{{ config('resrv-config.currency_symbol') }} {{ $row['original_price'] }}</span>
                        @endif
                        {{ config('resrv-config.currency_symbol') }} {{ $row['price'] }}
                    </span>
                    @endif
                    @if ($row['status'] === 'available')
                    <button
                        type="button"
                        class="px-4 py-2 text-sm font-medium rounded-lg {{ $entryId === $id ? 'text-blue-700 bg-white border border-blue-600' : 'text-white bg-blue-600 hover:bg-blue-800' }}"
                        wire:click="selectEntry('{{ $id }}')"
                        @if ($entryId === $id) aria-pressed="true" @endif
                    >
                        {{ $entryId === $id ? trans('statamic-resrv::frontend.entryChosen') : trans('statamic-resrv::frontend.chooseEntry') }}
                    </button>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
    @if ($entryId)
        @if ($this->showOptions)
        <div class="flex flex-col gap-y-6 my-4">
            <livewire:options
                :data="$this->data"
                :filter="$this->showOptions"
                :entryId="$entryId"
                :resultsId="$this->getId()"
                :effectiveRateId="$rateId"
                :key="'rate-results-options-'.$entryId"
            />
        </div>
        @endif
        @if ($this->showExtras)
        <div class="flex flex-col gap-y-6 my-4">
            <livewire:extras
                :data="$this->data"
                :filter="$this->showExtras"
                :entryId="$entryId"
                :resultsId="$this->getId()"
                :effectiveRateId="$rateId"
                :key="'rate-results-extras-'.$entryId"
            />
        </div>
        @endif
        <div class="mt-6 xl:mt-8">
            <button
                type="button"
                class="w-full px-6 py-3.5 text-base font-medium text-white bg-blue-700 hover:bg-blue-800 focus:ring-4 focus:outline-none focus:ring-blue-300 rounded-lg text-center"
                wire:click="checkout()"
            >
                {{ trans('statamic-resrv::frontend.bookNow') }}
            </button>
        </div>
    @endif
    @endif
    @foreach (['entry' => 'searchError', 'availability' => 'searchError', 'cutoff' => 'youAreTooLate'] as $key => $title)
        @if ($errors->has($key) && $data->hasDates())
        <div class="flex flex-col py-4">
            <dt class="text-lg font-medium">{{ trans('statamic-resrv::frontend.'.$title) }}</dt>
            <dd class="mb-1 text-gray-500">{{ $errors->first($key) }}</dd>
        </div>
        @endif
    @endforeach
    <div class="absolute left-0 right-0 top-0 w-full h-full bg-white/50" wire:loading.delay.long>
        <span class="flex items-center justify-center w-full h-full">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="animate-spin w-5 h-5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
            </svg>
        </span>
    </div>
</div>
