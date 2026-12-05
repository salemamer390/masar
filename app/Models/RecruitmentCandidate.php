<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecruitmentCandidate extends Model
{
    use BelongsToCompany;

    public const STAGES = ['applied', 'screening', 'interview', 'offer', 'hired', 'rejected'];

    protected $table = 'recruitment_candidates';
    protected $fillable = [
        'company_id', 'recruitment_job_id', 'full_name', 'position_title', 'phone', 'phone_key', 'email', 'stage', 'source',
        'cv_path', 'cv_name', 'notes', 'employee_id', 'hired_at',
    ];
    protected $casts = ['hired_at' => 'datetime'];

    public function job(): BelongsTo
    {
        return $this->belongsTo(RecruitmentJob::class, 'recruitment_job_id');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(RecruitmentInterview::class, 'candidate_id');
    }

    /** Digits only, last 10, so 0101..., +2010... and 2010... match each other. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        return $digits === '' ? null : substr($digits, -10);
    }
}
