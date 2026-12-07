<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Invite;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Invite-only signup rules in one place: the owner switch, each company's one
 * personal code and how many signups it admits, code validation and creation.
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

        if ($code !== '' && ! $this->tableReady()) {
            // The invites table is created by the owner from the database tab;
            // until then an invite link must not break the signup page.
            return ['ok' => false, 'invite' => null, 'error' => __('الدعوات غير مفعّلة بعد. جرّب تحديث الصفحة بعد قليل.')];
        }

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
            return ['ok' => false, 'invite' => $invite, 'error' => __('وصل كود الدعوة إلى الحد الأقصى لعدد التسجيلات.')];
        }

        if ($invite->email && $email && strcasecmp($invite->email, $email) !== 0) {
            return ['ok' => false, 'invite' => $invite, 'error' => __('كود الدعوة مخصص لبريد إلكتروني آخر.')];
        }

        return ['ok' => true, 'invite' => $invite, 'error' => null];
    }

    public function consume(Invite $invite): void
    {
        $invite->forceFill([
            'uses' => $invite->uses + 1,
            'last_used_at' => now(),
        ])->save();
    }

    public function quotaFor(?Company $company): int
    {
        if (! $company) {
            return $this->defaultQuota();
        }

        return max(0, (int) ($company->invite_quota ?? $this->defaultQuota()));
    }

    /**
     * The company's single personal invite code. Created on first need, and its
     * allowance follows the account's quota (never below the signups already
     * used).
     */
    public function companyInvite(Company $company, ?User $creator = null): Invite
    {
        $invite = Invite::query()->where('company_id', $company->id)->first();
        $quota = $this->quotaFor($company);

        if (! $invite) {
            return Invite::create([
                'code' => Invite::generateCode(),
                'company_id' => $company->id,
                'created_by_user_id' => $creator?->id ?? User::query()->where('company_id', $company->id)->orderBy('id')->value('id'),
                'note' => $company->name,
                'max_uses' => $quota,
            ]);
        }

        $target = max($quota, $invite->uses);
        if ((int) $invite->max_uses !== $target) {
            $invite->forceFill(['max_uses' => $target])->save();
        }

        return $invite;
    }

    /**
     * @param  array{note?:?string,email?:?string,max_uses?:int,expires_at?:?Carbon}  $options
     */
    public function createForPlatform(?User $user, array $options = []): Invite
    {
        $attributes = [
            'code' => Invite::generateCode(),
            'company_id' => null,
            'created_by_user_id' => $user?->id,
            'note' => $options['note'] ?? null,
            'email' => $options['email'] ?? null,
            'max_uses' => max(1, (int) ($options['max_uses'] ?? 1)),
            'expires_at' => $options['expires_at'] ?? null,
        ];

        // Kept on the invite so the request's phone and time survive the
        // request being deleted. Guarded until the column update has run.
        if ($this->inviteHasColumn('phone')) {
            $attributes['phone'] = $options['phone'] ?? null;
        }
        if ($this->inviteHasColumn('requested_at')) {
            $attributes['requested_at'] = $options['requested_at'] ?? null;
        }

        return Invite::create($attributes);
    }

    /** One column listing per request, so a loop of codes stays one check. */
    private function inviteHasColumn(string $column): bool
    {
        static $columns = null;

        if ($columns === null) {
            $columns = Schema::getColumnListing('invites');
        }

        return in_array($column, $columns, true);
    }

    /** Guard for pages that read invites before the migration has run. */
    public function tableReady(): bool
    {
        return Schema::hasTable('invites');
    }
}
