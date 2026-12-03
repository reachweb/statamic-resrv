<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * SQLite has no real date type, so overrides saved through Eloquent before 6.7.1 were stored
     * as "Y-m-d 00:00:00" while imports stored "Y-m-d". Rewrite them to "Y-m-d" so lookups by date
     * match. When a date has both forms (an import after a CP edit adds a second row the unique
     * index can't catch), keep the most recently updated row.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        DB::table('resrv_rate_prices')
            ->where('date', 'like', '% %')
            ->lazyById()
            ->each(function ($row) {
                $date = substr($row->date, 0, 10);

                $twin = DB::table('resrv_rate_prices')
                    ->where('rate_id', $row->rate_id)
                    ->where('statamic_id', $row->statamic_id)
                    ->where('date', $date)
                    ->first();

                if ($twin && [$twin->updated_at, $twin->id] > [$row->updated_at, $row->id]) {
                    DB::table('resrv_rate_prices')->where('id', $row->id)->delete();

                    return;
                }

                DB::transaction(function () use ($row, $twin, $date) {
                    if ($twin) {
                        DB::table('resrv_rate_prices')->where('id', $twin->id)->delete();
                    }

                    DB::table('resrv_rate_prices')->where('id', $row->id)->update(['date' => $date]);
                });
            });
    }

    public function down(): void
    {
        // Y-m-d is valid for the cast; nothing to restore.
    }
};
