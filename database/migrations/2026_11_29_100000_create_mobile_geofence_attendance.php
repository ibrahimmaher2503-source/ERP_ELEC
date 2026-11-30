<?php

use App\Modules\Organization\Application\PermissionCatalog;
use App\Modules\Organization\Application\SyncAdministratorPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE attendance_branch_geofences (
    id bigserial PRIMARY KEY,
    branch_id bigint NOT NULL UNIQUE REFERENCES branches(id),
    location_name varchar(200),
    latitude numeric(10,7) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(10,7) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    radius_meters integer NOT NULL DEFAULT 150 CHECK (radius_meters BETWEEN 10 AND 10000),
    max_accuracy_meters numeric(6,2) NOT NULL DEFAULT 30.00 CHECK (max_accuracy_meters BETWEEN 1 AND 500),
    default_shift_id bigint REFERENCES attendance_shifts(id),
    block_mock_location boolean NOT NULL DEFAULT true,
    block_compromised_device boolean NOT NULL DEFAULT true,
    active boolean NOT NULL DEFAULT true,
    version integer NOT NULL DEFAULT 1 CHECK (version > 0),
    updated_by bigint REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX attendance_branch_geofences_active_idx ON attendance_branch_geofences(active, branch_id);

CREATE TABLE attendance_employee_branches (
    id bigserial PRIMARY KEY,
    employee_id bigint NOT NULL REFERENCES organization_employees(id),
    branch_id bigint NOT NULL REFERENCES branches(id),
    default_shift_id bigint REFERENCES attendance_shifts(id),
    active boolean NOT NULL DEFAULT true,
    version integer NOT NULL DEFAULT 1 CHECK (version > 0),
    assigned_by bigint REFERENCES users(id),
    notes varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (employee_id, branch_id)
);
CREATE INDEX attendance_employee_branches_lookup_idx ON attendance_employee_branches(employee_id, active, branch_id);

CREATE TABLE attendance_employee_devices (
    id bigserial PRIMARY KEY,
    employee_id bigint NOT NULL REFERENCES organization_employees(id),
    user_id bigint NOT NULL REFERENCES users(id),
    device_uid varchar(128) NOT NULL,
    device_name varchar(200) NOT NULL,
    platform varchar(20) NOT NULL CHECK (platform IN ('android', 'ios')),
    os_version varchar(64),
    app_version varchar(32),
    fcm_token varchar(512),
    attestation_provider varchar(32) NOT NULL DEFAULT 'unverified',
    attestation_status varchar(20) NOT NULL DEFAULT 'unverified' CHECK (attestation_status IN ('verified', 'unverified', 'failed')),
    is_trusted boolean NOT NULL DEFAULT true,
    status varchar(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'revoked', 'pending_approval')),
    registered_at timestamptz NOT NULL DEFAULT now(),
    last_seen_at timestamptz NOT NULL DEFAULT now(),
    last_ip varchar(45),
    revoked_by bigint REFERENCES users(id),
    revoked_at timestamptz,
    revoke_reason varchar(500),
    version integer NOT NULL DEFAULT 1 CHECK (version > 0),
    UNIQUE (employee_id, device_uid)
);
CREATE INDEX attendance_employee_devices_status_idx ON attendance_employee_devices(employee_id, status);

