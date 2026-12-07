<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Employee;
use App\Models\EmployeeStatus;
use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentJob;
use App\Models\RecruitmentSheetSource;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\CompanyErasureService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RecruitmentModuleTest extends TestCase
{
    use DatabaseTransactions;

    private Company $a;
    private Company $b;
    private User $userA;
    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        EmployeeStatus::firstOrCreate(['name' => 'Active']);
        $plan = SubscriptionPlan::firstOrCreate(['slug' => 'test-unlimited'], ['name' => 'Test plan', 'employee_limit' => 10000, 'features' => []]);
        $this->a = Company::create(['name' => 'Rec A', 'slug' => 'rec-a', 'status' => 'active']);
        $this->b = Company::create(['name' => 'Rec B', 'slug' => 'rec-b', 'status' => 'active']);
        foreach ([$this->a, $this->b] as $c) {
            CompanySubscription::create(['company_id' => $c->id, 'subscription_plan_id' => $plan->id, 'status' => 'active', 'starts_at' => today()]);
        }
        $ra = Role::create(['name' => 'company_manager', 'display_name' => 'M A', 'company_id' => $this->a->id]);
        $rb = Role::create(['name' => 'company_manager', 'display_name' => 'M B', 'company_id' => $this->b->id]);
        $this->userA = User::create(['name' => 'User A', 'email' => 'rec-a@example.test', 'password' => bcrypt('x'), 'role_id' => $ra->id, 'company_id' => $this->a->id, 'is_active' => true]);
        $this->userB = User::create(['name' => 'User B', 'email' => 'rec-b@example.test', 'password' => bcrypt('x'), 'role_id' => $rb->id, 'company_id' => $this->b->id, 'is_active' => true]);
    }

    private function candidate(Company $c, string $name, string $stage = 'applied', ?string $phone = null): RecruitmentCandidate
    {
        return RecruitmentCandidate::withoutGlobalScopes()->create([
            'company_id' => $c->id, 'full_name' => $name, 'stage' => $stage, 'phone' => $phone,
            'phone_key' => RecruitmentCandidate::phoneKey($phone),
        ]);
    }

    public function test_pages_load_for_a_company_account(): void
    {
        $this->candidate($this->a, 'Alpha Candidate', 'screening');
        foreach (['recruitment.board', 'recruitment.jobs', 'recruitment.interviews'] as $route) {
            $this->actingAs($this->userA)->get(route($route))->assertOk();
        }
        $this->actingAs($this->userA)->get(route('recruitment.board'))->assertSee('Alpha Candidate');
    }

    public function test_recruitment_is_one_page_with_tabs_and_a_single_sidebar_entry(): void
    {
        $routes = ['recruitment.board', 'recruitment.interviews', 'recruitment.jobs'];
        foreach ($routes as $route) {
            $html = $this->actingAs($this->userA)->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('class="rc-tabs"', $html);
            $this->assertStringContainsString('class="rc-tab active" href="' . route($route) . '"', $html);
            foreach ($routes as $other) {
                $this->assertStringContainsString('href="' . route($other) . '"', $html);
            }
            // The old expandable sidebar group is gone: one entry opens the page.
            $this->assertStringNotContainsString('data-side-group-toggle', $html);
            $this->assertStringContainsString('href="' . route('recruitment.board') . '" class="nav-item active"', $html);
        }
    }

    public function test_other_company_records_are_invisible_and_untouchable(): void
    {
        $foreign = $this->candidate($this->b, 'Bravo Secret');
        $job = RecruitmentJob::withoutGlobalScopes()->create(['company_id' => $this->b->id, 'title' => 'Bravo Job', 'openings' => 1]);
        $iv = RecruitmentInterview::withoutGlobalScopes()->create(['company_id' => $this->b->id, 'candidate_id' => $foreign->id, 'scheduled_at' => now()->addDay()]);

        $this->actingAs($this->userA)->get(route('recruitment.board'))->assertDontSee('Bravo Secret');
        $this->actingAs($this->userA)->get(route('recruitment.jobs'))->assertDontSee('Bravo Job');
        $this->actingAs($this->userA)->get(route('recruitment.interviews'))->assertDontSee('Bravo Secret');

        $this->actingAs($this->userA)->patchJson(route('recruitment.candidates.stage', $foreign), ['stage' => 'offer'])->assertNotFound();
        $this->actingAs($this->userA)->put(route('recruitment.candidates.update', $foreign), ['full_name' => 'Hacked'])->assertNotFound();
        $this->actingAs($this->userA)->delete(route('recruitment.candidates.destroy', $foreign))->assertNotFound();
        $this->actingAs($this->userA)->post(route('recruitment.candidates.hire', $foreign), ['contract_start_date' => '2027-01-01', 'salary' => 5000])->assertNotFound();
        $this->actingAs($this->userA)->get(route('recruitment.candidates.cv', $foreign))->assertNotFound();
        $this->actingAs($this->userA)->patch(route('recruitment.jobs.toggle', $job))->assertNotFound();
        $this->actingAs($this->userA)->post(route('recruitment.interviews.evaluate', $iv), ['rating' => 5])->assertNotFound();

        // Cannot point own records at the other company's job or candidate.
        $this->actingAs($this->userA)->post(route('recruitment.candidates.store'), ['full_name' => 'X', 'recruitment_job_id' => $job->id])->assertSessionHasErrors('recruitment_job_id');
        $this->actingAs($this->userA)->post(route('recruitment.interviews.store'), ['candidate_id' => $foreign->id, 'scheduled_at' => '2027-01-01 10:00', 'mode' => 'online'])->assertSessionHasErrors('candidate_id');

        $this->assertSame('Bravo Secret', RecruitmentCandidate::withoutGlobalScopes()->find($foreign->id)->full_name);
        $this->assertSame('applied', RecruitmentCandidate::withoutGlobalScopes()->find($foreign->id)->stage);
    }

    public function test_platform_account_without_a_company_is_refused(): void
    {
        $platform = User::create(['name' => 'Plat', 'email' => 'plat-rec@example.test', 'password' => bcrypt('x'), 'role_id' => 1, 'is_active' => true]);
        $this->actingAs($platform)->get(route('recruitment.board'))->assertForbidden();
    }

    public function test_job_candidate_interview_flow_and_stage_move(): void
    {
        $this->actingAs($this->userA)->post(route('recruitment.jobs.store'), ['title' => 'Accountant', 'openings' => 2])->assertSessionHasNoErrors();
        $job = RecruitmentJob::where('title', 'Accountant')->firstOrFail();
        $this->assertSame($this->a->id, (int) $job->company_id);

        $this->actingAs($this->userA)->post(route('recruitment.candidates.store'), [
            'full_name' => 'Mona Ali', 'phone' => '01012345678', 'recruitment_job_id' => $job->id,
            'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $cand = RecruitmentCandidate::where('full_name', 'Mona Ali')->firstOrFail();
        Storage::disk('local')->assertExists($cand->cv_path);
        $this->actingAs($this->userA)->get(route('recruitment.candidates.cv', $cand))->assertOk();

        $this->actingAs($this->userA)->post(route('recruitment.interviews.store'), ['candidate_id' => $cand->id, 'scheduled_at' => now()->addDay()->format('Y-m-d H:i'), 'interviewer' => 'Boss', 'mode' => 'online'])->assertSessionHasNoErrors();
        $this->assertSame('interview', $cand->fresh()->stage);
        $iv = RecruitmentInterview::firstOrFail();
        $this->actingAs($this->userA)->post(route('recruitment.interviews.evaluate', $iv), ['rating' => 4, 'note' => 'good'])->assertSessionHasNoErrors();
        $this->assertSame('done', $iv->fresh()->status);

        $this->actingAs($this->userA)->patchJson(route('recruitment.candidates.stage', $cand), ['stage' => 'offer'])->assertOk();
        $this->actingAs($this->userA)->patchJson(route('recruitment.candidates.stage', $cand), ['stage' => 'nonsense'])->assertStatus(422);
        $this->assertSame('offer', $cand->fresh()->stage);
        $this->actingAs($this->userA)->get(route('recruitment.board'))->assertOk()->assertSee('Mona Ali');
    }

    public function test_hire_creates_an_employee_with_the_candidate_data_once(): void
    {
        $cand = $this->candidate($this->a, 'Hany Samir', 'offer', '01099998888');
        $cand->update(['email' => 'hany@example.test']);

        $this->actingAs($this->userA)->post(route('recruitment.candidates.hire', $cand), ['contract_start_date' => '2027-01-01', 'salary' => 7500, 'employee_code' => ''])
            ->assertSessionHasNoErrors();
        $cand->refresh();
        $this->assertSame('hired', $cand->stage);
        $this->assertNotNull($cand->employee_id);
        $emp = Employee::findOrFail($cand->employee_id);
        $this->assertSame($this->a->id, (int) $emp->company_id);
        $this->assertSame('Hany Samir', $emp->full_name);
        $this->assertSame('01099998888', $emp->phone);
        $this->assertSame('hany@example.test', $emp->email);
        $this->assertSame('2027-01-01', $emp->contract_start_date->toDateString());
        $this->assertGreaterThan(0, (float) $emp->gross_salary);

        // Second attempt must not create a second employee.
        $before = Employee::withoutGlobalScopes()->where('company_id', $this->a->id)->count();
        $this->actingAs($this->userA)->post(route('recruitment.candidates.hire', $cand), ['contract_start_date' => '2027-01-01', 'salary' => 7500])->assertSessionHas('error');
        $this->assertSame($before, Employee::withoutGlobalScopes()->where('company_id', $this->a->id)->count());
        // A hired candidate cannot be moved back.
        $this->actingAs($this->userA)->patchJson(route('recruitment.candidates.stage', $cand), ['stage' => 'applied'])->assertStatus(422);
    }

    public function test_hire_validation_errors_create_nothing(): void
    {
        $cand = $this->candidate($this->a, 'No Salary', 'offer');
        $this->actingAs($this->userA)->post(route('recruitment.candidates.hire', $cand), ['contract_start_date' => '2027-01-01'])->assertSessionHasErrors('salary');
        $this->assertNull($cand->fresh()->employee_id);
    }

    public function test_excel_csv_import_adds_new_and_updates_matching_candidates(): void
    {
        $existing = $this->candidate($this->a, 'Existing', 'applied', '+20 101 111 2222');
        $this->candidate($this->b, 'Other Company Same Phone', 'applied', '01033334444');
        $csv = "الاسم,التليفون,البريد,الوظيفة\nExisting Again,01011112222,,\nNew One,01033334444,new@example.test,\nNew One Dup,,NEW@example.test,\n,01055556666,,\nNew Two,01077778888,,Cook\n";
        $file = UploadedFile::fake()->createWithContent('c.csv', $csv);
        $this->actingAs($this->userA)->post(route('recruitment.candidates.import'), ['file' => $file])->assertSessionHasNoErrors();
        $names = RecruitmentCandidate::pluck('full_name')->sort()->values()->all();
        $this->assertSame(['Existing Again', 'New One', 'New Two'], $names);
        // The row with the same phone updated the existing candidate instead of adding one.
        $this->assertSame('Existing Again', $existing->fresh()->full_name);
        $this->assertSame('excel', RecruitmentCandidate::where('full_name', 'New One')->value('source'));
        $this->assertSame(1, RecruitmentCandidate::withoutGlobalScopes()->where('company_id', $this->b->id)->count());
    }

    public function test_sheet_sync_updates_matching_candidates_but_never_pulls_a_stage_back(): void
    {
        $sheets = [
            "Candidate,Phone,Interview Status\nAya,01111111111,Not Scheduled\nOmar,01222222222,Scheduled\nMona,01333333333,Rejected\n",
            "Candidate,Phone,Interview Status\nAya Ali,01111111111,Not Scheduled\nOmar,01222222222,Interviewed\nMona,01333333333,Scheduled\n",
        ];
        Http::fake(['docs.google.com/*' => function () use (&$sheets) {
            return Http::response(array_shift($sheets) ?? '', 200, ['Content-Type' => 'text/csv']);
        }]);
        $url = 'https://docs.google.com/spreadsheets/d/e/2PACX-upd123/pub?output=csv';
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => $url])->assertSessionHas('toast');
        $this->assertSame(3, RecruitmentCandidate::count());

        $aya = RecruitmentCandidate::where('full_name', 'Aya')->firstOrFail();
        $omar = RecruitmentCandidate::where('full_name', 'Omar')->firstOrFail();
        $mona = RecruitmentCandidate::where('full_name', 'Mona')->firstOrFail();
        $this->assertSame('applied', $aya->stage);
        $this->assertSame('interview', $omar->stage);
        $this->assertSame('rejected', $mona->stage);

        // The user drags Aya forward to offer; the sheet still says Not Scheduled.
        $aya->update(['stage' => 'offer']);

        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'))->assertSessionHas('toast');
        $this->assertSame(3, RecruitmentCandidate::count());
        $this->assertSame('Aya Ali', $aya->fresh()->full_name);
        $this->assertSame('offer', $aya->fresh()->stage);
        $this->assertSame('interview', $omar->fresh()->stage);
        // A rejected candidate is not reopened by a later status change in the sheet.
        $this->assertSame('rejected', $mona->fresh()->stage);
    }

    public function test_sheet_sync_can_start_from_a_chosen_row(): void
    {
        $csv = "Candidate,Phone\nOld One,01100000001\nOld Two,01100000002\nNew Three,01100000003\n";
        Http::fake(['docs.google.com/*' => Http::response($csv, 200, ['Content-Type' => 'text/csv'])]);
        $url = 'https://docs.google.com/spreadsheets/d/e/2PACX-row123/pub?output=csv';
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => $url, 'start_row' => 4])->assertSessionHas('toast');
        $this->assertSame(['New Three'], RecruitmentCandidate::pluck('full_name')->all());
        // A start row past the end of the sheet is a clear error, not an empty import.
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['start_row' => 50])->assertSessionHas('error');
        $this->assertSame(1, RecruitmentCandidate::count());
    }

    public function test_sheet_sync_reads_published_csv_and_is_repeatable(): void
    {
        Http::fake(['docs.google.com/*' => Http::response("Name,Phone,Email\nSheet Person,01122223333,sp@example.test\nSecond,01144445555,\n", 200, ['Content-Type' => 'text/csv'])]);
        $url = 'https://docs.google.com/spreadsheets/d/e/2PACX-abc123/pub?output=csv';
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => $url])->assertSessionHas('toast');
        $this->assertSame(2, RecruitmentCandidate::where('source', 'sheet')->count());
        $this->assertSame($url, RecruitmentSheetSource::first()->url);
        // Second sync with the saved link adds nothing.
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'))->assertSessionHas('toast');
        $this->assertSame(2, RecruitmentCandidate::count());
        // The other company has no saved sheet and no candidates.
        $this->assertSame(0, RecruitmentCandidate::withoutGlobalScopes()->where('company_id', $this->b->id)->count());
    }

    public function test_sheet_link_must_be_google_and_html_pages_are_rejected(): void
    {
        Http::fake();
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => 'https://evil.example.com/spreadsheets/d/abc/edit'])->assertSessionHas('error');
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => 'http://docs.google.com/spreadsheets/d/abc/edit'])->assertSessionHas('error');
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => 'https://docs.google.com.evil.example/spreadsheets/d/abc/edit'])->assertSessionHas('error');
        Http::assertNothingSent();

        Http::fake(['docs.google.com/*' => Http::response('<html>sign in</html>', 200)]);
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => 'https://docs.google.com/spreadsheets/d/abc123/edit?gid=5'])->assertSessionHas('error');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/spreadsheets/d/abc123/export?format=csv&gid=5'));
        $this->assertSame(0, RecruitmentCandidate::count());
    }

    public function test_sheet_position_shows_on_the_card_without_creating_a_job(): void
    {
        $sheets = [
            "Candidate,Phone,Position\nSara Adel,01155556666,Marketing Specialist\n",
            "Candidate,Phone,Position\nSara Adel,01155556666,Marketing Manager\n",
            "Candidate,Phone,Position\nSara Adel,01155556666,Accountant\n",
        ];
        Http::fake(['docs.google.com/*' => function () use (&$sheets) {
            return Http::response(array_shift($sheets) ?? '', 200, ['Content-Type' => 'text/csv']);
        }]);
        $url = 'https://docs.google.com/spreadsheets/d/e/2PACX-pos123/pub?output=csv';
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'), ['url' => $url])->assertSessionHas('toast');

        $sara = RecruitmentCandidate::where('full_name', 'Sara Adel')->firstOrFail();
        $this->assertSame('Marketing Specialist', $sara->position_title);
        $this->assertNull($sara->recruitment_job_id);
        // The position is text on the card, never a new job in the jobs page.
        $this->assertSame(0, RecruitmentJob::count());
        $this->assertNull($sara->notes);
        $this->actingAs($this->userA)->get(route('recruitment.board'))->assertSee('Marketing Specialist');

        // A changed position in the sheet updates the card on the next sync.
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'))->assertSessionHas('toast');
        $this->assertSame('Marketing Manager', $sara->fresh()->position_title);
        $this->assertSame(0, RecruitmentJob::count());

        // A position that matches a real job title stays as text and links that job.
        RecruitmentJob::create(['company_id' => $this->a->id, 'title' => 'Accountant', 'openings' => 1]);
        $this->actingAs($this->userA)->post(route('recruitment.sheet.sync'))->assertSessionHas('toast');
        $sara->refresh();
        $this->assertSame('Accountant', $sara->position_title);
        $this->assertNotNull($sara->recruitment_job_id);
        $this->assertSame(1, RecruitmentJob::count());
    }

    public function test_company_erasure_covers_recruitment_rows_and_files(): void
    {
        $cand = $this->candidate($this->a, 'Erase Me');
        Storage::disk('local')->put("recruitment/{$this->a->id}/cv/x.pdf", 'x');
        $cand->update(['cv_path' => "recruitment/{$this->a->id}/cv/x.pdf"]);
        RecruitmentJob::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'title' => 'J', 'openings' => 1]);
        $keep = $this->candidate($this->b, 'Keep Me');
        $svc = app(CompanyErasureService::class);

        $files = collect($svc->collectFiles($this->a->id))->pluck('path')->all();
        $this->assertContains("recruitment/{$this->a->id}/cv/x.pdf", $files);

        $steps = (new \ReflectionMethod($svc, 'steps'))->invoke($svc, $this->a->id);
        $mine = array_filter($steps, fn ($s) => str_starts_with($s[0], 'recruitment_'));
        $this->assertCount(4, $mine);
        foreach ($mine as [$table, $scope]) {
            $scope(\Illuminate\Support\Facades\DB::table($table))->delete();
        }
        $this->assertSame(0, RecruitmentCandidate::withoutGlobalScopes()->where('company_id', $this->a->id)->count());
        $this->assertSame(0, RecruitmentJob::withoutGlobalScopes()->where('company_id', $this->a->id)->count());
        $this->assertNotNull(RecruitmentCandidate::withoutGlobalScopes()->find($keep->id));
    }
}
