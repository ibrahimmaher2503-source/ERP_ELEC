<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use App\Modules\Attendance\Application\HrAttendanceAdminService;
use App\Modules\Attendance\Domain\AttendanceBranchGeofence;
use App\Modules\Attendance\Domain\AttendanceEmployeeBranch;
use App\Modules\Attendance\Domain\AttendancePunch;
use App\Modules\Attendance\Domain\AttendanceSchedule;
use App\Modules\Attendance\Presentation\AttendancePage;
use App\Modules\Organization\Application\Contracts\ContractException;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Application\PermissionCatalog;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use App\Modules\Organization\Domain\Branch;
use App\Modules\Organization\Presentation\EmployeesPage;
use Carbon\CarbonImmutable;
use Database\Seeders\AttendanceDemoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HrAttendanceAdministrationTest extends TestCase
{
    use DatabaseTransactions;

    private CarbonImmutable $testCairoNow;

    protected function setUp(): void
    {
        parent::setUp();

        PermissionAccess::forgetRequestSnapshot();

        $this->testCairoNow = CarbonImmutable::now('Africa/Cairo')
            ->startOfMonth()
            ->addDays(14)
            ->setTime(12, 0, 0);
        $this->travelTo($this->testCairoNow->utc());

        DB::table('companies')->insertOrIgnore([
            'id' => 1,
            'code' => 'CMP-TEST',
            'name' => 'Test Company',
            'currency' => 'EGP',
            'setup_complete' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        PermissionAccess::forgetRequestSnapshot();

        parent::tearDown();
    }

    private function grantBranchPermissions(User $user, array $branchIds, array $permissions): void
    {
        foreach ($branchIds as $branchId) {
            DB::table('user_branch_scopes')->insertOrIgnore([
                'user_id' => $user->id,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($permissions as $code) {
                DB::table('access_grants')->insertOrIgnore([
                    'user_id' => $user->id,
                    'permission_code' => $code,
                    'branch_id' => $branchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        PermissionAccess::forgetRequestSnapshot();
    }

    private function createShift(int $branchId, string $start = '08:00:00', string $end = '17:00:00', int $graceMinutes = 15): int
    {
        return DB::table('attendance_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'SH-'.Str::upper(Str::random(8)),
            'name' => 'وردية العمل',
            'start_time' => $start,
            'end_time' => $end,
            'break_minutes' => 0,
            'grace_minutes' => $graceMinutes,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createEmployee(int $branchId, string $name, ?int $userId = null): array
    {
        $code = 'EMP-'.Str::upper(Str::random(8));
        $id = DB::table('organization_employees')->insertGetId([
            'code' => $code,
            'name' => $name,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'starts_on' => $this->testCairoNow->subMonths(2)->toDateString(),
            'ends_on' => null,
            'active' => true,
            'job_title' => 'فني تشغيل',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['id' => $id, 'code' => $code, 'name' => $name];
    }

    public function test_default_deny_rbac_blocks_attendance_routes_and_admin_actions(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $employee = $this->createEmployee($branch->id, 'سعيد علي');
        $eventId = DB::table('attendance_event_logs')->insertGetId([
            'employee_id' => $employee['id'],
            'branch_id' => $branch->id,
            'event_type' => 'punch.check_in',
            'status' => 'flagged',
            'suspicious' => true,
            'suspicion_reasons' => json_encode(['mock_location_detected']),
            'occurred_at' => now(),
        ]);

        $unprivileged = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($unprivileged)->get('/attendance')->assertStatus(403);
        $this->actingAs($unprivileged)->get('/attendance/daily-export')->assertStatus(403);

        $service = app(HrAttendanceAdminService::class);

        $assertForbidden = function (callable $fn): void {
            $status = null;
            try {
                $fn();
            } catch (HttpException $e) {
                $status = $e->getStatusCode();
            } catch (ContractException $e) {
                $status = $e->getCode();
            }
            $this->assertSame(403, $status);
        };

        $assertForbidden(fn () => $service->saveBranchGeofence($unprivileged->id, $branch->id, 0, [
            'latitude' => 30.0444,
            'longitude' => 31.2357,
            'radius_meters' => 150,
            'max_accuracy_meters' => 30,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
        ]));

        $assertForbidden(fn () => $service->assignEmployeeBranch($unprivileged->id, $employee['id'], $branch->id, true));
        $assertForbidden(fn () => $service->reviewSuspiciousEvent($unprivileged->id, $eventId, 'acknowledged', 'مراجعة مرفوضة'));
    }

    public function test_administrator_role_automatically_receives_new_m15_permissions_and_branch_scope(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $admin = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);

        $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        $this->assertNotNull($adminRoleId);

        DB::table('user_roles')->insert([
            'user_id' => $admin->id,
            'role_id' => $adminRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(SyncAdministratorPermissions::class)->execute();
        PermissionAccess::forgetRequestSnapshot();

        $access = app(PermissionAccess::class);
        foreach (['M15.geofence_manage', 'M15.branch_assign', 'M15.security_review'] as $permission) {
            $this->assertArrayHasKey($permission, PermissionCatalog::DEFINITIONS);
            $this->assertTrue(
                $access->allows($admin, $permission, $branch->id),
                "Administrator must automatically allow {$permission}."
            );
        }

        $this->actingAs($admin)->get('/attendance')->assertStatus(200);
    }

    public function test_hr_geofence_management_optimistic_conflict_and_branch_assignment(): void
    {
        $branchA = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع القاهرة']);
        $branchB = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع الإسكندرية']);
        $shiftA = $this->createShift($branchA->id);
        $employee = $this->createEmployee($branchA->id, 'محمود إبراهيم');

        $hr = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branchA->id,
        ]);
        $this->grantBranchPermissions($hr, [$branchA->id, $branchB->id], [
            'M01.employee_view',
            'M15.view',
            'M15.geofence_manage',
            'M15.branch_assign',
        ]);

        $component = Livewire::actingAs($hr)->test(AttendancePage::class)
            ->call('setTab', 'geofencing')
            ->call('editGeofence', $branchA->id)
            ->set('geofenceForm.location_name', 'مقر القاهرة الرئيسي')
            ->set('geofenceForm.latitude', '30.0444000')
            ->set('geofenceForm.longitude', '31.2357000')
            ->set('geofenceForm.radius_meters', '200')
            ->set('geofenceForm.max_accuracy_meters', '25')
            ->set('geofenceForm.default_shift_id', (string) $shiftA)
            ->set('geofenceForm.block_mock_location', true)
            ->set('geofenceForm.block_compromised_device', true)
            ->set('geofenceForm.active', true)
            ->call('saveGeofence');

        $this->assertDatabaseHas('attendance_branch_geofences', [
            'branch_id' => $branchA->id,
            'location_name' => 'مقر القاهرة الرئيسي',
            'radius_meters' => 200,
            'default_shift_id' => $shiftA,
            'version' => 1,
        ]);

        // Load a stale form version (1), update concurrently to version 2, then attempt saveGeofence -> 409
        $staleComponent = Livewire::actingAs($hr)->test(AttendancePage::class)
            ->call('setTab', 'geofencing')
            ->call('editGeofence', $branchA->id);

        app(HrAttendanceAdminService::class)->saveBranchGeofence($hr->id, $branchA->id, 1, [
            'location_name' => 'تحديث متزامن',
            'latitude' => 30.0444000,
            'longitude' => 31.2357000,
            'radius_meters' => 175,
            'max_accuracy_meters' => 30,
            'default_shift_id' => $shiftA,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
        ]);

        $staleComponent
            ->set('geofenceForm.radius_meters', '250')
            ->call('saveGeofence')
            ->assertStatus(409);

        // Assign secondary Branch B to employee
        $component
            ->set('assignForm.employee_id', (string) $employee['id'])
            ->set('assignForm.branch_id', (string) $branchB->id)
            ->set('assignForm.active', true)
            ->set('assignForm.notes', 'تغطية فرع الإسكندرية')
            ->call('saveBranchAssignment');

        $this->assertDatabaseHas('attendance_employee_branches', [
            'employee_id' => $employee['id'],
            'branch_id' => $branchB->id,
            'active' => true,
            'notes' => 'تغطية فرع الإسكندرية',
        ]);
    }

    public function test_daily_overview_filters_and_utf8_csv_export_across_branches(): void
    {
        $branchA = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع المعادي']);
        $branchB = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع 6 أكتوبر']);

        $shiftAId = $this->createShift($branchA->id, '09:00:00', '17:00:00', 15);
        $shiftBId = $this->createShift($branchB->id, '09:00:00', '17:00:00', 15);
        $pastShiftBId = $this->createShift($branchB->id, '06:00:00', '08:00:00', 10);

        $shiftA = (array) DB::table('attendance_shifts')->find($shiftAId);
        $shiftB = (array) DB::table('attendance_shifts')->find($shiftBId);
        $pastShiftB = (array) DB::table('attendance_shifts')->find($pastShiftBId);

        $hr = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branchA->id,
        ]);
        $this->grantBranchPermissions($hr, [$branchA->id, $branchB->id], [
            'M01.employee_view',
            'M15.view',
            'M15.export',
        ]);

        $today = $this->testCairoNow->toDateString();

        // 1. Present employee (on time + checked out)
        $empPresent = $this->createEmployee($branchA->id, 'طارق الحاضر');
        $schedPresent = AttendanceSchedule::create([
            'employee_id' => $empPresent['id'],
            'branch_id' => $branchA->id,
            'shift_id' => $shiftAId,
            'work_date' => $today,
            'starts_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:00', 'Africa/Cairo')->utc(),
            'ends_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 17:00', 'Africa/Cairo')->utc(),
            'shift_snapshot' => $shiftA,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);
        AttendancePunch::create([
            'schedule_id' => $schedPresent->id,
            'employee_id' => $empPresent['id'],
            'branch_id' => $branchA->id,
            'occurred_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:05', 'Africa/Cairo')->utc(),
            'kind' => 'in',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);
        AttendancePunch::create([
            'schedule_id' => $schedPresent->id,
            'employee_id' => $empPresent['id'],
            'branch_id' => $branchA->id,
            'occurred_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 11:30', 'Africa/Cairo')->utc(),
            'kind' => 'out',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);

        // 2. Late employee (checked in 45 min after 09:00 + 15m grace)
        $empLate = $this->createEmployee($branchA->id, 'ياسر المتأخر');
        $schedLate = AttendanceSchedule::create([
            'employee_id' => $empLate['id'],
            'branch_id' => $branchA->id,
            'shift_id' => $shiftAId,
            'work_date' => $today,
            'starts_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:00', 'Africa/Cairo')->utc(),
            'ends_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 17:00', 'Africa/Cairo')->utc(),
            'shift_snapshot' => $shiftA,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);
        AttendancePunch::create([
            'schedule_id' => $schedLate->id,
            'employee_id' => $empLate['id'],
            'branch_id' => $branchA->id,
            'occurred_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:45', 'Africa/Cairo')->utc(),
            'kind' => 'in',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);
        AttendancePunch::create([
            'schedule_id' => $schedLate->id,
            'employee_id' => $empLate['id'],
            'branch_id' => $branchA->id,
            'occurred_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 11:45', 'Africa/Cairo')->utc(),
            'kind' => 'out',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);

        // 3. Missing checkout employee on Branch B
        $empMissing = $this->createEmployee($branchB->id, 'خالد الناقص');
        $schedMissing = AttendanceSchedule::create([
            'employee_id' => $empMissing['id'],
            'branch_id' => $branchB->id,
            'shift_id' => $shiftBId,
            'work_date' => $today,
            'starts_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:00', 'Africa/Cairo')->utc(),
            'ends_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 17:00', 'Africa/Cairo')->utc(),
            'shift_snapshot' => $shiftB,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);
        AttendancePunch::create([
            'schedule_id' => $schedMissing->id,
            'employee_id' => $empMissing['id'],
            'branch_id' => $branchB->id,
            'occurred_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 09:00', 'Africa/Cairo')->utc(),
            'kind' => 'in',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);

        // 4. Absent employee on Branch B (06:00-08:00 ended before 12:00 test time, zero punches)
        $empAbsent = $this->createEmployee($branchB->id, 'عمر الغائب');
        AttendanceSchedule::create([
            'employee_id' => $empAbsent['id'],
            'branch_id' => $branchB->id,
            'shift_id' => $pastShiftBId,
            'work_date' => $today,
            'starts_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 06:00', 'Africa/Cairo')->utc(),
            'ends_at' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $today.' 08:00', 'Africa/Cairo')->utc(),
            'shift_snapshot' => $pastShiftB,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $hr->id,
        ]);

        $page = Livewire::actingAs($hr)->test(AttendancePage::class)
            ->set('overviewDate', $today);

        // Filter: present (includes present + late)
        $page->set('overviewStatus', 'present')
            ->assertSee($empPresent['name'])
            ->assertSee($empLate['name'])
            ->assertDontSee($empMissing['name'])
            ->assertDontSee($empAbsent['name']);

        // Filter: late
        $page->set('overviewStatus', 'late')
            ->assertSee($empLate['name'])
            ->assertDontSee($empPresent['name']);

        // Filter: absent
        $page->set('overviewStatus', 'absent')
            ->assertSee($empAbsent['name'])
            ->assertDontSee($empPresent['name']);

        // Filter: missing_checkout
        $page->set('overviewStatus', 'missing_checkout')
            ->assertSee($empMissing['name'])
            ->assertDontSee($empPresent['name']);

        // Filter: branch_id = Branch B
        $page->set('overviewStatus', 'all')
            ->set('overviewBranch', (string) $branchB->id)
            ->assertSee($empMissing['name'])
            ->assertSee($empAbsent['name'])
            ->assertDontSee($empPresent['name']);

        // Filter: search by employee code
        $page->set('overviewBranch', '')
            ->set('overviewSearch', $empPresent['code'])
            ->assertSee($empPresent['name'])
            ->assertDontSee($empMissing['name']);

        // CSV Export
        $export = $this->actingAs($hr)->get('/attendance/daily-export?date='.$today);
        $export->assertStatus(200);

        $contentType = (string) $export->headers->get('Content-Type');
        $this->assertStringContainsString('text/csv', $contentType);
        $this->assertStringContainsString('UTF-8', $contentType);

        $cacheControl = (string) $export->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertSame('nosniff', $export->headers->get('X-Content-Type-Options'));

        $csv = $export->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('work_date,employee_code,employee_name', $csv);
        $this->assertStringContainsString($empPresent['code'], $csv);
        $this->assertStringContainsString($empMissing['code'], $csv);
    }

    public function test_hr_reviews_suspicious_event_and_revokes_mobile_device_immediately_invalidating_token(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $shiftId = $this->createShift($branch->id);
        DB::table('attendance_branch_geofences')->insert([
            'branch_id' => $branch->id,
            'location_name' => 'المقر الرئيسي',
            'latitude' => '30.0444000',
            'longitude' => '31.2357000',
            'radius_meters' => 150,
            'max_accuracy_meters' => '30.00',
            'default_shift_id' => $shiftId,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $password = 'MobilePass@123';
        $empUser = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'branch_id' => $branch->id,
        ]);
        $emp = $this->createEmployee($branch->id, 'حسام Security', $empUser->id);

        $deviceUid = 'device-hr-revoke-001';
        $login = $this->postJson('/api/v1/attendance/auth/login', [
            'email' => $empUser->email,
            'password' => $password,
            'device_uid' => $deviceUid,
            'device_name' => 'Pixel 8',
            'platform' => 'android',
        ])->assertStatus(200);

        $token = $login->json('data.token');
        $deviceId = (int) $login->json('data.device.id');

        // Trigger a suspicious mock-location attempt
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
                'is_mock_location' => true,
            ],
            ['Authorization' => 'Bearer '.$token, 'X-Device-Uid' => $deviceUid]
        )->assertStatus(422);

        $eventId = (int) DB::table('attendance_event_logs')
            ->where('employee_id', $emp['id'])
            ->where('suspicious', true)
            ->orderByDesc('id')
            ->value('id');
        $this->assertGreaterThan(0, $eventId);

        // Confirm token is active before HR revocation
        $this->getJson('/api/v1/attendance/today', ['Authorization' => 'Bearer '.$token, 'X-Device-Uid' => $deviceUid])
            ->assertStatus(200);

        $hr = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        $this->grantBranchPermissions($hr, [$branch->id], [
            'M01.employee_view',
            'M15.view',
            'M15.security_review',
        ]);

        Livewire::actingAs($hr)->test(AttendancePage::class)
            ->call('setTab', 'security')
            ->set("eventReviewResolution.{$eventId}", 'escalated')
            ->set("eventReviewNotes.{$eventId}", 'تم التحقق من محاولة الموقع الوهمي وتصعيدها.')
            ->call('reviewSuspiciousEvent', $eventId)
            ->set("deviceRevokeReason.{$deviceId}", 'جهاز مشبوه ومرفوض أمنيًا')
            ->call('revokeMobileDevice', $deviceId);

        $this->assertDatabaseHas('attendance_suspicious_reviews', [
            'event_log_id' => $eventId,
            'reviewed_by' => $hr->id,
            'resolution' => 'escalated',
        ]);

        $this->assertDatabaseHas('attendance_employee_devices', [
            'id' => $deviceId,
            'status' => 'revoked',
            'revoked_by' => $hr->id,
        ]);

        // Active token immediately fails with 401
        $this->getJson('/api/v1/attendance/today', ['Authorization' => 'Bearer '.$token, 'X-Device-Uid' => $deviceUid])
            ->assertStatus(401);
    }

    public function test_employees_page_allows_linking_user_account_when_operator_has_employee_manage_and_user_view(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $employee = $this->createEmployee($branch->id, 'كريم جمال', null);

        $linkableUser = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        DB::table('user_branch_scopes')->insert([
            'user_id' => $linkableUser->id,
            'branch_id' => $branch->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Operator WITHOUT M01.user_view cannot link user_id
        $limitedOperator = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        $this->grantBranchPermissions($limitedOperator, [$branch->id], [
            'M01.employee_view',
            'M01.employee_manage',
        ]);

        Livewire::actingAs($limitedOperator)->test(EmployeesPage::class)
            ->call('edit', $employee['id'])
            ->assertViewHas('canLinkUser', false)
            ->set('form.user_id', (string) $linkableUser->id)
            ->call('save');

        $this->assertNull(DB::table('organization_employees')->where('id', $employee['id'])->value('user_id'));

        // Operator WITH M01.employee_manage + M01.user_view can link user_id
        $fullOperator = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        $this->grantBranchPermissions($fullOperator, [$branch->id], [
            'M01.employee_view',
            'M01.employee_manage',
            'M01.user_view',
        ]);

        Livewire::actingAs($fullOperator)->test(EmployeesPage::class)
            ->call('edit', $employee['id'])
            ->assertViewHas('canLinkUser', true)
            ->set('form.user_id', (string) $linkableUser->id)
            ->call('save');

        $this->assertSame(
            $linkableUser->id,
            (int) DB::table('organization_employees')->where('id', $employee['id'])->value('user_id')
        );
    }

    public function test_factories_and_attendance_demo_seeder_are_idempotent_without_fabricating_punches_or_tokens(): void
    {
        $geofence = AttendanceBranchGeofence::factory()->create();
        $assignment = AttendanceEmployeeBranch::factory()->create();

        $this->assertGreaterThan(0, $geofence->branch_id);
        $this->assertDatabaseHas('branches', ['id' => $geofence->branch_id]);
        $this->assertSame('30.0561100', (string) $geofence->latitude);
        $this->assertSame('31.3301200', (string) $geofence->longitude);
        $this->assertSame(150, $geofence->radius_meters);
        $this->assertSame('30.00', (string) $geofence->max_accuracy_meters);
        $this->assertTrue($geofence->active);

        $this->assertGreaterThan(0, $assignment->employee_id);
        $this->assertGreaterThan(0, $assignment->branch_id);
        $this->assertDatabaseHas('organization_employees', ['id' => $assignment->employee_id]);
        $this->assertDatabaseHas('branches', ['id' => $assignment->branch_id]);
        $this->assertTrue($assignment->active);

        $scheduleCreationKey = Uuid::uuid5(Uuid::NAMESPACE_URL, 'erp-demo-eg-attendance-schedule-1')->toString();

        $assertDemoState = function () use ($scheduleCreationKey): void {
            $shifts = DB::table('attendance_shifts')->where('code', 'DEMO-EG-SHIFT-DAY')->get();
            $this->assertCount(1, $shifts);
            $shift = $shifts->first();

            $employees = DB::table('organization_employees')->where('code', 'DEMO-EG-EMP-ATTENDANCE')->get();
            $this->assertCount(1, $employees);
            $employee = $employees->first();

            $this->assertSame(
                1,
                DB::table('attendance_branch_geofences')->where('branch_id', $shift->branch_id)->count()
            );
            $this->assertSame(
                1,
                DB::table('attendance_employee_branches')
                    ->where('employee_id', $employee->id)
                    ->where('branch_id', $shift->branch_id)
                    ->count()
            );
            $this->assertSame(
                1,
                DB::table('attendance_schedules')->where('creation_key', $scheduleCreationKey)->count()
            );
        };

        $this->seed(AttendanceDemoSeeder::class);
        $assertDemoState();

        $this->seed(AttendanceDemoSeeder::class);
        $assertDemoState();

        foreach ([
            'attendance_punches',
            'attendance_employee_devices',
            'attendance_mobile_tokens',
            'attendance_punch_metadata',
            'attendance_event_logs',
            'attendance_suspicious_reviews',
        ] as $table) {
            $this->assertSame(
                0,
                DB::table($table)->count(),
                "AttendanceDemoSeeder must not fabricate records in {$table}."
            );
        }
    }

    public function test_mobile_apk_download_streams_binary_attachment_for_authorized_hr_and_linked_employee_and_blocks_unprivileged_user(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);

        $tempApk = tempnam(sys_get_temp_dir(), 'apk_');
        $this->assertNotFalse($tempApk);

        try {
            file_put_contents($tempApk, "PK\x03\x04test-apk-bytes");
            $expectedSha256 = strtoupper((string) hash_file('sha256', $tempApk));

            config()->set('attendance.apk_artifact_path', $tempApk);
            config()->set('attendance.apk_download_filename', 'technical-power-attendance-release.apk');

            // Unauthenticated access redirects to login
            $this->get('/attendance/mobile-app/download')->assertRedirect();

            // Active, verified Administrator receives 200 with APK binary headers
            $admin = User::factory()->create([
                'active' => true,
                'email_verified_at' => now(),
                'branch_id' => $branch->id,
            ]);
            $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
            $this->assertNotNull($adminRoleId);
            DB::table('user_roles')->insert([
                'user_id' => $admin->id,
                'role_id' => $adminRoleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            PermissionAccess::forgetRequestSnapshot();

            $adminResponse = $this->actingAs($admin)->get('/attendance/mobile-app/download');
            $adminResponse->assertStatus(200)
                ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
                ->assertHeader('X-APK-SHA256', $expectedSha256)
                ->assertHeader('X-Content-Type-Options', 'nosniff');

            $disposition = (string) $adminResponse->headers->get('Content-Disposition');
            $this->assertStringContainsString('attachment', $disposition);
            $this->assertStringContainsString('technical-power-attendance-release.apk', $disposition);

            $cacheControl = (string) $adminResponse->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cacheControl);
            $this->assertStringContainsString('no-store', $cacheControl);

            // Linked active employee with NO M15.* permissions also receives 200
            $linkedUser = User::factory()->create([
                'active' => true,
                'email_verified_at' => now(),
                'branch_id' => $branch->id,
            ]);
            $this->createEmployee($branch->id, 'موظف مرتبط بالتطبيق', $linkedUser->id);

            $linkedResponse = $this->actingAs($linkedUser)->get('/attendance/mobile-app/download');
            $linkedResponse->assertStatus(200)
                ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
                ->assertHeader('X-APK-SHA256', $expectedSha256);

            // Unprivileged user with NO M15.view and NO linked employee receives 403
            $unprivileged = User::factory()->create([
                'active' => true,
                'email_verified_at' => now(),
                'branch_id' => $branch->id,
            ]);
            $this->actingAs($unprivileged)->get('/attendance/mobile-app/download')->assertStatus(403);

            // Missing APK artifact returns 404 for authorized Administrator
            config()->set('attendance.apk_artifact_path', $tempApk.'-missing');
            $this->actingAs($admin)->get('/attendance/mobile-app/download')->assertStatus(404);
        } finally {
            @unlink($tempApk);
        }
    }

    public function test_removing_employee_branch_assignment_deletes_row_and_audits_and_blocks_subsequent_secondary_punch(): void
    {
        $branchA = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع أ']);
        $branchB = Branch::factory()->create(['company_id' => 1, 'active' => true, 'name' => 'فرع ب']);
        $shiftA = $this->createShift($branchA->id);
        $shiftB = $this->createShift($branchB->id);

        DB::table('attendance_branch_geofences')->insert([
            [
                'branch_id' => $branchA->id,
                'location_name' => 'موقع أ',
                'latitude' => '30.0444000',
                'longitude' => '31.2357000',
                'radius_meters' => 150,
                'max_accuracy_meters' => '30.00',
                'default_shift_id' => $shiftA,
                'block_mock_location' => true,
                'block_compromised_device' => true,
                'active' => true,
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'branch_id' => $branchB->id,
                'location_name' => 'موقع ب',
                'latitude' => '31.2001000',
                'longitude' => '29.9187000',
                'radius_meters' => 150,
                'max_accuracy_meters' => '30.00',
                'default_shift_id' => $shiftB,
                'block_mock_location' => true,
                'block_compromised_device' => true,
                'active' => true,
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $admin = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branchA->id,
        ]);
        $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        $this->assertNotNull($adminRoleId);
        DB::table('user_roles')->insert([
            'user_id' => $admin->id,
            'role_id' => $adminRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PermissionAccess::forgetRequestSnapshot();

        $password = 'MobilePass@123';
        $empUser = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'branch_id' => $branchA->id,
        ]);
        $employee = $this->createEmployee($branchA->id, 'علاء الدين', $empUser->id);

        $assignmentId = app(HrAttendanceAdminService::class)->assignEmployeeBranch(
            $admin->id,
            $employee['id'],
            $branchB->id,
            true,
            $shiftB,
            'إسناد مؤقت'
        );
        $this->assertDatabaseHas('attendance_employee_branches', [
            'id' => $assignmentId,
            'employee_id' => $employee['id'],
            'branch_id' => $branchB->id,
        ]);

        Livewire::actingAs($admin)->test(AttendancePage::class, ['tab' => 'geofencing'])
            ->call('removeAssignment', $assignmentId);

        $this->assertDatabaseMissing('attendance_employee_branches', ['id' => $assignmentId]);
        $this->assertDatabaseHas('audit_entries', [
            'actor_id' => $admin->id,
            'source_module' => 'Attendance',
            'source_type' => 'attendance_employee_branch',
            'source_id' => $assignmentId,
            'action' => 'employee_branch.removed',
        ]);

        $deviceUid = 'device-removed-branch-001';
        $login = $this->postJson('/api/v1/attendance/auth/login', [
            'email' => $empUser->email,
            'password' => $password,
            'device_uid' => $deviceUid,
            'device_name' => 'Pixel 8',
            'platform' => 'android',
        ])->assertStatus(200);

        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 31.2001000,
                'longitude' => 29.9187000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            ['Authorization' => 'Bearer '.$login->json('data.token'), 'X-Device-Uid' => $deviceUid]
        )->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_BRANCH');
    }

    public function test_attendance_page_deep_link_geofence_branch_renders_interactive_map_editor(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $admin = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        $this->assertNotNull($adminRoleId);
        DB::table('user_roles')->insert([
            'user_id' => $admin->id,
            'role_id' => $adminRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PermissionAccess::forgetRequestSnapshot();

        Livewire::actingAs($admin)->test(AttendancePage::class, [
            'tab' => 'geofencing',
            'geofenceBranch' => (string) $branch->id,
        ])
            ->assertSet('geofenceForm.branch_id', (string) $branch->id)
            ->assertSeeHtml('data-erp-geofence-map')
            ->assertSeeHtml('geofence-lat-input')
            ->assertSeeHtml('geofence-lng-input')
            ->assertSeeHtml('geofence-radius-input')
            ->assertSeeHtml('geofence-address-search');
    }

    public function test_mobile_locations_endpoint_returns_no_store_headers_and_reflects_latest_admin_geofence_updates(): void
    {
        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $shiftId = $this->createShift($branch->id);

        DB::table('attendance_branch_geofences')->insert([
            'branch_id' => $branch->id,
            'location_name' => 'الموقع الابتدائي',
            'latitude' => '30.0444000',
            'longitude' => '31.2357000',
            'radius_meters' => 150,
            'max_accuracy_meters' => '30.00',
            'default_shift_id' => $shiftId,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
        $this->assertNotNull($adminRoleId);
        DB::table('user_roles')->insert([
            'user_id' => $admin->id,
            'role_id' => $adminRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PermissionAccess::forgetRequestSnapshot();

        $password = 'MobilePass@123';
        $empUser = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'branch_id' => $branch->id,
        ]);
        $this->createEmployee($branch->id, 'رامي سعيد', $empUser->id);

        $deviceUid = 'device-locations-cache-001';
        $login = $this->postJson('/api/v1/attendance/auth/login', [
            'email' => $empUser->email,
            'password' => $password,
            'device_uid' => $deviceUid,
            'device_name' => 'Pixel 8',
            'platform' => 'android',
        ])->assertStatus(200);

        $headers = ['Authorization' => 'Bearer '.$login->json('data.token'), 'X-Device-Uid' => $deviceUid];

        $initialLocations = $this->getJson('/api/v1/attendance/locations', $headers);
        $initialLocations->assertStatus(200)
            ->assertJsonPath('data.locations.0.radius_meters', 150);
        $this->assertStringContainsString('no-store', (string) $initialLocations->headers->get('Cache-Control'));
        $this->assertEqualsWithDelta(30.0444, (float) $initialLocations->json('data.locations.0.latitude'), 0.00001);
        $this->assertEqualsWithDelta(31.2357, (float) $initialLocations->json('data.locations.0.longitude'), 0.00001);

        // Admin updates geofence coordinates and radius
        app(HrAttendanceAdminService::class)->saveBranchGeofence($admin->id, $branch->id, 1, [
            'location_name' => 'الموقع المحدث',
            'latitude' => 30.0600000,
            'longitude' => 31.3400000,
            'radius_meters' => 275,
            'max_accuracy_meters' => 25,
            'default_shift_id' => $shiftId,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
        ]);

        // Same Bearer token (no re-login) immediately reflects updated geofence in /locations and /today
        $updatedLocations = $this->getJson('/api/v1/attendance/locations', $headers);
        $updatedLocations->assertStatus(200)
            ->assertJsonPath('data.locations.0.radius_meters', 275);
        $this->assertStringContainsString('no-store', (string) $updatedLocations->headers->get('Cache-Control'));
        $this->assertEqualsWithDelta(30.06, (float) $updatedLocations->json('data.locations.0.latitude'), 0.00001);
        $this->assertEqualsWithDelta(31.34, (float) $updatedLocations->json('data.locations.0.longitude'), 0.00001);

        $updatedToday = $this->getJson('/api/v1/attendance/today', $headers);
        $updatedToday->assertStatus(200)
            ->assertJsonPath('data.authorized_locations.0.radius_meters', 275);
        $this->assertStringContainsString('no-store', (string) $updatedToday->headers->get('Cache-Control'));
        $this->assertEqualsWithDelta(30.06, (float) $updatedToday->json('data.authorized_locations.0.latitude'), 0.00001);
        $this->assertEqualsWithDelta(31.34, (float) $updatedToday->json('data.authorized_locations.0.longitude'), 0.00001);
    }
}
