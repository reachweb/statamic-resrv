<?php

namespace Reach\StatamicResrv\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Reach\StatamicResrv\Database\Factories\ExtraConditionFactory;
use Reach\StatamicResrv\Enums\ExtraConditionOperation as Operation;
use Reach\StatamicResrv\Livewire\Forms\AvailabilityData;
use Reach\StatamicResrv\Livewire\Forms\EnabledExtras;
use Reach\StatamicResrv\Traits\HandlesComparisons;

class ExtraCondition extends Model
{
    use HandlesComparisons, HasFactory;

    protected $table = 'resrv_extra_conditions';

    protected $primaryKey = 'extra_id';

    protected $guarded = [];

    protected $casts = [
        'conditions' => AsCollection::class,
    ];

    /**
     * Request-scoped memo of published extra ids per category, so repeated category-membership
     * checks across cart selections / parent children don't re-query the same category.
     *
     * @var array<int|string, Collection<int, int>>
     */
    private array $categoryExtraIdsCache = [];

    protected static function newFactory()
    {
        return ExtraConditionFactory::new();
    }

    public function parent()
    {
        return $this->belongsTo(Extra::class, 'extra_id');
    }

    public function requiredExtrasForEntry($statamic_id)
    {
        $extras = Extra::entriesWithConditions($statamic_id)
            ->get()
            ->transform(function ($extra) {
                $extra->conditions = collect(json_decode($extra->conditions));

                return $extra;
            });

        if ($extras->count() == 0) {
            return false;
        }

        $requiredConditions = $extras->mapWithKeys(function ($extra) {
            $required = $extra->conditions->filter(function ($condition) {
                return $condition->operation == 'required';
            });

            return [$extra->id => $required];
        });

        if ($requiredConditions->count() == 0) {
            return false;
        }

        return $requiredConditions;
    }

    public function hasRequiredExtrasSelected($statamic_id, $data)
    {
        $required = $this->requiredExtrasThatApply($statamic_id, $data);

        if (! $required || $required->count() == 0) {
            return true;
        }

        if (! Arr::exists($data, 'extras')) {
            return $required;
        }

        $check = $required->filter(function ($messages, $extra) use ($data) {
            if (! $data['extras']->contains('id', $extra)) {
                return true;
            }
        });

        if ($check->count() == 0) {
            return true;
        }

        return $check;
    }

    public function requiredExtrasThatApply($statamic_id, $data)
    {
        $required = $this->requiredExtrasForEntry($statamic_id);

        if (! $required) {
            return false;
        }

        $extrasThatApply = $required->mapWithKeys(function ($conditions, $extra_id) use ($data) {
            $neededExtras = collect();
            foreach ($conditions as $condition) {
                $checkedParameters = $this->checkAllParameters($condition, $extra_id, $data);
                if ($checkedParameters) {
                    $neededExtras->push($checkedParameters);
                }
            }

            return [$extra_id => $neededExtras];
        })->filter(fn ($item) => $item->count() !== 0);

        return $extrasThatApply;
    }

    /**
     * requiredExtrasThatApply() keeping the applying condition objects instead of their debug
     * messages, so callers can explain why an extra is required.
     *
     * @return Collection<int, Collection<int, object>> keyed by extra id
     */
    public function requiredConditionsThatApply($statamic_id, $data): Collection
    {
        $required = $this->requiredExtrasForEntry($statamic_id);

        if (! $required) {
            return collect();
        }

        return $required
            ->map(fn ($conditions, $extraId) => collect($conditions)
                ->filter(fn ($condition) => (bool) $this->checkAllParameters($condition, $extraId, $data))
                ->values())
            ->filter(fn (Collection $conditions) => $conditions->isNotEmpty());
    }

    public function calculateConditionArrays(Collection $extras, EnabledExtras $enabledExtras, AvailabilityData|Reservation|array $data): Collection
    {
        $required = collect();
        $hide = collect();
        $data = $this->mergeData($data, $enabledExtras);
        $extras->each(function ($extra) use ($data, $required, $hide) {
            $extra->conditions->each(function ($condition) use ($data, $required, $hide) {
                [$requiredConditions, $hideConditions] = $condition->createConditionsArray($data);
                if ($requiredConditions->count() > 0) {
                    $required->push($requiredConditions->toArray());
                }
                if ($hideConditions->count() > 0) {
                    $hide->push($hideConditions->toArray());
                }
            });
        });

        return collect([
            'required' => $required->flatten(),
            'hide' => $hide->flatten(),
        ]);
    }

