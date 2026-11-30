<?php

namespace Database\Seeders;

use App\Modules\Attendance\Domain\AttendanceBranchGeofence;
use App\Modules\Attendance\Domain\AttendanceEmployeeBranch;
use App\Modules\Attendance\Domain\AttendanceSchedule;
use App\Modules\Attendance\Domain\AttendanceShift;
use App\Modules\Organization\Domain\Employee;
use App\Modules\System\Application\RecordAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class AttendanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $expected = app()->environment('testing') ? 'erp_elec_new_test' : 'erp_elec_new';
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== $expected) {
            throw new \RuntimeException('Attendance demo is restricted to local/testing PostgreSQL.');
        }
        DB::transaction(function () {
            DB::select('select pg_advisory_xact_lock(10401)');
            DB::select('select pg_advisory_xact_lock(151501)');
            $shift = AttendanceShift::where('code', 'DEMO-EG-SHIFT-DAY')->first()
                ?? AttendanceShift::factory()->create(['code' => 'DEMO-EG-SHIFT-DAY']);
            $employee = Employee::where('code', 'DEMO-EG-EMP-ATTENDANCE')->first()
                ?? Employee::factory()->create(['code' => 'DEMO-EG-EMP-ATTENDANCE', 'branch_id' => $shift->branch_id]);
            $geofence = AttendanceBranchGeofence::where('branch_id', $shift->branch_id)->first();
            if (! $geofence) {
                $geofence = AttendanceBranchGeofence::factory()->create([
                    'branch_id' => $shift->branch_id,
                    'location_name' => 'مقر الفرع الرئيسي — مدينة نصر (DEMO-EG)',
                    'latitude' => '30.0561100',
                    'longitude' => '31.3301200',
                    'radius_meters' => 150,
                    'max_accuracy_meters' => '30.00',
                    'default_shift_id' => $shift->id,
                ]);
                app(RecordAudit::class)->execute(null, 'attendance_geofence', $geofence->id, 'demo.created', null, ['identity' => 'DEMO-EG-GEOFENCE-001', 'branch_id' => $shift->branch_id], 'succeeded', 'Attendance');
            }
            if (! AttendanceEmployeeBranch::where('employee_id', $employee->id)->where('branch_id', $shift->branch_id)->exists()) {
                $assignment = AttendanceEmployeeBranch::factory()->create([
                    'employee_id' => $employee->id,
                    'branch_id' => $shift->branch_id,
                    'default_shift_id' => $shift->id,
                    'notes' => 'DEMO-EG: إسناد فرع الحضور الأساسي',
                ]);
                app(RecordAudit::class)->execute(null, 'attendance_employee_branch', $assignment->id, 'demo.created', null, ['identity' => 'DEMO-EG-EMP-BRANCH-001', 'employee_id' => $employee->id, 'branch_id' => $shift->branch_id], 'succeeded', 'Attendance');
            }
            $key = Uuid::uuid5(Uuid::NAMESPACE_URL, 'erp-demo-eg-attendance-schedule-1')->toString();
            if (! AttendanceSchedule::where('creation_key', $key)->exists()) {
                $s = AttendanceSchedule::factory()->create(['creation_key' => $key, 'shift_id' => $shift->id, 'branch_id' => $shift->branch_id, 'employee_id' => $employee->id]);
                app(RecordAudit::class)->execute(null, 'attendance_schedule', $s->id, 'demo.created', null, ['identity' => 'DEMO-EG-ATTENDANCE-SCHEDULE-001', 'state' => 'planned'], 'succeeded', 'Attendance');
            }
        });

        $this->call(AdministratorPermissionsSeeder::class);
    }
}
