<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Company extends Model
{
    protected $fillable = ['name','slug','email','phone','status','employee_portal_enabled','invite_quota','invited_by_invite_id'];

    public function subscriptions(): HasMany { return $this->hasMany(CompanySubscription::class); }
    public function invite(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Invite::class, 'invited_by_invite_id'); }
    public function activeSubscription(): ?CompanySubscription { return $this->subscriptions()->whereIn('status',['trial','active'])->latest('id')->first(); }
}
