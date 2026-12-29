<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A flight row is one visit, not one aircraft: an aircraft returning on a
     * later day gets a fresh row (new first_seen_at), so it can be allocated
     * a gate again. Before this, the row was unique per aircraft and its
     * first_seen_at never moved, so returning aircraft were stale forever.
     */
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->dropUnique(['icao24', 'airport_icao', 'direction']);
            $table->unique(['icao24', 'airport_icao', 'direction', 'first_seen_at'], 'flights_visit_unique');
        });
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->dropUnique('flights_visit_unique');
            $table->unique(['icao24', 'airport_icao', 'direction']);
        });
    }
};
