<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Organization\Application\Contracts\OrganizationApi;
use App\Modules\System\Application\RecordAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class MobileAttendanceService
{
    public function __construct(
        private readonly GeofenceCalculator $geofenceCalculator,
        private readonly AttendanceEventLogger $eventLogger,
        private readonly AttendanceReports $reports,
        private readonly AttendanceActions $actions,
        private readonly OrganizationApi $organizationApi,
    ) {}

    /** @return list<array<string,mixed>> */
    public function locations(array $context): array
    {
        return $this->geofenceCalculator->authorizedLocationsForEmployee(
            $context['employee']['id'],
            $context['employee']['branch_id']
        );
    }

    public function today(array $context): array
    {
        $employee = $context['employee'];
        $primaryBranch = $context['primary_branch'];
        $now = CarbonImmutable::now('UTC');
        $cairoToday = $now->setTimezone('Africa/Cairo')->toDateString();
        $locations = $this->locations($context);

        $openSession = $this->findOpenSession((int) $employee['id'], $now);
        $schedule = $openSession['schedule'] ?? $this->findScheduleForToday((int) $employee['id'], $now, $cairoToday);

        $shiftInfo = null;
        $daySummary = null;
        $punchesPayload = [];

        if ($schedule) {
            $shift = json_decode($schedule->shift_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $daySummary = $this->reports->day($schedule);
            $punches = DB::table('attendance_punches as p')
                ->leftJoin('attendance_punch_metadata as pm', 'pm.punch_id', '=', 'p.id')
                ->where('p.schedule_id', $schedule->id)
                ->orderBy('p.occurred_at')
                ->get(['p.*', 'pm.distance_meters', 'pm.accuracy_meters', 'pm.source', 'pm.suspicious']);

            $branchMap = collect($this->organizationApi->companyBranches())->keyBy('id');
            $punchesPayload = $punches->map(fn ($p) => [
                'id' => (int) $p->id,
                'kind' => (string) $p->kind,
                'branch_id' => (int) $p->branch_id,
                'branch_name' => $branchMap->get((int) $p->branch_id)['name'] ?? null,
                'occurred_at' => CarbonImmutable::parse($p->occurred_at)->utc()->toIso8601String(),
                'source' => $p->source ?? 'web_manual',
                'distance_meters' => $p->distance_meters !== null ? (float) $p->distance_meters : null,
                'accuracy_meters' => $p->accuracy_meters !== null ? (float) $p->accuracy_meters : null,
                'suspicious' => (bool) ($p->suspicious ?? false),
            ])->all();

            $shiftInfo = [
                'id' => (int) $schedule->shift_id,
                'schedule_id' => (int) $schedule->id,
                'code' => $shift['code'] ?? null,
                'name' => $shift['name'] ?? 'الوردية المجدولة',
                'work_date' => $schedule->work_date,
                'start_time' => substr((string) ($shift['start_time'] ?? ''), 0, 5),
                'end_time' => substr((string) ($shift['end_time'] ?? ''), 0, 5),
                'scheduled_start' => $daySummary['scheduled_start'],
                'scheduled_end' => $daySummary['scheduled_end'],
                'break_minutes' => (int) ($shift['break_minutes'] ?? 0),
                'grace_minutes' => (int) ($shift['grace_minutes'] ?? 0),
                'materialized' => true,
            ];
        } else {
            $defaultShift = $this->resolveDefaultShift((int) $employee['id'], (int) $employee['branch_id'], null);
            if ($defaultShift) {
                [$start, $end] = $this->shiftWindowForDate($defaultShift, $cairoToday);
                $shiftInfo = [
                    'id' => (int) $defaultShift->id,
                    'schedule_id' => null,
                    'code' => $defaultShift->code,
                    'name' => $defaultShift->name,
                    'work_date' => $cairoToday,
                    'start_time' => substr((string) $defaultShift->start_time, 0, 5),
                    'end_time' => substr((string) $defaultShift->end_time, 0, 5),
                    'scheduled_start' => $start->utc()->toIso8601String(),
                    'scheduled_end' => $end->utc()->toIso8601String(),
                    'break_minutes' => (int) $defaultShift->break_minutes,
                    'grace_minutes' => (int) $defaultShift->grace_minutes,
                    'materialized' => false,
                ];
            }
        }

        $isOpen = $openSession !== null;
        $checkIn = $daySummary['check_in'] ?? null;
        $checkOut = $daySummary['check_out'] ?? null;
        $workedMinutes = $daySummary['worked_minutes'] ?? 0;

        if ($isOpen && $checkIn && ! $checkOut) {
            $workedMinutes = max(0, intdiv($now->timestamp - CarbonImmutable::parse($checkIn)->timestamp, 60));
        }

        $status = match (true) {
            $daySummary && $daySummary['leave'] => 'on_leave',
            $isOpen => 'checked_in',
            $daySummary && $checkIn && $checkOut => 'completed',
            $daySummary && $daySummary['missing_punch'] => 'missing_checkout',
            $daySummary && $daySummary['absent'] => 'absent',
            $shiftInfo !== null => 'not_checked_in',
            default => 'no_shift',
        };

        $canCheckIn = ! $isOpen && ! ($daySummary && $checkIn && $checkOut) && ! ($daySummary && $daySummary['leave']) && $shiftInfo !== null;
        $canCheckOut = $isOpen;

        return [
            'server_time' => $now->toIso8601String(),
            'timezone' => 'Africa/Cairo',
            'today_date' => $cairoToday,
            'employee' => $employee,
            'primary_branch' => $primaryBranch,
            'authorized_locations_count' => count($locations),
            'authorized_locations' => $locations,
            'current_shift' => $shiftInfo,
            'attendance' => [
                'status' => $status,
                'is_checked_in' => $isOpen,
                'can_check_in' => $canCheckIn,
                'can_check_out' => $canCheckOut,
                'check_in_at' => $checkIn,
                'check_out_at' => $checkOut,
                'worked_minutes' => $workedMinutes,
                'late_minutes' => $daySummary['late_minutes'] ?? 0,
                'early_minutes' => $daySummary['early_minutes'] ?? 0,
                'missing_punch' => (bool) ($daySummary['missing_punch'] ?? false),
                'punches' => $punchesPayload,
            ],
        ];
    }

    public function checkIn(array $context, array $input, string $ip, string $userAgent): array
    {
        return $this->performPunch($context, 'in', $input, $ip, $userAgent);
    }

    public function checkOut(array $context, array $input, string $ip, string $userAgent): array
    {
        return $this->performPunch($context, 'out', $input, $ip, $userAgent);
    }

    private function performPunch(array $context, string $kind, array $input, string $ip, string $userAgent): array
    {
        $d = Validator::make($input, [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy_meters' => 'required|numeric|min:0.01|max:5000',
            'idempotency_key' => 'required|uuid',
            'branch_id' => 'nullable|integer|min:1',
            'is_mock_location' => 'nullable|boolean',
            'is_rooted_or_jailbroken' => 'nullable|boolean',
            'attestation_provider' => 'nullable|in:play_integrity,app_attest,unverified',
            'attestation_token' => 'nullable|string|max:4096',
        ])->validate();

        $employee = $context['employee'];
        $user = $context['user'];
        $device = $context['device'];
        $employeeId = (int) $employee['id'];
        $userId = (int) $user['id'];
        $primaryBranchId = (int) $employee['branch_id'];
        $deviceId = (int) $context['device_id'];

        $lat = (float) $d['latitude'];
        $lon = (float) $d['longitude'];
        $accuracy = (float) $d['accuracy_meters'];
        $requestedBranchId = isset($d['branch_id']) ? (int) $d['branch_id'] : null;
        $key = (string) $d['idempotency_key'];
        $requestType = $kind === 'in' ? 'mobile_in' : 'mobile_out';
        $payloadFingerprint = hash('sha256', json_encode([
            $employeeId,
            $kind,
            number_format($lat, 7, '.', ''),
            number_format($lon, 7, '.', ''),
            number_format($accuracy, 2, '.', ''),
            $requestedBranchId,
        ], JSON_THROW_ON_ERROR));

        $eventType = $kind === 'in' ? 'punch.check_in' : 'punch.check_out';

        try {
            $result = DB::transaction(function () use (
                $employee,
                $employeeId,
                $userId,
                $primaryBranchId,
                $deviceId,
                $device,
                $kind,
                $lat,
                $lon,
                $accuracy,
                $requestedBranchId,
                $key,
                $requestType,
                $payloadFingerprint,
                $d,
                $ip
            ) {
                DB::select('select pg_advisory_xact_lock(10401)');
                DB::select('select pg_advisory_xact_lock(151501)');
                DB::select('select pg_advisory_xact_lock(151502, ?)', [$employeeId]);

                // 1. Idempotency replay check first.
                $existingRequest = DB::table('attendance_requests')->where('creation_key', $key)->first();
                if ($existingRequest) {
                    if ((int) $existingRequest->created_by !== $userId || $existingRequest->type !== $requestType || ! hash_equals((string) $existingRequest->payload_hash, $payloadFingerprint)) {
                        throw new MobileApiException(
                            'DUPLICATE_REQUEST_KEY_CONFLICT',
                            'مفتاح الطلب مستخدم مسبقًا لعملية أخرى.',
                            409
                        );
                    }

                    $punch = DB::table('attendance_punches')->find($existingRequest->source_id);
                    $meta = DB::table('attendance_punch_metadata')->where('punch_id', $existingRequest->source_id)->first();
                    $schedule = DB::table('attendance_schedules')->find($punch->schedule_id);
                    $snapshot = json_decode((string) $meta->geofence_snapshot, true, 512, JSON_THROW_ON_ERROR);

                    return [
                        'idempotent_replay' => true,
                        'punch_id' => (int) $punch->id,
                        'schedule_id' => (int) $punch->schedule_id,
                        'work_date' => $schedule->work_date,
                        'kind' => (string) $punch->kind,
                        'occurred_at' => CarbonImmutable::parse($punch->occurred_at)->utc()->toIso8601String(),
                        'branch_id' => (int) $punch->branch_id,
                        'branch_name' => $snapshot['branch_name'] ?? null,
                        'distance_meters' => (float) $meta->distance_meters,
                        'allowed_radius_meters' => (int) $meta->allowed_radius_meters,
                        'accuracy_meters' => (float) $meta->accuracy_meters,
                        'suspicious' => (bool) $meta->suspicious,
                        'suspicion_reasons' => json_decode((string) $meta->suspicion_reasons, true, 512, JSON_THROW_ON_ERROR),
                    ];
                }

                // 2. Server-side Haversine geofence + GPS accuracy + branch authorization check.
                $geofence = $this->geofenceCalculator->evaluate(
                    $employeeId,
                    $primaryBranchId,
                    $lat,
                    $lon,
                    $accuracy,
                    $requestedBranchId
                );

                if (! ($geofence['allowed'] ?? false)) {
                    throw new MobileApiException(
                        $geofence['error_code'],
                        $geofence['message'],
                        (int) ($geofence['http_status'] ?? 422),
                        array_merge($geofence['details'] ?? [], [
                            'branch_id' => $geofence['branch_id'] ?? null,
                            'distance_meters' => $geofence['distance_meters'] ?? null,
                            'allowed_radius_meters' => $geofence['allowed_radius_meters'] ?? null,
                        ])
                    );
                }

                $branch = $geofence['branch'];
                $matchedBranchId = (int) $geofence['branch_id'];
                $distanceMeters = (float) $geofence['distance_meters'];
                $allowedRadius = (int) $geofence['allowed_radius_meters'];

                // 3. Anti-fraud & integrity checks.
                $isMock = (bool) ($d['is_mock_location'] ?? false);
                $isCompromised = (bool) ($d['is_rooted_or_jailbroken'] ?? false) || ! ($device['is_trusted'] ?? true);
                $suspicionReasons = [];

                if ($isMock) {
                    $suspicionReasons[] = 'mock_location_detected';
                    if ($branch['block_mock_location']) {
                        throw new MobileApiException(
                            'MOCK_LOCATION_DETECTED',
                            'تم رصد استخدام موقع جغرافي وهمي (Mock Location). تم رفض التسجيل وإبلاغ الموارد البشرية.',
                            422,
                            [
                                'branch_id' => $matchedBranchId,
                                'distance_meters' => $distanceMeters,
                                'allowed_radius_meters' => $allowedRadius,
                            ],
                            true,
                            $suspicionReasons
                        );
                    }
                }

                if ($isCompromised) {
                    $suspicionReasons[] = 'compromised_device_detected';
                    if ($branch['block_compromised_device']) {
                        throw new MobileApiException(
                            'COMPROMISED_DEVICE_DETECTED',
                            'تم رصد جهاز غير آمن (Root/Jailbreak)؛ التسجيل محظور وفق سياسة الشركة.',
                            403,
                            [
                                'branch_id' => $matchedBranchId,
                                'distance_meters' => $distanceMeters,
                                'allowed_radius_meters' => $allowedRadius,
                            ],
                            true,
                            $suspicionReasons
                        );
                    }
                }

                $now = CarbonImmutable::now('UTC');
                $recentMeta = DB::table('attendance_punch_metadata as pm')
                    ->join('attendance_punches as p', 'p.id', '=', 'pm.punch_id')
                    ->where('pm.employee_id', $employeeId)
                    ->where('pm.source', 'mobile_gps')
                    ->where('p.occurred_at', '>=', $now->subHours(12))
                    ->orderByDesc('p.occurred_at')
                    ->first(['pm.latitude', 'pm.longitude', 'p.occurred_at']);

                if ($recentMeta) {
                    $travelMeters = $this->geofenceCalculator->haversineMeters(
                        (float) $recentMeta->latitude,
                        (float) $recentMeta->longitude,
                        $lat,
                        $lon
                    );
                    $elapsedSeconds = max(1, $now->timestamp - CarbonImmutable::parse($recentMeta->occurred_at)->timestamp);
                    $speedKmh = ($travelMeters / 1000.0) / ($elapsedSeconds / 3600.0);
                    if ($travelMeters > 1000 && $speedKmh > (float) config('attendance.max_plausible_speed_kmh', 250.0)) {
                        $suspicionReasons[] = 'impossible_travel_speed';
                    }
                }

                $suspicious = $suspicionReasons !== [];
                $cairoToday = $now->setTimezone('Africa/Cairo')->toDateString();

                // 4. Open session & schedule resolution.
                $openSession = $this->findOpenSession($employeeId, $now);

                if ($kind === 'in') {
                    if ($openSession !== null) {
                        throw new MobileApiException(
                            'OPEN_SESSION_EXISTS',
                            'لديك جلسة حضور مفتوحة بالفعل. يجب تسجيل الانصراف أولاً.',
                            409,
                            ['branch_id' => $matchedBranchId, 'schedule_id' => (int) $openSession['schedule']->id, 'distance_meters' => $distanceMeters, 'allowed_radius_meters' => $allowedRadius]
                        );
                    }

                    $schedule = $this->findScheduleForToday($employeeId, $now, $cairoToday);
                    if (! $schedule) {
                        $shift = $this->resolveDefaultShift($employeeId, $primaryBranchId, $matchedBranchId);
                        if (! $shift) {
                            throw new MobileApiException(
                                'NO_ACTIVE_SHIFT_SCHEDULE',
                                'لا توجد وردية مجدولة لك اليوم أو وردية افتراضية للفرع. تواصل مع الموارد البشرية.',
                                422,
                                ['branch_id' => $matchedBranchId, 'distance_meters' => $distanceMeters, 'allowed_radius_meters' => $allowedRadius]
                            );
                        }
                        $this->ensureMonthUnlocked($employeeId, $cairoToday);
                        [$start, $end] = $this->shiftWindowForDate($shift, $cairoToday);
                        $scheduleId = DB::table('attendance_schedules')->insertGetId([
                            'employee_id' => $employeeId,
                            'branch_id' => (int) $shift->branch_id,
                            'shift_id' => (int) $shift->id,
                            'work_date' => $cairoToday,
                            'starts_at' => $start->utc(),
                            'ends_at' => $end->utc(),
                            'shift_snapshot' => json_encode((array) $shift + ['employee' => $employee], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'creation_key' => (string) Str::uuid(),
                            'created_by' => $userId,
                        ]);
                        $schedule = DB::table('attendance_schedules')->find($scheduleId);
                    }

                    $this->ensureMonthUnlocked($employeeId, $schedule->work_date);

                    $existingPunches = DB::table('attendance_punches')->where('schedule_id', $schedule->id)->orderBy('occurred_at')->get();
                    if ($existingPunches->contains('kind', 'in')) {
                        throw new MobileApiException(
                            'SHIFT_ALREADY_COMPLETED',
                            'تم تسجيل الحضور مسبقًا لوردية اليوم.',
                            409,
                            ['branch_id' => $matchedBranchId, 'schedule_id' => (int) $schedule->id, 'distance_meters' => $distanceMeters, 'allowed_radius_meters' => $allowedRadius]
                        );
                    }
                } else {
                    if ($openSession === null) {
                        throw new MobileApiException(
                            'NO_OPEN_SESSION',
                            'لا توجد جلسة حضور مفتوحة لتسجيل الانصراف.',
                            409,
                            ['branch_id' => $matchedBranchId, 'distance_meters' => $distanceMeters, 'allowed_radius_meters' => $allowedRadius]
                        );
                    }

                    if ($openSession['state'] === 'break') {
                        throw new MobileApiException(
                            'BREAK_IN_PROGRESS',
                            'أنت حاليًا في استراحة مسجلة؛ أنهِ الاستراحة قبل تسجيل الانصراف.',
                            409,
                            ['branch_id' => $matchedBranchId, 'schedule_id' => (int) $openSession['schedule']->id, 'distance_meters' => $distanceMeters, 'allowed_radius_meters' => $allowedRadius]
                        );
                    }

                    $schedule = $openSession['schedule'];
                    $this->ensureMonthUnlocked($employeeId, $schedule->work_date);
                }

                // Ensure monotonic timestamp for unique(employee_id, occurred_at).
                $latestPunch = DB::table('attendance_punches')
                    ->where('employee_id', $employeeId)
                    ->orderByDesc('occurred_at')
                    ->value('occurred_at');

                if ($latestPunch !== null) {
                    $latestInstant = CarbonImmutable::parse($latestPunch)->utc();
                    if ($now->lte($latestInstant)) {
                        $now = $latestInstant->addMillisecond();
                    }
                }

                $punchId = DB::table('attendance_punches')->insertGetId([
                    'schedule_id' => $schedule->id,
                    'employee_id' => $employeeId,
                    'branch_id' => $matchedBranchId,
                    'occurred_at' => $now,
                    'kind' => $kind,
                    'creation_key' => $key,
                    'created_by' => $userId,
                ]);

                DB::table('attendance_punch_metadata')->insert([
                    'punch_id' => $punchId,
                    'employee_id' => $employeeId,
                    'branch_id' => $matchedBranchId,
                    'device_id' => $deviceId,
                    'source' => 'mobile_gps',
                    'latitude' => number_format($lat, 7, '.', ''),
                    'longitude' => number_format($lon, 7, '.', ''),
                    'accuracy_meters' => number_format($accuracy, 2, '.', ''),
                    'distance_meters' => number_format($distanceMeters, 2, '.', ''),
                    'allowed_radius_meters' => $allowedRadius,
                    'max_accuracy_meters' => number_format((float) $geofence['max_accuracy_meters'], 2, '.', ''),
                    'geofence_snapshot' => json_encode($geofence['geofence_snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_mock_location' => $isMock,
                    'is_compromised_device' => $isCompromised,
                    'suspicious' => $suspicious,
                    'suspicion_reasons' => json_encode($suspicionReasons, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'ip_address' => mb_substr($ip, 0, 45),
                    'created_at' => now(),
                ]);

                DB::table('attendance_requests')->insert([
                    'creation_key' => $key,
                    'type' => $requestType,
                    'payload_hash' => $payloadFingerprint,
                    'source_id' => $punchId,
                    'created_by' => $userId,
                ]);

                app(RecordAudit::class)->execute(
                    $userId,
                    'attendance',
                    $punchId,
                    'mobile.punch_'.$kind,
                    null,
                    [
                        'employee_id' => $employeeId,
                        'schedule_id' => (int) $schedule->id,
                        'branch_id' => $matchedBranchId,
                        'distance_meters' => $distanceMeters,
                        'accuracy_meters' => $accuracy,
                        'suspicious' => $suspicious,
                        'occurred_at' => $now->toIso8601String(),
                    ],
                    'succeeded',
                    'Attendance'
                );

                return [
                    'idempotent_replay' => false,
                    'punch_id' => $punchId,
                    'schedule_id' => (int) $schedule->id,
                    'work_date' => $schedule->work_date,
                    'kind' => $kind,
                    'occurred_at' => $now->toIso8601String(),
                    'branch_id' => $matchedBranchId,
                    'branch_name' => $branch['branch_name'],
                    'distance_meters' => $distanceMeters,
                    'allowed_radius_meters' => $allowedRadius,
                    'accuracy_meters' => round($accuracy, 2),
                    'suspicious' => $suspicious,
                    'suspicion_reasons' => $suspicionReasons,
                ];
            }, 3);
        } catch (MobileApiException $e) {
            $this->eventLogger->log([
                'employee_id' => $employeeId,
                'user_id' => $userId,
                'branch_id' => $e->details['branch_id'] ?? $requestedBranchId ?? $primaryBranchId,
                'device_id' => $deviceId,
                'event_type' => $eventType,
                'status' => $e->suspicious ? 'flagged' : 'rejected',
                'error_code' => $e->errorCode,
                'suspicious' => $e->suspicious,
                'suspicion_reasons' => $e->suspicionReasons,
                'latitude' => $lat,
                'longitude' => $lon,
                'accuracy_meters' => $accuracy,
                'distance_meters' => $e->details['distance_meters'] ?? null,
                'allowed_radius_meters' => $e->details['allowed_radius_meters'] ?? null,
                'idempotency_key' => $key,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'payload' => ['message' => $e->getMessage()],
            ]);

            if ($e->suspicious) {
                app(RecordAudit::class)->execute(
                    $userId,
                    'attendance_security',
                    $employeeId,
                    'mobile.suspicious_attempt',
                    null,
                    ['error_code' => $e->errorCode, 'reasons' => $e->suspicionReasons, 'branch_id' => $e->details['branch_id'] ?? $primaryBranchId],
                    'failed',
                    'Attendance'
                );
            }

            throw $e;
        }

        if (! $result['idempotent_replay']) {
            $this->eventLogger->log([
                'employee_id' => $employeeId,
                'user_id' => $userId,
                'branch_id' => $result['branch_id'],
                'device_id' => $deviceId,
                'punch_id' => $result['punch_id'],
                'event_type' => $eventType,
                'status' => $result['suspicious'] ? 'flagged' : 'succeeded',
                'suspicious' => $result['suspicious'],
                'suspicion_reasons' => $result['suspicion_reasons'],
                'latitude' => $lat,
                'longitude' => $lon,
                'accuracy_meters' => $accuracy,
                'distance_meters' => $result['distance_meters'],
                'allowed_radius_meters' => $result['allowed_radius_meters'],
                'idempotency_key' => $key,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'payload' => ['schedule_id' => $result['schedule_id'], 'work_date' => $result['work_date']],
            ]);
        }

        return $result + ['today' => $this->today($context)];
    }

    public function history(array $context, array $filters): array
    {
        $d = Validator::make($filters, [
            'month' => 'nullable|date_format:Y-m',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ])->validate();

        $employeeId = (int) $context['employee']['id'];
        $month = $d['month'] ?? now('Africa/Cairo')->format('Y-m');
        $from = $d['from'] ?? ($month.'-01');
        $to = $d['to'] ?? CarbonImmutable::parse($month.'-01', 'Africa/Cairo')->endOfMonth()->toDateString();

        if (CarbonImmutable::parse($to)->diffInDays(CarbonImmutable::parse($from), true) > 93) {
            throw new MobileApiException('DATE_RANGE_TOO_LARGE', 'نطاق السجل لا يتجاوز 93 يومًا في الطلب الواحد.', 422);
        }

        $schedules = DB::table('attendance_schedules')
            ->where('employee_id', $employeeId)
            ->whereBetween('work_date', [$from, $to])
            ->orderByDesc('work_date')
            ->get();

        $scheduleIds = $schedules->pluck('id')->all();
        $branchMap = collect($this->organizationApi->companyBranches())->keyBy('id');

        $punchesBySchedule = DB::table('attendance_punches as p')
            ->leftJoin('attendance_punch_metadata as pm', 'pm.punch_id', '=', 'p.id')
            ->whereIn('p.schedule_id', $scheduleIds)
            ->orderBy('p.occurred_at')
            ->get(['p.id', 'p.schedule_id', 'p.kind', 'p.branch_id', 'pm.distance_meters', 'pm.source'])
            ->groupBy('schedule_id');

        $adjustmentsBySchedule = DB::table('attendance_adjustments')
            ->whereIn('schedule_id', $scheduleIds)
            ->orderByDesc('id')
            ->get()
            ->groupBy('schedule_id');

        $today = now('Africa/Cairo')->toDateString();
        $days = $schedules->map(function ($s) use ($punchesBySchedule, $adjustmentsBySchedule, $branchMap, $today) {
            $day = $this->reports->day($s);
            $shift = json_decode((string) $s->shift_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $punches = $punchesBySchedule->get($s->id, collect());
            $inPunch = $punches->firstWhere('kind', 'in');
            $outPunch = $punches->last(fn ($p) => $p->kind === 'out');
            $pendingAdjustments = $adjustmentsBySchedule->get($s->id, collect())->where('status', 'pending')->count();

            $isOpenToday = $s->work_date === $today && $day['check_in'] && ! $day['check_out'];
            $status = match (true) {
                $day['leave'] => 'leave',
                $day['absent'] => 'absent',
                $isOpenToday => 'checked_in',
                $day['missing_punch'] => 'missing_checkout',
                $day['check_in'] && $day['late_minutes'] > 0 => 'late',
                (bool) $day['check_in'] => 'present',
                $day['work_date'] >= $today => 'scheduled',
                default => 'absent',
            };

            return [
                'schedule_id' => $day['schedule_id'],
                'work_date' => $day['work_date'],
                'shift_name' => $shift['name'] ?? 'الوردية',
                'scheduled_start' => $day['scheduled_start'],
                'scheduled_end' => $day['scheduled_end'],
                'check_in' => $day['check_in'],
                'check_out' => $day['check_out'],
                'worked_minutes' => $day['worked_minutes'],
                'worked_hours' => number_format($day['worked_minutes'] / 60, 2, '.', ''),
                'late_minutes' => $day['late_minutes'],
                'early_minutes' => $day['early_minutes'],
                'break_minutes' => $day['break_minutes'],
                'approved_overtime_minutes' => $day['approved_overtime_minutes'],
                'missing_punch' => $day['missing_punch'],
                'absent' => $day['absent'],
                'leave' => $day['leave'],
                'status' => $status,
                'check_in_branch' => $inPunch ? ($branchMap->get((int) $inPunch->branch_id)['name'] ?? null) : null,
                'check_out_branch' => $outPunch ? ($branchMap->get((int) $outPunch->branch_id)['name'] ?? null) : null,
                'pending_adjustments_count' => $pendingAdjustments,
                'correction_id' => $day['correction_id'],
            ];
        })->values()->all();

        return [
            'from' => $from,
            'to' => $to,
            'timezone' => 'Africa/Cairo',
            'records' => $days,
        ];
    }

    public function summary(array $context, ?string $month = null): array
    {
        $targetMonth = $month ?: now('Africa/Cairo')->format('Y-m');
        Validator::make(['month' => $targetMonth], ['month' => 'required|date_format:Y-m'])->validate();

        $history = $this->history($context, ['month' => $targetMonth]);
        $records = $history['records'];

        $locked = DB::table('attendance_timesheets')
            ->where('employee_id', $context['employee']['id'])
            ->where('month', $targetMonth.'-01')
            ->exists();

        $presentDays = 0;
        $lateDays = 0;
        $absentDays = 0;
        $leaveDays = 0;
        $missingCheckouts = 0;
        $workedMinutes = 0;
        $lateMinutes = 0;
        $overtimeMinutes = 0;

        foreach ($records as $r) {
            if ($r['check_in'] !== null) {
                $presentDays++;
            }
            if ($r['late_minutes'] > 0) {
                $lateDays++;
            }
            if ($r['absent']) {
                $absentDays++;
            }
            if ($r['leave']) {
                $leaveDays++;
            }
            if ($r['missing_punch']) {
                $missingCheckouts++;
            }
            $workedMinutes += $r['worked_minutes'];
            $lateMinutes += $r['late_minutes'];
            $overtimeMinutes += $r['approved_overtime_minutes'];
        }

        return [
            'month' => $targetMonth,
            'locked' => $locked,
            'scheduled_days' => count($records),
            'present_days' => $presentDays,
            'late_days' => $lateDays,
            'absent_days' => $absentDays,
            'leave_days' => $leaveDays,
            'missing_checkouts' => $missingCheckouts,
            'total_worked_minutes' => $workedMinutes,
            'total_worked_hours' => number_format($workedMinutes / 60, 2, '.', ''),
            'total_late_minutes' => $lateMinutes,
            'approved_overtime_minutes' => $overtimeMinutes,
        ];
    }

    public function listExceptions(array $context): array
    {
        $employeeId = (int) $context['employee']['id'];

        return DB::table('attendance_adjustments as a')
            ->join('attendance_schedules as s', 's.id', '=', 'a.schedule_id')
            ->where('s.employee_id', $employeeId)
            ->orderByDesc('a.id')
            ->limit(100)
            ->get(['a.id', 'a.schedule_id', 's.work_date', 'a.kind', 'a.data', 'a.status', 'a.reason as review_reason', 'a.created_at', 'a.reviewed_at', 'a.version'])
            ->map(function ($row) {
                $data = json_decode((string) $row->data, true, 512, JSON_THROW_ON_ERROR);

                return [
                    'id' => (int) $row->id,
                    'schedule_id' => (int) $row->schedule_id,
                    'work_date' => $row->work_date,
                    'kind' => (string) $row->kind,
                    'status' => (string) $row->status,
                    'reason' => $data['reason'] ?? '',
                    'check_in' => $data['check_in'] ?? null,
                    'check_out' => $data['check_out'] ?? null,
                    'break_minutes' => $data['break_minutes'] ?? null,
                    'minutes' => $data['minutes'] ?? null,
                    'review_reason' => $row->review_reason,
                    'created_at' => CarbonImmutable::parse($row->created_at)->utc()->toIso8601String(),
                    'reviewed_at' => $row->reviewed_at ? CarbonImmutable::parse($row->reviewed_at)->utc()->toIso8601String() : null,
                ];
            })
            ->all();
    }

    public function submitException(array $context, array $input, string $ip, string $userAgent): array
    {
        $base = Validator::make($input, [
            'schedule_id' => 'nullable|integer|min:1',
            'work_date' => 'nullable|date_format:Y-m-d',
            'kind' => 'required|in:correction,leave,overtime',
            'idempotency_key' => 'required|uuid',
            'reason' => 'required|string|min:5|max:2000',
            'check_in' => 'required_if:kind,correction|string',
            'check_out' => 'required_if:kind,correction|string',
            'break_minutes' => 'required_if:kind,correction|integer|min:0|max:1439',
            'minutes' => 'required_if:kind,overtime|integer|min:1|max:1439',
        ])->validate();

        if (empty($base['schedule_id']) && empty($base['work_date'])) {
            throw new MobileApiException('SCHEDULE_OR_DATE_REQUIRED', 'يلزم تحديد الوردية أو تاريخ العمل.', 422);
        }

        $employee = $context['employee'];
        $employeeId = (int) $employee['id'];
        $userId = (int) $context['user']['id'];
        $kind = (string) $base['kind'];
        $key = (string) $base['idempotency_key'];

        $adjustmentData = ['reason' => trim($base['reason'])];
        if ($kind === 'correction') {
            $inTime = $this->actions->instant((string) $base['check_in']);
            $outTime = $this->actions->instant((string) $base['check_out']);
            $adjustmentData += [
                'check_in' => $inTime->toIso8601String(),
                'check_out' => $outTime->toIso8601String(),
                'break_minutes' => (int) $base['break_minutes'],
            ];
        } elseif ($kind === 'overtime') {
            $adjustmentData['minutes'] = (int) $base['minutes'];
        }

        $result = DB::transaction(function () use ($employeeId, $employee, $userId, $base, $kind, $adjustmentData, $key) {
            DB::select('select pg_advisory_xact_lock(10401)');
            DB::select('select pg_advisory_xact_lock(151501)');
            DB::select('select pg_advisory_xact_lock(151502, ?)', [$employeeId]);

            $existingReq = DB::table('attendance_requests')->where('creation_key', $key)->first();
            $schedule = ! empty($base['schedule_id'])
                ? DB::table('attendance_schedules')->find((int) $base['schedule_id'])
                : DB::table('attendance_schedules')->where('employee_id', $employeeId)->where('work_date', $base['work_date'])->first();

            if (! $schedule && ! empty($base['work_date']) && empty($base['schedule_id'])) {
                $shift = $this->resolveDefaultShift($employeeId, (int) $employee['branch_id'], null);
                if (! $shift) {
                    throw new MobileApiException('NO_ACTIVE_SHIFT_SCHEDULE', 'لا توجد وردية مجدولة لهذا التاريخ.', 422);
                }
                $this->ensureMonthUnlocked($employeeId, $base['work_date']);
                [$start, $end] = $this->shiftWindowForDate($shift, $base['work_date']);
                $scheduleId = DB::table('attendance_schedules')->insertGetId([
                    'employee_id' => $employeeId,
                    'branch_id' => (int) $shift->branch_id,
                    'shift_id' => (int) $shift->id,
                    'work_date' => $base['work_date'],
                    'starts_at' => $start->utc(),
                    'ends_at' => $end->utc(),
                    'shift_snapshot' => json_encode((array) $shift + ['employee' => $employee], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'creation_key' => (string) Str::uuid(),
                    'created_by' => $userId,
                ]);
                $schedule = DB::table('attendance_schedules')->find($scheduleId);
            }

            if (! $schedule) {
                throw new MobileApiException('SCHEDULE_NOT_FOUND', 'سجل الوردية غير موجود.', 404);
            }

            if ((int) $schedule->employee_id !== $employeeId) {
                throw new MobileApiException('UNAUTHORIZED_SCHEDULE', 'لا يمكنك تقديم طلب استثناء لموظف آخر.', 403);
            }

            $payloadHash = hash('sha256', json_encode([(int) $schedule->id, $kind, $adjustmentData], JSON_THROW_ON_ERROR));
            if ($existingReq) {
                if ((int) $existingReq->created_by !== $userId || $existingReq->type !== 'adjustment' || ! hash_equals((string) $existingReq->payload_hash, $payloadHash)) {
                    throw new MobileApiException('DUPLICATE_REQUEST_KEY_CONFLICT', 'مفتاح الطلب مستخدم مسبقًا لطلب مختلف.', 409);
                }

                $adj = DB::table('attendance_adjustments')->find($existingReq->source_id);

                return [
                    'idempotent_replay' => true,
                    'id' => (int) $adj->id,
                    'schedule_id' => (int) $adj->schedule_id,
                    'work_date' => $schedule->work_date,
                    'kind' => (string) $adj->kind,
                    'status' => (string) $adj->status,
                    'version' => (int) $adj->version,
                ];
            }

            $this->ensureMonthUnlocked($employeeId, $schedule->work_date);

            if ($kind === 'correction') {
                $in = CarbonImmutable::parse($adjustmentData['check_in'])->utc();
                $out = CarbonImmutable::parse($adjustmentData['check_out'])->utc();
                $valid = $in->lt($out)
                    && ! $out->isFuture()
                    && $in->setTimezone('Africa/Cairo')->toDateString() === $schedule->work_date
                    && ($out->timestamp - $in->timestamp) <= 90000
                    && ($out->timestamp - $in->timestamp) > ($adjustmentData['break_minutes'] * 60);

                if (! $valid) {
                    throw new MobileApiException('INVALID_CORRECTION_WINDOW', 'فترة التصحيح غير صالحة أو خارج تاريخ الوردية.', 422);
                }
            } else {
                $row = $this->reports->day($schedule);
                if ($kind === 'leave' && ($row['check_in'] !== null || $row['check_out'] !== null)) {
                    throw new MobileApiException('LEAVE_CONFLICTS_WITH_PUNCH', 'الإجازة لا تمحو حضوراً فعلياً مسجلاً.', 409);
                }
                if ($kind === 'overtime' && ($row['missing_punch'] || $adjustmentData['minutes'] > $row['extra_minutes'])) {
                    throw new MobileApiException('INVALID_OVERTIME_MINUTES', 'الوقت الإضافي لا يتجاوز الوقائع الفعلية.', 422);
                }
            }

            if (DB::table('attendance_adjustments')->where('schedule_id', $schedule->id)->where('kind', $kind)->where('status', 'pending')->exists()) {
                throw new MobileApiException('PENDING_EXCEPTION_EXISTS', 'يوجد طلب مماثل قيد المراجعة لهذه الوردية.', 409);
            }

            $id = DB::table('attendance_adjustments')->insertGetId([
                'schedule_id' => $schedule->id,
                'kind' => $kind,
                'data' => json_encode($adjustmentData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'creation_key' => $key,
                'created_by' => $userId,
            ]);

            DB::table('attendance_requests')->insert([
                'creation_key' => $key,
                'type' => 'adjustment',
                'payload_hash' => $payloadHash,
                'source_id' => $id,
                'created_by' => $userId,
            ]);

            app(RecordAudit::class)->execute(
                $userId,
                'attendance',
                $id,
                'mobile.exception_requested',
                null,
                ['employee_id' => $employeeId, 'schedule_id' => (int) $schedule->id, 'kind' => $kind],
                'succeeded',
                'Attendance'
            );

            return [
                'idempotent_replay' => false,
                'id' => $id,
                'schedule_id' => (int) $schedule->id,
                'work_date' => $schedule->work_date,
                'kind' => $kind,
                'status' => 'pending',
                'version' => 1,
            ];
        }, 3);

        if (! $result['idempotent_replay']) {
            $this->eventLogger->log([
                'employee_id' => $employeeId,
                'user_id' => $userId,
                'branch_id' => (int) $employee['branch_id'],
                'device_id' => $context['device_id'],
                'event_type' => 'exception.requested',
                'status' => 'succeeded',
                'idempotency_key' => $key,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'payload' => ['adjustment_id' => $result['id'], 'kind' => $kind, 'work_date' => $result['work_date']],
            ]);
        }

        return $result;
    }

    private function ensureMonthUnlocked(int $employeeId, string $workDate): void
    {
        if (DB::table('attendance_timesheets')->where('employee_id', $employeeId)->where('month', substr($workDate, 0, 7).'-01')->exists()) {
            throw new MobileApiException('TIMESHEET_LOCKED', 'كشف شهر بداية الوردية مقفل ولا يقبل تعديلات أو بصمات.', 409);
        }
    }

    /** @return ?array{schedule: object, state: string} */
    private function findOpenSession(int $employeeId, CarbonImmutable $now): ?array
    {
        $grace = (int) config('attendance.post_shift_checkout_grace_minutes', 360);
        $windowStart = $now->subMinutes($grace);

        $candidates = DB::table('attendance_schedules')
            ->where('employee_id', $employeeId)
            ->where('starts_at', '<=', $now->addHours(24))
            ->where('ends_at', '>=', $windowStart)
            ->orderByDesc('starts_at')
            ->get();

        foreach ($candidates as $schedule) {
            $punches = DB::table('attendance_punches')
                ->where('schedule_id', $schedule->id)
                ->orderBy('occurred_at')
                ->get(['kind']);

            if ($punches->isEmpty()) {
                continue;
            }

            $state = 'out';
            foreach ($punches as $p) {
                $state = match ($p->kind) {
                    'in', 'break_end' => 'in',
                    'break_start' => 'break',
                    'out' => 'out',
                    default => $state,
                };
            }

            if ($state === 'in' || $state === 'break') {
                return ['schedule' => $schedule, 'state' => $state];
            }
        }

        return null;
    }

    private function findScheduleForToday(int $employeeId, CarbonImmutable $now, string $cairoToday): ?object
    {
        $activeWindow = DB::table('attendance_schedules')
            ->where('employee_id', $employeeId)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now)
            ->orderBy('starts_at')
            ->first();

        if ($activeWindow) {
            return $activeWindow;
        }

        return DB::table('attendance_schedules')
            ->where('employee_id', $employeeId)
            ->where('work_date', $cairoToday)
            ->first();
    }

    private function resolveDefaultShift(int $employeeId, int $primaryBranchId, ?int $matchedBranchId): ?object
    {
        $candidateBranches = array_values(array_unique(array_filter([$matchedBranchId, $primaryBranchId])));
        foreach ($candidateBranches as $branchId) {
            $empShiftId = DB::table('attendance_employee_branches')
                ->where('employee_id', $employeeId)
                ->where('branch_id', $branchId)
                ->where('active', true)
                ->value('default_shift_id');

            if ($empShiftId) {
                $shift = DB::table('attendance_shifts')->find($empShiftId);
                if ($shift) {
                    return $shift;
                }
            }

            $fenceShiftId = DB::table('attendance_branch_geofences')
                ->where('branch_id', $branchId)
                ->where('active', true)
                ->value('default_shift_id');

            if ($fenceShiftId) {
                $shift = DB::table('attendance_shifts')->find($fenceShiftId);
                if ($shift) {
                    return $shift;
                }
            }

            $branchShifts = DB::table('attendance_shifts')->where('branch_id', $branchId)->limit(2)->get();
            if ($branchShifts->count() === 1) {
                return $branchShifts->first();
            }
        }

        return null;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function shiftWindowForDate(object $shift, string $workDate): array
    {
        $startClock = substr((string) $shift->start_time, 0, 5);
        $endClock = substr((string) $shift->end_time, 0, 5);
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $workDate.' '.$startClock, 'Africa/Cairo');
        $endDate = $endClock < $startClock
            ? CarbonImmutable::parse($workDate, 'Africa/Cairo')->addDay()->toDateString()
            : $workDate;
        $end = CarbonImmutable::createFromFormat('!Y-m-d H:i', $endDate.' '.$endClock, 'Africa/Cairo');

        return [$start, $end];
    }
}