CREATE TABLE attendance_mobile_tokens (
    id bigserial PRIMARY KEY,
    user_id bigint NOT NULL REFERENCES users(id),
    employee_id bigint NOT NULL REFERENCES organization_employees(id),
    device_id bigint NOT NULL REFERENCES attendance_employee_devices(id),
    token_hash char(64) NOT NULL UNIQUE,
    user_session_version integer NOT NULL CHECK (user_session_version > 0),
    expires_at timestamptz NOT NULL,
    last_used_at timestamptz,
    revoked_at timestamptz,
    ip_address varchar(45),
    user_agent varchar(500),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX attendance_mobile_tokens_active_idx ON attendance_mobile_tokens(user_id, revoked_at, expires_at);

CREATE TABLE attendance_punch_metadata (
    punch_id bigint PRIMARY KEY REFERENCES attendance_punches(id),
    employee_id bigint NOT NULL REFERENCES organization_employees(id),
    branch_id bigint NOT NULL REFERENCES branches(id),
    device_id bigint REFERENCES attendance_employee_devices(id),
    source varchar(20) NOT NULL DEFAULT 'mobile_gps' CHECK (source IN ('mobile_gps', 'web_manual', 'csv_import')),
    latitude numeric(10,7) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(10,7) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    accuracy_meters numeric(8,2) NOT NULL CHECK (accuracy_meters >= 0),
    distance_meters numeric(10,2) NOT NULL CHECK (distance_meters >= 0),
    allowed_radius_meters integer NOT NULL CHECK (allowed_radius_meters > 0),
    max_accuracy_meters numeric(6,2) NOT NULL CHECK (max_accuracy_meters > 0),
    geofence_snapshot jsonb NOT NULL,
    is_mock_location boolean NOT NULL DEFAULT false,
    is_compromised_device boolean NOT NULL DEFAULT false,
    suspicious boolean NOT NULL DEFAULT false,
    suspicion_reasons jsonb NOT NULL DEFAULT '[]'::jsonb,
    ip_address varchar(45),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX attendance_punch_metadata_emp_idx ON attendance_punch_metadata(employee_id, created_at DESC);
CREATE INDEX attendance_punch_metadata_suspicious_idx ON attendance_punch_metadata(branch_id, suspicious);

CREATE TABLE attendance_event_logs (
    id bigserial PRIMARY KEY,
    employee_id bigint REFERENCES organization_employees(id),
    user_id bigint REFERENCES users(id),
    branch_id bigint REFERENCES branches(id),
    device_id bigint REFERENCES attendance_employee_devices(id),
    punch_id bigint REFERENCES attendance_punches(id),
    event_type varchar(40) NOT NULL,
    status varchar(20) NOT NULL CHECK (status IN ('succeeded', 'rejected', 'flagged')),
    error_code varchar(64),
    suspicious boolean NOT NULL DEFAULT false,
    suspicion_reasons jsonb NOT NULL DEFAULT '[]'::jsonb,
    latitude numeric(10,7),
    longitude numeric(10,7),
    accuracy_meters numeric(8,2),
    distance_meters numeric(10,2),
    allowed_radius_meters integer,
    idempotency_key uuid,
    ip_address varchar(45),
    user_agent varchar(500),
    payload jsonb NOT NULL DEFAULT '{}'::jsonb,
    occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX attendance_event_logs_occurred_idx ON attendance_event_logs(occurred_at DESC);
CREATE INDEX attendance_event_logs_branch_suspicious_idx ON attendance_event_logs(branch_id, suspicious, occurred_at DESC);
CREATE INDEX attendance_event_logs_employee_idx ON attendance_event_logs(employee_id, occurred_at DESC);

CREATE TABLE attendance_suspicious_reviews (
    id bigserial PRIMARY KEY,
    event_log_id bigint NOT NULL UNIQUE REFERENCES attendance_event_logs(id),
    reviewed_by bigint NOT NULL REFERENCES users(id),
    resolution varchar(24) NOT NULL CHECK (resolution IN ('acknowledged', 'escalated', 'false_positive')),
    notes text NOT NULL,
    reviewed_at timestamptz NOT NULL DEFAULT now()
);
SQL);

        foreach (['punch_metadata', 'event_logs', 'suspicious_reviews'] as $table) {
            DB::unprepared("CREATE TRIGGER attendance_{$table}_immutable BEFORE UPDATE OR DELETE ON attendance_{$table} FOR EACH ROW EXECUTE FUNCTION accounting_immutable_record()");
        }

        foreach (['M15.geofence_manage', 'M15.branch_assign', 'M15.security_review'] as $key) {
            [$label, $scope] = PermissionCatalog::DEFINITIONS[$key];
            DB::table('permission_catalog')->updateOrInsert(
                ['code' => $key],
                [
                    'label' => $label,
                    'scope' => $scope,
                    'module' => 'M15 · الحضور والانصراف',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        app(SyncAdministratorPermissions::class)->execute();
    }

    public function down(): void
    {
        throw new RuntimeException('Mobile attendance and geofence audit history must be retained; use forward migrations.');
    }
};
