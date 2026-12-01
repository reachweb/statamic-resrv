<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A rate's title and description on the other Statamic sites, as [site => [title, description]]:
     * title and description stay the default site's, and each falls back to them. A reservation keeps
     * the site it was booked on, so its emails and the CP show the rate in that site; null for
     * reservations made before, and for those made in the CP, which show the default site's.
     */
    public function up(): void
    {
        Schema::table('resrv_rates', function (Blueprint $table) {
            $table->json('translations')->nullable()->after('description');
        });

        Schema::table('resrv_reservations', function (Blueprint $table) {
            $table->string('site')->nullable()->after('rate_id');
        });
    }

    public function down(): void
    {
        Schema::table('resrv_rates', function (Blueprint $table) {
            $table->dropColumn('translations');
        });

        Schema::table('resrv_reservations', function (Blueprint $table) {
            $table->dropColumn('site');
        });
    }
};
