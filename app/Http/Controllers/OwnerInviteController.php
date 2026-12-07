<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Invite;
use App\Models\InviteRequest;
use App\Models\PlatformSetting;
use App\Services\InviteService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use App\Notifications\InviteCodeNotification;

/**
 * Owner controls for invite-only signup: the on/off switch, the default
 * quota for new accounts, and platform invite codes the owner can hand out.
 */
class OwnerInviteController extends Controller
{
    public function updateMode(Request $request, InviteService $invites)
    {
        $data = $request->validate([
            'invite_only' => ['required', 'in:0,1'],
        ]);

        $enabled = $data['invite_only'] === '1';
        $invites->setInviteOnly($enabled);

        ActivityLog::record(
            'invite_mode_changed',
            $enabled
                ? __('تم تفعيل التسجيل بالدعوة فقط.')
                : __('تم إرجاع التسجيل المفتوح للجميع.'),
            null,
            null,
            ['signup_invite_only' => $enabled ? '1' : '0'],
            'invites'
        );

        return redirect()
            ->route('owner.index')
            ->with('open_owner_tab', 'invites')
            ->with('toast', $enabled
                ? __('تم تفعيل التسجيل بالدعوة فقط. لن يستطيع أحد إنشاء حساب بدون كود.')
                : __('تم إرجاع التسجيل المفتوح. أي شخص يستطيع إنشاء حساب الآن.'));
    }

    public function updateSupportWhatsapp(Request $request)
    {
        $data = $request->validate([
            'support_whatsapp' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-]{8,20}$/'],
        ], [
            'support_whatsapp.regex' => __('اكتب رقم واتساب صحيح بصيغة دولية، مثل +201558331688.'),
        ]);

        $digits = preg_replace('/\D+/', '', $data['support_whatsapp']);
        PlatformSetting::put('support_whatsapp', $digits);

        ActivityLog::record(
            'support_whatsapp_changed',
            __('تم تغيير رقم واتساب الدعم.'),
            null,
            null,
            ['support_whatsapp' => $digits],
            'invites'
        );

