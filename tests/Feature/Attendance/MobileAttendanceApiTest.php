<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use App\Modules\Attendance\Application\AttendanceActions;
use App\Modules\Attendance\Domain\AttendancePunch;
use App\Modules\Attendance\Domain\AttendanceSchedule;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Application\RevokeUserSessions;
use App\Modules\Organization\Domain\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MobileAttendanceApiTest extends TestCase
{
    use DatabaseTransactions;

    private CarbonImmutable $testCairoNow;

    protected function setUp(): void
    {
        parent::setUp();

        PermissionAccess::forgetRequestSnapshot();

        // Anchor tests on the 15th of the current Cairo month at 10:00 AM so
        // subDays(2) stays in the same month and 08:00-18:00 shifts are active.
        $this->testCairoNow = CarbonImmutable::now('Africa/Cairo')
            ->startOfMonth()
            ->addDays(14)
            ->setTime(10, 0, 0);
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
        DB::purge('pgsql_concurrent_probe');

        parent::tearDown();
    }

    private function createBranchWithGeofence(
        float $lat = 30.0444000,
        float $lon = 31.2357000,
        int $radiusMeters = 150,
        float $maxAccuracyMeters = 30.00,
        bool $withDefaultShift = true,
    ): array {
        $branch = Branch::factory()->create([
            'company_id' => 1,
            'active' => true,
        ]);

        $shiftId = null;
        if ($withDefaultShift) {
            $shiftId = DB::table('attendance_shifts')->insertGetId([
                'branch_id' => $branch->id,
                'code' => 'SH-'.Str::upper(Str::random(8)),
                'name' => 'الوردية الصباحية',
                'start_time' => '08:00:00',
                'end_time' => '18:00:00',
                'break_minutes' => 0,
                'grace_minutes' => 15,
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('attendance_branch_geofences')->insert([
            'branch_id' => $branch->id,
            'location_name' => 'موقع '.$branch->name,
            'latitude' => number_format($lat, 7, '.', ''),
            'longitude' => number_format($lon, 7, '.', ''),
            'radius_meters' => $radiusMeters,
            'max_accuracy_meters' => number_format($maxAccuracyMeters, 2, '.', ''),
            'default_shift_id' => $shiftId,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['branch' => $branch, 'shift_id' => $shiftId];
    }

    private function createEmployeeActor(int $branchId, string $password = 'Secret@12345'): array
    {
        $user = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'branch_id' => $branchId,
            'session_version' => 1,
        ]);

        $code = 'EMP-'.Str::upper(Str::random(8));
        $employeeId = DB::table('organization_employees')->insertGetId([
            'code' => $code,
            'name' => 'أحمد محمود حسن',
            'branch_id' => $branchId,
            'user_id' => $user->id,
            'starts_on' => $this->testCairoNow->subMonths(3)->toDateString(),
            'ends_on' => null,
            'active' => true,
            'job_title' => 'مهندس كهرباء',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'user' => $user,
            'employee_id' => $employeeId,
            'employee_code' => $code,
            'password' => $password,
        ];
    }

    private function loginMobile(
        string $email,
        string $password,
        string $deviceUid = 'android-test-device-001',
        array $overrides = [],
    ): array {
        $response = $this->postJson('/api/v1/attendance/auth/login', array_merge([
            'email' => $email,
            'password' => $password,
            'device_uid' => $deviceUid,
            'device_name' => 'Samsung Galaxy S24',
            'platform' => 'android',
            'os_version' => 'Android 14',
            'app_version' => '1.0.0+1',
        ], $overrides));

        return [$response, $response->json('data')];
    }

    private function mobileHeaders(string $token, string $deviceUid = 'android-test-device-001'): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'X-Device-Uid' => $deviceUid,
            'Accept' => 'application/json',
        ];
    }

    public function test_login_device_registration_today_locations_and_rejection_of_unlinked_or_wrong_password(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $unlinkedUser = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make('Secret@12345'),
            'branch_id' => $branch->id,
        ]);

        // Unlinked user is rejected
        [$unlinkedResponse] = $this->loginMobile($unlinkedUser->email, 'Secret@12345', 'unlinked-device-001');
        $unlinkedResponse->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'EMPLOYEE_NOT_LINKED');

        $this->assertDatabaseHas('attendance_event_logs', [
            'user_id' => $unlinkedUser->id,
            'event_type' => 'auth.login_failed',
            'status' => 'rejected',
            'error_code' => 'EMPLOYEE_NOT_LINKED',
        ]);

        // Wrong password is rejected
        [$wrongPwdResponse] = $this->loginMobile($actor['user']->email, 'WrongPassword!', 'device-wrong-pwd-001');
        $wrongPwdResponse->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        // Valid login registers device and issues Bearer token
        $deviceUid = 'device-valid-0001';
        [$loginResponse, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);
        $loginResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.employee.id', $actor['employee_id'])
            ->assertJsonPath('data.employee.code', $actor['employee_code'])
            ->assertJsonPath('data.primary_branch.id', $branch->id);

        $this->assertNotEmpty($loginData['token']);
        $this->assertDatabaseHas('attendance_employee_devices', [
            'employee_id' => $actor['employee_id'],
            'user_id' => $actor['user']->id,
            'device_uid' => $deviceUid,
            'platform' => 'android',
            'status' => 'active',
        ]);

        $token = $loginData['token'];

        // GET /today
        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($token, $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employee.code', $actor['employee_code'])
            ->assertJsonPath('data.attendance.status', 'not_checked_in')
            ->assertJsonPath('data.attendance.can_check_in', true)
            ->assertJsonPath('data.attendance.can_check_out', false);

        // GET /locations
        $this->getJson('/api/v1/attendance/locations', $this->mobileHeaders($token, $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.locations.0.branch_id', $branch->id)
            ->assertJsonPath('data.locations.0.geofence_configured', true)
            ->assertJsonPath('data.locations.0.radius_meters', 150);
    }

    public function test_check_in_and_check_out_inside_geofence_persists_metadata_events_and_audit(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-checkin-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);
        $token = $loginData['token'];

        $checkInKey = (string) Str::uuid();
        $checkInLat = 30.0445000; // ~11.1 meters from branch center
        $checkInLon = 31.2357000;

        $checkInResponse = $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => $checkInLat,
                'longitude' => $checkInLon,
                'accuracy_meters' => 12.5,
                'idempotency_key' => $checkInKey,
            ],
            $this->mobileHeaders($token, $deviceUid) + ['Idempotency-Key' => $checkInKey]
        );

        $checkInResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.kind', 'in')
            ->assertJsonPath('data.branch_id', $branch->id)
            ->assertJsonPath('data.occurred_at', $this->testCairoNow->utc()->toIso8601String())
            ->assertJsonPath('data.today.attendance.status', 'checked_in')
            ->assertJsonPath('data.today.attendance.can_check_in', false)
            ->assertJsonPath('data.today.attendance.can_check_out', true);

        $punchId = (int) $checkInResponse->json('data.punch_id');

        $meta = DB::table('attendance_punch_metadata')->where('punch_id', $punchId)->first();
        $this->assertNotNull($meta);
        $this->assertSame('mobile_gps', $meta->source);
        $this->assertEqualsWithDelta($checkInLat, (float) $meta->latitude, 0.000001);
        $this->assertEqualsWithDelta($checkInLon, (float) $meta->longitude, 0.000001);
        $this->assertEqualsWithDelta(12.5, (float) $meta->accuracy_meters, 0.01);
        $this->assertLessThanOrEqual(150.0, (float) $meta->distance_meters);
        $snapshot = json_decode((string) $meta->geofence_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($branch->id, $snapshot['branch_id']);
        $this->assertSame(150, $snapshot['radius_meters']);

        $this->assertDatabaseHas('attendance_event_logs', [
            'employee_id' => $actor['employee_id'],
            'punch_id' => $punchId,
            'event_type' => 'punch.check_in',
            'status' => 'succeeded',
        ]);

        $this->assertDatabaseHas('audit_entries', [
            'actor_id' => $actor['user']->id,
            'source_module' => 'Attendance',
            'source_type' => 'attendance',
            'source_id' => $punchId,
            'action' => 'mobile.punch_in',
        ]);

        // Advance 2 hours (120 minutes) for check-out
        $this->travel(2)->hours();
        $checkOutKey = (string) Str::uuid();

        $checkOutResponse = $this->postJson(
            '/api/v1/attendance/check-out',
            [
                'latitude' => 30.0444500,
                'longitude' => 31.2357200,
                'accuracy_meters' => 10.0,
                'idempotency_key' => $checkOutKey,
            ],
            $this->mobileHeaders($token, $deviceUid) + ['Idempotency-Key' => $checkOutKey]
        );

        $checkOutResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.kind', 'out')
            ->assertJsonPath('data.today.attendance.status', 'completed')
            ->assertJsonPath('data.today.attendance.can_check_out', false)
            ->assertJsonPath('data.today.attendance.worked_minutes', 120);

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($token, $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('data.attendance.status', 'completed')
            ->assertJsonPath('data.attendance.can_check_in', false)
            ->assertJsonPath('data.attendance.can_check_out', false)
            ->assertJsonPath('data.attendance.worked_minutes', 120);
    }

    public function test_outside_geofence_is_rejected_and_logged(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-outside-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $key = (string) Str::uuid();
        $response = $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0489000, // ~500m north
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => $key,
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        );

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'OUTSIDE_GEOFENCE');

        $this->assertSame(0, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
        $this->assertDatabaseHas('attendance_event_logs', [
            'employee_id' => $actor['employee_id'],
            'event_type' => 'punch.check_in',
            'status' => 'rejected',
            'error_code' => 'OUTSIDE_GEOFENCE',
            'idempotency_key' => $key,
        ]);
    }

    public function test_unauthorized_branch_is_rejected_for_physical_location_and_explicit_branch_id(): void
    {
        ['branch' => $branchA] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        ['branch' => $branchB] = $this->createBranchWithGeofence(31.2001000, 29.9187000, 150, 30.00);
        $actor = $this->createEmployeeActor($branchA->id);
        $deviceUid = 'device-unauth-branch-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        // Physically inside Branch B's geofence without passing branch_id
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 31.2001000,
                'longitude' => 29.9187000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_BRANCH');

        // Explicitly passing Branch B's branch_id
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'branch_id' => $branchB->id,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_BRANCH');

        $this->assertSame(0, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
    }

    public function test_poor_gps_accuracy_is_rejected_without_creating_punch(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-poor-acc-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 65.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'POOR_GPS_ACCURACY');

        $this->assertSame(0, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
    }

    public function test_mock_location_and_compromised_device_are_rejected_and_flagged_suspicious(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-fraud-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $mockKey = (string) Str::uuid();
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => $mockKey,
                'is_mock_location' => true,
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(422)
            ->assertJsonPath('error.code', 'MOCK_LOCATION_DETECTED');

        $this->assertDatabaseHas('attendance_event_logs', [
            'employee_id' => $actor['employee_id'],
            'idempotency_key' => $mockKey,
            'status' => 'flagged',
            'suspicious' => true,
            'error_code' => 'MOCK_LOCATION_DETECTED',
        ]);

        $rootKey = (string) Str::uuid();
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => $rootKey,
                'is_rooted_or_jailbroken' => true,
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(403)
            ->assertJsonPath('error.code', 'COMPROMISED_DEVICE_DETECTED');

        $this->assertDatabaseHas('attendance_event_logs', [
            'employee_id' => $actor['employee_id'],
            'idempotency_key' => $rootKey,
            'status' => 'flagged',
            'suspicious' => true,
            'error_code' => 'COMPROMISED_DEVICE_DETECTED',
        ]);

        $this->assertSame(0, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
    }

    public function test_duplicate_check_in_while_open_session_exists_returns_409(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-open-session-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(201);

        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(409)
            ->assertJsonPath('error.code', 'OPEN_SESSION_EXISTS');

        $this->assertSame(1, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->where('kind', 'in')->count());
    }

    public function test_idempotent_replay_and_conflicting_payload_with_same_key(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-idempotency-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $idempotencyKey = (string) Str::uuid();
        $payload = [
            'latitude' => 30.0444100,
            'longitude' => 31.2357100,
            'accuracy_meters' => 11.0,
            'idempotency_key' => $idempotencyKey,
        ];

        $first = $this->postJson(
            '/api/v1/attendance/check-in',
            $payload,
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(201);

        $punchId = $first->json('data.punch_id');

        // Replay identical request -> HTTP 200 with idempotent_replay = true
        $this->postJson(
            '/api/v1/attendance/check-in',
            $payload,
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.punch_id', $punchId);

        // Reuse same key with altered coordinates -> HTTP 409 DUPLICATE_REQUEST_KEY_CONFLICT
        $this->postJson(
            '/api/v1/attendance/check-in',
            array_merge($payload, ['latitude' => 30.0446000]),
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE_REQUEST_KEY_CONFLICT');

        $this->assertSame(1, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
    }

    public function test_missing_checkout_appears_in_history_and_summary_while_allowing_todays_check_in(): void
    {
        ['branch' => $branch, 'shift_id' => $shiftId] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-missing-out-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $priorDate = $this->testCairoNow->subDays(2)->toDateString();
        $shiftRow = (array) DB::table('attendance_shifts')->find($shiftId);
        $priorStart = CarbonImmutable::createFromFormat('!Y-m-d H:i', $priorDate.' 08:00', 'Africa/Cairo');
        $priorEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i', $priorDate.' 18:00', 'Africa/Cairo');

        $priorSchedule = AttendanceSchedule::create([
            'employee_id' => $actor['employee_id'],
            'branch_id' => $branch->id,
            'shift_id' => $shiftId,
            'work_date' => $priorDate,
            'starts_at' => $priorStart->utc(),
            'ends_at' => $priorEnd->utc(),
            'shift_snapshot' => $shiftRow,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $actor['user']->id,
        ]);

        AttendancePunch::create([
            'schedule_id' => $priorSchedule->id,
            'employee_id' => $actor['employee_id'],
            'branch_id' => $branch->id,
            'occurred_at' => $priorStart->addMinutes(10)->utc(),
            'kind' => 'in',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $actor['user']->id,
        ]);

        $month = $this->testCairoNow->format('Y-m');

        $this->getJson('/api/v1/attendance/history?month='.$month, $this->mobileHeaders($loginData['token'], $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('data.records.0.work_date', $priorDate)
            ->assertJsonPath('data.records.0.missing_punch', true)
            ->assertJsonPath('data.records.0.status', 'missing_checkout');

        $this->getJson('/api/v1/attendance/summary?month='.$month, $this->mobileHeaders($loginData['token'], $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('data.missing_checkouts', 1);

        // Today's check-in is still allowed
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(201)
            ->assertJsonPath('data.work_date', $this->testCairoNow->toDateString());
    }

    public function test_token_expiry_erp_session_revocation_and_logout_invalidate_access(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);

        // 1. Expired token -> 401 TOKEN_EXPIRED
        $deviceUid1 = 'device-expiry-001';
        [, $login1] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid1);
        [$tokenId1] = explode('|', $login1['token'], 2);
        DB::table('attendance_mobile_tokens')->where('id', (int) $tokenId1)->update([
            'expires_at' => $this->testCairoNow->subMinute()->utc(),
        ]);

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($login1['token'], $deviceUid1))
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'TOKEN_EXPIRED');

        // 2. ERP session revocation -> 401 SESSION_REVOKED
        $deviceUid2 = 'device-revoke-002';
        [, $login2] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid2);
        app(RevokeUserSessions::class)->execute($actor['user']->id);

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($login2['token'], $deviceUid2))
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REVOKED');

        // 3. Mobile logout -> token revoked -> 401 TOKEN_INVALID
        [, $login3] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid2);
        $this->postJson('/api/v1/attendance/auth/logout', [], $this->mobileHeaders($login3['token'], $deviceUid2))
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($login3['token'], $deviceUid2))
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'TOKEN_INVALID');
    }

    public function test_multiple_branch_assignment_allows_check_in_and_check_out_at_secondary_branch(): void
    {
        ['branch' => $branchA] = $this->createBranchWithGeofence(30.0444000, 31.2357000, 150, 30.00);
        ['branch' => $branchB, 'shift_id' => $shiftB] = $this->createBranchWithGeofence(31.2001000, 29.9187000, 150, 30.00);
        $actor = $this->createEmployeeActor($branchA->id);

        DB::table('attendance_employee_branches')->insert([
            'employee_id' => $actor['employee_id'],
            'branch_id' => $branchB->id,
            'default_shift_id' => $shiftB,
            'active' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deviceUid = 'device-multi-branch-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $this->getJson('/api/v1/attendance/locations', $this->mobileHeaders($loginData['token'], $deviceUid))
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.locations');

        $checkIn = $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 31.2001000,
                'longitude' => 29.9187000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        );

        $checkIn->assertStatus(201)
            ->assertJsonPath('data.branch_id', $branchB->id);

        $this->travel(1)->hour();

        $checkOut = $this->postJson(
            '/api/v1/attendance/check-out',
            [
                'latitude' => 31.2001200,
                'longitude' => 29.9187100,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        );

        $checkOut->assertStatus(201)
            ->assertJsonPath('data.branch_id', $branchB->id);

        $punches = DB::table('attendance_punches')
            ->where('employee_id', $actor['employee_id'])
            ->orderBy('occurred_at')
            ->get();

        $this->assertCount(2, $punches);
        $this->assertSame($branchB->id, (int) $punches[0]->branch_id);
        $this->assertSame($branchB->id, (int) $punches[1]->branch_id);
    }

    public function test_concurrent_advisory_lock_blocks_second_connection_and_overlapping_check_in_returns_409(): void
    {
        ['branch' => $branch] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-concurrency-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        // First check-in acquires pg_advisory_xact_lock(151502, $employeeId) inside the test's PG transaction
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(201);

        // Probe from a second independent PostgreSQL connection to confirm advisory lock exclusion
        config([
            'database.connections.pgsql_concurrent_probe' => config('database.connections.pgsql'),
        ]);
        $probe = DB::connection('pgsql_concurrent_probe');
        $probe->beginTransaction();
        try {
            $acquired = (bool) $probe->selectOne(
                'SELECT pg_try_advisory_xact_lock(151502, ?) AS acquired',
                [$actor['employee_id']]
            )->acquired;

            $this->assertFalse($acquired, 'Second PostgreSQL connection must not acquire employee check-in advisory lock while held.');
        } finally {
            $probe->rollBack();
            DB::purge('pgsql_concurrent_probe');
        }

        // Second check-in attempt with distinct idempotency key is serialized and rejected with 409
        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(409)
            ->assertJsonPath('error.code', 'OPEN_SESSION_EXISTS');

        $this->assertSame(1, DB::table('attendance_punches')->where('employee_id', $actor['employee_id'])->count());
    }

    public function test_correction_workflow_blocks_self_approval_and_preserves_immutable_punch(): void
    {
        ['branch' => $branch, 'shift_id' => $shiftId] = $this->createBranchWithGeofence();
        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-correction-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);

        $workDate = $this->testCairoNow->subDays(2)->toDateString();
        $shiftRow = (array) DB::table('attendance_shifts')->find($shiftId);
        $schedStart = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' 08:00', 'Africa/Cairo');
        $schedEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' 18:00', 'Africa/Cairo');

        $schedule = AttendanceSchedule::create([
            'employee_id' => $actor['employee_id'],
            'branch_id' => $branch->id,
            'shift_id' => $shiftId,
            'work_date' => $workDate,
            'starts_at' => $schedStart->utc(),
            'ends_at' => $schedEnd->utc(),
            'shift_snapshot' => $shiftRow,
            'creation_key' => (string) Str::uuid(),
            'created_by' => $actor['user']->id,
        ]);

        $originalPunch = AttendancePunch::create([
            'schedule_id' => $schedule->id,
            'employee_id' => $actor['employee_id'],
            'branch_id' => $branch->id,
            'occurred_at' => $schedStart->addMinutes(45)->utc(),
            'kind' => 'in',
            'creation_key' => (string) Str::uuid(),
            'created_by' => $actor['user']->id,
        ]);

        $correctedIn = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' 08:00', 'Africa/Cairo')->toIso8601String();
        $correctedOut = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' 17:00', 'Africa/Cairo')->toIso8601String();

        $exceptionResponse = $this->postJson(
            '/api/v1/attendance/exception',
            [
                'schedule_id' => $schedule->id,
                'kind' => 'correction',
                'check_in' => $correctedIn,
                'check_out' => $correctedOut,
                'break_minutes' => 30,
                'reason' => 'نسيت تسجيل الانصراف عند نهاية العمل.',
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($loginData['token'], $deviceUid)
        );

        $exceptionResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.kind', 'correction');

        $adjustmentId = (int) $exceptionResponse->json('data.id');

        // Grant M15.adjustment_approve to requester to prove self-approval is still blocked (403)
        DB::table('user_branch_scopes')->insert([
            'user_id' => $actor['user']->id,
            'branch_id' => $branch->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('access_grants')->insert([
            'user_id' => $actor['user']->id,
            'permission_code' => 'M15.adjustment_approve',
            'branch_id' => $branch->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PermissionAccess::forgetRequestSnapshot();

        $actions = app(AttendanceActions::class);
        $selfBlocked = false;
        try {
            $actions->approveAdjustment($actor['user']->id, $adjustmentId, 1, true, 'محاولة اعتماد ذاتي');
        } catch (HttpException $e) {
            $selfBlocked = $e->getStatusCode() === 403;
        }
        $this->assertTrue($selfBlocked, 'Self-approval of attendance correction must fail with 403.');

        // Independent HR reviewer approves correction
        $hrReviewer = User::factory()->create([
            'active' => true,
            'email_verified_at' => now(),
            'branch_id' => $branch->id,
        ]);
        DB::table('user_branch_scopes')->insert([
            'user_id' => $hrReviewer->id,
            'branch_id' => $branch->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (['M15.adjustment_approve', 'M15.view', 'M01.employee_view'] as $perm) {
            DB::table('access_grants')->insert([
                'user_id' => $hrReviewer->id,
                'permission_code' => $perm,
                'branch_id' => $branch->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        PermissionAccess::forgetRequestSnapshot();

        $actions->approveAdjustment($hrReviewer->id, $adjustmentId, 1, true, 'اعتماد مستقل لتصحيح الحضور');

        $timesheet = $actions->timesheet($hrReviewer->id, $actor['employee_id'], $this->testCairoNow->format('Y-m'));
        $day = collect($timesheet['days'])->firstWhere('schedule_id', $schedule->id);
        $this->assertNotNull($day);
        $this->assertSame(510, $day['worked_minutes']); // 9 hours - 30 min break
        $this->assertFalse($day['missing_punch']);
        $this->assertSame($adjustmentId, $day['correction_id']);
        $this->assertSame(CarbonImmutable::parse($correctedIn)->utc()->toIso8601String(), $day['check_in']);
        $this->assertSame(CarbonImmutable::parse($correctedOut)->utc()->toIso8601String(), $day['check_out']);

        // Mobile /history reflects corrected timestamps
        $this->getJson(
            '/api/v1/attendance/history?month='.$this->testCairoNow->format('Y-m'),
            $this->mobileHeaders($loginData['token'], $deviceUid)
        )->assertStatus(200)
            ->assertJsonPath('data.records.0.worked_minutes', 510)
            ->assertJsonPath('data.records.0.missing_punch', false)
            ->assertJsonPath('data.records.0.correction_id', $adjustmentId);

        // Original punch row remains completely untouched and immutable
        $persistedPunch = DB::table('attendance_punches')->find($originalPunch->id);
        $this->assertNotNull($persistedPunch);
        $this->assertSame($originalPunch->occurred_at->toIso8601String(), CarbonImmutable::parse($persistedPunch->occurred_at)->utc()->toIso8601String());
        $this->assertSame('in', $persistedPunch->kind);
        $this->assertSame($branch->id, (int) $persistedPunch->branch_id);
        $this->assertSame($originalPunch->creation_key, $persistedPunch->creation_key);
    }

    public function test_early_check_in_before_shift_start_remains_open_session_for_today_and_check_out(): void
    {
        $earlyCairo = CarbonImmutable::parse('2026-11-15 06:30:00', 'Africa/Cairo');
        $this->travelTo($earlyCairo->utc());

        $branch = Branch::factory()->create(['company_id' => 1, 'active' => true]);
        $shiftId = DB::table('attendance_shifts')->insertGetId([
            'branch_id' => $branch->id,
            'code' => 'SH-'.Str::upper(Str::random(8)),
            'name' => 'وردية التاسعة صباحًا',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'break_minutes' => 0,
            'grace_minutes' => 15,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('attendance_branch_geofences')->insert([
            'branch_id' => $branch->id,
            'location_name' => 'موقع '.$branch->name,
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

        $actor = $this->createEmployeeActor($branch->id);
        $deviceUid = 'device-early-checkin-001';
        [, $loginData] = $this->loginMobile($actor['user']->email, $actor['password'], $deviceUid);
        $token = $loginData['token'];

        $this->postJson(
            '/api/v1/attendance/check-in',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($token, $deviceUid)
        )->assertStatus(201)
            ->assertJsonPath('data.kind', 'in')
            ->assertJsonPath('data.occurred_at', '2026-11-15T04:30:00+00:00');

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($token, $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('data.attendance.status', 'checked_in')
            ->assertJsonPath('data.attendance.is_checked_in', true)
            ->assertJsonPath('data.attendance.can_check_out', true)
            ->assertJsonPath('data.attendance.can_check_in', false);

        // Advance 15 minutes to 06:45 Cairo (still before 09:00 shift start) and check out
        $this->travel(15)->minutes();

        $this->postJson(
            '/api/v1/attendance/check-out',
            [
                'latitude' => 30.0444000,
                'longitude' => 31.2357000,
                'accuracy_meters' => 10.0,
                'idempotency_key' => (string) Str::uuid(),
            ],
            $this->mobileHeaders($token, $deviceUid)
        )->assertStatus(201)
            ->assertJsonPath('data.kind', 'out')
            ->assertJsonPath('data.today.attendance.status', 'completed');

        $this->getJson('/api/v1/attendance/today', $this->mobileHeaders($token, $deviceUid))
            ->assertStatus(200)
            ->assertJsonPath('data.attendance.status', 'completed');
    }
}
