<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruitmentInterview extends Model
{
    use BelongsToCompany;

    protected $table = 'recruitment_interviews';
    protected $fillable = ['company_id', 'candidate_id', 'scheduled_at', 'interviewer', 'mode', 'status', 'rating', 'note'];
    protected $casts = ['scheduled_at' => 'datetime'];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(RecruitmentCandidate::class, 'candidate_id');
    }

    /** Scheduled interview whose time has passed and still has no result. */
    public function awaitingEvaluation(): bool
    {
        return $this->status === 'scheduled' && $this->scheduled_at->isPast();
    }
}