        return redirect()
            ->route('owner.index')
            ->with('open_owner_tab', 'invites')
            ->with('toast', __('تم حفظ رقم واتساب الدعم.'));
    }

    public function updateFingerprintLock(Request $request)
    {
        $data = $request->validate([
            'fingerprint_lock' => ['required', 'in:0,1'],
        ]);

        $locked = $data['fingerprint_lock'] === '1';
        PlatformSetting::put('fingerprint_lock', $locked ? '1' : '0');

        ActivityLog::record(
            'fingerprint_lock_changed',
            $locked
                ? __('تم تفعيل قفل صفحات البصمة.')
                : __('تم إيقاف قفل صفحات البصمة.'),
            null,
            null,
            ['fingerprint_lock' => $locked ? '1' : '0'],
            'invites'
        );

        return redirect()
            ->route('owner.index')
            ->with('open_owner_tab', 'invites')
            ->with('toast', $locked
                ? __('تم تفعيل قفل صفحات البصمة.')
                : __('تم إيقاف القفل. صفحات البصمة تعمل بشكل طبيعي الآن.'));
    }

    public function updateSettings(Request $request, InviteService $invites)
    {
        $data = $request->validate([
            'default_quota' => ['required', 'integer', 'min:0', 'max:'.InviteService::MAX_QUOTA],
        ], [
            'default_quota.required' => __('أدخل عدد الدعوات الافتراضي.'),
            'default_quota.integer' => __('عدد الدعوات يجب أن يكون رقمًا.'),
            'default_quota.min' => __('عدد الدعوات لا يقل عن صفر.'),
            'default_quota.max' => __('عدد الدعوات كبير جدًا.'),
        ]);

        $invites->setDefaultQuota((int) $data['default_quota']);

        ActivityLog::record(
            'invite_quota_changed',
            __('تم تحديث عدد الدعوات الافتراضي لكل حساب جديد إلى :count.', ['count' => $data['default_quota']]),
            null,
            null,
            ['invite_default_quota' => (string) $data['default_quota']],
            'invites'
        );

        return redirect()
            ->route('owner.index')
            ->with('open_owner_tab', 'invites')
            ->with('toast', __('تم حفظ عدد الدعوات الافتراضي. يسري على الحسابات الجديدة.'));
    }

    public function store(Request $request, InviteService $invites)
    {
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:50'],
            'note' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:100'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ], [
            'count.required' => __('حدد عدد الأكواد المطلوب.'),
            'count.min' => __('أنشئ كودًا واحدًا على الأقل.'),
            'count.max' => __('الحد الأقصى 50 كودًا في المرة.'),
            'email.email' => __('يرجى إدخال بريد إلكتروني صحيح.'),
        ]);

        $options = [
            'note' => $data['note'] ?? null,
            'email' => $data['email'] ?? null,
            'max_uses' => (int) ($data['max_uses'] ?? 1),
            'expires_at' => ! empty($data['expires_in_days'])
                ? Carbon::now()->addDays((int) $data['expires_in_days'])
                : null,
        ];

        $created = collect();
        for ($i = 0; $i < (int) $data['count']; $i++) {
            $created->push($invites->createForPlatform(auth('owner')->user(), $options));
        }

        ActivityLog::record(
            'invites_generated',
            __('أنشأ :count كود دعوة.', ['count' => $created->count()]),
            null,
            null,
            ['codes' => $created->pluck('code')->all()],
            'invites'
        );

        return redirect()
            ->route('owner.index')
            ->with('open_owner_tab', 'invites')
            ->with('toast', __('تم إنشاء :count كود دعوة.', ['count' => $created->count()]));
    }

    public function destroy(Invite $invite)
    {
        if ($invite->isRevoked()) {
            return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
                ->with('toast', __('الدعوة ملغاة بالفعل.'));
        }

        $invite->forceFill(['revoked_at' => now()])->save();

        ActivityLog::record(
            'invite_revoked',
            __('ألغى كود الدعوة: :code', ['code' => $invite->code]),
            $invite,
            ['revoked_at' => null],
            ['revoked_at' => now()->toDateTimeString()],
            'invites'
        );

        return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
            ->with('toast', __('تم إلغاء كود الدعوة.'));
    }

    /**
     * طلب دعوة من صفحة التسجيل: إنشاء كود لصاحب الطلب.
     * الكود بيظهر في الجدول بنسخ سريع، وصاحب الطلب بيتعلّم «تم إرسال الدعوة».
     */
    public function sendInviteRequest(Request $request, InviteRequest $inviteRequest, InviteService $invites)
    {
        if (! $invites->tableReady()) {
            return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
                ->with('toast', __('نفّذ تحديث قاعدة البيانات الخاص بالدعوات أولًا.'));
        }

        if ($inviteRequest->status === InviteRequest::STATUS_INVITED && $inviteRequest->invite) {
            return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
                ->with('toast', __('الدعوة اتعملت بالفعل للطلب ده.'));
        }

        $invite = $invites->createForPlatform(auth('owner')->user(), [
            'note' => __('طلب دعوة: :name', ['name' => $inviteRequest->name]),
            'email' => $inviteRequest->email,
            'phone' => $inviteRequest->phone,
            'requested_at' => $inviteRequest->created_at,
            'max_uses' => 1,
            'expires_at' => Carbon::now()->addDays(7),
        ]);

        $inviteRequest->forceFill([
            'status' => InviteRequest::STATUS_INVITED,
            'invite_id' => $invite->id,
            'handled_at' => now(),
        ])->save();

        ActivityLog::record(
            'invite_request_invited',
            __('أنشأ كود دعوة لطلب :name.', ['name' => $inviteRequest->name]),
            $inviteRequest,
            null,
            ['code' => $invite->code, 'email' => $inviteRequest->email],
            'invites'
        );

        $emailed = false;
        config(['app.name' => 'ODIR HR']);
        try {
            Notification::route('mail', $inviteRequest->email)->notify(new InviteCodeNotification(
                $inviteRequest->name,
                $invite->code,
                Carbon::now()->addDays(7)->format('d/m/Y')
            ));
            $emailed = true;
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
            ->with('toast', $emailed
                ? __('اتعمل كود الدعوة :code واتبعت على :email.', ['code' => $invite->code, 'email' => $inviteRequest->email])
                : __('اتعمل كود الدعوة :code لكن الإيميل مااتبعتش. انسخه وابعته على :email.', ['code' => $invite->code, 'email' => $inviteRequest->email]));
    }

    public function closeInviteRequest(InviteRequest $inviteRequest)
    {
        if ($inviteRequest->status === InviteRequest::STATUS_CLOSED) {
            return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
                ->with('toast', __('الطلب مغلق بالفعل.'));
        }

        $inviteRequest->forceFill([
            'status' => InviteRequest::STATUS_CLOSED,
            'handled_at' => now(),
        ])->save();

        ActivityLog::record(
            'invite_request_closed',
            __('أغلق طلب دعوة: :name', ['name' => $inviteRequest->name]),
            $inviteRequest,
            ['status' => InviteRequest::STATUS_INVITED],
            ['status' => InviteRequest::STATUS_CLOSED],
            'invites'
        );

        return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
            ->with('toast', __('تم إغلاق طلب الدعوة.'));
    }

    public function destroyInviteRequest(InviteRequest $inviteRequest)
    {
        $name = $inviteRequest->name;
        $inviteRequest->delete();

        ActivityLog::record(
            'invite_request_deleted',
            __('حذف طلب دعوة: :name', ['name' => $name]),
            null,
            null,
            null,
            'invites'
        );

        return redirect()->route('owner.index')->with('open_owner_tab', 'invites')
            ->with('toast', __('تم حذف طلب الدعوة.'));
    }
}
