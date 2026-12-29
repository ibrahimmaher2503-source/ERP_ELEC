<?php

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\AttendanceAccess;
use App\Modules\Attendance\Application\AttendanceActions;
use App\Modules\Attendance\Application\AttendanceImport;
use App\Modules\Attendance\Application\HrAttendanceAdminService;
use App\Modules\Organization\Application\Contracts\OrganizationApi;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

final class AttendancePage extends Component
{
    use WithFileUploads;

    #[Url]
    public string $tab = 'overview';

    #[Url]
    public string $branch = '';

    #[Url]
    public string $employee = '';

    public string $employeeSearch = '';

    #[Url]
    public string $month = '';

    #[Url]
    public string $geofenceBranch = '';

    public string $overviewDate = '';

    public string $overviewBranch = '';

    public string $overviewStatus = 'all';

    public string $overviewSearch = '';

    public array $shift = ['branch_id' => '', 'code' => '', 'name' => '', 'start_time' => '', 'end_time' => '', 'break_minutes' => '', 'grace_minutes' => ''];

    public array $schedule = ['shift_id' => '', 'date' => ''];

    public array $punch = ['time' => '', 'kind' => ''];

    public array $adjustment = ['schedule_id' => '', 'kind' => '', 'check_in' => '', 'check_out' => '', 'break_minutes' => '', 'minutes' => '', 'reason' => ''];

    public string $reviewReason = '';

    public array $pendingReviewReason = [];

    public string $lockReason = '';

    public $file;

    public array $geofenceForm = [
        'branch_id' => '',
        'location_name' => '',
        'latitude' => '',
        'longitude' => '',
        'radius_meters' => '150',
        'max_accuracy_meters' => '30',
        'default_shift_id' => '',
        'block_mock_location' => true,
        'block_compromised_device' => true,
        'active' => true,
    ];

    #[Locked]
    public int $geofenceVersion = 0;

    public array $assignForm = [
        'employee_id' => '',
        'branch_id' => '',
        'default_shift_id' => '',
        'active' => true,
        'notes' => '',
    ];

    public array $eventReviewResolution = [];

    public array $eventReviewNotes = [];

    public array $deviceRevokeReason = [];

    #[Locked]
    public ?int $shiftId = null;

    #[Locked]
    public int $shiftVersion = 0;

