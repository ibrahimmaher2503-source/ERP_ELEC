# M15 Mobile GPS Geofencing Attendance System — Technical, Security & Deployment Reference

## 1. Phase 1 Existing ERP Audit Report

An architectural and schema audit of the existing Laravel 13 modular monolith (`c:\projects\ERP_ELEC_NEW`) established the following baseline prior to implementation:

### Reused Existing Components
- **Runtime & Data Stack**: Laravel 13.17, PHP 8.4, Livewire 4.1, Flux UI 2.13 (free), Tailwind CSS 4, Vite, and PostgreSQL 17 (isolated dev cluster at `127.0.0.1:5443` / `erp_elec_new`; separate test database `erp_elec_new_test`).
- **M01 Organization (`app/Modules/Organization`)**:
  - `companies` (singleton `id = 1`), `branches` (`id`, `code`, `name`, `address`, `active`, `version`), and `users` (`id`, `name`, `email`, `password`, `active`, `email_verified_at`, `session_version`, `last_login_at`).
  - `organization_employees` (`id`, `code`, `name`, `branch_id`, `user_id` unique FK -> `users.id`, `starts_on`, `ends_on`, `active`, `job_title`, `version`), protected by `organization_employee_guard`.
  - `PermissionCatalog`, `PermissionAccess`, `RevokeUserSessions`, `SyncAdministratorPermissions` (auto-syncing all registered permission keys to `Administrator` after migrations), and `OrganizationApi` / `OrganizationService` typed boundary contracts.
  - `EmployeesPage` (`/organization/employees`) and `EmployeeProfilePage` (`/organization/employees/{employee}`).
- **M15 Attendance (`app/Modules/Attendance`)**:
  - `attendance_shifts`, `attendance_schedules` (immutable via `accounting_immutable_record()`), `attendance_punches` (immutable, `UNIQUE(employee_id, occurred_at)`), `attendance_adjustments` (`correction`, `leave`, `overtime` with `org_self_approval_guard`), `attendance_timesheets` (SHA-256 locked snapshots), and `attendance_requests` (UUID idempotency receipts).
  - `AttendanceAccess`, `AttendanceActions`, `AttendanceReports` (`AttendanceApi`), `AttendanceImport`, `AttendancePage` (`/attendance`), and `AttendanceExportController`.
- **M17 System (`app/Modules/System`)**:
  - `RecordAudit` writing immutable rows to `audit_entries` (`prevent_erp_audit_mutation()`).

### Missing Components Added
- **Schema & Permissions**: Branch geofence configuration (`attendance_branch_geofences`), employee multi-branch authorization (`attendance_employee_branches`), employee mobile device registry (`attendance_employee_devices`), hashed Bearer sessions bound to `users.session_version` (`attendance_mobile_tokens`), immutable GPS evidence (`attendance_punch_metadata`), append-only security/attempt logs (`attendance_event_logs`), HR suspicious review resolutions (`attendance_suspicious_reviews`), and three branch-scoped permissions (`M15.geofence_manage`, `M15.branch_assign`, `M15.security_review`).
- **REST API v1**: Mounted `routes/api.php` in `bootstrap/app.php` with rate limiters in `AppServiceProvider.php`, Bearer + Device middleware (`EnsureMobileAttendanceAuth`), server-side Haversine geofencing (`GeofenceCalculator`), and `MobileAuthController` / `MobileAttendanceController`.
- **HR ERP Dashboard**: Upgraded `AttendancePage` (`/attendance`) with four tabs (`overview`, `timesheet`, `geofencing`, `security`), cross-branch daily CSV export (`GET /attendance/daily-export`), and optional `user_id` linking in `EmployeesPage`.
- **Flutter Mobile Client (`mobile/`)**: Native Android (Kotlin) and iOS (Swift) application supporting Arabic RTL (default) and English LTR.

### Bounded Context Integrity
- `M15 Attendance` executes zero direct SQL queries or writes against `users`, `branches`, or `organization_employees`. All identity, authentication, employee validity, branch directory, and user display-name operations flow exclusively through `OrganizationApi`.
- All timestamps persist in UTC (`timestamptz`) and display in `Africa/Cairo`. Geographic coordinates and radii use PostgreSQL `NUMERIC` and exact server-side Haversine math.

---

## 2. Database Schema Additions

