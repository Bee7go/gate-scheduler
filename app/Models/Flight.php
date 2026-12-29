<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 */
class Flight extends Model
{
    use HasFactory;
    use Prunable;

    protected $fillable = [
        'icao24',
        'airport_icao',
        'direction',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'allocation_attempted_at' => 'datetime',
    ];

    public function gateAllocation(): HasOne
    {
        return $this->hasOne(GateAllocation::class, 'flight_id');
    }

    /**
     * Flights that never received a gate age out; allocated flights are kept
     * because statistics read them for up to 92-day periods.
     */
    public function prunable(): Builder
    {
        $days = (int) config('services.sync.unallocated_flight_retention_days');

        return static::query()
            ->doesntHave('gateAllocation')
            ->where('created_at', '<', now()->subDays($days));
    }
}
