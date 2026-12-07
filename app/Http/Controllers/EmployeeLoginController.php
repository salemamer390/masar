<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * HR owns the employee's login. HR creates it with a username and a password,
 * and can set a new password at any time. Nobody can read a password back: only
 * the hash is stored. The employee changes his own password from his page.
 */
class EmployeeLoginController extends Controller
{
    public function store(Request $request, Employee $employee)
    {
        $this->assertSameCompany($employee);
        abort_if($this->existingUser($employee), 422, __('حساب الموظف ده موجود بالفعل.'));

        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'username.unique' => __('اسم المستخدم مستخدم بالفعل، اختر اسمًا آخر.'),
            'username.regex' => __('اسم المستخدم يقبل الحروف الإنجليزية والأرقام والنقطة والشرطة فقط.'),
            'password.min' => __('كلمة المرور يجب ألا تقل عن 8 أحرف.'),
        ]);

        $role = Role::where('company_id', $employee->company_id)->where('name', 'employee')->first();
        abort_if(!$role, 422, __('دور الموظف غير موجود لهذه الشركة.'));

        $user = User::create([
            'name' => $employee->full_name,
            'username' => strtolower($data['username']),
            'email' => $employee->email ?: null,
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'is_active' => true,
        ]);

        ActivityLog::record('employee_login_create', "تم إنشاء حساب بوابة الموظف: {$employee->full_name}.", $user);

        return back()->with('toast', __('تم إنشاء حساب الموظف. سلّم اسم المستخدم وكلمة المرور للموظف.'));
    }

    public function update(Request $request, Employee $employee)
    {
        $this->assertSameCompany($employee);
        $user = $this->existingUser($employee);
        abort_if(!$user, 404, __('لا يوجد حساب لهذا الموظف.'));

        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ], [
            'username.unique' => __('اسم المستخدم مستخدم بالفعل، اختر اسمًا آخر.'),
            'username.regex' => __('اسم المستخدم يقبل الحروف الإنجليزية والأرقام والنقطة والشرطة فقط.'),
            'password.min' => __('كلمة المرور يجب ألا تقل عن 8 أحرف.'),
        ]);

        $user->name = $employee->full_name;
        $user->username = strtolower($data['username']);
        $user->email = $employee->email ?: null;
        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }
        $user->save();

        if (!empty($data['password'])) {
            // The password-changed notification and the session fingerprint check
            // both run off the new hash, so the employee's open sessions end.
            $user->sendPasswordChangedNotification();
        }

        ActivityLog::record('employee_login_update', "تم تحديث حساب بوابة الموظف: {$employee->full_name}.", $user);

        return back()->with('toast', empty($data['password'])
            ? __('تم تحديث بيانات الحساب.')
            : __('تم تعيين كلمة مرور جديدة. سلّمها للموظف.'));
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
