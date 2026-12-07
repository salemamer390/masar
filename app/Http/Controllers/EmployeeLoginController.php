<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DefaultCompanyRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * HR owns the employee's login. HR creates it with a username and a password,
 * and can set a new password at any time. Nobody can read a password back: only
 * the hash is stored. The employee changes his own password from his page.
 *
 * The login name is the email on the employee's own record, read at sign-in time:
 * nothing is copied onto the user row, so editing the employee's email changes
 * the login email immediately and no stale address can sign in.
 */
class EmployeeLoginController extends Controller
{
    public function store(Request $request, Employee $employee)
    {
        $this->assertSameCompany($employee);
        // A second create for the same employee is a normal thing to click, not a
        // server error: say it and let the manager change the password instead.
        if ($this->existingUser($employee)) {
            return back()->with('error', __('حساب الموظف ده موجود بالفعل. غيّر كلمة المرور من نفس الكارت.'));
        }

        $email = self::loginEmailFor($employee);
        if ($email === null) {
            return back()->with('error', __('أضف بريد الموظف الإلكتروني أولًا، وبعدها اعمل حساب الدخول.'));
        }
        if (self::emailTakenByAnother($email, $employee)) {
            return back()->with('error', __('البريد :email مستخدم لحساب دخول آخر. غيّر بريد الموظف الأول.', ['email' => $email]));
        }

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'password.min' => __('كلمة المرور يجب ألا تقل عن 8 أحرف.'),
            'password.confirmed' => __('تأكيد كلمة المرور مش مطابق.'),
        ]);

        $role = $this->employeeRoleFor($employee);
        if (!$role) {
            return back()->withInput()->with('error', __('تعذر تجهيز دور الموظف لهذه الشركة. حاول مرة أخرى.'));
        }

        $user = User::create([
            'name' => $employee->full_name,
            // Internal, stable handle: the employee never types it, and it cannot go
            // stale when his email changes. Sign-in resolves the account from the
            // employee's email and then authenticates against this handle.
            'username' => self::handleFor($employee),
            'email' => null,
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'is_active' => true,
        ]);

        ActivityLog::record('employee_login_create', "تم إنشاء حساب بوابة الموظف: {$employee->full_name}.", $user);

        return back()->with('toast', __('تم إنشاء حساب الموظف. الموظف يدخل ببريده الإلكتروني (:email) وكلمة المرور اللي عيّنتها.', ['email' => $email]));
    }

    public function update(Request $request, Employee $employee)
    {
        $this->assertSameCompany($employee);
        $user = $this->existingUser($employee);
        abort_if(!$user, 404, __('لا يوجد حساب لهذا الموظف.'));

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'password.min' => __('كلمة المرور يجب ألا تقل عن 8 أحرف.'),
            'password.confirmed' => __('تأكيد كلمة المرور مش مطابق.'),
        ]);

        $user->name = $employee->full_name;
        $user->password = Hash::make($data['password']);
        $user->save();

        // The password-changed notification and the session fingerprint check
        // both run off the new hash, so the employee's open sessions end.
        $user->sendPasswordChangedNotification();

        ActivityLog::record('employee_login_update', "تم تعيين كلمة مرور جديدة لحساب بوابة الموظف: {$employee->full_name}.", $user);

        return back()->with('toast', __('تم تعيين كلمة مرور جديدة. سلّمها للموظف.'));
    }

    /** The employee's login email, or null when the record has no usable email. */
    public static function loginEmailFor(Employee $employee): ?string
    {
        $email = trim((string) $employee->email);

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** True when another account already signs in with this email, in this company or any other. */
    public static function emailTakenByAnother(string $email, Employee $employee): bool
    {
        $lower = mb_strtolower($email);

        if (User::whereRaw('LOWER(email) = ?', [$lower])->exists()) {
            return true;
        }

        return User::whereNotNull('employee_id')
            ->where('employee_id', '!=', $employee->id)
            ->whereHas('employee', fn ($query) => $query->whereRaw('LOWER(email) = ?', [$lower]))
            ->exists();
    }

    /** A unique, stable internal handle for a portal account; never shown or typed. */
    private static function handleFor(Employee $employee): string
    {
        $base = 'emp-'.$employee->id;
        $handle = $base;
        $suffix = 1;
        while (User::where('username', $handle)->exists()) {
            $handle = $base.'-'.(++$suffix);
        }

        return $handle;
    }

    /**
     * The company's «employee» role. Companies created before this role was part of
     * the default catalogue have no such row, so it is created here on first use
     * instead of failing the request the manager just made.
     */
    private function employeeRoleFor(Employee $employee): ?Role
    {
        $companyId = (int) $employee->company_id;
        $role = Role::withoutGlobalScopes()->where('company_id', $companyId)->where('name', 'employee')->first();
        if ($role) {
            return $role;
        }

        [$displayName, $description, $permissions] = DefaultCompanyRoles::definitions()['employee'];
        $role = Role::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'name' => 'employee',
            'display_name' => $displayName,
            'description' => $description,
        ]);
        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id')->all());

        return $role;
    }

    private function existingUser(Employee $employee): ?User
    {
        return User::where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereHas('role', fn ($query) => $query->where('name', 'employee'))
            ->first();
    }

    private function assertSameCompany(Employee $employee): void
    {
        abort_unless((int) $employee->company_id === (int) auth()->user()?->company_id, 404);
    }
}
