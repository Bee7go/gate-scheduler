<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Scopes are now required at key creation. Keys from before scopes
     * existed (scopes = null) were unrestricted; give them all three scopes
     * explicitly so their access does not change.
     */
    public function up(): void
    {
        DB::table('api_keys')
            ->whereNull('scopes')
            ->update(['scopes' => json_encode(['read', 'write', 'sync'])]);
    }

    /**
     * Irreversible by design: which keys were null cannot be known afterwards,
     * and reverting would only widen access. Restore from backup if needed.
     */
    public function down(): void
    {
        //
    }
};
