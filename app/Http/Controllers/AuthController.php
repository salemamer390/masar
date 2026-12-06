<?php

namespace App\Http\Controllers;

use App\Rules\NotDisposableEmail;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use App\Models\Company;
use App\Models\Role;
use App\Models\Permission;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\CompanySubscription;
use App\Services\InviteService;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }
        return response()
            ->view('auth.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ], [
            'email.required' => __('البريد الإلكتروني مطلوب.'),
            'email.email' => __('يرجى إدخال بريد إلكتروني صحيح.'),
            'password.required' => __('كلمة المرور مطلوبة.'),
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $user = Auth::user();

            if (!$user->is_active) {
                Auth::logout();
                return back()->withErrors([
                    'email' => __('هذا الحساب معطل حاليًا. يرجى مراجعة مدير النظام.'),
                ]);
            }
            if (!$user->isSuperAdmin()) {
                $subscription = $user->company_id ? CompanySubscription::where('company_id', $user->company_id)->whereIn('status', ['trial', 'active'])->latest('id')->first() : null;
                $message = !$user->company_id || !$user->company || $user->company->status !== 'active'
                    ? __('حساب الشركة غير نشط حاليًا. يرجى التواصل مع مدير المنصة.')
                    : (!$subscription ? __('لا يوجد اشتراك نشط لهذه الشركة. يرجى التواصل لتفعيل الاشتراك.') : (($subscription->ends_at && $subscription->ends_at->endOfDay()->lt(now())) ? __('انتهت مدة التجربة أو الاشتراك. يرجى التواصل مع مدير المنصة لتجديده.') : null));
                if ($message) {
                    if ($subscription && $subscription->ends_at && $subscription->ends_at->endOfDay()->lt(now())) $subscription->update(['status' => 'expired']);
                    Auth::logout();
                    return back()->withErrors(['email' => __($message)]);
                }
            }

            $user->update(['last_login_at' => now()]);
            ActivityLog::record('login', 'تم تسجيل الدخول بنجاح للنظام.');

            $request->session()->regenerate();
            return redirect()->intended(route('dashboard'));
        }

        return back()->withErrors([
            'email' => __('البيانات المدخلة غير صحيحة، يرجى المحاولة مرة أخرى.'),
        ])->onlyInput('email');
    }

    public function registerCompany(Request $request, InviteService $invites)
    {
        $inviteOnly = $invites->inviteOnly();

        if (\App\Support\SignupDeviceLimit::reached($request)) {
            return back()->withErrors(['registration' => __('تم الوصول إلى الحد الأقصى لعدد الحسابات المسموح بإنشائها من هذا الجهاز (3 حسابات). للمساعدة تواصل مع الدعم.')])->withInput($request->except(['password', 'password_confirmation']));
        }

        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:190'],
            'owner_name' => ['required', 'string', 'max:150'],
            'employee_count' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'email' => ['required', 'email', 'max:190', new NotDisposableEmail(), 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:50'],
            'terms_accepted' => ['accepted'],
            'invite_code' => [$inviteOnly ? 'required' : 'nullable', 'string', 'max:40'],
        ], [
            'invite_code.required' => __('أدخل كود الدعوة للمتابعة.'),
        ]);

        // Invite-only mode: a valid code is required before any company is
        // created. Existing accounts are untouched; this only gates signup.
        $invite = null;
        if ($inviteOnly) {
            $check = $invites->check($data['invite_code'] ?? null, $data['email']);
            if (! $check['ok']) {
                return back()->withErrors(['invite_code' => $check['error']])->withInput();
            }
            $invite = $check['invite'];
        }

        // Until public plans are launched, every new company starts with the
        // standard 1,000-employee plan. The value is never taken from the UI.
        $data['employee_count'] = 1000;

        $plan = SubscriptionPlan::query()
            ->where('employee_limit', 1000)
            ->where('is_active', true)
            ->orderBy('employee_limit')
            ->first();

        if (!$plan) {
            return back()->withErrors(['registration' => __('لا توجد باقة نشطة تناسب عدد الموظفين المختار حاليًا.')])->withInput();
        }

        $user = DB::transaction(function () use ($data, $plan, $invites, $invite): User {
            $baseSlug = Str::slug($data['company_name']) ?: 'company';
            $slug = $baseSlug;
            $suffix = 1;
            while (Company::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $suffix++;
            }

            $company = Company::create([
                'name' => $data['company_name'],
                'slug' => $slug,
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'status' => 'active',
                // Every new account can invite people; the owner controls the default.
                'invite_quota' => $invites->defaultQuota(),
                'invited_by_invite_id' => $invite?->id,
            ]);

            CompanySubscription::create([
                'company_id' => $company->id,
                'subscription_plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => today(),
                'ends_at' => null,
                'trial_days' => 0,
            ]);

            $role = Role::firstOrCreate(
                ['company_id' => $company->id, 'name' => 'company_manager'],
                ['display_name' => 'مدير الشركة', 'description' => 'مالك الشركة ومدير حساباتها وصلاحياتها.']
            );
            $role->permissions()->sync(Permission::query()->pluck('id')->all());

            $user = User::create([
                'name' => $data['owner_name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role_id' => $role->id,
                'company_id' => $company->id,
                'is_active' => true,
                'email_confirm_deadline_at' => now()->addDays(\App\Support\EmailConfirmation::GRACE_DAYS),
            ]);

            if ($invite) {
                $invites->consume($invite);
            }

            // The new company gets its own single personal invite code.
            $invites->companyInvite($company, $user);

            return $user;
        });

        $deviceToken = \App\Support\SignupDeviceLimit::record($request, $user->id);

        $user->sendEmailVerificationNotification(true);

        Auth::login($user);
        $request->session()->regenerate();

        $response = redirect()->route('dashboard')->with('toast', __('تم إنشاء الشركة وحساب مديرها وتفعيل الباقة المناسبة بنجاح.'));

        return $deviceToken
            ? $response->withCookie(cookie(\App\Support\SignupDeviceLimit::COOKIE, $deviceToken, 60 * 24 * 365 * 5, '/', null, $request->isSecure(), true))
            : $response;
    }

    public function logout(Request $request)
    {
        ActivityLog::record('logout', 'تم تسجيل الخروج من النظام.');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    public function sendResetLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        // Always use the same response so the page does not reveal whether an
        // account exists. Laravel stores a hashed, time-limited token and
        // dispatches the standard password-reset notification.
        Password::sendResetLink(['email' => $data['email']]);

        return redirect()->route('password.request')->with(
            'site_success',
            __('إذا كان البريد الإلكتروني مسجلاً، سيتم إرسال رابط آمن لإعادة تعيين كلمة المرور.')
        );
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset(
            $data,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                // Opening the reset link proves the owner reads this mailbox.
                if (!$user->hasVerifiedEmail()) {
                    $user->markEmailAsVerified();
                }
                $user->sendPasswordChangedNotification();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => __($status)])->withInput($request->only('email'));
        }

        return redirect()->route('login')->with(
            'site_success',
            __('تم تحديث كلمة المرور بنجاح. يمكنك تسجيل الدخول الآن.')
        );
    }
}
