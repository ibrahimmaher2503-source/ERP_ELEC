<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Organization\Application\Contracts\OrganizationApi;
use App\Modules\System\Application\RecordAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class HrAttendanceAdminService
{
    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceActions $actions,
        private readonly AttendanceReports $reports,
        private readonly OrganizationApi $organizationApi,
        private readonly AttendanceEventLogger $eventLogger,
    ) {}

    public function saveBranchGeofence(int $actor, int $branchId, int $expectedVersion, array $input): int
    {
        $this->access->authorize($actor, $branchId, 'geofence_manage');

        $d = Validator::make($input, [
            'location_name' => 'nullable|string|max:200',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'radius_meters' => 'required|integer|min:10|max:10000',
            'max_accuracy_meters' => 'required|numeric|min:1|max:500',
            'default_shift_id' => 'nullable|integer|min:1',
            'block_mock_location' => 'required|boolean',
            'block_compromised_device' => 'required|boolean',
            'active' => 'required|boolean',
        ])->validate();

        return DB::transaction(function () use ($actor, $branchId, $expectedVersion, $d) {
            $this->actions->lock();

            if (! empty($d['default_shift_id'])) {
                $shift = DB::table('attendance_shifts')
                    ->where('id', (int) $d['default_shift_id'])
                    ->where('branch_id', $branchId)
                    ->first();
                abort_unless($shift, 422, 'الوردية الافتراضية يجب أن تنتمي إلى نفس الفرع.');
            }

            $existing = DB::table('attendance_branch_geofences')->where('branch_id', $branchId)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->version === $expectedVersion, 409, 'تغيّرت إعدادات النطاق الجغرافي؛ أعد التحميل.');
            }

            $values = [
                'branch_id' => $branchId,
                'location_name' => isset($d['location_name']) && trim((string) $d['location_name']) !== '' ? trim((string) $d['location_name']) : null,
                'latitude' => number_format((float) $d['latitude'], 7, '.', ''),
                'longitude' => number_format((float) $d['longitude'], 7, '.', ''),
                'radius_meters' => (int) $d['radius_meters'],
                'max_accuracy_meters' => number_format((float) $d['max_accuracy_meters'], 2, '.', ''),
                'default_shift_id' => ! empty($d['default_shift_id']) ? (int) $d['default_shift_id'] : null,
                'block_mock_location' => (bool) $d['block_mock_location'],
                'block_compromised_device' => (bool) $d['block_compromised_device'],
                'active' => (bool) $d['active'],
                'version' => $existing ? ((int) $existing->version + 1) : 1,
                'updated_by' => $actor,
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('attendance_branch_geofences')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = DB::table('attendance_branch_geofences')->insertGetId($values + ['created_at' => now()]);
            }

            app(RecordAudit::class)->execute(
                $actor,
                'attendance_geofence',
                $id,
                $existing ? 'geofence.updated' : 'geofence.created',
                $existing ? (array) $existing : null,
                $values,
                'succeeded',
                'Attendance'
            );

            return $id;
        }, 3);
    }

    public function assignEmployeeBranch(
        int $actor,
        int $employeeId,
        int $branchId,
        bool $active,
        ?int $defaultShiftId = null,
        ?string $notes = null,
    ): int {
        $identity = $this->organizationApi->employeeIdentity($actor, $employeeId);
        $this->access->authorize($actor, (int) $identity['branch_id'], 'branch_assign');
        $this->access->authorize($actor, $branchId, 'branch_assign');

        if ($notes !== null) {
            Validator::make(['notes' => $notes], ['notes' => 'nullable|string|max:500'])->validate();
        }

        return DB::transaction(function () use ($actor, $employeeId, $branchId, $active, $defaultShiftId, $notes) {
            $this->actions->lock();

            if ($defaultShiftId !== null) {
                $shift = DB::table('attendance_shifts')
                    ->where('id', $defaultShiftId)
                    ->where('branch_id', $branchId)
                    ->first();
                abort_unless($shift, 422, 'الوردية الافتراضية لا تتبع الفرع المحدد.');
            }

            $existing = DB::table('attendance_employee_branches')
                ->where('employee_id', $employeeId)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->first();

            $values = [
                'employee_id' => $employeeId,
                'branch_id' => $branchId,
                'default_shift_id' => $defaultShiftId,
                'active' => $active,
                'assigned_by' => $actor,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'version' => $existing ? ((int) $existing->version + 1) : 1,
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('attendance_employee_branches')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = DB::table('attendance_employee_branches')->insertGetId($values + ['created_at' => now()]);
            }

            app(RecordAudit::class)->execute(
                $actor,
                'attendance_employee_branch',
                $id,
                'employee_branch.assigned',
                $existing ? (array) $existing : null,
                $values,
                'succeeded',
                'Attendance'
            );

            return $id;
        }, 3);
    }

    public function removeEmployeeBranch(int $actor, int $assignmentId): void
    {
        $existing = DB::table('attendance_employee_branches')->find($assignmentId);
        abort_unless($existing, 404);

        $identity = $this->organizationApi->employeeIdentity($actor, (int) $existing->employee_id);
        $this->access->authorize($actor, (int) $identity['branch_id'], 'branch_assign');
        $this->access->authorize($actor, (int) $existing->branch_id, 'branch_assign');

        DB::transaction(function () use ($actor, $assignmentId): void {
            $this->actions->lock();
            $locked = DB::table('attendance_employee_branches')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_unless($locked, 404);

            DB::table('attendance_employee_branches')->where('id', $assignmentId)->delete();

            app(RecordAudit::class)->execute(
                $actor,
                'attendance_employee_branch',
                $assignmentId,
                'employee_branch.removed',
                (array) $locked,
                [
                    'removed' => true,
                    'employee_id' => (int) $locked->employee_id,
                    'branch_id' => (int) $locked->branch_id,
                ],
                'succeeded',
                'Attendance'
            );
        }, 3);
    }

    public function reviewSuspiciousEvent(int $actor, int $eventLogId, string $resolution, string $notes): int
    {
        $d = Validator::make(
            ['resolution' => $resolution, 'notes' => $notes],
            ['resolution' => 'required|in:acknowledged,escalated,false_positive', 'notes' => 'required|string|min:5|max:2000']
        )->validate();

        return DB::transaction(function () use ($actor, $eventLogId, $d) {
            $this->actions->lock();
            $event = DB::table('attendance_event_logs')->where('id', $eventLogId)->first();
            abort_unless($event, 404);
            $branchId = (int) ($event->branch_id ?? 0);
            if ($branchId < 1 && $event->employee_id) {
                $branchId = (int) $this->organizationApi->employeeIdentity($actor, (int) $event->employee_id)['branch_id'];
            }
            $this->access->authorize($actor, $branchId, 'security_review');

            abort_if(DB::table('attendance_suspicious_reviews')->where('event_log_id', $eventLogId)->exists(), 409, 'تمت مراجعة هذه المحاولة مسبقًا.');

            $id = DB::table('attendance_suspicious_reviews')->insertGetId([
                'event_log_id' => $eventLogId,
                'reviewed_by' => $actor,
                'resolution' => $d['resolution'],
                'notes' => trim($d['notes']),
                'reviewed_at' => now(),
            ]);

            app(RecordAudit::class)->execute(
                $actor,
                'attendance_suspicious_review',
                $id,
                'security_event.reviewed',
                null,
                ['event_log_id' => $eventLogId, 'resolution' => $d['resolution'], 'notes' => trim($d['notes'])],
                'succeeded',
                'Attendance'
            );

            return $id;
        }, 3);
    }

    public function revokeDevice(int $actor, int $deviceId, string $reason): void
    {
        $d = Validator::make(['reason' => $reason], ['reason' => 'required|string|min:3|max:500'])->validate();

        $device = DB::table('attendance_employee_devices')->find($deviceId);
        abort_unless($device, 404);
        $identity = $this->organizationApi->employeeIdentity($actor, (int) $device->employee_id);
        $this->access->authorize($actor, (int) $identity['branch_id'], 'security_review');

        DB::transaction(function () use ($actor, $deviceId, $d) {
            $this->actions->lock();
            $locked = DB::table('attendance_employee_devices')->where('id', $deviceId)->lockForUpdate()->first();
            abort_unless($locked, 404);
            abort_if($locked->status === 'revoked', 409, 'الجهاز ملغى بالفعل.');

            DB::table('attendance_employee_devices')->where('id', $deviceId)->update([
                'status' => 'revoked',
                'revoked_by' => $actor,
                'revoked_at' => now(),
                'revoke_reason' => trim($d['reason']),
                'version' => ((int) $locked->version) + 1,
            ]);

            DB::table('attendance_mobile_tokens')
                ->where('device_id', $deviceId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            app(RecordAudit::class)->execute(
                $actor,
                'attendance_employee_device',
                $deviceId,
                'mobile.device_revoked_hr',
                ['status' => $locked->status],
                ['status' => 'revoked', 'reason' => trim($d['reason'])],
                'succeeded',
                'Attendance'
            );
        }, 3);

        $this->eventLogger->log([
            'employee_id' => (int) $device->employee_id,
            'user_id' => $actor,
            'branch_id' => (int) $identity['branch_id'],
            'device_id' => $deviceId,
            'event_type' => 'device.revoked_hr',
            'status' => 'succeeded',
            'payload' => ['reason' => trim($d['reason'])],
        ]);
    }

    public function dailyOverview(int $actor, array $filters = []): array
    {
        $authorizedBranches = $this->access->branches($actor, 'view');
        abort_unless($authorizedBranches !== [], 403);
        $allowedIds = array_column($authorizedBranches, 'id');

        $d = Validator::make($filters, [
            'branch_id' => 'nullable|integer|min:1',
            'date' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:all,present,late,absent,missing_checkout,leave,not_started',
            'search' => 'nullable|string|max:200',
        ])->validate();

        $targetBranchIds = ! empty($d['branch_id'])
            ? (in_array((int) $d['branch_id'], $allowedIds, true) ? [(int) $d['branch_id']] : abort(403))
            : $allowedIds;

        $date = $d['date'] ?? now('Africa/Cairo')->toDateString();
        $statusFilter = $d['status'] ?? 'all';
        $search = trim((string) ($d['search'] ?? ''));

        $employees = $this->organizationApi->employeesByBranches($actor, $targetBranchIds, $search, true);
        $branchMap = array_column($authorizedBranches, 'name', 'id');

        $employeeIds = array_column($employees, 'id');
        $schedules = $employeeIds === []
            ? collect()
            : DB::table('attendance_schedules')
                ->whereIn('employee_id', $employeeIds)
                ->where('work_date', $date)
                ->get()
                ->keyBy('employee_id');

        $scheduleIds = $schedules->pluck('id')->all();
        $punchesBySchedule = $scheduleIds === []
            ? collect()
            : DB::table('attendance_punches as p')
                ->leftJoin('attendance_punch_metadata as pm', 'pm.punch_id', '=', 'p.id')
                ->whereIn('p.schedule_id', $scheduleIds)
                ->orderBy('p.occurred_at')
                ->get(['p.id', 'p.schedule_id', 'p.kind', 'p.branch_id', 'p.occurred_at', 'pm.distance_meters', 'pm.source', 'pm.suspicious'])
                ->groupBy('schedule_id');

        $counts = [
            'total_employees' => count($employees),
            'present' => 0,
            'late' => 0,
            'absent' => 0,
            'missing_checkout' => 0,
            'leave' => 0,
            'not_started' => 0,
        ];

        $allBranchNames = collect($this->organizationApi->companyBranches())->pluck('name', 'id')->all();
        $rows = [];
        $todayCairo = now('Africa/Cairo')->toDateString();

        foreach ($employees as $emp) {
            $s = $schedules->get((int) $emp['id']);
            if (! $s) {
                $status = $date < $todayCairo ? 'absent' : 'not_started';
                $counts[$status]++;
                $row = [
                    'employee_id' => (int) $emp['id'],
                    'employee_code' => $emp['code'],
                    'employee_name' => $emp['name'],
                    'job_title' => $emp['job_title'] ?? null,
                    'branch_id' => (int) $emp['branch_id'],
                    'branch_name' => $branchMap[$emp['branch_id']] ?? '',
                    'schedule_id' => null,
                    'shift_name' => null,
                    'work_date' => $date,
                    'check_in' => null,
                    'check_out' => null,
                    'check_in_branch' => null,
                    'worked_minutes' => 0,
                    'late_minutes' => 0,
                    'status' => $status,
                    'suspicious' => false,
                    'distance_meters' => null,
                ];
            } else {
                $day = $this->reports->day($s);
                $shift = json_decode((string) $s->shift_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $punches = $punchesBySchedule->get($s->id, collect());
                $inPunch = $punches->firstWhere('kind', 'in');
                $suspicious = $punches->contains(fn ($p) => (bool) ($p->suspicious ?? false));

                $status = match (true) {
                    $day['leave'] => 'leave',
                    $day['absent'] => 'absent',
                    $day['missing_punch'] => 'missing_checkout',
                    $day['check_in'] && $day['late_minutes'] > 0 => 'late',
                    (bool) $day['check_in'] => 'present',
                    $date < $todayCairo => 'absent',
                    default => 'not_started',
                };

                if ($status === 'late') {
                    $counts['present']++;
                    $counts['late']++;
                } elseif (isset($counts[$status])) {
                    $counts[$status]++;
                }

                $row = [
                    'employee_id' => (int) $emp['id'],
                    'employee_code' => $emp['code'],
                    'employee_name' => $emp['name'],
                    'job_title' => $emp['job_title'] ?? null,
                    'branch_id' => (int) $emp['branch_id'],
                    'branch_name' => $branchMap[$emp['branch_id']] ?? '',
                    'schedule_id' => (int) $s->id,
                    'shift_name' => $shift['name'] ?? '',
                    'work_date' => $date,
                    'check_in' => $day['check_in'],
                    'check_out' => $day['check_out'],
                    'check_in_branch' => $inPunch ? ($allBranchNames[$inPunch->branch_id] ?? null) : null,
                    'worked_minutes' => $day['worked_minutes'],
                    'late_minutes' => $day['late_minutes'],
                    'status' => $status,
                    'suspicious' => $suspicious,
                    'distance_meters' => $inPunch && $inPunch->distance_meters !== null ? (float) $inPunch->distance_meters : null,
                ];
            }

            if ($statusFilter === 'all' || $row['status'] === $statusFilter || ($statusFilter === 'present' && $row['status'] === 'late')) {
                $rows[] = $row;
            }
        }

        $suspiciousCount = DB::table('attendance_event_logs as el')
            ->leftJoin('attendance_suspicious_reviews as sr', 'sr.event_log_id', '=', 'el.id')
            ->whereIn('el.branch_id', $targetBranchIds)
            ->where('el.suspicious', true)
            ->whereNull('sr.id')
            ->count();

        return [
            'date' => $date,
            'counts' => $counts + ['pending_suspicious' => $suspiciousCount],
            'rows' => $rows,
        ];
    }

    public function dailyCsv(int $actor, array $filters = []): array
    {
        $authorizedExport = array_column($this->access->branches($actor, 'export'), 'id');
        if (! empty($filters['branch_id'])) {
            abort_unless(in_array((int) $filters['branch_id'], $authorizedExport, true), 403);
        } else {
            abort_unless($authorizedExport !== [], 403);
        }

        $overview = $this->dailyOverview($actor, $filters);
        $overview['rows'] = array_values(array_filter(
            $overview['rows'],
            fn (array $row) => in_array((int) $row['branch_id'], $authorizedExport, true)
        ));

        return $overview;
    }
}
