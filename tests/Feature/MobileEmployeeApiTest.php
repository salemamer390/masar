<?php
namespace Tests\Feature;
use App\Models\{Attendance, Company, CompanySubscription, Employee, EmployeeStatus, Role, SubscriptionPlan, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileEmployeeApiTest extends TestCase {
 use DatabaseTransactions;
 private Company $company;
 private User $manager;
 private User $emp;
 private User $other;
 private User $unlinked;
 private Employee $e1;
 private Employee $e2;

 protected function setUp(): void {
  parent::setUp();
  Storage::fake('local');
  $status = EmployeeStatus::firstOrCreate(['name' => 'Active']);
  $plan = SubscriptionPlan::firstOrCreate(['slug' => 'test-unlimited'], ['name' => 'Test plan', 'employee_limit' => 10000, 'features' => []]);
  $this->company = Company::create(['name' => 'Co', 'slug' => 'co-me', 'status' => 'active']);
  CompanySubscription::create(['company_id' => $this->company->id, 'subscription_plan_id' => $plan->id, 'status' => 'active', 'starts_at' => today()]);
  $mgr = Role::create(['name' => 'company_manager', 'display_name' => 'Mgr', 'company_id' => $this->company->id]);
  $role = Role::create(['name' => 'employee', 'display_name' => 'Emp', 'company_id' => $this->company->id]);
  $this->e1 = Employee::create(['employee_code' => '7001', 'first_name' => 'One', 'full_name' => 'Employee One', 'company_id' => $this->company->id, 'status_id' => $status->id]);
  $this->e2 = Employee::create(['employee_code' => '7002', 'first_name' => 'Two', 'full_name' => 'Employee Two', 'company_id' => $this->company->id, 'status_id' => $status->id]);
  $mk = fn ($n, $r, $eid) => User::create(['name' => $n, 'email' => $n.'@me.test', 'password' => bcrypt('secret'), 'role_id' => $r->id, 'company_id' => $this->company->id, 'is_active' => true, 'employee_id' => $eid]);
  $this->manager = $mk('mgr', $mgr, null);
  $this->emp = $mk('emp1', $role, $this->e1->id);
  $this->other = $mk('emp2', $role, $this->e2->id);
  $this->unlinked = $mk('nolink', $role, null);
 }

 private function setGeo(float $lat = 30.0444, float $lng = 31.2357, int $radius = 150, bool $required = true) {
  $this->actingAs($this->manager);
  return $this->putJson('/mobile/v1/settings/geofence', ['lat' => $lat, 'lng' => $lng, 'radius_m' => $radius, 'required' => $required]);
 }

 public function test_me_returns_only_the_signed_in_employee_and_unlinked_accounts_are_refused(): void {
  $this->actingAs($this->emp);
  $this->getJson('/mobile/v1/me')->assertOk()->assertJsonPath('data.employee.code', '7001')->assertJsonPath('data.today', null);
  $this->getJson('/mobile/v1/me/attendance')->assertOk()->assertJsonPath('total', 0);
  foreach (['me', 'me/attendance', 'me/leaves', 'me/requests', 'me/payslips', 'me/request-types'] as $p) $this->getJson('/mobile/v1/'.$p)->assertOk();
  $this->actingAs($this->unlinked);
  $this->getJson('/mobile/v1/me')->assertForbidden();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'latitude' => 30, 'longitude' => 31])->assertForbidden();
 }

 public function test_punch_in_out_inside_geofence_stores_gps_and_ignores_client_employee_id(): void {
  $this->setGeo()->assertOk();
  $this->actingAs($this->emp);
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'employee_id' => $this->e2->id, 'latitude' => 30.0445, 'longitude' => 31.2358, 'accuracy' => 20])
   ->assertOk()->assertJsonPath('success', true);
  $this->assertSame(0, Attendance::where('employee_id', $this->e2->id)->count());
  $row = Attendance::where('employee_id', $this->e1->id)->firstOrFail();
  $this->assertSame('mobile', $row->source);
  $this->assertNotNull($row->check_in);
  $this->assertNotNull($row->punch_in_lat);
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'latitude' => 30.0445, 'longitude' => 31.2358, 'accuracy' => 20])->assertUnprocessable();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'out', 'latitude' => 30.0445, 'longitude' => 31.2358, 'accuracy' => 20])->assertOk();
  $this->assertNotNull($row->fresh()->check_out);
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'out', 'latitude' => 30.0445, 'longitude' => 31.2358, 'accuracy' => 20])->assertUnprocessable();
 }

 public function test_punch_outside_geofence_weak_accuracy_mocked_and_out_before_in_are_rejected(): void {
  $this->setGeo()->assertOk();
  $this->actingAs($this->emp);
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'latitude' => 30.1, 'longitude' => 31.3, 'accuracy' => 10])->assertUnprocessable();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'latitude' => 30.0444, 'longitude' => 31.2357, 'accuracy' => 900])->assertUnprocessable();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'in', 'latitude' => 30.0444, 'longitude' => 31.2357, 'accuracy' => 10, 'mocked' => true])->assertUnprocessable();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'out', 'latitude' => 30.0444, 'longitude' => 31.2357, 'accuracy' => 10])->assertUnprocessable();
  $this->postJson('/mobile/v1/me/punch', ['direction' => 'sideways', 'latitude' => 30, 'longitude' => 31])->assertUnprocessable();
  $this->assertSame(0, Attendance::where('employee_id', $this->e1->id)->count());
 }

 public function test_geofence_settings_need_hr_permission_and_validate_input(): void {
  $this->actingAs($this->emp);
  $this->getJson('/mobile/v1/settings/geofence')->assertForbidden();
  $this->putJson('/mobile/v1/settings/geofence', ['lat' => 30, 'lng' => 31, 'radius_m' => 100, 'required' => true])->assertForbidden();
  $this->actingAs($this->manager);
  $this->putJson('/mobile/v1/settings/geofence', ['radius_m' => 100, 'required' => true])->assertUnprocessable();
  $this->putJson('/mobile/v1/settings/geofence', ['lat' => 30, 'lng' => 31, 'radius_m' => 5, 'required' => false])->assertUnprocessable();
  $this->putJson('/mobile/v1/settings/geofence', ['lat' => 95, 'lng' => 31, 'radius_m' => 100, 'required' => false])->assertUnprocessable();
  $this->setGeo(30.0444, 31.2357, 200, true)->assertOk()->assertJsonPath('data.radius_m', 200)->assertJsonPath('data.required', true);
  $this->getJson('/mobile/v1/settings/geofence')->assertOk()->assertJsonPath('data.configured', true);
 }

 public function test_payslips_are_limited_to_the_signed_in_employee(): void {
  $this->actingAs($this->emp);
  $this->getJson('/mobile/v1/me/payslips')->assertOk()->assertJsonPath('total', 0);
  $this->getJson('/mobile/v1/me/payslips/999999/pdf')->assertNotFound();
 }
}