Forward migration: `database/migrations/2026_11_29_100000_create_mobile_geofence_attendance.php`

| Table | Purpose | Immutability / Constraints |
|---|---|---|
| `attendance_branch_geofences` | Per-branch coordinates, radius (default `150`m), max GPS accuracy (default `30.00`m), default shift, anti-fraud toggles | `UNIQUE(branch_id)`, `CHECK(latitude/longitude/radius/accuracy)`, optimistic `version` |
| `attendance_employee_branches` | Authorizes employees to attend at additional branches (or override shift/active state) | `UNIQUE(employee_id, branch_id)`, FK to `organization_employees` & `branches` |
| `attendance_employee_devices` | Tracks employee mobile devices, platform, attestation status, trust state, revocation | `UNIQUE(employee_id, device_uid)`, `CHECK(platform IN ('android','ios'))` |
| `attendance_mobile_tokens` | SHA-256 hashed Bearer tokens bound to `device_id` and `users.session_version` | `UNIQUE(token_hash)`, `revoked_at`, `expires_at` |
| `attendance_punch_metadata` | Immutable GPS coords, accuracy, Haversine distance, geofence snapshot, security flags per punch | `accounting_immutable_record()` trigger (`BEFORE UPDATE OR DELETE`) |
| `attendance_event_logs` | Append-only audit log of logins, punches, rejected attempts, and suspicious flags | `accounting_immutable_record()` trigger (`BEFORE UPDATE OR DELETE`) |
| `attendance_suspicious_reviews` | HR review decisions (`acknowledged`, `escalated`, `false_positive`) linked 1:1 to event logs | `UNIQUE(event_log_id)`, `accounting_immutable_record()` trigger |

---

## 3. REST API v1 Specification (`/api/v1/attendance/`)

