<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The allocator processes a bounded batch per run. Ordering that batch by
     * last attempt (never-attempted first) instead of age keeps blocked
     * flights from monopolizing it: fresh flights are considered immediately,
     * blocked ones retry in rotation.
     */
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->timestamp('allocation_attempted_at')->nullable()->after('last_seen_at');
            $table->index('allocation_attempted_at');
        });

        // Backfill existing flights so only genuinely new ones count as
        // never-attempted. Without this, the first sync after deploying sees
        // the whole backlog as "fresh", ties fall back to oldest-first, and
        // a backlog larger than the batch stalls new flights one more time.
        DB::table('flights')->update(['allocation_attempted_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->dropIndex(['allocation_attempted_at']);
            $table->dropColumn('allocation_attempted_at');
        });
    }
};