    private function mergeData(AvailabilityData|Reservation|array $data, EnabledExtras $enabledExtras): array
    {
        if (is_array($data)) {
            return array_merge($data, ['extras' => $enabledExtras->extras->keys()]);
        }

        return array_merge(
            $data instanceof Reservation ? $data->toArray() : $data->toResrvArray(),
            ['extras' => $enabledExtras->extras->keys()]
        );
    }

    protected function createConditionsArray(array $data): array
    {
        $required = collect();
        $hide = collect();

        $this->conditions->each(function ($condition) use ($data, $required, $hide) {
            $condition = (object) $condition;

            if (! $this->shouldApplyCondition($condition, $data)) {
                $this->handleNotApplied($this->extra_id, $condition, $hide);

                return;
            }

            $this->handleApplied($this->extra_id, $condition, $required, $hide);
        });

        return [$required, $hide];
    }

    private function shouldApplyCondition(object $condition, array $data): bool
    {
        return match ($condition->type) {
            'always' => true,
            'pickup_time' => $this->checkTime($condition, $data['date_start']),
            'dropoff_time' => $this->checkTime($condition, $data['date_end']),
            'reservation_dates' => $this->checkDates($condition, $data),
            'reservation_duration' => $this->checkDuration($condition, $data),
            'extra_selected' => $this->checkInSelectedExtras($condition, $data),
            'extra_not_selected' => $this->checkNotInSelectedExtras($condition, $data),
            'extra_in_category_selected' => $this->checkExtraInCategorySelected($condition, $data),
            'no_extra_in_category_selected' => $this->checkNoExtraInCategorySelected($condition, $data),
            'rate' => $this->checkRate($condition, $data),
            default => false
        };
    }

    /**
     * Whether this extra's rate conditions keep it from $rateId: a "show" condition whose rates don't
     * include it, or a "hide" one whose rates do. Pricing and validation refuse the extra on such a
     * rate, so the other condition types, which hang on the visitor's selection, are not read here.
     */
    public function hidesForRate(int|string|null $rateId): bool
    {
        return collect($this->conditions)->contains(function ($condition) use ($rateId) {
            $condition = (object) $condition;

            if (($condition->type ?? null) !== 'rate') {
                return false;
            }

            $applies = $this->checkRate($condition, ['rate_id' => $rateId]);

            return match ($condition->operation ?? null) {
                Operation::SHOW->value => ! $applies,
                Operation::HIDDEN->value => $applies,
                default => false,
            };
        });
    }

    private function handleApplied(int $extraId, object $condition, Collection $required, Collection $hide): void
    {
        match ($condition->operation) {
            Operation::REQUIRED->value => $required->push($extraId),
            Operation::HIDDEN->value => $hide->push($extraId),
            default => null
        };
    }

    private function handleNotApplied(int $extraId, object $condition, Collection $hide): void
    {
        if ($condition->operation === Operation::SHOW->value) {
            $hide->push($extraId);
        }
    }

    // TODO: Why is this also here since we have shouldApplyCondition?
    protected function checkAllParameters($condition, $extra_id, $data)
    {
        switch ($condition->type) {
            case 'always':
                return 'Extra always required';
                break;
            case 'pickup_time':
                if ($this->checkTime($condition, $data['date_start'])) {
                    return 'Extra required because pick up time is in condition range';
                }
                break;
            case 'dropoff_time':
                if ($this->checkTime($condition, $data['date_end'])) {
                    return 'Extra required because drop off up time is in condition range';
                }
                break;
            case 'reservation_dates':
                if ($this->checkDates($condition, $data)) {
                    return 'Extra required because reservation dates are in condition range';
                }
                break;
            case 'reservation_duration':
                if ($this->checkDuration($condition, $data)) {
                    return 'Extra required because reservation duration are in condition range';
                }
                break;
            case 'extra_selected':
                if ($this->checkSelected($condition, $data)) {
                    return 'Extra required because extra with ID '.$condition->value.' is selected';
                }
                break;
            case 'extra_not_selected':
                if ($this->checkNotSelected($condition, $data)) {
                    return 'Extra required because extra with ID '.$condition->value.' is not selected';
                }
                break;
            case 'extra_in_category_selected':
                if ($this->checkExtraInCategorySelected($condition, $data)) {
                    return 'Extra required because an extra in category with ID '.$condition->value.' is selected';
                }
                break;
            case 'no_extra_in_category_selected':
                if ($this->checkNoExtraInCategorySelected($condition, $data)) {
                    return 'Extra required because no extra in category with ID '.$condition->value.' is selected';
                }
                break;
            case 'rate':
                if ($this->checkRate($condition, $data)) {
                    return 'Extra required because the rate with ID '.($data['rate_id'] ?? '').' is selected';
                }
                break;
        }
    }

