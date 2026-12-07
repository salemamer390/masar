<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Employee;
use App\Models\EmployeeStatus;
use App\Models\PayrollRecord;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The employee self-service account: one page, nothing else, and a payslip that
 * only opens for the employee's own closed month.
 */
class EmployeePortalTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;
    private Employee $employee;
    private User $employeeUser;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $status = EmployeeStatus::firstOrCreate(['name' => 'Active']);
        $plan = SubscriptionPlan::firstOrCreate(['slug' => 'portal-test'], ['name' => 'T', 'employee_limit' => 1000, 'features' => []]);
        $this->company = Company::create([
            'name' => 'Portal Co', 'slug' => 'portal-co-'.uniqid(), 'status' => 'active',
        ]);
        CompanySubscription::create([
            'company_id' => $this->company->id, 'subscription_plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => '2026-01-01',
        ]);

        $managerRole = Role::create(['name' => 'company_manager', 'display_name' => 'Manager', 'company_id' => $this->company->id]);
        $employeeRole = Role::create(['name' => 'employee', 'display_name' => 'Employee', 'company_id' => $this->company->id]);

        $this->manager = User::create([
            'name' => 'Manager', 'email' => 'manager-'.uniqid().'@example.test', 'password' => bcrypt('secret123'),
            'role_id' => $managerRole->id, 'company_id' => $this->company->id, 'is_active' => true,
        ]);

        $this->actingAs($this->manager);
        $this->employee = Employee::create([
            'employee_code' => 'E-'.uniqid(), 'first_name' => 'Portal', 'full_name' => 'Portal Employee',
            'company_id' => $this->company->id, 'status_id' => $status->id, 'hire_date' => '2025-01-01',
        ]);

        $this->employeeUser = User::create([
            'name' => 'Portal Employee', 'username' => 'portal-'.uniqid(), 'email' => null,
            'password' => Hash::make('secret123'), 'role_id' => $employeeRole->id,
            'company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'is_active' => true,
        ]);
    }

    private function record(string $status, Employee $employee, ?string $month = null): PayrollRecord
    {
        $month ??= $status === 'Locked' ? '2026-11-01' : '2026-12-01';
        $run = PayrollRun::create([
            'company_id' => $this->company->id, 'payroll_month' => $month, 'status' => $status,
            'period_start' => $month, 'period_end' => $month,
        ]);

        return PayrollRecord::create([
            'company_id' => $this->company->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id,
            'payroll_month' => $month, 'basic_salary' => 10000, 'allowances' => 2000, 'gross_salary' => 12000,
            'net_salary' => 10500, 'status' => $status === 'Locked' ? 'Locked' : 'Draft',
            'is_locked' => $status === 'Locked',
            'calculation_snapshot' => ['to_date_entitlement' => 12000, 'inputs' => []],
        ]);
    }

    public function test_employee_signs_in_with_a_username_and_lands_on_his_page(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post('/login', ['email' => $this->employeeUser->username, 'password' => 'secret123'])
            ->assertRedirect('/me');

        $this->actingAs($this->employeeUser)
            ->get('/me')
            ->assertOk()
            ->assertSee('Portal Employee');
    }

    public function test_employee_is_blocked_from_every_other_screen(): void
    {
        $this->actingAs($this->employeeUser);

        $this->get('/dashboard')->assertRedirect('/me');
        $this->get('/owner')->assertRedirect('/me');
        $this->get('/employees')->assertRedirect('/me');
        $this->get('/mobile/v1/summary')->assertStatus(403);
    }

    public function test_payslip_only_opens_for_his_own_closed_month(): void
    {
        $this->actingAs($this->employeeUser);

        $locked = $this->record('Locked', $this->employee);
        $draft = $this->record('Draft', $this->employee);

        $otherEmployee = Employee::create([
            'employee_code' => 'E-other-'.uniqid(), 'first_name' => 'Other', 'full_name' => 'Other Employee',
            'company_id' => $this->company->id, 'status_id' => EmployeeStatus::firstOrCreate(['name' => 'Active'])->id,
            'hire_date' => '2025-01-01',
        ]);
        $otherRecord = $this->record('Locked', $otherEmployee, '2026-10-01');

        $this->get(route('me.payslip', $draft))->assertStatus(403);
        $this->get(route('me.payslip', $otherRecord))->assertStatus(403);
        $this->get(route('me.payslip', $locked))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_employee_signs_in_with_the_email_on_his_record(): void
    {
        $this->employee->update(['email' => 'portal.employee@example.test']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post('/login', ['email' => 'portal.employee@example.test', 'password' => 'secret123'])
            ->assertRedirect('/me');
    }

    public function test_changing_the_employee_email_moves_the_login_email_with_it(): void
    {
        $this->employee->update(['email' => 'first.address@example.test']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post('/login', ['email' => 'first.address@example.test', 'password' => 'secret123'])
            ->assertRedirect('/me');

        $this->employee->update(['email' => 'second.address@example.test']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->post('/login', ['email' => 'first.address@example.test', 'password' => 'secret123']);
        $this->assertGuest();

        $this->post('/login', ['email' => 'second.address@example.test', 'password' => 'secret123'])
            ->assertRedirect('/me');
    }

    public function test_creating_a_login_without_an_employee_email_asks_for_the_email_first(): void
    {
        $employee = Employee::create([
            'employee_code' => 'E-'.uniqid(), 'first_name' => 'NoMail', 'full_name' => 'No Mail Employee',
            'company_id' => $this->company->id, 'status_id' => $this->employee->status_id, 'hire_date' => '2025-01-01',
        ]);

        $response = $this->post(route('employees.login.store', $employee), [
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(0, User::where('employee_id', $employee->id)->count());
    }

    public function test_creating_a_login_with_an_email_used_by_another_account_is_refused(): void
    {
        $this->employee->update(['email' => 'shared.address@example.test']);
        $other = Employee::create([
            'employee_code' => 'E-'.uniqid(), 'first_name' => 'Other', 'full_name' => 'Other Mail Employee',
            'company_id' => $this->company->id, 'status_id' => $this->employee->status_id, 'hire_date' => '2025-01-01',
            'email' => 'shared.address@example.test',
        ]);

        $response = $this->post(route('employees.login.store', $other), [
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(0, User::where('employee_id', $other->id)->count());
    }

    /**
     * A company created before the «employee» role existed has no such row. Creating
     * the portal login must still work: the role is made on first use.
     */
    public function test_creating_a_portal_login_works_when_the_company_has_no_employee_role(): void
    {
        $this->employeeUser->delete();
        Role::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'employee')->delete();

        $employee = Employee::create([
            'employee_code' => 'E-'.uniqid(), 'first_name' => 'NoRole', 'full_name' => 'No Role Employee',
            'company_id' => $this->company->id, 'status_id' => $this->employee->status_id, 'hire_date' => '2025-01-01',
            'email' => 'norole.'.uniqid().'@example.test',
        ]);

        $response = $this->post(route('employees.login.store', $employee), [
            'username' => 'norole-'.uniqid(),
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('roles', ['company_id' => $this->company->id, 'name' => 'employee']);
        $this->assertDatabaseHas('users', ['employee_id' => $employee->id, 'company_id' => $this->company->id]);
    }

    /** A second create for the same employee answers with a message, not a 422 page. */
    public function test_creating_a_portal_login_twice_shows_a_message_instead_of_an_error_page(): void
    {
        $response = $this->post(route('employees.login.store', $this->employee), [
            'username' => 'again-'.uniqid(),
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(1, User::where('employee_id', $this->employee->id)->count());
    }
}
