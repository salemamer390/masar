<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A single invite code. Platform codes (company_id null) are created by the
 * owner; company codes are shared by a company account with its own quota.
 */
class Invite extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_USED = 'used';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'code', 'company_id', 'created_by_user_id',
        'note', 'email', 'phone', 'requested_at',
        'max_uses', 'uses', 'expires_at', 'revoked_at', 'last_used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
        'requested_at' => 'datetime',
        'max_uses' => 'integer',
        'uses' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Companies that created their account with this code. */
    public function invitedCompanies(): HasMany
    {
        return $this->hasMany(Company::class, 'invited_by_invite_id');
    }

    /** The signup-page request this code was created for, if any. */
    public function inviteRequest(): HasOne
    {
        return $this->hasOne(InviteRequest::class);
    }

    /**
     * The requester's phone: copied onto the invite when the code was created
     * for a signup-page request, or read from that request while it exists.
     */
    public function requesterPhone(): ?string
    {
        $own = trim((string) $this->phone);

        if ($own !== '') {
            return $own;
        }

        // Only the loaded relation: the owner panel loads it when the requests
        // table exists, so this never queries per row or hits a missing table.
        return $this->relationLoaded('inviteRequest') ? ($this->inviteRequest?->phone ?: null) : null;
    }

    /** When the signup-page request came in, kept after the request is deleted. */
    public function requestedAt(): ?Carbon
    {
        return $this->requested_at
            ?? ($this->relationLoaded('inviteRequest') ? $this->inviteRequest?->created_at : null);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isExhausted(): bool
    {
        return $this->uses >= $this->max_uses;
    }

    public function remaining(): int
    {
        return max(0, (int) $this->max_uses - (int) $this->uses);
    }

    public function isUsable(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired() && ! $this->isExhausted();
    }

    public function statusKey(): string
    {
        if ($this->isRevoked()) {
            return self::STATUS_REVOKED;
        }
        if ($this->isExpired()) {
            return self::STATUS_EXPIRED;
        }
        if ($this->isExhausted()) {
            return self::STATUS_USED;
        }

        return self::STATUS_ACTIVE;
    }

    public function statusLabel(): string
    {
        return [
            self::STATUS_ACTIVE => __('صالحة'),
            self::STATUS_USED => __('مستخدمة'),
            self::STATUS_EXPIRED => __('منتهية'),
            self::STATUS_REVOKED => __('ملغاة'),
        ][$this->statusKey()];
    }

    public static function generateCode(): string
    {
        do {
            $code = 'ODIR-'.strtoupper(Str::random(6));
        } while (static::query()->where('code', $code)->exists());

        return $code;
    }

    public function signupUrl(): string
    {
        return route('site.signup', ['invite' => $this->code]);
    }

    public function shareText(): string
    {
        return __('انضم إلى :brand عبر هذه الدعوة', ['brand' => config('app.brand', 'ODIR HR')]).': '.$this->signupUrl();
    }
}
