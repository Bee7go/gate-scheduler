<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A window is identified by its gate and interval. The unique index makes
     * creation race-safe (createOrFirst / firstOrCreate recover from the
     * constraint instead of double-booking); exact duplicates that may exist
     * from before are collapsed first, keeping the oldest row.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            DELETE FROM gate_unavailabilities
            WHERE id NOT IN (
                SELECT MIN(id) FROM gate_unavailabilities
                GROUP BY gate_id, start_at, end_at
            )
        SQL);

        Schema::table('gate_unavailabilities', function (Blueprint $table) {
            $table->unique(['gate_id', 'start_at', 'end_at'], 'gate_unavailabilities_window_unique');
        });
    }

    public function down(): void
    {
        Schema::table('gate_unavailabilities', function (Blueprint $table) {
            $table->dropUnique('gate_unavailabilities_window_unique');
        });
    }
};
