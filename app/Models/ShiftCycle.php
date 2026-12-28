<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A repeating rotation: an ordered list of shifts, each for a number of days,
 * anchored on a start date and repeating with no end date.
 */
class ShiftCycle extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'start_date',
    ];

    protected $casts = [
        'start_date' => 'date',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(ShiftCycleShift::class)->orderBy('position');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** Total length of one full turn of the cycle in days. */
    public function durationDays(): int
    {
        $days = (int) $this->entries->sum(fn (ShiftCycleShift $entry) => max(1, (int) $entry->days));

        return $days > 0 ? $days : 0;
    }
}
