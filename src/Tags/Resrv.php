<?php

namespace Reach\StatamicResrv\Tags;

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Reach\StatamicResrv\Enums\ReservationStatus;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Support\BookingSession;
use Reach\StatamicResrv\Traits\HandlesMultisiteIds;
use Statamic\Exceptions\NotFoundHttpException;
use Statamic\Tags\Tags;

class Resrv extends Tags
{
    use HandlesMultisiteIds;

    public function searchJson()
    {
        // HTML-safe flags so the JSON is safe to embed directly in markup or attributes;
        // Antlers does not escape tag output, and default /-escaping alone is fragile.
        return json_encode(app(BookingSession::class)->search(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    public function reservationFromUri()
    {
        $validator = Validator::make(request()->all(), [
            'ref' => 'required|string|max:255',
            'hash' => 'required|string|size:64',
        ]);

        if ($validator->fails()) {
            throw new NotFoundHttpException;
        }

        $reservation = Reservation::findForCustomerLookup(
            request()->get('ref'),
            request()->get('hash'),
            $this->lookupStatuses(),
        );

        if (! $reservation) {
            throw new NotFoundHttpException;
        }

        // A pair cannot loop over an Eloquent model (it prints the model's JSON instead), so it gets
        // the array: prices as strings, the entry's id, title, slug and url, and the customer.
        // A variable keeps the model, whose relations and accessors (rate, extras, childs...)
        // Antlers reads lazily.
        return $this->isPair ? $reservation->toArray() : $reservation;
    }

    /**
     * Statuses a customer deep link may resolve to: live bookings (confirmed + partner) by
     * default, or an explicit pipe-separated `statuses` parameter for pages that need more.
     *
     * @return string[]
     */
    protected function lookupStatuses(): array
    {
        $statuses = $this->params->get('statuses');

        if (! $statuses) {
            return ReservationStatus::live();
        }

        return collect(explode('|', $statuses))
            ->map(fn (string $status) => trim($status))
            ->map(function (string $status) use ($statuses) {
                if ($status === '') {
                    throw new \Exception('Resrv Tag error: Empty status segment in statuses parameter: '.$statuses);
                }

                $case = ReservationStatus::tryFrom($status);

                if ($case === null) {
                    throw new \Exception('Resrv Tag error: Invalid reservation status: '.$status);
                }

                return $case->value;
            })
            ->values()
            ->all();
    }

    public function cutoff()
    {
        $entryId = $this->params->get('entry') ?? $this->context->get('id');
        $date = $this->params->get('date') ?? now()->format('Y-m-d');

        if (! $entryId) {
            return throw new \Exception('Resrv Tag error: No entry ID provided or could be found in context.');
        }

        try {
            // Resrv data lives on the origin entry; a localization's id has no row of its own.
            $resrvEntry = ResrvEntry::whereItemId($this->getDefaultSiteEntry($entryId)->id());
        } catch (\Exception $e) {
            return throw new \Exception('Resrv Tag error: Entry not found for ID: '.$entryId);
        }

        $schedule = $resrvEntry->getCutoffScheduleForDate($date);

        if (! $schedule) {
            return [
                'has_cutoff_rules' => false,
                'starting_time' => null,
                'cutoff_time' => null,
                'cutoff_hours' => null,
                'schedule_name' => null,
            ];
        }

        // Calculate cutoff time
        $reservationDate = Carbon::parse($date);
        $startingDateTime = Carbon::parse($reservationDate->format('Y-m-d').' '.$schedule['starting_time']);
        $cutoffDateTime = $startingDateTime->copy()->subHours($schedule['cutoff_hours']);

        return [
            'has_cutoff_rules' => true,
            'starting_time' => $schedule['starting_time'],
            'cutoff_time' => $cutoffDateTime->format('H:i'),
            'cutoff_datetime' => $cutoffDateTime->toISOString(),
            'cutoff_hours' => $schedule['cutoff_hours'],
            'schedule_name' => $schedule['schedule_name'],
            'is_past_cutoff' => Carbon::now()->greaterThan($cutoffDateTime),
        ];
    }
}
