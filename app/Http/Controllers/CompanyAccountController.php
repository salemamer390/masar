<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Employee;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionRenewalRequest;
use App\Models\User;
use Illuminate\Http\Request;

class CompanyAccountController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        if ($user->isSuperAdmin() && !$user->company_id) {
            return redirect()->route('subscriptions.index');
        }

        abort_unless($user->company_id, 403, __('الحساب غير مرتبط بشركة.'));

        // Every query below is explicitly scoped to the authenticated company.
        $companyId = $user->company_id;

        $subscription = CompanySubscription::with('plan')
            ->where('company_id', $companyId)
            ->latest('id')
            ->first();

        $inactiveStatuses = [
            'منتهي الخدمة', 'منتهى الخدمة', 'موقوف', 'قيد التعيين',
            'Terminated', 'Suspended', 'Pending',
        ];

        $employeeCount = Employee::where('company_id', $companyId)
            ->whereHas('status', fn ($query) => $query->whereNotIn('name', $inactiveStatuses))
            ->count();

        $users = User::with('role')
            ->where('company_id', $companyId)
            ->whereHas('role', fn ($query) => $query->where('name', '!=', 'company_manager'))
            ->latest('id')
            ->get();

        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('employee_limit')
            ->get();

        $renewals = SubscriptionRenewalRequest::with('plan')
            ->where('company_id', $companyId)
            ->latest()
            ->limit(10)
            ->get();

        $company = Company::find($companyId);

        return view('company.account', compact(
            'subscription', 'employeeCount', 'users', 'plans', 'renewals', 'company'
        ));
    }

    /**
     * Rename the authenticated company. Only the display name is written; the
     * slug, subscription and every other field stay as they are. The payslip and
     * every report read companies.name, so the new name shows there immediately.
     */
    /**
     * The company-level switch for the employee self-service page. Turning it off
     * stops employee logins and ends the open employee sessions of this company.
     */
    public function updateEmployeePortal(Request $request)
    {
        $user = auth()->user();
        abort_unless($user?->company_id, 403, __('الحساب غير مرتبط بشركة.'));
        abort_unless($user->role?->name === 'company_manager', 403, __('تشغيل أو إيقاف بوابة الموظف متاح لمدير الشركة فقط.'));

        $data = $request->validate([
            'employee_portal_enabled' => ['required', 'boolean'],
        ]);

        $company = Company::findOrFail($user->company_id);
        $enabled = (bool) $data['employee_portal_enabled'];
        if ((bool) $company->employee_portal_enabled === $enabled) {
            return back()->with('toast', __('لم يتغير شيء.'));
        }

        $company->update(['employee_portal_enabled' => $enabled]);
        ActivityLog::record(
            'employee_portal_toggle',
            $enabled ? 'تم تشغيل بوابة الموظف.' : 'تم إيقاف بوابة الموظف.',
            $company
        );

        return back()->with('toast', $enabled
            ? __('تم تشغيل بوابة الموظف. الموظفون يقدروا يدخلوا بصفحتهم دلوقتي.')
            : __('تم إيقاف بوابة الموظف. الدخول لصفحة الموظف متوقف حاليًا.'));
    }

    public function updateName(Request $request)
    {
        $user = auth()->user();

        abort_unless($user?->company_id, 403, __('الحساب غير مرتبط بشركة.'));
        abort_unless($user->role?->name === 'company_manager', 403, __('تعديل اسم الشركة متاح لمدير الشركة فقط.'));

        // Same rule as registration: required, text, up to 190 characters.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
        ], [], ['name' => __('اسم الشركة')]);

        $name = trim(preg_replace('/\s+/u', ' ', $data['name']) ?? '');
        if ($name === '') {
            return back()->withErrors(['name' => __('اكتب اسم الشركة.')])->withInput();
        }

        $company = Company::findOrFail($user->company_id);
        if ($name === $company->name) {
            return back()->with('toast', __('اسم الشركة لم يتغير.'));
        }

        $oldName = $company->name;
        $company->update(['name' => $name]);
        ActivityLog::record(
            'company_rename',
            "تم تغيير اسم الشركة من «{$oldName}» إلى «{$name}».",
            $company,
            ['name' => $oldName],
            ['name' => $name],
            'company'
        );

        return back()->with('toast', __('تم حفظ اسم الشركة. سيظهر بالاسم الجديد في قسيمة الراتب وكل التقارير.'));
    }
}