    /** Whether the stay's rate is one of the condition's rates. */
    protected function checkRate($condition, $data): bool
    {
        $rateId = $data['rate_id'] ?? null;

        if (! is_numeric($rateId)) {
            return false;
        }

        return collect(Arr::wrap($condition->value ?? []))
            ->map(fn ($id) => (int) $id)
            ->contains((int) $rateId);
    }

    protected function checkTime($condition, $date)
    {
        $time_start = Carbon::createFromTimeString($condition->time_start);
        $time_end = Carbon::createFromTimeString($condition->time_end);
        $payload = new Carbon($date);

        $start_minutes = $time_start->hour * 60 + $time_start->minute;
        $end_minutes = $time_end->hour * 60 + $time_end->minute;
        $payload_minutes = $payload->hour * 60 + $payload->minute;

        // Overnight window (e.g. 21:00 -> 08:00): in range if after start OR before end.
        if ($end_minutes < $start_minutes) {
            return $payload_minutes >= $start_minutes || $payload_minutes <= $end_minutes;
        }

        // Same-day window: must fall within both bounds.
        return $payload_minutes >= $start_minutes && $payload_minutes <= $end_minutes;
    }

    protected function checkDates($condition, $data)
    {
        $condition_start = new Carbon($condition->date_start);
        $condition_end = new Carbon($condition->date_end);
        $date_start = new Carbon($data['date_start']);
        $date_end = new Carbon($data['date_end']);
        if ($condition_start->lessThanOrEqualTo($date_start) && $condition_end->greaterThanOrEqualTo($date_end)) {
            return true;
        }

        return false;
    }

    protected function checkDuration($condition, $data)
    {
        $date_start = new Carbon($data['date_start']);
        $date_end = new Carbon($data['date_end']);
        $duration = (int) $date_start->startOfDay()->diffInDays($date_end->startOfDay(), true);

        return $this->compare($duration, $condition->comparison, $condition->value);
    }

    protected function checkSelected($condition, $data)
    {
        if (! Arr::exists($data, 'extras')) {
            return false;
        }
        if ($data['extras']->contains('id', $condition->value)) {
            return true;
        }

        return false;
    }

    protected function checkNotSelected($condition, $data)
    {
        if (! Arr::exists($data, 'extras')) {
            return false;
        }
        if ($data['extras']->doesntContain('id', $condition->value)) {
            return true;
        }

        return false;
    }

    protected function checkInSelectedExtras($condition, $data)
    {
        if (! Arr::exists($data, 'extras') || $data['extras']->count() == 0) {
            return false;
        }

        if ($data['extras']->contains($condition->value)) {
            return true;
        }

        return false;
    }

    protected function checkNotInSelectedExtras($condition, $data)
    {
        if (! Arr::exists($data, 'extras')) {
            return false;
        }

        if ($data['extras']->doesntContain($condition->value)) {
            return true;
        }

        return false;
    }

    protected function checkExtraInCategorySelected($condition, $data)
    {
        if (! Arr::exists($data, 'extras') || $data['extras']->count() == 0) {
            return false;
        }

        $categoryExtras = $this->extraIdsInCategory($condition->value);

        // Selections arrive as plain ids (extras UI) or as id/quantity rows (checkout, manual reservations).
        $selected = $data['extras']->filter(function ($extra) use ($categoryExtras) {
            return $categoryExtras->contains(is_array($extra) ? ($extra['id'] ?? null) : $extra);
        });

        return $selected->count() > 0;
    }

    private function extraIdsInCategory($categoryId): Collection
    {
        return $this->categoryExtraIdsCache[$categoryId] ??= Extra::where('category_id', $categoryId)
            ->where('published', true)
            ->pluck('id');
    }

    protected function checkNoExtraInCategorySelected($condition, $data)
    {
        if (! Arr::exists($data, 'extras')) {
            return true; // No extras provided → none in category selected
        }

        $categoryExtras = $this->extraIdsInCategory($condition->value);

        // Selections arrive as plain ids (extras UI) or as id/quantity rows (checkout, manual reservations).
        $selected = $data['extras']->filter(function ($extra) use ($categoryExtras) {
            return $categoryExtras->contains(is_array($extra) ? ($extra['id'] ?? null) : $extra);
        });

        return $selected->count() == 0;
    }
}
