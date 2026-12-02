<?php

namespace Reach\StatamicResrv\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Reach\StatamicResrv\Database\Factories\ExtraFactory;
use Reach\StatamicResrv\Enums\AddonBlocker;
use Reach\StatamicResrv\Facades\Price;
use Reach\StatamicResrv\Money\Price as PriceClass;
use Reach\StatamicResrv\Scopes\OrderScope;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Traits\HandlesAvailabilityDates;
use Reach\StatamicResrv\Traits\HandlesMultisiteIds;
use Reach\StatamicResrv\Traits\HandlesOrdering;

class Extra extends Model
{
    use HandlesAvailabilityDates, HandlesMultisiteIds, HandlesOrdering, HasFactory, SoftDeletes;

    protected $table = 'resrv_extras';

    /**
     * The data type of the primary key ID.
     * Set to string for PostgreSQL compatibility with dynamic_pricing_assignments table.
     *
     * @var string
     */
    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'slug',
        'category_id',
        'price',
        'price_type',
        'allow_multiple',
        'custom',
        'override_label',
        'maximum',
        'description',
        'order',
        'published',
    ];

    protected $casts = [
        'published' => 'boolean',
        'allow_multiple' => 'boolean',
        'price' => PriceClass::class,
    ];

    protected $with = ['conditions'];

    protected static function newFactory()
    {
        return ExtraFactory::new();
    }

    public function conditions()
    {
        return $this->hasOne(ExtraCondition::class);
    }

    public function category()
    {
        return $this->belongsTo(ExtraCategory::class, 'category_id');
    }

    public function entries()
    {
        return $this->belongsToMany(Entry::class, 'resrv_entry_extra');
    }

    public function getPriceAttribute($value)
    {
        return Price::create($value);
    }

    protected static function booted()
    {
        static::addGlobalScope(new OrderScope);
    }

    protected function orderingQuery()
    {
        return $this->newQuery()->where('category_id', $this->category_id);
    }

    public function priceForDates($data)
    {
        $this->initiateAvailabilityUnsafe($data);

        $dynamicPricing = $this->getDynamicPricing($this->id, $this->price);

        if ($dynamicPricing) {
            $this->price = $dynamicPricing->applyRest($this->price)->format();
        }

        $basePrice = $this->calculatePriceByType($data);

        if ($dynamicPricing) {
            $basePrice = $dynamicPricing->applyClamps($basePrice);
        }

        return $this->applyQuantityIfNeeded($basePrice)->format();
    }

    private function calculatePriceByType($data)
    {
        switch ($this->price_type) {
            case 'relative':
                return $this->calculateRelativePrice($data);
            case 'perday':
                return $this->calculatePerDayPrice();
            case 'custom':
                return $this->calculateCustomPrice($data);
            default:
                return $this->calculateDefaultPrice();
        }
    }

    private function calculateRelativePrice($data)
    {
        return $this->price->multiply($this->getRelativePrice($data));
    }

    private function calculatePerDayPrice()
    {
        return $this->price->multiply($this->duration);
    }

    private function calculateCustomPrice($data)
    {
        return $this->price->multiply($this->getCustomPrice($data));
    }

    private function calculateDefaultPrice()
    {
        return $this->price;
    }

    private function applyQuantityIfNeeded($price)
    {
        if (config('resrv-config.ignore_quantity_for_prices', false)) {
            return $price;
        }

        // The rate may divide the booked quantity (units_per_addon) — see HandlesAvailabilityDates::quantityForAddons().
        $quantity = $this->quantityForAddons();

        return $quantity > 1 ? $price->multiply($quantity) : $price;
    }

    public function priceForReservation($reservation)
    {
        $data = [];
        $data['date_start'] = $reservation->date_start;
        $data['date_end'] = $reservation->date_end;
        $data['quantity'] = $reservation->quantity;
        $data['item_id'] = $reservation->item_id ?? $reservation->parent->item_id;
        if ($reservation->rate_id) {
            $data['rate_id'] = $reservation->rate_id;
        }

        return $this->priceForDates($data);
    }

    // The line for $quantity units, clamped as a whole by dynamic pricing; priceForDates() is one unit's
    // price. AddonQuote prices both.
    public function calculatePrice($data, $quantity)
    {
        $this->initiateAvailabilityUnsafe($data);

        $dynamicPricing = $this->getDynamicPricing($this->id, $this->price);

        if ($dynamicPricing) {
            $this->price = $dynamicPricing->applyRest($this->price)->format();
        }
        if ($this->price_type == 'perday') {
            $price = $this->price->multiply($quantity)->multiply($this->duration);
        }
        if ($this->price_type == 'fixed') {
            $price = $this->price->multiply($quantity);
        }
        if ($this->price_type == 'relative') {
            $price = $this->price->multiply($this->getRelativePrice($data))->multiply($quantity);
        }
        if ($this->price_type == 'custom') {
            $price = $this->price->multiply($this->getCustomPrice($data))->multiply($quantity);
        }
        if ($dynamicPricing) {
            $price = $dynamicPricing->applyClamps($price);
        }

        return $this->applyQuantityIfNeeded($price);
    }

    /**
     * The line charged for this extra on the reservation. The manual-reservation flow and the
     * checkout snapshot it on the pivot (total) because a binding dynamic-pricing clamp makes the
     * line non-linear in the unit price — and a rounded unit price cannot rebuild it
     * (100.00 ÷ 3 × 3 = 99.99). Older checkout rows carry no total and are price × quantity.
     */
    public function priceFromPivot()
    {
        if (($this->pivot->total ?? null) !== null) {
            return Price::create($this->pivot->total)->format();
        }

        return Price::create($this->pivot->price)->multiply($this->pivot->quantity)->format();
    }

    /**
     * Why $quantity units of this extra cannot be booked, or null when they can. An extra that
     * does not allow multiple carries no maximum, so it is capped at one unit here.
     */
    public function quantityBlocker(int $quantity): ?AddonBlocker
    {
        return match (true) {
            ! $this->allow_multiple && $quantity > 1 => AddonBlocker::ExtraNotMultiple,
            $this->maximum > 0 && $quantity > $this->maximum => AddonBlocker::ExtraOverMaximum,
            default => null,
        };
    }

    /** quantityBlocker() as the message the checkout form and the CP both show. */
    public function quantityError(int $quantity): ?string
    {
        return match ($this->quantityBlocker($quantity)) {
            AddonBlocker::ExtraNotMultiple => __('The extra ":name" cannot be added more than once.', ['name' => $this->name]),
            AddonBlocker::ExtraOverMaximum => __('The selected quantity exceeds the maximum allowed for this extra.'),
            default => null,
        };
    }

    /**
     * The extras a customer can see and select: published, not trashed (global scope) and not in
     * an unpublished category. Apply it on an entry's extras() relation for the attachment half.
     * An extra without a category (or whose category was deleted — category_id is nulled) is
     * listed under "Uncategorized" (HandlesExtrasQueries::createExtraCategoryObject()), so only
     * a live, unpublished category hides it. AddonQuote lists and books extras through this scope;
     * the required-extras gate (scopeEntriesWithConditions()) is a raw query that re-applies
     * published + not trashed by hand and shares only the category subquery — keep the two in step.
     */
    public function scopeSelectable($query)
    {
        return $query->where('resrv_extras.published', true)
            ->whereNotExists(self::unpublishedCategoryQuery());
    }

    /**
     * EXISTS-subquery for "this extra's category is unpublished". A closure rather than a scope so
     * the raw query in scopeEntriesWithConditions(), which bypasses Eloquent, can share it.
     */
    public static function unpublishedCategoryQuery(): \Closure
    {
        return fn ($query) => $query->select(DB::raw(1))
            ->from('resrv_extra_categories')
            ->whereColumn('resrv_extra_categories.id', 'resrv_extras.category_id')
            ->where('resrv_extra_categories.published', false);
    }

    public function scopeEntriesWithConditions($query, $entry)
    {
        $statamicEntry = $this->getDefaultSiteEntry($entry);
        $entry = Entry::whereItemId($statamicEntry->id());

        // This raw query bypasses scopeSelectable() and the SoftDeletes global scope, so apply the
        // same predicate by hand — the required-extras gate must only enforce extras the customer
        // can actually see and select, otherwise an unpublished/trashed required extra (or one in
        // an unpublished category) permanently blocks checkout.
        return DB::table('resrv_extras')
            ->join('resrv_entry_extra', function ($join) use ($entry) {
                $join->on('resrv_extras.id', '=', 'resrv_entry_extra.extra_id')
                    ->where('resrv_entry_extra.entry_id', '=', $entry->id);
            })
            ->join('resrv_extra_conditions', function ($join) {
                $join->on('resrv_extras.id', '=', 'resrv_extra_conditions.extra_id');
            })
            ->where('resrv_extras.published', true)
            ->whereNull('resrv_extras.deleted_at')
            ->whereNotExists(self::unpublishedCategoryQuery())
            ->select('resrv_extras.*', 'resrv_extra_conditions.*');
    }

    protected function getRelativePrice($data)
    {
        // AddonQuote looks the stay's price up once for all its relative extras.
        if (is_array($data) && array_key_exists('relative_price', $data)) {
            return $data['relative_price'];
        }

        if ($data instanceof Reservation) {
            $data = $this->initiateAvailabilityFromReservation($data);
        }

        return (new Availability)->getPricing($data, $data['item_id'], true);
    }

    protected function getCustomPrice($reservation)
    {
        if (! $reservation instanceof Reservation) {
            if (array_key_exists('customer', $reservation)) {
                $customer = $reservation['customer'];
            } else {
                // This part handles the case when the extra is loaded before checkout
                $customer = app(BookingSession::class)->search()['customer'] ?? null;

                if (is_array($customer) && self::isCustomPriceMultiplier($customer[$this->custom] ?? null)) {
                    return $customer[$this->custom];
                }

                // Fail gracefully if not found, or not a count the price can multiply by
                return 1;
            }
        } else {
            // Use customerData accessor instead of customer property
            if (! $reservation->customerData || ! $reservation->customerData->has($this->custom)) {
                return 1;
            }
            $customer = $reservation->customerData;
        }

        if (! $customer->has($this->custom)) {
            throw new \Exception('The custom price data is missing for extra '.$this->name);
        }

        $value = $customer->get($this->custom);

        if (! self::isCustomPriceMultiplier($value)) {
            throw new \Exception('The custom price data is not a number of 0 or more for extra '.$this->name);
        }

        return $value;
    }

    /**
     * Whether a customer value can multiply a custom extra's price: a number of 0 or more. The guest
     * counts come from the visitor's search, so a negative one would lower the total.
     */
    public static function isCustomPriceMultiplier(mixed $value): bool
    {
        return is_numeric($value) && $value >= 0;
    }

    protected function initiateAvailabilityFromReservation($data)
    {
        $reservationData = [];
        $reservationData['date_start'] = $data->date_start;
        $reservationData['date_end'] = $data->date_end;
        $reservationData['quantity'] = $data->quantity;
        $reservationData['item_id'] = $data->item_id ?? $data->parent->item_id;
        if ($data->rate_id) {
            $reservationData['rate_id'] = $data->rate_id;
        }

        return $reservationData;
    }

    protected function getDynamicPricing($id, $price)
    {
        return DynamicPricing::searchForExtra($id, $price, $this->date_start, $this->date_end, $this->duration);
    }
}
