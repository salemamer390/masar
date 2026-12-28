<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named working window inside one company.
 *
 * The default shift («الدوام الرسمي») mirrors the company's أوقات الدوام
 * settings; its start/end/grace are written back to those settings so there is
 * one source of truth. Any other shift is a plain company row.
 */
class Shift extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'start_time',
        'end_time',
        'grace_minutes',
        'is_default',
        'sort_order',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'grace_minutes' => 'integer',
        'sort_order' => 'integer',
    ];

    public function cycleEntries(): HasMany
    {
        return $this->hasMany(ShiftCycleShift::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** The shift window ends on the following calendar day. */
    public function isOvernight(): bool
    {
        return $this->minutesOf($this->end_time) <= $this->minutesOf($this->start_time);
    }

    /** Length of the shift in minutes, counting an overnight shift in full. */
    public function durationMinutes(): int
    {
        $start = $this->minutesOf($this->start_time);
        $end = $this->minutesOf($this->end_time);
        if ($end <= $start) {
            $end += 1440;
        }

        return $end - $start;
    }

    /** @return array{0:int,1:int} start and end as minutes from midnight (end may exceed 1440) */
    public function windowMinutes(): array
    {
        $start = $this->minutesOf($this->start_time);
        $end = $this->minutesOf($this->end_time);
        if ($end <= $start) {
            $end += 1440;
        }

        return [$start, $end];
    }

    public function startLabel(): string
    {
        return $this->clockLabel($this->start_time);
    }

    public function endLabel(): string
    {
        return $this->clockLabel($this->end_time);
    }

    private function clockLabel($value): string
    {
        $value = is_string($value) ? $value : '';
        return substr($value, 0, 5);
    }

    private function minutesOf($time): int
    {
        $parts = explode(':', substr((string) $time, 0, 5));
        return ((int) ($parts[0] ?? 0) * 60) + (int) ($parts[1] ?? 0);
    }
}
