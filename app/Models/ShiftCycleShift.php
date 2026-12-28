<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of a shift cycle: a shift worked for a number of days in order. */
class ShiftCycleShift extends Model
{
    protected $table = 'shift_cycle_shifts';

    protected $fillable = [
        'shift_cycle_id',
        'shift_id',
        'position',
        'days',
    ];

    protected $casts = [
        'position' => 'integer',
        'days' => 'integer',
    ];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(ShiftCycle::class, 'shift_cycle_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
