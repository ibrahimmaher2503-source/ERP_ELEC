<?php

namespace App\Modules\Attendance\Application;

use Illuminate\Support\Facades\DB;

final class AttendanceEventLogger
{
    public function log(array $attributes): int
    {
        return DB::table('attendance_event_logs')->insertGetId([
            'employee_id' => $attributes['employee_id'] ?? null,
            'user_id' => $attributes['user_id'] ?? null,
            'branch_id' => $attributes['branch_id'] ?? null,
            'device_id' => $attributes['device_id'] ?? null,
            'punch_id' => $attributes['punch_id'] ?? null,
            'event_type' => $attributes['event_type'],
            'status' => $attributes['status'],
            'error_code' => $attributes['error_code'] ?? null,
            'suspicious' => (bool) ($attributes['suspicious'] ?? false),
            'suspicion_reasons' => json_encode(array_values($attributes['suspicion_reasons'] ?? []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'latitude' => isset($attributes['latitude']) ? number_format((float) $attributes['latitude'], 7, '.', '') : null,
            'longitude' => isset($attributes['longitude']) ? number_format((float) $attributes['longitude'], 7, '.', '') : null,
            'accuracy_meters' => isset($attributes['accuracy_meters']) ? number_format((float) $attributes['accuracy_meters'], 2, '.', '') : null,
            'distance_meters' => isset($attributes['distance_meters']) ? number_format((float) $attributes['distance_meters'], 2, '.', '') : null,
            'allowed_radius_meters' => $attributes['allowed_radius_meters'] ?? null,
            'idempotency_key' => $attributes['idempotency_key'] ?? null,
            'ip_address' => isset($attributes['ip_address']) ? mb_substr((string) $attributes['ip_address'], 0, 45) : null,
            'user_agent' => isset($attributes['user_agent']) ? mb_substr((string) $attributes['user_agent'], 0, 500) : null,
            'payload' => json_encode($attributes['payload'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'occurred_at' => $attributes['occurred_at'] ?? now(),
        ]);
    }
}
