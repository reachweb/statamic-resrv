<?php

namespace Reach\StatamicResrv\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Reach\StatamicResrv\Database\Factories\ChildReservationFactory;
use Reach\StatamicResrv\Money\Price as PriceClass;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Site;

class ChildReservation extends Model
{
    use HasFactory;

    protected $table = 'resrv_child_reservations';

    // Explicit allow-list (vs. $guarded = []) so untrusted input can't mass-assign the primary key
    // or any column not written by app code.
    protected $fillable = [
        'reservation_id',
        'date_start',
        'date_end',
        'quantity',
        'rate_id',
        'cancellation_policy',
        'free_cancellation_period',
        'price',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'date_start' => 'datetime',
        'date_end' => 'datetime',
        'price' => PriceClass::class,
        'free_cancellation_period' => 'integer',
    ];

    protected static function newFactory()
    {
        return ChildReservationFactory::new();
    }

    public function parent()
    {
        return $this->belongsTo(Reservation::class, 'reservation_id');
    }

    public function rate(): BelongsTo
    {
        return $this->belongsTo(Rate::class, 'rate_id')->withTrashed();
    }

    /** The rate's title on $site, or on the site of the reservation it belongs to (Reservation::getRateLabel()). */
    public function getRateLabel(?string $site = null): string
    {
        $site ??= $this->parent?->site ?? Site::default()->handle();

        return $this->rate?->titleFor($site) ?? 'Default';
    }

    /** The entry the rate is linked to, on the same site as getRateLabel(). */
    public function getRateEntry(?string $site = null): ?EntryContract
    {
        return $this->rate?->linkedEntry($site ?? $this->parent?->site ?? Site::default()->handle());
    }

    public function getPropertyAttributeLabel(): string
    {
        return $this->getRateLabel();
    }
}
