<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RecruitmentSheetSource extends Model
{
    use BelongsToCompany;

    protected $table = 'recruitment_sheet_sources';
    protected $fillable = ['company_id', 'url', 'last_synced_at', 'last_result'];
    protected $casts = ['last_synced_at' => 'datetime'];
}
