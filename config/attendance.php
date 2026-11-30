<?php

return [
    'default_radius_meters' => (int) env('ATTENDANCE_DEFAULT_RADIUS_METERS', 150),
    'default_max_accuracy_meters' => (float) env('ATTENDANCE_DEFAULT_MAX_ACCURACY_METERS', 30.0),
    'token_ttl_days' => (int) env('ATTENDANCE_MOBILE_TOKEN_TTL_DAYS', 30),
    'max_active_devices_per_employee' => (int) env('ATTENDANCE_MAX_DEVICES_PER_EMPLOYEE', 2),
    'post_shift_checkout_grace_minutes' => (int) env('ATTENDANCE_POST_SHIFT_GRACE_MINUTES', 360),
    'max_plausible_speed_kmh' => (float) env('ATTENDANCE_MAX_PLAUSIBLE_SPEED_KMH', 250.0),
    'apk_artifact_path' => env('ATTENDANCE_APK_PATH', base_path('artifacts/mobile/technical-power-attendance-release.apk')),
    'apk_download_filename' => env('ATTENDANCE_APK_FILENAME', 'technical-power-attendance-release.apk'),
];
