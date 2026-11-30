<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Organization\Application\Contracts\OrganizationApi;
use App\Modules\System\Application\RecordAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class MobileAuthService
{
    public function __construct(
        private readonly OrganizationApi $organizationApi,
        private readonly AttendanceEventLogger $eventLogger,
        private readonly GeofenceCalculator $geofenceCalculator,
    ) {}

    public function login(array $input, string $ip, string $userAgent): array
    {
        $d = Validator::make($input, [
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:1|max:255',
            'device_uid' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/D'],
            'device_name' => 'required|string|min:2|max:200',
            'platform' => 'required|in:android,ios',
            'os_version' => 'nullable|string|max:64',
            'app_version' => 'nullable|string|max:32',
            'fcm_token' => 'nullable|string|max:512',
            'attestation_provider' => 'nullable|in:play_integrity,app_attest,unverified',
            'attestation_token' => 'nullable|string|max:4096',
            'is_rooted_or_jailbroken' => 'nullable|boolean',
        ])->validate();

        $today = now('Africa/Cairo')->toDateString();
        $auth = $this->organizationApi->authenticateMobileEmployee($d['email'], $d['password'], $today);

        if (! ($auth['ok'] ?? false)) {
            $reason = $auth['reason'] ?? 'INVALID_CREDENTIALS';
            [$status, $message] = match ($reason) {
                'INVALID_CREDENTIALS' => [401, 'البريد الإلكتروني أو كلمة المرور غير صحيحة.'],
                'ACCOUNT_INACTIVE', 'ACCOUNT_UNVERIFIED' => [403, 'الحساب غير نشط أو غير مؤكد؛ تواصل مع الإدارة.'],
                'EMPLOYEE_NOT_LINKED', 'EMPLOYEE_INACTIVE' => [403, 'هذا الحساب غير مرتبط بموظف نشط حاليًا.'],
                'PRIMARY_BRANCH_INACTIVE' => [403, 'الفرع الأساسي للموظف غير نشط.'],
                default => [403, 'تعذر تسجيل الدخول لهذا الحساب.'],
            };

            $this->eventLogger->log([
                'employee_id' => $auth['employee_id'] ?? null,
                'user_id' => $auth['user_id'] ?? null,
                'branch_id' => $auth['branch_id'] ?? null,
                'event_type' => 'auth.login_failed',
                'status' => 'rejected',
                'error_code' => $reason,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'payload' => ['device_uid' => $d['device_uid'], 'platform' => $d['platform']],
            ]);

            throw new MobileApiException($reason, $message, $status);
        }

        $user = $auth['user'];
        $employee = $auth['employee'];
        $primaryBranch = $auth['primary_branch'];

        $compromised = (bool) ($d['is_rooted_or_jailbroken'] ?? false);
        $provider = $d['attestation_provider'] ?? 'unverified';
        $hasToken = isset($d['attestation_token']) && trim((string) $d['attestation_token']) !== '';
        $attestationStatus = $compromised
            ? 'failed'
            : (($provider !== 'unverified' && $hasToken) ? 'verified' : 'unverified');

        try {
            $issued = DB::transaction(function () use ($d, $user, $employee, $ip, $userAgent, $compromised, $provider, $attestationStatus) {
                DB::select('select pg_advisory_xact_lock(151503, ?)', [$employee['id']]);

                $existing = DB::table('attendance_employee_devices')
                    ->where('employee_id', $employee['id'])
                    ->where('device_uid', $d['device_uid'])
                    ->lockForUpdate()
                    ->first();

                if ($existing && $existing->status === 'revoked') {
                    throw new MobileApiException(
                        'DEVICE_REVOKED',
                        'تم إلغاء صلاحية هذا الجهاز من قبل إدارة الموارد البشرية.',
                        403,
                        ['device_id' => (int) $existing->id],
                        true,
                        ['revoked_device_login_attempt']
                    );
                }

                $maxDevices = (int) config('attendance.max_active_devices_per_employee', 2);
                if (! $existing) {
                    $activeCount = DB::table('attendance_employee_devices')
                        ->where('employee_id', $employee['id'])
                        ->where('status', 'active')
                        ->count();

                    if ($activeCount >= $maxDevices) {
                        throw new MobileApiException(
                            'DEVICE_LIMIT_REACHED',
                            'تم بلوغ الحد الأقصى للأجهزة المسجلة لهذا الموظف. قم بإزالة جهاز قديم أو تواصل مع الموارد البشرية.',
                            403,
                            ['max_devices' => $maxDevices, 'active_devices' => $activeCount]
                        );
                    }

                    $deviceId = DB::table('attendance_employee_devices')->insertGetId([
                        'employee_id' => $employee['id'],
                        'user_id' => $user['id'],
                        'device_uid' => $d['device_uid'],
                        'device_name' => trim($d['device_name']),
                        'platform' => $d['platform'],
                        'os_version' => $d['os_version'] ?? null,
                        'app_version' => $d['app_version'] ?? null,
                        'fcm_token' => $d['fcm_token'] ?? null,
                        'attestation_provider' => $provider,
                        'attestation_status' => $attestationStatus,
                        'is_trusted' => ! $compromised,
                        'status' => 'active',
                        'registered_at' => now(),
                        'last_seen_at' => now(),
                        'last_ip' => mb_substr($ip, 0, 45),
                        'version' => 1,
                    ]);
                } else {
                    $deviceId = (int) $existing->id;
                    DB::table('attendance_employee_devices')->where('id', $deviceId)->update([
                        'user_id' => $user['id'],
                        'device_name' => trim($d['device_name']),
                        'platform' => $d['platform'],
                        'os_version' => $d['os_version'] ?? $existing->os_version,
                        'app_version' => $d['app_version'] ?? $existing->app_version,
                        'fcm_token' => array_key_exists('fcm_token', $d) ? $d['fcm_token'] : $existing->fcm_token,
                        'attestation_provider' => $provider,
                        'attestation_status' => $attestationStatus,
                        'is_trusted' => ! $compromised,
                        'last_seen_at' => now(),
                        'last_ip' => mb_substr($ip, 0, 45),
                        'version' => ((int) $existing->version) + 1,
                    ]);
                }

                $plainSecret = Str::random(64);
                $expiresAt = CarbonImmutable::now('UTC')->addDays((int) config('attendance.token_ttl_days', 30));

                $tokenId = DB::table('attendance_mobile_tokens')->insertGetId([
                    'user_id' => $user['id'],
                    'employee_id' => $employee['id'],
                    'device_id' => $deviceId,
                    'token_hash' => hash('sha256', $plainSecret),
                    'user_session_version' => $user['session_version'],
                    'expires_at' => $expiresAt,
                    'last_used_at' => now(),
                    'ip_address' => mb_substr($ip, 0, 45),
                    'user_agent' => mb_substr($userAgent, 0, 500),
                    'created_at' => now(),
                ]);

                $device = DB::table('attendance_employee_devices')->find($deviceId);

                app(RecordAudit::class)->execute(
                    $user['id'],
                    'attendance_mobile_session',
                    $tokenId,
                    'mobile.login',
                    null,
                    [
                        'employee_id' => $employee['id'],
                        'device_id' => $deviceId,
                        'platform' => $d['platform'],
                        'compromised' => $compromised,
                    ],
                    'succeeded',
                    'Attendance'
                );

                return [
                    'token' => $tokenId.'|'.$plainSecret,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'device' => $this->formatDevice($device, $deviceId),
                    'device_id' => $deviceId,
                ];
            }, 3);
        } catch (MobileApiException $e) {
            $this->eventLogger->log([
                'employee_id' => $employee['id'],
                'user_id' => $user['id'],
                'branch_id' => $employee['branch_id'],
                'device_id' => $e->details['device_id'] ?? null,
                'event_type' => 'auth.login_rejected',
                'status' => $e->suspicious ? 'flagged' : 'rejected',
                'error_code' => $e->errorCode,
                'suspicious' => $e->suspicious,
                'suspicion_reasons' => $e->suspicionReasons,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'payload' => ['device_uid' => $d['device_uid'], 'platform' => $d['platform']],
            ]);
            throw $e;
        }

        $this->eventLogger->log([
            'employee_id' => $employee['id'],
            'user_id' => $user['id'],
            'branch_id' => $employee['branch_id'],
            'device_id' => $issued['device_id'],
            'event_type' => 'auth.login',
            'status' => $compromised ? 'flagged' : 'succeeded',
            'suspicious' => $compromised,
            'suspicion_reasons' => $compromised ? ['compromised_device_detected'] : [],
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'payload' => ['platform' => $d['platform'], 'attestation_status' => $attestationStatus],
        ]);

        return [
            'token' => $issued['token'],
            'token_type' => 'Bearer',
            'expires_at' => $issued['expires_at'],
            'user' => [
                'id' => $user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
            ],
            'employee' => $employee,
            'primary_branch' => $primaryBranch,
            'device' => $issued['device'],
            'authorized_branches' => $this->geofenceCalculator->authorizedLocationsForEmployee($employee['id'], $employee['branch_id']),
        ];
    }

    public function authenticateToken(string $bearerToken, ?string $deviceUidHeader = null): array
    {
        $parts = explode('|', trim($bearerToken), 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[0]) || $parts[1] === '') {
            throw new MobileApiException('TOKEN_INVALID', 'رمز الجلسة غير صالح.', 401);
        }

        $tokenId = (int) $parts[0];
        $secret = $parts[1];

        $tokenRow = DB::table('attendance_mobile_tokens')->where('id', $tokenId)->first();
        if (! $tokenRow || $tokenRow->revoked_at !== null || ! hash_equals((string) $tokenRow->token_hash, hash('sha256', $secret))) {
            throw new MobileApiException('TOKEN_INVALID', 'انتهت الجلسة أو تم إلغاؤها؛ سجل الدخول مجددًا.', 401);
        }

        if (CarbonImmutable::parse($tokenRow->expires_at)->isPast()) {
            throw new MobileApiException('TOKEN_EXPIRED', 'انتهت صلاحية الجلسة؛ يرجى تسجيل الدخول مجددًا.', 401);
        }

        $device = DB::table('attendance_employee_devices')->where('id', $tokenRow->device_id)->first();
        if (! $device || $device->status !== 'active') {
            throw new MobileApiException('DEVICE_REVOKED', 'تم إلغاء اعتماد هذا الجهاز؛ يرجى مراجعة الموارد البشرية.', 401);
        }

        if ($deviceUidHeader !== null && trim($deviceUidHeader) !== '' && ! hash_equals((string) $device->device_uid, trim($deviceUidHeader))) {
            throw new MobileApiException('DEVICE_MISMATCH', 'الجهاز المستخدم لا يطابق الجلسة المسجلة.', 401, [], true, ['token_device_mismatch']);
        }

        $actorCheck = $this->organizationApi->verifyMobileSessionActor(
            (int) $tokenRow->user_id,
            (int) $tokenRow->employee_id,
            (int) $tokenRow->user_session_version,
            now('Africa/Cairo')->toDateString()
        );

        if (! ($actorCheck['ok'] ?? false)) {
            $reason = $actorCheck['reason'] ?? 'SESSION_REVOKED';
            $status = in_array($reason, ['SESSION_REVOKED'], true) ? 401 : 403;
            throw new MobileApiException($reason, 'تم إيقاف الجلسة أو تعطيل صلاحية الموظف.', $status);
        }

        $now = now();
        try {
            if (! $tokenRow->last_used_at || CarbonImmutable::parse($tokenRow->last_used_at)->lt($now->subMinute())) {
                DB::table('attendance_mobile_tokens')->where('id', $tokenId)->update(['last_used_at' => $now]);
                DB::table('attendance_employee_devices')->where('id', $device->id)->update(['last_seen_at' => $now]);
            }
        } catch (Throwable) {
            // Non-critical usage heartbeat failure must never break authenticated read endpoints.
        }

        return [
            'token_id' => $tokenId,
            'device_id' => (int) $device->id,
            'device' => $this->formatDevice($device, (int) $device->id),
            'user' => $actorCheck['user'],
            'employee' => $actorCheck['employee'],
            'primary_branch' => $actorCheck['primary_branch'],
            'auth_user' => $this->organizationApi->findVerifiedActiveUser((int) $tokenRow->user_id),
        ];
    }

    public function logout(array $context, string $ip, string $userAgent): void
    {
        DB::transaction(function () use ($context) {
            DB::table('attendance_mobile_tokens')
                ->where('id', $context['token_id'])
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            app(RecordAudit::class)->execute(
                $context['user']['id'],
                'attendance_mobile_session',
                $context['token_id'],
                'mobile.logout',
                null,
                ['employee_id' => $context['employee']['id'], 'device_id' => $context['device_id']],
                'succeeded',
                'Attendance'
            );
        }, 3);

        $this->eventLogger->log([
            'employee_id' => $context['employee']['id'],
            'user_id' => $context['user']['id'],
            'branch_id' => $context['employee']['branch_id'],
            'device_id' => $context['device_id'],
            'event_type' => 'auth.logout',
            'status' => 'succeeded',
            'ip_address' => $ip,
            'user_agent' => $userAgent,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function devices(int $employeeId, int $currentDeviceId): array
    {
        return DB::table('attendance_employee_devices')
            ->where('employee_id', $employeeId)
            ->orderByDesc('last_seen_at')
            ->get()
            ->map(fn ($row) => $this->formatDevice($row, $currentDeviceId))
            ->all();
    }

    public function revokeOwnDevice(array $context, int $targetDeviceId, string $ip, string $userAgent): void
    {
        $device = DB::table('attendance_employee_devices')
            ->where('id', $targetDeviceId)
            ->where('employee_id', $context['employee']['id'])
            ->first();

        if (! $device) {
            throw new MobileApiException('DEVICE_NOT_FOUND', 'الجهاز المطلوب غير موجود.', 404);
        }

        DB::transaction(function () use ($context, $device) {
            DB::table('attendance_employee_devices')
                ->where('id', $device->id)
                ->update([
                    'status' => 'revoked',
                    'revoked_by' => $context['user']['id'],
                    'revoked_at' => now(),
                    'revoke_reason' => 'ألغى الموظف الجلسة من التطبيق.',
                    'version' => ((int) $device->version) + 1,
                ]);

            DB::table('attendance_mobile_tokens')
                ->where('device_id', $device->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            app(RecordAudit::class)->execute(
                $context['user']['id'],
                'attendance_employee_device',
                (int) $device->id,
                'mobile.device_revoked_self',
                ['status' => $device->status],
                ['status' => 'revoked', 'employee_id' => $context['employee']['id']],
                'succeeded',
                'Attendance'
            );
        }, 3);

        $this->eventLogger->log([
            'employee_id' => $context['employee']['id'],
            'user_id' => $context['user']['id'],
            'branch_id' => $context['employee']['branch_id'],
            'device_id' => (int) $device->id,
            'event_type' => 'device.revoked_self',
            'status' => 'succeeded',
            'ip_address' => $ip,
            'user_agent' => $userAgent,
        ]);
    }

    private function formatDevice(object $row, int $currentDeviceId): array
    {
        return [
            'id' => (int) $row->id,
            'device_uid' => (string) $row->device_uid,
            'device_name' => (string) $row->device_name,
            'platform' => (string) $row->platform,
            'os_version' => $row->os_version,
            'app_version' => $row->app_version,
            'attestation_provider' => (string) $row->attestation_provider,
            'attestation_status' => (string) $row->attestation_status,
            'is_trusted' => (bool) $row->is_trusted,
            'status' => (string) $row->status,
            'is_current' => (int) $row->id === $currentDeviceId,
            'registered_at' => CarbonImmutable::parse($row->registered_at)->utc()->toIso8601String(),
            'last_seen_at' => CarbonImmutable::parse($row->last_seen_at)->utc()->toIso8601String(),
        ];
    }
}
