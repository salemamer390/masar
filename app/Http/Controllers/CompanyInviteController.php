<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Invite;
use App\Services\InviteService;
use Illuminate\Http\Request;

/**
 * A company account shares its own invites. Each account has a quota
 * (10 by default) and every invite it creates counts against it.
 */
class CompanyInviteController extends Controller
{
    public function index(InviteService $invites)
    {
        $user = auth()->user();
        abort_unless($user?->company_id, 403, __('الحساب غير مرتبط بشركة.'));

        $company = $user->company;
        abort_unless($company, 403, __('الحساب غير مرتبط بشركة.'));

        $rows = \Illuminate\Support\Facades\Schema::hasTable('invites')
            ? Invite::query()->where('company_id', $company->id)->latest('id')->get()
            : collect();

        return view('company.invites', [
            'company' => $company,
            'invites' => $rows,
            'quota' => $invites->quotaFor($company),
            'usedQuota' => $invites->usedQuota($company),
            'remainingQuota' => $invites->remainingQuota($company),
            'inviteOnly' => $invites->inviteOnly(),
        ]);
    }

    public function store(Request $request, InviteService $invites)
    {
        $user = auth()->user();
        abort_unless($user?->company_id, 403, __('الحساب غير مرتبط بشركة.'));

        $company = $user->company;
        abort_unless($company, 403, __('الحساب غير مرتبط بشركة.'));

        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('invites'), 503, __('الدعوات غير مفعّلة بعد.'));

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190'],
        ], [
            'email.email' => __('يرجى إدخال بريد إلكتروني صحيح.'),
        ]);

        if ($invites->remainingQuota($company) <= 0) {
            return back()->withErrors(['invite' => __('لا توجد دعوات متبقية في حساب شركتك. تواصل معنا لزيادة العدد.')]);
        }

        $invite = $invites->createForCompany($company, $user, $data);

        ActivityLog::record(
            'invite_created',
            __('أنشأ دعوة جديدة: :code', ['code' => $invite->code]),
            $invite,
            null,
            ['code' => $invite->code],
            'invites'
        );

        return redirect()
            ->route('company.invites')
            ->with('toast', __('تم إنشاء الدعوة. شارك الرابط مع من تريد دعوته.'))
            ->with('new_invite_id', $invite->id);
    }

    public function destroy(Invite $invite)
    {
        $user = auth()->user();
        abort_unless($user?->company_id && (int) $invite->company_id === (int) $user->company_id, 404);

        if ($invite->isRevoked()) {
            return back()->with('toast', __('الدعوة ملغاة بالفعل.'));
        }

        if ($invite->uses > 0) {
            return back()->withErrors(['invite' => __('لا يمكن إلغاء دعوة استُخدمت بالفعل.')]);
        }

        $invite->forceFill(['revoked_at' => now()])->save();

        ActivityLog::record(
            'invite_revoked',
            __('ألغى الدعوة: :code', ['code' => $invite->code]),
            $invite,
            ['revoked_at' => null],
            ['revoked_at' => now()->toDateTimeString()],
            'invites'
        );

        return back()->with('toast', __('تم إلغاء الدعوة.'));
    }
}