    public function updatedBranch(): void
    {
        $this->reset('employee', 'shiftId', 'shiftVersion', 'shift');
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['overview', 'timesheet', 'geofencing', 'security'], true) ? $tab : 'overview';
        $this->resetValidation();
    }

    public function inspectEmployee(int $employeeId, int $branchId): void
    {
        $this->branch = (string) $branchId;
        $this->employee = (string) $employeeId;
        $this->tab = 'timesheet';
    }

    public function editShift(int $id): void
    {
        $s = DB::table('attendance_shifts')->find($id);
        abort_unless($s, 404);
        app(AttendanceAccess::class)->authorize(auth()->id(), (int) $s->branch_id, 'shift_manage');
        $this->shiftId = $id;
        $this->shiftVersion = (int) $s->version;
        $this->branch = (string) $s->branch_id;
        $this->shift = array_intersect_key((array) $s, $this->shift);
        $this->shift['start_time'] = substr($s->start_time, 0, 5);
        $this->shift['end_time'] = substr($s->end_time, 0, 5);
        $this->tab = 'timesheet';
    }

    public function mount(): void
    {
        if (Validator::make(['month' => $this->month], ['month' => 'required|date_format:Y-m'])->fails()) {
            $this->month = now('Africa/Cairo')->format('Y-m');
        }
        if (Validator::make(['date' => $this->overviewDate], ['date' => 'required|date_format:Y-m-d'])->fails()) {
            $this->overviewDate = now('Africa/Cairo')->toDateString();
        }
        if ($this->employee !== '' && ! request()->has('tab')) {
            $this->tab = 'timesheet';
        }
        if (! in_array($this->tab, ['overview', 'timesheet', 'geofencing', 'security'], true)) {
            $this->tab = 'overview';
        }
        if ($this->tab === 'geofencing' && ctype_digit($this->geofenceBranch) && (int) $this->geofenceBranch > 0) {
            $this->editGeofence((int) $this->geofenceBranch);
        }
    }

    private function localTime(?string $time): string
    {
        $time = (string) ($time ?? '');
        Validator::make(compact('time'), ['time' => 'required|date_format:Y-m-d\TH:i'])->validate();
        $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $time, 'Africa/Cairo');
        abort_unless($date->format('Y-m-d\TH:i') === $time, 422, 'الوقت المحلي غير موجود.');

        return $date->toIso8601String();
    }

    public function saveShift(): void
    {
        $d = $this->shift;
        $d['branch_id'] = (int) $this->branch;
        app(AttendanceActions::class)->saveShift(auth()->id(), $this->shiftId, $this->shiftVersion, $d);
        $this->reset('shift', 'shiftId', 'shiftVersion');
        session()->flash('status', 'تم حفظ الوردية.');
    }

    public function saveSchedule(): void
    {
        app(AttendanceActions::class)->schedule(auth()->id(), (int) $this->employee, (int) $this->schedule['shift_id'], $this->schedule['date'], (string) Str::uuid());
        session()->flash('status', 'تمت جدولة الوردية.');
    }

    public function recordPunch(): void
    {
        app(AttendanceActions::class)->punch(auth()->id(), (int) $this->employee, $this->localTime($this->punch['time']), $this->punch['kind'], (string) Str::uuid());
        $this->reset('punch');
        session()->flash('status', 'تم تسجيل واقعة الحضور.');
    }

    public function requestAdjustment(): void
    {
        $d = ['reason' => $this->adjustment['reason']];
        if ($this->adjustment['kind'] === 'correction') {
            $d += ['check_in' => $this->localTime($this->adjustment['check_in']), 'check_out' => $this->localTime($this->adjustment['check_out']), 'break_minutes' => $this->adjustment['break_minutes']];
        } elseif ($this->adjustment['kind'] === 'overtime') {
            $d['minutes'] = $this->adjustment['minutes'];
        }
        app(AttendanceActions::class)->requestAdjustment(auth()->id(), (int) $this->adjustment['schedule_id'], $this->adjustment['kind'], $d, (string) Str::uuid());
        $this->reset('adjustment');
        session()->flash('status', 'تم إرسال الطلب للمراجعة المستقلة.');
    }

    public function decide(int $id, int $version, bool $approved): void
    {
        $reason = trim((string) ($this->pendingReviewReason[$id] ?? '')) !== ''
            ? (string) $this->pendingReviewReason[$id]
            : $this->reviewReason;

        app(AttendanceActions::class)->approveAdjustment(auth()->id(), $id, $version, $approved, $reason);
        unset($this->pendingReviewReason[$id]);
        session()->flash('status', 'تم حفظ قرار المراجعة.');
    }

    public function lockSheet(): void
    {
        app(AttendanceActions::class)->lockTimesheet(auth()->id(), (int) $this->employee, $this->month, $this->lockReason);
        session()->flash('status', 'تم إقفال كشف الشهر والاحتفاظ ببصمته.');
    }

    public function import(): void
    {
        $this->validate([
            'file' => ['required', 'file', 'max:2048', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel'],
        ]);
        try {
            $result = app(AttendanceImport::class)->import(auth()->id(), $this->file);
        } finally {
            if ($this->file instanceof TemporaryUploadedFile) {
                $this->file->delete();
            }
            $this->reset('file');
        }
        session()->flash('status', 'تم استيراد '.count($result['punch_ids']).' واقعة؛ التكرارات تحتفظ بالسجل الأصلي.');
    }

    public function editGeofence(int $branchId): void
    {
        app(AttendanceAccess::class)->authorize(auth()->id(), $branchId, 'geofence_manage');
        $this->geofenceBranch = (string) $branchId;
        $existing = DB::table('attendance_branch_geofences')->where('branch_id', $branchId)->first();
        if ($existing) {
            $this->geofenceVersion = (int) $existing->version;
            $this->geofenceForm = [
                'branch_id' => (string) $existing->branch_id,
                'location_name' => (string) ($existing->location_name ?? ''),
                'latitude' => (string) $existing->latitude,
                'longitude' => (string) $existing->longitude,
                'radius_meters' => (string) $existing->radius_meters,
                'max_accuracy_meters' => (string) $existing->max_accuracy_meters,
                'default_shift_id' => $existing->default_shift_id ? (string) $existing->default_shift_id : '',
                'block_mock_location' => (bool) $existing->block_mock_location,
                'block_compromised_device' => (bool) $existing->block_compromised_device,
                'active' => (bool) $existing->active,
            ];
        } else {
            $this->geofenceVersion = 0;
            $this->geofenceForm = [
                'branch_id' => (string) $branchId,
                'location_name' => '',
                'latitude' => '30.0444200',
                'longitude' => '31.2357100',
                'radius_meters' => (string) config('attendance.default_radius_meters', 150),
                'max_accuracy_meters' => (string) config('attendance.default_max_accuracy_meters', 30),
                'default_shift_id' => '',
                'block_mock_location' => true,
                'block_compromised_device' => true,
                'active' => true,
            ];
        }
        $this->resetValidation();
        $this->tab = 'geofencing';
        $this->dispatch('geofence-editor-opened', branchId: $branchId);
    }

    public function closeGeofenceEditor(): void
    {
        $this->geofenceBranch = '';
        $this->geofenceVersion = 0;
        $this->geofenceForm = [
            'branch_id' => '',
            'location_name' => '',
            'latitude' => '',
            'longitude' => '',
            'radius_meters' => '150',
            'max_accuracy_meters' => '30',
            'default_shift_id' => '',
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
        ];
        $this->resetValidation();
    }

    public function saveGeofence(): void
    {
        $branchId = (int) ($this->geofenceForm['branch_id'] ?? 0);
        abort_unless($branchId > 0, 422, 'اختر الفرع أولًا.');
        app(HrAttendanceAdminService::class)->saveBranchGeofence(
            auth()->id(),
            $branchId,
            $this->geofenceVersion,
            [
                'location_name' => $this->geofenceForm['location_name'] ?? null,
                'latitude' => $this->geofenceForm['latitude'] ?? '',
                'longitude' => $this->geofenceForm['longitude'] ?? '',
                'radius_meters' => $this->geofenceForm['radius_meters'] ?? 150,
                'max_accuracy_meters' => $this->geofenceForm['max_accuracy_meters'] ?? 30,
                'default_shift_id' => ! empty($this->geofenceForm['default_shift_id']) ? (int) $this->geofenceForm['default_shift_id'] : null,
                'block_mock_location' => (bool) ($this->geofenceForm['block_mock_location'] ?? true),
                'block_compromised_device' => (bool) ($this->geofenceForm['block_compromised_device'] ?? true),
                'active' => (bool) ($this->geofenceForm['active'] ?? true),
            ]
        );

        $this->geofenceVersion = (int) DB::table('attendance_branch_geofences')->where('branch_id', $branchId)->value('version');
        session()->flash('status', 'تم حفظ إعدادات النطاق الجغرافي للفرع.');
    }

    public function saveBranchAssignment(): void
    {
        app(HrAttendanceAdminService::class)->assignEmployeeBranch(
            auth()->id(),
            (int) ($this->assignForm['employee_id'] ?? 0),
            (int) ($this->assignForm['branch_id'] ?? 0),
            (bool) ($this->assignForm['active'] ?? true),
            ! empty($this->assignForm['default_shift_id']) ? (int) $this->assignForm['default_shift_id'] : null,
            $this->assignForm['notes'] ?? null
        );
        $this->assignForm = ['employee_id' => '', 'branch_id' => '', 'default_shift_id' => '', 'active' => true, 'notes' => ''];
        session()->flash('status', 'تم حفظ إسناد فرع الحضور للموظف.');
    }

    public function toggleAssignment(int $id, bool $active): void
    {
        $row = DB::table('attendance_employee_branches')->find($id);
        abort_unless($row, 404);
        app(HrAttendanceAdminService::class)->assignEmployeeBranch(
            auth()->id(),
            (int) $row->employee_id,
            (int) $row->branch_id,
            $active,
            $row->default_shift_id ? (int) $row->default_shift_id : null,
            $row->notes
        );
        session()->flash('status', $active ? 'تم تفعيل صلاحية الفرع للموظف.' : 'تم تعطيل صلاحية الفرع للموظف.');
    }

    public function removeAssignment(int $id): void
    {
        app(HrAttendanceAdminService::class)->removeEmployeeBranch(auth()->id(), $id);
        session()->flash('status', 'تمت إزالة إسناد الفرع للموظف.');
    }

    public function reviewSuspiciousEvent(int $eventId): void
    {
        $resolution = $this->eventReviewResolution[$eventId] ?? 'acknowledged';
        $notes = (string) ($this->eventReviewNotes[$eventId] ?? '');
        app(HrAttendanceAdminService::class)->reviewSuspiciousEvent(auth()->id(), $eventId, $resolution, $notes);
        unset($this->eventReviewResolution[$eventId], $this->eventReviewNotes[$eventId]);
        session()->flash('status', 'تم توثيق مراجعة المحاولة الأمنية.');
    }

    public function revokeMobileDevice(int $deviceId): void
    {
        $reason = trim((string) ($this->deviceRevokeReason[$deviceId] ?? '')) ?: 'إلغاء اعتماد الجهاز من لوحة الموارد البشرية.';
        app(HrAttendanceAdminService::class)->revokeDevice(auth()->id(), $deviceId, $reason);
        unset($this->deviceRevokeReason[$deviceId]);
        session()->flash('status', 'تم إلغاء اعتماد الجهاز وإنهاء جلساته.');
    }

    public function render()
    {
        $access = app(AttendanceAccess::class);
        $orgApi = app(OrganizationApi::class);
        $branches = $access->branches(auth()->id());
        abort_unless($branches, 403);
        $branchIds = array_column($branches, 'id');

        $allowed = in_array((int) $this->branch, $branchIds, true);
        $employees = $allowed ? $orgApi->employeesByBranches(auth()->id(), [(int) $this->branch], mb_substr($this->employeeSearch, 0, 200), false) : [];
        $sheet = null;
        if ($this->employee !== '') {
            $month = Validator::make(['month' => $this->month], ['month' => 'required|date_format:Y-m']);
            if ($month->fails()) {
                $this->addError('month', $month->errors()->first('month'));
            } else {
                $this->resetValidation('month');
                $sheet = app(AttendanceActions::class)->timesheet(auth()->id(), (int) $this->employee, $this->month);
            }
        }
        if ($allowed && $sheet && ! collect($employees)->contains('id', (int) $this->employee)) {
            $selected = $orgApi->employeeIdentity(auth()->id(), (int) $this->employee);
            if ((int) $selected['branch_id'] === (int) $this->branch) {
                $employees[] = $selected;
            }
        }

        $shifts = DB::table('attendance_shifts')
            ->whereIn('branch_id', $branchIds)
            ->when($allowed, fn ($q) => $q->where('branch_id', (int) $this->branch))
            ->orderBy('code')
            ->limit(100)
            ->get();

        $scheduleIds = $sheet ? array_column($sheet['days'], 'schedule_id') : [];
        $requests = DB::table('attendance_adjustments')->whereIn('schedule_id', $scheduleIds)->orderByDesc('id')->limit(100)->get();

        $permissions = [];
        foreach (['shift_manage', 'schedule_manage', 'punch_manage', 'adjustment_request', 'adjustment_approve', 'timesheet_lock', 'export'] as $p) {
            $permissions[$p] = in_array((int) $this->branch, array_column($access->branches(auth()->id(), $p), 'id'), true);
        }

        $globalPermissions = [];
        foreach (['export', 'geofence_manage', 'branch_assign', 'adjustment_approve', 'security_review'] as $p) {
            $globalPermissions[$p] = array_column($access->branches(auth()->id(), $p), 'id');
        }

        $overview = null;
        if ($this->tab === 'overview') {
            $overview = app(HrAttendanceAdminService::class)->dailyOverview(auth()->id(), [
                'branch_id' => $this->overviewBranch !== '' ? (int) $this->overviewBranch : null,
                'date' => $this->overviewDate,
                'status' => $this->overviewStatus,
                'search' => $this->overviewSearch,
            ]);
        }

        $geofenceRows = collect();
        $branchAssignments = collect();
        $assignableEmployees = [];
        $geofenceShifts = collect();

        if ($this->tab === 'geofencing') {
            $geofenceBranchIds = $globalPermissions['geofence_manage'] !== [] ? $globalPermissions['geofence_manage'] : $branchIds;
            $geofences = DB::table('attendance_branch_geofences')->whereIn('branch_id', $geofenceBranchIds)->get()->keyBy('branch_id');
            $allShifts = DB::table('attendance_shifts')->whereIn('branch_id', $branchIds)->orderBy('name')->get();
            $shiftNames = $allShifts->pluck('name', 'id');

            $geofenceRows = collect($branches)
                ->filter(fn ($b) => in_array((int) $b['id'], $geofenceBranchIds, true))
                ->map(function ($b) use ($geofences, $shiftNames) {
                    $fence = $geofences->get((int) $b['id']);

                    return [
                        'branch_id' => (int) $b['id'],
                        'branch_code' => $b['code'],
                        'branch_name' => $b['name'],
                        'branch_active' => $b['active'],
                        'geofence' => $fence,
                        'default_shift_name' => $fence?->default_shift_id ? ($shiftNames[$fence->default_shift_id] ?? null) : null,
                    ];
                })->values();

            $selectedFenceBranch = (int) ($this->geofenceForm['branch_id'] ?? 0);
            $geofenceShifts = $selectedFenceBranch > 0
                ? $allShifts->where('branch_id', $selectedFenceBranch)->values()
                : collect();

            $assignBranches = $globalPermissions['branch_assign'] ?: $branchIds;
            $assignableEmployees = $orgApi->employeesByBranches(auth()->id(), $assignBranches, '', true);
            $empMap = collect($orgApi->employeesByBranches(auth()->id(), $branchIds, '', false))->keyBy('id');
            $branchNameMap = array_column($branches, 'name', 'id');

            $branchAssignments = DB::table('attendance_employee_branches')
                ->whereIn('branch_id', $branchIds)
                ->orderByDesc('id')
                ->limit(200)
                ->get()
                ->map(function ($a) use ($empMap, $branchNameMap, $shiftNames) {
                    $emp = $empMap->get((int) $a->employee_id);

                    return [
                        'id' => (int) $a->id,
                        'employee_id' => (int) $a->employee_id,
                        'employee_code' => $emp['code'] ?? '#'.$a->employee_id,
                        'employee_name' => $emp['name'] ?? 'موظف #'.$a->employee_id,
                        'primary_branch_name' => $emp ? ($branchNameMap[$emp['branch_id']] ?? '') : '',
                        'branch_id' => (int) $a->branch_id,
                        'branch_name' => $branchNameMap[$a->branch_id] ?? '',
                        'default_shift_name' => $a->default_shift_id ? ($shiftNames[$a->default_shift_id] ?? null) : null,
                        'active' => (bool) $a->active,
                        'notes' => $a->notes,
                    ];
                });
        }

        $pendingAdjustments = collect();
        $suspiciousEvents = collect();
        $mobileDevices = collect();
        $actorNames = [];

        if ($this->tab === 'security') {
            $allEmployeesMap = collect($orgApi->employeesByBranches(auth()->id(), $branchIds, '', false))->keyBy('id');
            $branchNameMap = array_column($branches, 'name', 'id');

            $approveBranches = $globalPermissions['adjustment_approve'] ?: $branchIds;
            $pendingAdjustments = DB::table('attendance_adjustments as a')
                ->join('attendance_schedules as s', 's.id', '=', 'a.schedule_id')
                ->whereIn('s.branch_id', $approveBranches)
                ->where('a.status', 'pending')
                ->orderByDesc('a.id')
                ->limit(100)
                ->get(['a.*', 's.employee_id', 's.branch_id', 's.work_date'])
                ->map(function ($row) use ($allEmployeesMap, $branchNameMap) {
                    $emp = $allEmployeesMap->get((int) $row->employee_id);
                    $data = json_decode((string) $row->data, true, 512, JSON_THROW_ON_ERROR);

                    return [
                        'id' => (int) $row->id,
                        'version' => (int) $row->version,
                        'kind' => $row->kind,
                        'work_date' => $row->work_date,
                        'branch_id' => (int) $row->branch_id,
                        'branch_name' => $branchNameMap[$row->branch_id] ?? '',
                        'employee_id' => (int) $row->employee_id,
                        'employee_name' => $emp['name'] ?? 'موظف #'.$row->employee_id,
                        'employee_code' => $emp['code'] ?? '',
                        'created_by' => (int) $row->created_by,
                        'data' => $data,
                    ];
                });

            $reviewBranches = $globalPermissions['security_review'] ?: $branchIds;
            $suspiciousEvents = DB::table('attendance_event_logs as el')
                ->leftJoin('attendance_suspicious_reviews as sr', 'sr.event_log_id', '=', 'el.id')
                ->whereIn('el.branch_id', $reviewBranches)
                ->where(fn ($q) => $q->where('el.suspicious', true)->orWhereIn('el.status', ['rejected', 'flagged']))
                ->orderByDesc('el.id')
                ->limit(100)
                ->get(['el.*', 'sr.id as review_id', 'sr.resolution', 'sr.notes as review_notes', 'sr.reviewed_by', 'sr.reviewed_at']);

            $employeeIdsInScope = $allEmployeesMap->keys()->all();
            $mobileDevices = $employeeIdsInScope === []
                ? collect()
                : DB::table('attendance_employee_devices')
                    ->whereIn('employee_id', $employeeIdsInScope)
                    ->orderByDesc('last_seen_at')
                    ->limit(150)
                    ->get()
                    ->map(function ($d) use ($allEmployeesMap, $branchNameMap) {
                        $emp = $allEmployeesMap->get((int) $d->employee_id);

                        return [
                            'id' => (int) $d->id,
                            'employee_id' => (int) $d->employee_id,
                            'employee_name' => $emp['name'] ?? 'موظف #'.$d->employee_id,
                            'employee_code' => $emp['code'] ?? '',
                            'branch_id' => $emp['branch_id'] ?? 0,
                            'branch_name' => $emp ? ($branchNameMap[$emp['branch_id']] ?? '') : '',
                            'device_name' => $d->device_name,
                            'device_uid' => $d->device_uid,
                            'platform' => $d->platform,
                            'os_version' => $d->os_version,
                            'attestation_provider' => $d->attestation_provider,
                            'attestation_status' => $d->attestation_status,
                            'is_trusted' => (bool) $d->is_trusted,
                            'status' => $d->status,
                            'last_seen_at' => $d->last_seen_at,
                            'revoke_reason' => $d->revoke_reason,
                        ];
                    });

            $userIdsToResolve = array_merge(
                $pendingAdjustments->pluck('created_by')->all(),
                $suspiciousEvents->pluck('reviewed_by')->filter()->all()
            );
            $actorNames = $orgApi->userDisplayNames(auth()->id(), $userIdsToResolve);
        }

        return view('attendance.index', compact(
            'branches',
            'employees',
            'shifts',
            'sheet',
            'requests',
            'permissions',
            'globalPermissions',
            'overview',
            'geofenceRows',
            'geofenceShifts',
            'branchAssignments',
            'assignableEmployees',
            'pendingAdjustments',
            'suspiciousEvents',
            'mobileDevices',
            'actorNames'
        ));
    }
}
