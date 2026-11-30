<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Attendance\Domain\AttendanceBranchGeofence;
use App\Modules\Attendance\Domain\AttendanceShift;
use App\Modules\Organization\Application\PermissionAccess;
use App\Modules\Organization\Domain\Branch;
use App\Modules\Organization\Domain\Employee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SetupLocalAttendanceUat extends Command
{
    protected $signature = 'erp:setup-local-attendance-uat {--reset-geofence : Reset the primary local UAT branch geofence back to default Nasr City coordinates}';

    protected $description = 'Create synthetic LOCAL-UAT branches, shift, geofence, HR admin, and linked employees for local development testing';

    public function handle(): int
    {
        if (! app()->environment('local') || DB::getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'erp_elec_new') {
            $this->error('Refusing to run outside local environment on erp_elec_new.');

            return self::FAILURE;
        }

        $summary = DB::transaction(function (): array {
            DB::select('select pg_advisory_xact_lock(10401)');
            DB::select('select pg_advisory_xact_lock(151501)');

            $branch1 = Branch::query()->where('code', 'LOCAL-UAT-BR-01')->first();
            if (! $branch1) {
                $branch1 = Branch::create([
                    'company_id' => 1,
                    'code' => 'LOCAL-UAT-BR-01',
                    'name' => 'فرع الفحص المحلي — مدينة نصر',
                    'address' => 'مدينة نصر، القاهرة (بيئة الفحص المحلي)',
                    'manager_name' => 'مدير الموارد البشرية — فحص محلي',
                    'active' => true,
                    'version' => 1,
                ]);
            }

            $branch2 = Branch::query()->where('code', 'LOCAL-UAT-BR-02')->first();
            if (! $branch2) {
                $branch2 = Branch::create([
                    'company_id' => 1,
                    'code' => 'LOCAL-UAT-BR-02',
                    'name' => 'فرع الفحص المحلي — المعادي',
                    'address' => 'المعادي، القاهرة (فرع ثانوي للفحص المحلي)',
                    'manager_name' => 'مشرف المعادي — فحص محلي',
                    'active' => true,
                    'version' => 1,
                ]);
            }

            $shift = AttendanceShift::query()->where('code', 'LOCAL-UAT-SHIFT-24H')->first();
            if (! $shift) {
                $shift = AttendanceShift::create([
                    'branch_id' => $branch1->id,
                    'code' => 'LOCAL-UAT-SHIFT-24H',
                    'name' => 'وردية فحص محلي مرنة (24 ساعة)',
                    'start_time' => '00:00:00',
                    'end_time' => '23:59:00',
                    'break_minutes' => 0,
                    'grace_minutes' => 60,
                    'version' => 1,
                ]);
            }

            $geofence = AttendanceBranchGeofence::query()->where('branch_id', $branch1->id)->first();
            if (! $geofence) {
                $geofence = AttendanceBranchGeofence::create([
                    'branch_id' => $branch1->id,
                    'location_name' => 'مقر مدينة نصر — فحص محلي',
                    'latitude' => '30.0561100',
                    'longitude' => '31.3301200',
                    'radius_meters' => 150,
                    'max_accuracy_meters' => '50.00',
                    'default_shift_id' => $shift->id,
                    'block_mock_location' => false,
                    'block_compromised_device' => false,
                    'active' => true,
                    'version' => 1,
                ]);
            } elseif ($this->option('reset-geofence')) {
                $geofence->update([
                    'location_name' => 'مقر مدينة نصر — فحص محلي',
                    'latitude' => '30.0561100',
                    'longitude' => '31.3301200',
                    'radius_meters' => 150,
                    'max_accuracy_meters' => '50.00',
                    'default_shift_id' => $shift->id,
                    'block_mock_location' => false,
                    'block_compromised_device' => false,
                    'active' => true,
                    'version' => $geofence->version + 1,
                ]);
            }

            $passwordHash = Hash::make('LocalErp#2026!');

            $hrUser = $this->upsertLocalUser('hr.uat@local.erp', 'مدير الموارد البشرية — فحص محلي', $branch1->id, $passwordHash);
            $adminRoleId = DB::table('roles')->where('code', 'Administrator')->value('id');
            if ($adminRoleId) {
                DB::table('user_roles')->insertOrIgnore([
                    'user_id' => $hrUser->id,
                    'role_id' => $adminRoleId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            PermissionAccess::forgetRequestSnapshot();

            $empUser1 = $this->upsertLocalUser('employee1.uat@local.erp', 'كريم طارق — موظف فحص محلي 1', $branch1->id, $passwordHash);
            $emp1 = Employee::query()->where('code', 'LOCAL-UAT-EMP-001')->first();
            if (! $emp1) {
                $emp1 = Employee::create([
                    'code' => 'LOCAL-UAT-EMP-001',
                    'name' => 'كريم طارق — موظف فحص محلي 1',
                    'branch_id' => $branch1->id,
                    'user_id' => $empUser1->id,
                    'starts_on' => '2026-01-01',
                    'active' => true,
                    'job_title' => 'مهندس مواقع',
                ]);
            } elseif ((int) $emp1->user_id !== (int) $empUser1->id || ! $emp1->active) {
                $emp1->update(['user_id' => $empUser1->id, 'active' => true]);
            }

            $empUser2 = $this->upsertLocalUser('employee2.uat@local.erp', 'سارة عادل — موظفة فحص محلي 2', $branch1->id, $passwordHash);
            $emp2 = Employee::query()->where('code', 'LOCAL-UAT-EMP-002')->first();
            if (! $emp2) {
                $emp2 = Employee::create([
                    'code' => 'LOCAL-UAT-EMP-002',
                    'name' => 'سارة عادل — موظفة فحص محلي 2',
                    'branch_id' => $branch1->id,
                    'user_id' => $empUser2->id,
                    'starts_on' => '2026-01-01',
                    'active' => true,
                    'job_title' => 'أخصائي صيانة كهربائية',
                ]);
            } elseif ((int) $emp2->user_id !== (int) $empUser2->id || ! $emp2->active) {
                $emp2->update(['user_id' => $empUser2->id, 'active' => true]);
            }

            return [
                'branch_1_id' => $branch1->id,
                'branch_2_id' => $branch2->id,
                'shift_id' => $shift->id,
                'geofence_id' => $geofence->id,
                'hr_user_id' => $hrUser->id,
                'employee_1_id' => $emp1->id,
                'employee_2_id' => $emp2->id,
            ];
        });

        $this->info('Local attendance UAT records ready: '.json_encode($summary));

        return self::SUCCESS;
    }

    private function upsertLocalUser(string $email, string $name, int $branchId, string $passwordHash): User
    {
        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            $user = new User;
            $user->email = $email;
        }
        $user->name = $name;
        $user->password = $passwordHash;
        $user->active = true;
        $user->email_verified_at = now();
        $user->branch_id = $branchId;
        $user->save();

        return $user;
    }
}