All authenticated requests require:
- `Authorization: Bearer <token_id>|<secret>`
- `X-Device-Uid: <device_uid>` (verified with constant-time `hash_equals` against the token's registered device)
- `Accept: application/json`
- `Idempotency-Key: <uuid-v4>` (supported in header or `idempotency_key` JSON body on write requests)

| Method & Endpoint | Auth | Rate Limiter | Description |
|---|---|---|---|
| `POST /api/v1/attendance/auth/login` (alias `POST /api/v1/auth/login`) | Public | `attendance-login` (15/min per IP+email) | Authenticates active verified linked employee, registers/validates device, returns Bearer token & profile |
| `POST /api/v1/attendance/auth/logout` (alias `POST /api/v1/auth/logout`) | Bearer | `attendance-write` (30/min per user) | Revokes current mobile token and logs event |
| `GET /api/v1/attendance/auth/me` | Bearer | `attendance-read` (120/min per user) | Current authenticated user, employee, primary branch, and device |
| `GET /api/v1/attendance/devices` | Bearer | `attendance-read` | Lists employee's registered mobile devices |
| `DELETE /api/v1/attendance/devices/{device}` | Bearer | `attendance-write` | Employee self-revokes a registered device and its tokens |
| `GET /api/v1/attendance/today` | Bearer | `attendance-read` | Today's attendance status, current shift, check-in/out times, worked minutes, authorized locations |
| `GET /api/v1/attendance/locations` | Bearer | `attendance-read` | Employee's authorized branches and active geofence configuration |
| `POST /api/v1/attendance/check-in` | Bearer | `attendance-write` | Server-validated GPS geofence check-in with server timestamp and idempotency |
| `POST /api/v1/attendance/check-out` | Bearer | `attendance-write` | Server-validated GPS geofence check-out closing the open session |
| `GET /api/v1/attendance/history` | Bearer | `attendance-read` | Daily attendance history (`?month=YYYY-MM` or `?from=&to=`) |
| `GET /api/v1/attendance/summary` | Bearer | `attendance-read` | Monthly attendance KPIs (`?month=YYYY-MM`) |
| `GET /api/v1/attendance/exceptions` | Bearer | `attendance-read` | Employee's submitted correction/leave/overtime requests |
| `POST /api/v1/attendance/exception` | Bearer | `attendance-write` | Submits pending adjustment (`correction`, `leave`, `overtime`) for independent HR approval |

### Standard Error Codes
- `401`: `UNAUTHENTICATED`, `TOKEN_INVALID`, `TOKEN_EXPIRED`, `SESSION_REVOKED`, `DEVICE_REVOKED`, `DEVICE_MISMATCH`
- `403`: `UNAUTHORIZED_BRANCH`, `COMPROMISED_DEVICE_DETECTED`, `DEVICE_LIMIT_REACHED`, `DEVICE_REVOKED`, `UNAUTHORIZED_SCHEDULE`
- `409`: `OPEN_SESSION_EXISTS`, `NO_OPEN_SESSION`, `SHIFT_ALREADY_COMPLETED`, `DUPLICATE_REQUEST_KEY_CONFLICT`, `TIMESHEET_LOCKED`, `PENDING_EXCEPTION_EXISTS`
- `422`: `OUTSIDE_GEOFENCE`, `POOR_GPS_ACCURACY`, `MOCK_LOCATION_DETECTED`, `BRANCH_GEOFENCE_NOT_CONFIGURED`, `NO_ACTIVE_SHIFT_SCHEDULE`, `VALIDATION_ERROR`

---

## 4. Security & Anti-Fraud Architecture

1. **Transport & Token Security**:
   - Mobile builds with `APP_ENV=production|staging` reject any non-HTTPS `API_BASE_URL` at startup.
   - Android `network_security_config.xml` and iOS `NSAppTransportSecurity` disable arbitrary cleartext traffic (`cleartextTrafficPermitted="false"`, `NSAllowsArbitraryLoads=false`), permitting HTTP only on loopback `127.0.0.1` / `10.0.2.2` / `localhost` for local development.
   - Tokens are stored in Android EncryptedSharedPreferences / iOS Keychain (`flutter_secure_storage`), persisted server-side solely as SHA-256 hashes, and invalidated immediately whenever an ERP administrator revokes sessions (`users.session_version`), disables the user/employee, or revokes the device.
2. **Server-Side Geofencing & Anti-Fraud**:
   - The client app never authorizes branches or computes authoritative check-in eligibility. The server derives authorized branches from `organization_employees.branch_id` + active `attendance_employee_branches`, calculates Haversine distance (`R = 6,371,000` m), checks GPS `accuracy_meters`, enforces per-branch mock-location and root/jailbreak policies, and evaluates impossible travel speed (`> 250 km/h` between consecutive punches).
   - Native bridges (`MainActivity.kt` on Android, `AppDelegate.swift` on iOS) inspect root/jailbreak indicators, mock-location settings, Play Store / Play Integrity availability (`play_integrity`), and `DCAppAttestService` availability (`app_attest`).
   - **Security Disclosure**: Client-side GPS spoofing (kernel-level modules, external Bluetooth GPS emulators, or rooted/jailbroken hooks) **cannot be prevented 100% on untrusted consumer devices**. To manage residual risk safely, all suspicious or rejected attempts are logged immutably in `attendance_event_logs` and surfaced in HR Security Review (`M15.security_review`), and every check-in/out captures full GPS evidence without ever silently overwriting original punches.
3. **Privacy Guarantee (Zero Background Tracking)**:
   - Neither Android (`AndroidManifest.xml`) nor iOS (`Info.plist`) declares background location permissions (`ACCESS_BACKGROUND_LOCATION` and `NSLocationAlwaysAndWhenInUseUsageDescription` are intentionally omitted). GPS coordinates are requested strictly on demand when the employee initiates verification, check-in, or check-out.

---

## 5. Android Build, Environment Configuration & Direct ERP Distribution

### Build-Time Mobile Configuration (`--dart-define`)
Pass environment values at build time (never commit API secrets or DB credentials into `mobile/`):
```bash
cd mobile
flutter build apk --release \
  --dart-define=APP_ENV=production \
  --dart-define=API_BASE_URL=https://erp.example.com
```
- `APP_ENV`: `development` (allows `http://10.0.2.2:8000` / `http://127.0.0.1:8000` loopback testing only) or `staging` / `production` (`AppConfig.apiBaseUrl` throws `StateError` if `API_BASE_URL` is not `https://`).
- `API_BASE_URL`: Origin of the Laravel ERP server (no trailing slash). Requests append `/api/v1/attendance/...`.

### Backend Configuration Reference (`config/attendance.php` & `.env`)
| Env Variable | Default | Purpose |
|---|---|---|
| `ATTENDANCE_DEFAULT_RADIUS_METERS` | `150` | Initial allowed branch geofence radius (meters) |
| `ATTENDANCE_DEFAULT_MAX_ACCURACY_METERS` | `30.0` | Maximum accepted GPS horizontal accuracy (meters) |
| `ATTENDANCE_MOBILE_TOKEN_TTL_DAYS` | `30` | Mobile Bearer token lifetime before re-login |
| `ATTENDANCE_MAX_DEVICES_PER_EMPLOYEE` | `2` | Max active registered mobile devices per employee |
| `ATTENDANCE_POST_SHIFT_GRACE_MINUTES` | `360` | Window after shift end during which an open check-out remains valid |
| `ATTENDANCE_MAX_PLAUSIBLE_SPEED_KMH` | `250.0` | Speed threshold flagging impossible travel across punches |
| `ATTENDANCE_APK_PATH` | `artifacts/mobile/technical-power-attendance-release.apk` | Server file path streamed by `GET /attendance/mobile-app/download` |
| `ATTENDANCE_APK_FILENAME` | `technical-power-attendance-release.apk` | HTTP `Content-Disposition` filename for ERP APK downloads |

### HR Prerequisites Before Onboarding Employees
1. **Link Employee to ERP Account**: In `/organization/employees` (`M01.employee_manage` + `M01.user_view`), link each active employee record (`organization_employees.user_id`) to an active, verified ERP `users` account (`active = true`, `email_verified_at` set).
2. **Configure Shifts**: Ensure active shifts exist for each operating branch under `/attendance` -> `كشف الموظف والورديات`.
3. **Configure Branch Geofences**: Under `/attendance` -> `النطاق الجغرافي وتعيين الفروع` (`M15.geofence_manage`), set each branch's exact latitude, longitude, allowed radius (`150`m default), max GPS accuracy (`30.00`m default), default shift, and anti-fraud toggles (`block_mock_location`, `block_compromised_device`).
4. **Assign Multi-Branch Staff**: Where an employee operates across additional branches, add active assignments under `attendance_employee_branches` (`M15.branch_assign`). Employees can never choose an unassigned branch manually.

### Release Signing (`mobile/android/key.properties`)
Before distributing any production APK to employees:
1. Generate a private upload/release keystore **outside Git**:
   ```bash
   keytool -genkey -v -keystore /secure/keys/erp-attendance-release.jks -keyalg RSA -keysize 2048 -validity 3650 -alias attendance
   ```
2. Create `mobile/android/key.properties` (git-ignored):
   ```properties
   storePassword=YOUR_KEYSTORE_PASSWORD
   keyPassword=YOUR_KEY_PASSWORD
   keyAlias=attendance
   storeFile=/secure/keys/erp-attendance-release.jks
   ```
3. Build the release-signed APK pointing at the live HTTPS target domain:
   ```bash
   cd mobile
   flutter build apk --release --dart-define=APP_ENV=production --dart-define=API_BASE_URL=https://erp.example.com
   ```
   (When `mobile/android/key.properties` is absent in local verification builds, Gradle falls back to APK Signature Scheme v2 debug signing for internal UAT builds only. Keep the production keystore permanent and backed up offline—re-signing with a different key prevents in-place upgrades on installed phones.)

### Employee Installation Guide (Authenticated ERP Portal Download)
1. **Download Over HTTPS**: Sign in to the ERP web portal (`auth`, `verified`) as an authorized HR operator or active linked employee and open **Attendance** (`/attendance` -> click **تحميل تطبيق الموبايل (APK)** in the page header) or browse directly to `GET /attendance/mobile-app/download`.
   - The ERP streams the binary with `Content-Type: application/vnd.android.package-archive`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, and `X-APK-SHA256`.
   - Optionally confirm the downloaded file's SHA-256 matches the published checksum before installing.
2. **Allow Sideload Install**: On Android, tap the downloaded `.apk` and allow **Install unknown apps** for the browser/file manager when prompted.
3. **Grant Location Permission**: On first launch/check-in, select **While using the app** (**أثناء استخدام التطبيق**) and keep High-Accuracy GPS enabled. Background location is never requested.
4. **Authenticate & Bind Device**: Sign in with the employee's ERP email and password. The server binds up to `ATTENDANCE_MAX_DEVICES_PER_EMPLOYEE` active devices per employee.

### Staging & Production Deployment Sequence
> **Release Hold**: **Do not deploy to production or distribute the APK to employees** until: (a) a real target domain/TLS certificate exists (`APP_URL=https://...`), (b) `mobile/android/key.properties` signs the APK with the company release keystore and matches `API_BASE_URL`, and (c) real-device GPS UAT passes inside and outside an authorized branch.

Aligned with `ops/vps/README.md` and `ops/vps/nginx.conf.template`:
1. Take a coordinated backup of the target PostgreSQL database and private storage before maintenance.
2. Prepare `.env` from `.env.production.example` (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`), and set `ATTENDANCE_APK_PATH` (pointing to a read-only release-signed APK readable by the `electrical-erp` service account outside Git).
3. Run locked dependencies (`composer install --no-dev`), frontend build (`npm run build`), forward migrations (`php artisan migrate --force`, which automatically runs `SyncAdministratorPermissions` on `MigrationsEnded`), and Laravel caches (`php artisan config:cache && php artisan route:cache && php artisan view:cache`). Never run demo seeders in production.
4. Confirm Nginx terminates TLS 1.2/1.3, forwards `Authorization`, `X-Device-Uid`, and `Idempotency-Key` headers cleanly (Nginx passes standard custom headers without underscores by default), and verify `/up` and `GET /attendance` before employee rollout.

---

## 6. iOS Build & Apple Distribution Options (With Realistic Limitations)

> **Important Apple Platform Constraint**: Apple does **not** allow arbitrary, unrestricted `.ipa` sideloading from a public website onto standard employee iPhones without an approved Apple signing and distribution channel.

### Building the iOS Release Archive (macOS + Xcode Required)
On a macOS build host with Xcode installed:
```bash
cd mobile
flutter build ipa --release \
  --export-options-plist=ios/ExportOptions.plist \
  --dart-define=APP_ENV=production \
  --dart-define=API_BASE_URL=https://erp.example.com
```
Copy `mobile/ios/ExportOptions.plist.example` to `mobile/ios/ExportOptions.plist` and set your Apple Developer `teamID` and chosen distribution `method`.

### Supported Apple Distribution Methods & Limitations
1. **Unlisted App on App Store / App Store Connect (`method: app-store-connect`) — Recommended for Mixed/BYOD Staff**:
   - Hosted and signed by Apple; discoverable only via direct private link (not public App Store search).
   - Works on all employee iPhones with zero UDID registration or 90-day expiry. Requires Apple App Review approval.
2. **Apple Business Manager (ABM) Custom Apps (`method: app-store-connect` with Private Organization Assignment)**:
   - Private internal distribution directly to your organization's ABM account; distributed via MDM (Intune, Jamf, Mosyle) or one-time redemption codes. No public visibility.
3. **TestFlight (`method: app-store-connect`)**:
   - Supports up to 10,000 external testers by email/public link. **Limitation**: builds expire after **90 days** and require periodic re-uploads. Suitable for pilot/UAT rollouts, not permanent production.
4. **Ad Hoc Distribution (`method: release-testing` / `ad-hoc`)**:
   - Direct `.ipa` install via Apple Configurator, MDM, or HTTPS manifest (`itms-services://`). **Limitation**: strictly capped at **100 iPhones (UDIDs) per membership year** and requires re-signing when new employees join.
5. **Apple Developer Enterprise Program ($299/year, `method: enterprise`)**:
   - Enables internal company-hosted OTA `.ipa` installation (`itms-services://` manifest over HTTPS) without App Store Review. **Limitation**: Apple enforces strict eligibility (typically 100+ employees, DUNS verification, and exclusive in-house employee-only usage).

---

## 7. Real-Device Field UAT & Troubleshooting Guide

### Required Real-Device Pre-Distribution UAT Protocol
Once the release-signed APK is built for your staging/production HTTPS URL and loaded onto a physical Android device with SIM/Wi-Fi + GPS:
1. Verify **Environment Binding**: Confirm the app reaches `https://<your-domain>/api/v1/attendance/auth/login` over valid TLS and shows the linked employee, shift, and active branch geofences (`GET /today`).
2. Test **Inside Geofence Check-In**: Stand inside the branch's physical `150`m radius with clear sky/Wi-Fi positioning (`accuracy <= 30`m), tap **تسجيل الحضور**, confirm `201` success, Cairo timestamp display, and immutability of metadata in ERP `/attendance`.
3. Test **Outside Geofence Rejection**: Move physically outside `radius_meters` (e.g., `> 200`m away), attempt check-in or check-out, confirm clear `OUTSIDE_GEOFENCE` distance rejection in Arabic/English and check the logged rejected attempt under ERP `/attendance` -> `الاستثناءات والأمان والأجهزة`.
4. Test **Inside Geofence Check-Out**: Return inside the geofence, tap **تسجيل الانصراف**, verify session completion, worked minutes, and matching CSV export row in ERP `/attendance`.

### Troubleshooting Common Operational Errors
| Symptom / Error Code | Root Cause | Resolution |
|---|---|---|
| `OUTSIDE_GEOFENCE` (`422`) | Device GPS coordinates fall outside branch radius (`distance_meters > radius_meters`) | Confirm branch pin lat/lng in ERP `/attendance` (`النطاق الجغرافي`), step outdoors briefly for a clean fix, or widen `radius_meters` for sprawling sites |
| `POOR_GPS_ACCURACY` (`422`) | Reported GPS horizontal accuracy exceeds branch `max_accuracy_meters` (`30.00`m default) | Enable Android Google Location Accuracy / Wi-Fi scanning indoors, wait 5–10 seconds outdoors, and retry **التحقق من الموقع** |
| Permanently denied location | Employee chose "Don't ask again" | Tap **الإعدادات** in the app banner -> Permissions -> Location -> **Allow only while using the app** |
| `UNAUTHORIZED_BRANCH` (`403`) | Employee's primary branch or `attendance_employee_branches` lacks the branch at that location | Assign the branch under `/attendance` -> `النطاق الجغرافي وتعيين الفروع` (`M15.branch_assign`) |
| `OPEN_SESSION_EXISTS` / `NO_OPEN_SESSION` (`409`) | Already checked in without check-out, or attempting check-out with no open punch today | Review **سجل الحضور**; if yesterday's check-out was missed, submit a **تصحيح** (`correction`) request for independent HR approval |
| `MOCK_LOCATION_DETECTED` / `COMPROMISED_DEVICE_DETECTED` | Developer mock-location app active or rooted/unlocked OS detected | Disable mock-location apps in Android Developer Options; HR reviews flagged events under `/attendance` -> Security tab |
| `DEVICE_LIMIT_REACHED` (`403`) or `DEVICE_REVOKED` (`401`) | Employee exceeded `max_active_devices_per_employee` (`2`) or HR/user revoked device | Revoke old phone in Mobile App -> **الأجهزة المسجلة** or ERP `/attendance` -> Security tab -> **إلغاء الجهاز** |
| `SESSION_REVOKED` / `TOKEN_EXPIRED` (`401`) | ERP admin incremented `session_version`, deactivated account/employee, or token aged past 30 days | Log out/in again after HR restores active/verified user + active employee status |
| App refuses to start with `HTTPS is mandatory` / TLS error | Non-HTTPS `API_BASE_URL` compiled with `APP_ENV=production|staging`, or untrusted self-signed cert | Rebuild with valid publicly trusted CA HTTPS URL (`--dart-define=API_BASE_URL=https://...`) |
| Android `INSTALL_FAILED_UPDATE_INCOMPATIBLE` | Trying to install a release-keystore APK over an earlier debug-signed UAT APK | Uninstall the debug-signed UAT build first (`com.technicalpower.erp.erp_attendance`), then install the release-signed APK |

---

## 7B. Local Development & Interactive Verification Setup

### Local Backend & Database Services
- **PostgreSQL 17 Local Cluster**: Runs on `127.0.0.1:5443` serving `erp_elec_new` (development) and `erp_elec_new_test` (isolated PHPUnit test DB).
- **Laravel HTTP Listeners**:
  - LAN phones (`dev.lan.local.json`): `php artisan serve --host=0.0.0.0 --port=8000` (e.g., `http://192.168.1.75:8000`).
  - Android Emulator / local loopback fallback: if `127.0.0.1:8000` is bound on the Windows host by another process, run an uncontested listener via `php artisan serve --host=0.0.0.0 --port=8008`, reachable from Android Emulator at `http://10.0.2.2:8008` and from desktop browsers at `http://127.0.0.1:8008`.
- **Idempotent Local UAT Seed Command**:
  - `php artisan erp:setup-local-attendance-uat` (pass `--reset-geofence` to reset `LOCAL-UAT-BR-01` back to Nasr City `30.0561100, 31.3301200`, radius `150m`). Restricted strictly to `APP_ENV=local` and `DB_DATABASE=erp_elec_new`. Creates synthetic `LOCAL-UAT-BR-01`, `LOCAL-UAT-BR-02`, `hr.uat@local.erp`, `employee1.uat@local.erp`, and `employee2.uat@local.erp` without disturbing existing owner records.

### Flutter Local Configurations & Dynamic Sync
- **Environment Files** under `mobile/config/`:
  - `dev.android-emulator.json` (`http://10.0.2.2:8000`)
  - `dev.ios-simulator.json` (`http://127.0.0.1:8000`)
  - `dev.lan.example.json` / git-ignored `dev.lan.local.json` (`http://<LAN-IP>:8000`)
  - `production.json` & `production.example.json` (`APP_ENV=production`, `API_BASE_URL=https://erp.technicalpower.org`)
- **Debug-Only Cleartext HTTP**: `mobile/android/app/src/debug/res/xml/network_security_config.xml` enables cleartext HTTP solely for debug builds; `mobile/android/app/src/main/res/xml/network_security_config.xml` remains strict HTTPS-only for release APKs.
- **Runtime Dev Endpoint Switcher**: In `APP_ENV=development` only, the Login Screen displays an `API` toggle allowing switches (e.g., `http://10.0.2.2:8008`) without rebuilding; `HttpAttendanceApiClient` resolves `AppConfig.apiV1AttendanceBase` dynamically per request.
- **No-Cache Geofence Sync & Tab Refresh**: `/api/v1/attendance/locations` returns `Cache-Control: no-store, no-cache, must-revalidate, private`. The mobile app refreshes on app resume (`WidgetsBindingObserver`), manual refresh, GPS verification / Authorized Branches modal, and automatically updates `History`, `Exceptions`, and `Devices` tabs on punch state updates or tab switches (`_syncRevision`).

### Interactive Admin GPS Geofence Map
- Accessible directly from `/organization/branches` row actions (`موقع الـ GPS والنطاق الجغرافي` linking to `/attendance?tab=geofencing&geofenceBranch={id}`) or `/attendance?tab=geofencing`.
- Renders a Leaflet map (`[data-erp-geofence-map]`) with draggable branch marker, click-to-place pin, Nominatim address search, browser GPS shortcut, radius slider (`10..2000m`), visual metric `L.circle` geofence preview, and bidirectional manual lat/lng/radius inputs as offline/fallback controls.

---

## 8. Verification Summary (Automated vs Real-Device)

### Automated Checks (Observed in Isolated Test & Build Environment After Final Edits)
- **PHPUnit Attendance & HR Administration Suite** (`tests/Feature/Attendance/MobileAttendanceApiTest.php`, `tests/Feature/Attendance/HrAttendanceAdministrationTest.php` on `erp_elec_new_test`): **25 passed** (`284 assertions`, `19.23s`), covering geofence check-in/out, outside-geofence rejection, unauthorized branch rejection, poor GPS accuracy rejection, mock-location & compromised-device flagging, open-session `409`, idempotent replay vs `409` payload conflict, missing check-out visibility, early pre-shift check-in open session continuity, token expiry / ERP `session_version` revocation / logout invalidation, secondary branch attendance & removal, concurrent PostgreSQL advisory lock serialization, HR self-approval guard & immutable punch preservation, RBAC default-deny + `Administrator` auto-grant, optimistic locking conflict (`409`), interactive Leaflet geofence route/editor checks, `no-store` header verification on `/locations`, UTF-8 CSV export, suspicious event review + device revocation, employee-user linking, factory + double-run `AttendanceDemoSeeder` idempotency, and authenticated binary APK download (`GET /attendance/mobile-app/download`).
- **Laravel Pint**:
  - `php vendor/bin/pint --test app bootstrap/app.php bootstrap/providers.php config database routes tests/Feature tests/Unit`: **passed** (`0` issues across all application, config, database, routing, and PHPUnit suites).
- **Blade View Cache & Vite Production Build**: `php artisan view:cache` and `npm run build` (`vite v8.3.4`) both succeeded (`exit 0`, bundling Leaflet JS/CSS assets cleanly).
- **Flutter Static Analysis & Widget/Unit Tests** (`mobile/test/widget_test.dart`): `flutter analyze --no-pub` reported `No issues found!`; `flutter test` passed **9/9 tests** (including dynamic geofence sync without rebuild, runtime dev API URL switching without client recreation, and automatic History tab refresh after punches/tab switches).
- **Android Release APK Artifact**: Built via `flutter build apk --release --dart-define-from-file=config/production.json` (`APP_ENV=production`, `API_BASE_URL=https://erp.technicalpower.org`, `assembleRelease` exit `0`, `126.6s`), staged at `artifacts/mobile/technical-power-attendance-release.apk` (`52,244,055` bytes / `49.8 MB`, git-ignored) with identical downloadable artifact checksum **SHA-256**: `4999C8FE6A1BEF8C71DA2E4E0B1C8CFB53B8C79A95635F45761B393638F2C8DF`.

### Live Local End-to-End Verification (Simulated Android Emulator GPS + Live Browser)
Executed against local PostgreSQL `erp_elec_new`, Laravel on `http://127.0.0.1:8008` / `http://10.0.2.2:8008`, live Chromium HR session (`hr.uat@local.erp`), and debug APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`) running on WHPX Android 14 Emulator `erp_attendance_pixel` (`emulator-5554`) with simulated GPS (`adb emu geo fix`):
- **Mobile E2E (`employee1.uat@local.erp`, `employee2.uat@local.erp`)**: Verified dev API switching to `http://10.0.2.2:8008`, `employee1` login, Authorized Branches modal (`30.05611, 31.33012`, `150m`), server `OUTSIDE_GEOFENCE` rejection (`1371.5m`), inside-geofence check-in (`22:21`) & check-out (`22:24`), Arabic RTL <-> English LTR toggle, monthly History summary/record view & automatic History reload on tab selection, exception submission (`Traffic delay local UAT test`), registered Android device view, clean logout, dynamic geofence sync without APK rebuild (`30.00741, 31.49132`, `300m`), `employee2` old Nasr City pin rejection (`16435.9m > 300m`), and `employee2` check-in (`22:41`) + check-out (`22:42`) at `219.1m` north of the updated New Cairo pin (outside old `150m`, inside new `300m`).
- **Live HR Admin Browser Verification (`http://127.0.0.1:8008`)**: Verified `/organization/branches` row shortcut -> interactive Leaflet map editor (`?tab=geofencing&geofenceBranch=42`), updating `LOCAL-UAT-BR-01` to `مقر التجمع الخامس المحدث` (`30.0074100, 31.4913200`, `300m`) with post-reload persistence, assigning & removing `employee2`'s secondary branch (`LOCAL-UAT-BR-02`), daily overview (`?tab=overview`, `الحاضرون: 2`), and Security/Exceptions/Devices tab (`?tab=security`).
- **Local `erp_elec_new` Integrity**: Verified all pre-existing non-UAT counts remained intact (`branches: 41`, `users: 143`, `employees: 34`, `shifts: 6`, `punches: 1850`, `adjustments: 120`) alongside the isolated UAT test records.

### Real-Device, Signing & Production Status (Not Executed Here)
- **Physical Android Device Hardware GPS**: **Not run** (`adb devices -l` reported `0` physical USB devices attached; GPS verification above used simulated Android Emulator fixes via `adb emu geo fix`, which must be distinguished from physical field GPS hardware testing). Real handset GPS accuracy, indoor drift, and live HTTPS field walks remain **Pending Field UAT**.
- **Release Signing & Production Server**: `lib/arm64-v8a/libapp.so` inside the Release APK compiles in `https://erp.technicalpower.org` (`APP_ENV=production`). Ensure your server at `https://erp.technicalpower.org` receives the updated Laravel code (`npm run build`, `php artisan migrate --force`, `php artisan optimize:clear`) before staff test login. Note that `mobile/android/key.properties` is absent, so the staged Release APK still uses `CN=Android Debug` fallback signing until the company release keystore is supplied.
- **iOS `.ipa` Build**: Not archived here (Windows host lacks macOS + Xcode).
