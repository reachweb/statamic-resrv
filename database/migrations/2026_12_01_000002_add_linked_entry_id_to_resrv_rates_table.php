<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An optional Statamic entry in any collection that a rate stands for, such as a cruise's page:
     * the id of the entry's origin, which resolves to the entry on each site.
     */
    public function up(): void
    {
        Schema::table('resrv_rates', function (Blueprint $table) {
            $table->string('linked_entry_id')->nullable()->after('translations');
        });
    }

    public function down(): void
    {
        Schema::table('resrv_rates', function (Blueprint $table) {
            $table->dropColumn('linked_entry_id');
        });
    }
};
