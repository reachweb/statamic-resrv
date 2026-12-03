<?php

namespace Reach\StatamicResrv\Tests\Rate;

use Illuminate\Support\Facades\DB;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Tests\TestCase;

class RatePriceDateMigrationTest extends TestCase
{
    public function test_normalises_sqlite_override_dates_and_keeps_the_newest_duplicate()
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite stores a time in the date column.');
        }

        $rate = Rate::factory()->create();

        $row = fn (string $date, float $price, string $updatedAt) => [
            'rate_id' => $rate->id,
            'statamic_id' => 'entry',
            'date' => $date,
            'price' => $price,
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ];

        DB::table('resrv_rate_prices')->insert([
            // Saved in the CP only.
            $row('2027-06-10 00:00:00', 10, '2027-01-01 10:00:00'),
            // CP edit, then a newer import of the same date.
            $row('2027-06-11 00:00:00', 20, '2027-01-01 10:00:00'),
            $row('2027-06-11', 21, '2027-01-02 10:00:00'),
            // Import, then a newer CP edit of the same date.
            $row('2027-06-12', 30, '2027-01-01 10:00:00'),
            $row('2027-06-12 00:00:00', 31, '2027-01-02 10:00:00'),
        ]);

        (include __DIR__.'/../../database/migrations/2026_12_03_000000_normalize_resrv_rate_prices_dates.php')->up();

        $this->assertSame(
            ['2027-06-10' => 10.0, '2027-06-11' => 21.0, '2027-06-12' => 31.0],
            DB::table('resrv_rate_prices')->orderBy('date')->pluck('price', 'date')->map(fn ($p) => (float) $p)->all()
        );
    }
}
