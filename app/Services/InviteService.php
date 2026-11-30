<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Invite;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Invite-only signup rules in one place: the owner switch, the per-account
 * quota, code validation and code creation.
 */
class InviteService
{
    public const SETTING_MODE = 'signup_invite_only';
    public const SETTING_DEFAULT_QUOTA = 'invite_default_quota';
    public const DEFAULT_QUOTA = 10;
    public const MAX_QUOTA = 1000;

    public function inviteOnly(): bool
    {
        return PlatformSetting::bool(self::SETTING_MODE, false);
    }

    public function setInviteOnly(bool $enabled): void
    {
        PlatformSetting::put(self::SETTING_MODE, $enabled ? '1' : '0');
    }

    public function defaultQuota(): int
    {
        $value = (int) PlatformSetting::get(self::SETTING_DEFAULT_QUOTA, (string) self::DEFAULT_QUOTA);

        return max(0, min(self::MAX_QUOTA, $value));
    }

    public function setDefaultQuota(int $quota): void
    {
        PlatformSetting::put(self::SETTING_DEFAULT_QUOTA, (string) max(0, min(self::MAX_QUOTA, $quota)));
    }

    public function normalizeCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    /**
     * @return array{ok:bool,invite:?Invite,error:?string}
     */
    public function check(?string $code, ?string $email = null): array
    {
        $code = $this->normalizeCode($code);

        if ($code === '') {
            return ['ok' => false, 'invite' => null, 'error' => __('أدخل كود الدعوة للمتابعة.')];
        }

        $invite = Invite::query()->where('code', $code)->first();

        if (! $invite) {
            return ['ok' => false, 'invite' => null, 'error' => __('كود الدعوة غير صحيح.')];
        }

        if ($invite->isRevoked()) {
            return ['ok' => false, 'invite' => $invite, 'error' => __('تم إلغاء كود الدعوة.')];
        }

        if ($invite->isExpired()) {
            return ['ok' => false, 'invite' => $invite, 'error' => __('انتهت صلاحية كود الدعوة.')];
        }

        if ($invite->isExhausted()) {
            return ['ok' => false, 'invite' => $invite, 'error' => __('تم استخدام كود الدعوة بالفعل.')];
        }

        if ($invite->email && $email && strcasecmp($invite->email, $email) !== 0) {
            return ['ok' => false, 'invite' => $invite, 'error' => __('كود الدعوة مخصص لبريد إلكتروني آخر.')];
        }

        return ['ok' => true, 'invite' => $invite, 'error' => null];
    }

    public function consume(Invite $invite, ?Company $acceptedCompany = null): void
    {
        $invite->forceFill([
            'uses' => $invite->uses + 1,
            'last_used_at' => now(),
            'accepted_company_id' => $acceptedCompany?->id ?? $invite->accepted_company_id,
        ])->save();
    }

    public function quotaFor(?Company $company): int
    {
        if (! $company) {
            return $this->defaultQuota();
        }

        return max(0, (int) ($company->invite_quota ?? $this->defaultQuota()));
    }

    /** Invites that still count against the account quota. */
    public function usedQuota(?Company $company): int
    {
        if (! $company || ! Schema::hasTable('invites')) {
            return 0;
        }

        return Invite::query()
            ->where('company_id', $company->id)
            ->whereNull('revoked_at')
            ->count();
    }

    public function remainingQuota(?Company $company): int
    {
        return max(0, $this->quotaFor($company) - $this->usedQuota($company));
    }

    /**
     * @param  array{note?:?string,email?:?string,max_uses?:int,expires_at?:?Carbon}  $options
     */
    public function createForCompany(Company $company, ?User $user, array $options = []): Invite
    {
        return Invite::create([
            'code' => Invite::generateCode(),
            'company_id' => $company->id,
            'created_by_user_id' => $user?->id,
            'note' => $options['note'] ?? null,
            'email' => $options['email'] ?? null,
            'max_uses' => max(1, (int) ($options['max_uses'] ?? 1)),
            'expires_at' => $options['expires_at'] ?? null,
        ]);
    }

    /**
     * @param  array{note?:?string,email?:?string,max_uses?:int,expires_at?:?Carbon}  $options
     */
    public function createForPlatform(?User $user, array $options = []): Invite
    {
        return Invite::create([
            'code' => Invite::generateCode(),
            'company_id' => null,
            'created_by_user_id' => $user?->id,
            'note' => $options['note'] ?? null,
            'email' => $options['email'] ?? null,
            'max_uses' => max(1, (int) ($options['max_uses'] ?? 1)),
            'expires_at' => $options['expires_at'] ?? null,
        ]);
    }
}
