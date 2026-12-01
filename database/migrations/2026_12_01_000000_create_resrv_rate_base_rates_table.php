<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The base rates a shared rate draws from besides its base_rate_id, for example the time
     * blocks a boat trip spans: a full-day cruise takes one unit from the morning block (its
     * base_rate_id) and one from the afternoon block (a row here). A booking takes stock from
     * every base, and a day is available only while every base has enough. base_rate_id stays
     * the primary base: relative prices and the CP availability view still read it.
     */
    public function up(): void
    {
        Schema::create('resrv_rate_base_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rate_id')->constrained('resrv_rates')->cascadeOnDelete();
            $table->foreignId('base_rate_id')->constrained('resrv_rates')->cascadeOnDelete();

            $table->unique(['rate_id', 'base_rate_id']);
            $table->index('base_rate_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resrv_rate_base_rates');
    }
};
