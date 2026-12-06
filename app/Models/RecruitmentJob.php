<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecruitmentJob extends Model
{
    use BelongsToCompany;

    protected $table = 'recruitment_jobs';
    protected $fillable = ['company_id', 'title', 'department_id', 'openings', 'status', 'notes'];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(RecruitmentCandidate::class, 'recruitment_job_id');
    }
}
