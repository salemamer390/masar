<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A visitor's request for an invite code from the signup page. The owner
 * answers it from /owner by creating a code for the requested email.
 */
class InviteRequest extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_INVITED = 'invited';
    public const STATUS_CLOSED = 'closed';

    protected $fillable = ['name', 'email', 'phone', 'status', 'invite_id', 'handled_at'];

    protected $casts = ['handled_at' => 'datetime'];

    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class);
    }

    public function isNew(): bool
    {
        return $this->status === self::STATUS_NEW;
    }

    public function statusLabel(): string
    {
        return [
            self::STATUS_NEW => __('جديد'),
            self::STATUS_INVITED => __('تم إرسال الدعوة'),
            self::STATUS_CLOSED => __('مغلق'),
        ][$this->status] ?? __('جديد');
    }
}
