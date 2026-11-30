import 'dart:convert';

import 'package:erp_attendance/app.dart';
import 'package:erp_attendance/core/config/app_config.dart';
import 'package:erp_attendance/core/models/attendance_models.dart';
import 'package:erp_attendance/core/network/attendance_api_client.dart';
import 'package:erp_attendance/core/security/device_location_service.dart';
import 'package:erp_attendance/core/storage/session_storage.dart';
import 'package:erp_attendance/features/history/attendance_history_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

class FakeSessionStorage implements SessionStorage {
  FakeSessionStorage({
    String? initialToken,
    String initialLanguage = 'ar',
    String deviceUid = 'tp-test-device-001',
  }) : _token = initialToken,
       _language = initialLanguage,
       _deviceUid = deviceUid;

  String? _token;
  String _language;
  String? _devApiBaseUrl;
  final String _deviceUid;

  @override
  Future<void> clearToken() async {
    _token = null;
  }

  @override
  Future<String> getOrCreateDeviceUid() async => _deviceUid;

  @override
  Future<String?> readDevApiBaseUrl() async => _devApiBaseUrl;

  @override
  Future<String> readLanguageCode() async => _language;

  @override
  Future<String?> readToken() async => _token;

  @override
  Future<void> saveDevApiBaseUrl(String? url) async {
    _devApiBaseUrl = (url == null || url.trim().isEmpty) ? null : url.trim();
  }

  @override
  Future<void> saveLanguageCode(String code) async {
    _language = code == 'en' ? 'en' : 'ar';
  }

  @override
  Future<void> saveToken(String token) async {
    _token = token;
  }
}

class FakeLocationSecurityService implements LocationSecurityService {
  FakeLocationSecurityService({
    DeviceMetadata? deviceMetadata,
    SecurityAssessment? securityAssessment,
    GpsVerificationReading? nextReading,
  }) : _deviceMetadata =
           deviceMetadata ??
           const DeviceMetadata(
             deviceName: 'Pixel 8 Test',
             platform: 'android',
             osVersion: 'Android 14',
             appVersion: '1.0.0+1',
           ),
       _securityAssessment =
           securityAssessment ??
           const SecurityAssessment(
             isRootedOrJailbroken: false,
             legacyMockSetting: false,
             attestationProvider: 'unverified',
           ),
       _nextReading = nextReading;

  DeviceMetadata _deviceMetadata;
  final SecurityAssessment _securityAssessment;
  GpsVerificationReading? _nextReading;
  int openSettingsCalls = 0;

  void setDeviceMetadata(DeviceMetadata metadata) {
    _deviceMetadata = metadata;
  }

  void setNextReading(GpsVerificationReading reading) {
    _nextReading = reading;
  }

  @override
  Future<SecurityAssessment> assessDeviceSecurity() async =>
      _securityAssessment;

  @override
  Future<GpsVerificationReading> captureGpsForAttendance(
    List<AuthorizedLocation> authorizedLocations,
  ) async {
    if (_nextReading != null) {
      return _nextReading!;
    }
    final primary = authorizedLocations.isNotEmpty
        ? authorizedLocations.first
        : null;
    return GpsVerificationReading(
      outcome: GpsCaptureOutcome.success,
      securityAssessment: _securityAssessment,
      latitude: 30.0444,
      longitude: 31.2357,
      accuracyMeters: 10.0,
      nearestAuthorizedBranch: primary,
      previewDistanceMeters: 12.0,
      isWithinPreviewRadius: true,
      isPreviewAccuracyAcceptable: true,
    );
  }

  @override
  Future<DeviceMetadata> getDeviceMetadata() async => _deviceMetadata;

  @override
  Future<void> openAppLocationSettings() async {
    openSettingsCalls++;
  }
}

class FakeAttendanceApi implements AttendanceApi {
  FakeAttendanceApi({
    required this.storage,
    required this.onUnauthorized,
    required this.localeCodeProvider,
    TodayAttendanceState? initialToday,
  }) : _today = initialToday ?? buildTodayState();

  final SessionStorage storage;
  final VoidCallback onUnauthorized;
  final String Function() localeCodeProvider;

  TodayAttendanceState _today;
  int loginCalls = 0;
  int fetchHistoryCalls = 0;
  int fetchSummaryCalls = 0;
  List<AttendanceDayRecord> _historyRecords = const [];
  AttendanceMonthSummary? _summaryOverride;

  void setTodayState(TodayAttendanceState next) {
    _today = next;
  }

  void setHistoryData(
    List<AttendanceDayRecord> records, [
    AttendanceMonthSummary? summary,
  ]) {
    _historyRecords = records;
    _summaryOverride = summary;
  }

  int checkInCalls = 0;
  int checkOutCalls = 0;
  ApiException? checkInException;
  ApiException? checkOutException;
  bool triggerUnauthorizedOnCheckIn = false;

  static TodayAttendanceState buildTodayState({
    String status = 'not_checked_in',
    bool isCheckedIn = false,
    bool canCheckIn = true,
    bool canCheckOut = false,
    String? checkInAt,
    String? checkOutAt,
    int workedMinutes = 0,
    int lateMinutes = 0,
  }) {
    return TodayAttendanceState(
      todayDate: '2026-11-15',
      employee: const EmployeeProfile(
        id: 7,
        code: 'EMP-101',
        name: 'أحمد محمد',
        branchId: 1,
        jobTitle: 'مهندس كهرباء',
      ),
      primaryBranch: const BranchSummary(
        id: 1,
        code: 'BR-CAI',
        name: 'الفرع الرئيسي - القاهرة',
        address: 'مدينة نصر',
      ),
      authorizedLocations: const [
        AuthorizedLocation(
          branchId: 1,
          branchCode: 'BR-CAI',
          branchName: 'الفرع الرئيسي - القاهرة',
          isPrimary: true,
          geofenceConfigured: true,
          locationName: 'مقر القاهرة',
          latitude: 30.0444,
          longitude: 31.2357,
          radiusMeters: 150,
          maxAccuracyMeters: 30,
          active: true,
        ),
        AuthorizedLocation(
          branchId: 2,
          branchCode: 'BR-ALX',
          branchName: 'فرع الإسكندرية',
          isPrimary: false,
          geofenceConfigured: true,
          locationName: 'مقر سموحة',
          latitude: 31.2001,
          longitude: 29.9187,
          radiusMeters: 200,
          maxAccuracyMeters: 35,
          active: true,
        ),
      ],
      currentShift: const ShiftSummary(
        id: 3,
        scheduleId: 11,
        name: 'الوردية الصباحية',
        workDate: '2026-11-15',
        startTime: '09:00',
        endTime: '17:00',
        graceMinutes: 15,
      ),
      status: status,
      isCheckedIn: isCheckedIn,
      canCheckIn: canCheckIn,
      canCheckOut: canCheckOut,
      checkInAt: checkInAt,
      checkOutAt: checkOutAt,
      workedMinutes: workedMinutes,
      lateMinutes: lateMinutes,
    );
  }

  @override
  Future<TodayAttendanceState> login({
    required String email,
    required String password,
    required DeviceMetadata device,
    required SecurityAssessment security,
  }) async {
    loginCalls++;
    await storage.saveToken('1|fake-bearer-token');
    return _today;
  }

  @override
  Future<void> logout() async {
    await storage.clearToken();
  }

  @override
  Future<TodayAttendanceState> fetchToday() async => _today;

  @override
  Future<List<AuthorizedLocation>> fetchLocations() async =>
      _today.authorizedLocations;

  @override
  Future<PunchActionResult> checkIn({
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  }) async {
    checkInCalls++;
    if (triggerUnauthorizedOnCheckIn) {
      await storage.clearToken();
      onUnauthorized();
      throw const ApiException(
        code: 'TOKEN_EXPIRED',
        message: 'انتهت صلاحية الجلسة؛ يرجى تسجيل الدخول مجددًا.',
        statusCode: 401,
      );
    }
    if (checkInException != null) {
      throw checkInException!;
    }
    const occurredAt = '2026-11-15T07:05:00Z'; // 09:05 Africa/Cairo
    _today = buildTodayState(
      status: 'checked_in',
      isCheckedIn: true,
      canCheckIn: false,
      canCheckOut: true,
      checkInAt: occurredAt,
      workedMinutes: 0,
    );
    return PunchActionResult(
      punchId: 101,
      kind: 'in',
      occurredAt: occurredAt,
      branchName: _today.primaryBranch.name,
      distanceMeters: 12.0,
      idempotentReplay: false,
      today: _today,
    );
  }

  @override
  Future<PunchActionResult> checkOut({
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  }) async {
    checkOutCalls++;
    if (checkOutException != null) {
      throw checkOutException!;
    }
    const checkInAt = '2026-11-15T07:05:00Z'; // 09:05 Africa/Cairo
    const checkOutAt = '2026-11-15T15:05:00Z'; // 17:05 Africa/Cairo
    _today = buildTodayState(
      status: 'completed',
      isCheckedIn: false,
      canCheckIn: false,
      canCheckOut: false,
      checkInAt: checkInAt,
      checkOutAt: checkOutAt,
      workedMinutes: 480,
    );
    return PunchActionResult(
      punchId: 102,
      kind: 'out',
      occurredAt: checkOutAt,
      branchName: _today.primaryBranch.name,
      distanceMeters: 10.0,
      idempotentReplay: false,
      today: _today,
    );
  }

  @override
  Future<List<AttendanceDayRecord>> fetchHistory(String month) async {
    fetchHistoryCalls++;
    return _historyRecords;
  }

  @override
  Future<AttendanceMonthSummary> fetchSummary(String month) async {
    fetchSummaryCalls++;
    return _summaryOverride ??
        AttendanceMonthSummary(
          month: month,
          presentDays: 0,
          lateDays: 0,
          absentDays: 0,
          leaveDays: 0,
          missingCheckouts: 0,
          totalWorkedMinutes: 0,
          totalLateMinutes: 0,
        );
  }

  @override
  Future<List<AttendanceExceptionItem>> fetchExceptions() async => const [];

  @override
  Future<void> submitException({
    required String workDate,
    required String kind,
    required String reason,
    required String idempotencyKey,
    String? checkInIso,
    String? checkOutIso,
    int? breakMinutes,
    int? overtimeMinutes,
  }) async {}

  @override
  Future<List<RegisteredDevice>> fetchDevices() async => const [];

  @override
  Future<void> revokeDevice(int deviceId) async {}
}

void main() {
  testWidgets(
    '1. Login validation, Arabic RTL default, English LTR toggle, and transition to Home Dashboard',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage();
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      // Default is Arabic RTL
      expect(find.text('بوابة الحضور الذكية'), findsOneWidget);
      expect(
        Directionality.of(tester.element(find.text('بوابة الحضور الذكية'))),
        TextDirection.rtl,
      );

      // Empty submit triggers validation errors
      await tester.tap(find.byKey(const Key('login_submit_button')));
      await tester.pumpAndSettle();
      expect(find.text('أدخل البريد الإلكتروني الصحيح.'), findsOneWidget);
      expect(find.text('أدخل كلمة المرور.'), findsOneWidget);
      expect(api.loginCalls, 0);

      // Toggle to English LTR
      await tester.tap(find.byKey(const Key('login_language_toggle')));
      await tester.pumpAndSettle();
      expect(find.text('TP Attendance'), findsOneWidget);
      expect(find.text('Employee Sign In'), findsOneWidget);
      expect(
        Directionality.of(tester.element(find.text('TP Attendance'))),
        TextDirection.ltr,
      );

      // Enter valid credentials and sign in
      await tester.enterText(
        find.byKey(const Key('login_email_field')),
        'ahmed@example.com',
      );
      await tester.enterText(
        find.byKey(const Key('login_password_field')),
        'Secret@123',
      );
      await tester.tap(find.byKey(const Key('login_submit_button')));
      await tester.pumpAndSettle();

      expect(api.loginCalls, 1);
      expect(find.byKey(const Key('check_in_button')), findsOneWidget);
      expect(find.text('أحمد محمد'), findsOneWidget);
    },
  );

  testWidgets(
    '2. Home Dashboard displays employee profile, shift, metrics, and Authorized Branches modal with no manual branch selector',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|active-token');
      final location = FakeLocationSecurityService();

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) => FakeAttendanceApi(
                storage: storage,
                onUnauthorized: onUnauthorized,
                localeCodeProvider: localeCodeProvider,
                initialToday: FakeAttendanceApi.buildTodayState(
                  status: 'completed',
                  canCheckIn: false,
                  canCheckOut: false,
                  checkInAt: '2026-11-15T07:05:00Z',
                  checkOutAt: '2026-11-15T15:10:00Z',
                  workedMinutes: 485,
                ),
              ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('أحمد محمد'), findsOneWidget);
      expect(find.textContaining('EMP-101'), findsOneWidget);
      expect(find.textContaining('الفرع الرئيسي - القاهرة'), findsOneWidget);
      expect(
        find.textContaining('الوردية الصباحية (09:00 – 17:00)'),
        findsOneWidget,
      );
      expect(find.text('09:05'), findsOneWidget);
      expect(find.text('17:10'), findsOneWidget);
      expect(find.text('8 س 5 د'), findsOneWidget);

      // Confirm no manual branch dropdown/selector exists on the dashboard
      expect(find.byType(DropdownButton<int>), findsNothing);
      expect(find.byType(DropdownButtonFormField<int>), findsNothing);

      // Open Authorized Branches modal
      await tester.tap(find.byKey(const Key('view_authorized_branches_btn')));
      await tester.pumpAndSettle();

      expect(find.text('مواقع العمل المصرح بها'), findsOneWidget);
      expect(
        find.text('يتم التحقق من الفرع المصرح به تلقائيًا عبر الخادم'),
        findsOneWidget,
      );
      expect(find.text('فرع الإسكندرية'), findsOneWidget);
    },
  );

  testWidgets(
    '3. Android and iOS location permission denied and deniedForever show error feedback and open-settings without calling checkIn API',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|active-token');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      // Android permissionDenied
      location.setDeviceMetadata(
        const DeviceMetadata(
          deviceName: 'Samsung S24',
          platform: 'android',
          osVersion: 'Android 14',
          appVersion: '1.0.0+1',
        ),
      );
      location.setNextReading(
        const GpsVerificationReading(
          outcome: GpsCaptureOutcome.permissionDenied,
          securityAssessment: SecurityAssessment(
            isRootedOrJailbroken: false,
            legacyMockSetting: false,
            attestationProvider: 'play_integrity',
          ),
        ),
      );

      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(api.checkInCalls, 0);
      expect(find.byKey(const Key('punch_feedback_banner')), findsOneWidget);
      expect(
        find.text('تم رفض إذن الموقع؛ فعّل إذن الموقع للمتابعة.'),
        findsNWidgets(2),
      );

      // iOS permissionDeniedForever shows open-settings action
      location.setDeviceMetadata(
        const DeviceMetadata(
          deviceName: 'iPhone 15 Pro',
          platform: 'ios',
          osVersion: 'iOS 17.5',
          appVersion: '1.0.0+1',
        ),
      );
      location.setNextReading(
        const GpsVerificationReading(
          outcome: GpsCaptureOutcome.permissionDeniedForever,
          securityAssessment: SecurityAssessment(
            isRootedOrJailbroken: false,
            legacyMockSetting: false,
            attestationProvider: 'app_attest',
          ),
        ),
      );

      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(api.checkInCalls, 0);
      expect(
        find.text('تم حظر إذن الموقع نهائيًا؛ افتح إعدادات التطبيق لتفعيله.'),
        findsNWidgets(2),
      );
      expect(find.text('الإعدادات'), findsOneWidget);

      await tester.ensureVisible(find.text('الإعدادات'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('الإعدادات'));
      await tester.pumpAndSettle();
      expect(location.openSettingsCalls, 1);
    },
  );

  testWidgets(
    '4. Poor GPS accuracy, outside geofence previews, and server OUTSIDE_GEOFENCE / POOR_GPS_ACCURACY errors render banners',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|active-token');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      final branch = api._today.authorizedLocations.first;
      const security = SecurityAssessment(
        isRootedOrJailbroken: false,
        legacyMockSetting: false,
        attestationProvider: 'unverified',
      );

      // Poor GPS accuracy preview
      location.setNextReading(
        GpsVerificationReading(
          outcome: GpsCaptureOutcome.success,
          securityAssessment: security,
          latitude: 30.0444,
          longitude: 31.2357,
          accuracyMeters: 65.0,
          nearestAuthorizedBranch: branch,
          previewDistanceMeters: 5.0,
          isWithinPreviewRadius: true,
          isPreviewAccuracyAcceptable: false,
        ),
      );

      await tester.ensureVisible(find.byKey(const Key('verify_gps_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('verify_gps_button')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('gps_status_banner')), findsOneWidget);
      expect(
        find.text('دقة GPS غير كافية (65.0 م / الحد 30 م)'),
        findsOneWidget,
      );

      // Outside geofence preview
      location.setNextReading(
        GpsVerificationReading(
          outcome: GpsCaptureOutcome.success,
          securityAssessment: security,
          latitude: 30.0490,
          longitude: 31.2357,
          accuracyMeters: 10.0,
          nearestAuthorizedBranch: branch,
          previewDistanceMeters: 512.3,
          isWithinPreviewRadius: false,
          isPreviewAccuracyAcceptable: true,
        ),
      );

      await tester.ensureVisible(find.byKey(const Key('verify_gps_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('verify_gps_button')));
      await tester.pumpAndSettle();
      expect(find.textContaining('خارج النطاق المسموح'), findsOneWidget);

      // Server OUTSIDE_GEOFENCE error banner on check-in
      api.checkInException = const ApiException(
        code: 'OUTSIDE_GEOFENCE',
        message: 'أنت خارج النطاق الجغرافي المسموح للفرع (512.3 م).',
        statusCode: 422,
      );
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('punch_feedback_banner')), findsOneWidget);
      expect(
        find.text('أنت خارج النطاق الجغرافي المسموح للفرع (512.3 م).'),
        findsOneWidget,
      );

      // Server POOR_GPS_ACCURACY error banner on check-in
      api.checkInException = const ApiException(
        code: 'POOR_GPS_ACCURACY',
        message: 'دقة إشارة GPS الحالية (65.0 م) غير كافية.',
        statusCode: 422,
      );
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(
        find.text('دقة إشارة GPS الحالية (65.0 م) غير كافية.'),
        findsOneWidget,
      );
    },
  );

  testWidgets(
    '5. Successful Check-In updates state to checked_in and enables Check-Out; Check-Out updates check-out time and working hours',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|active-token');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      // Initially Check-Out is disabled
      final initialCheckOutBtn = tester.widget<FilledButton>(
        find.byKey(const Key('check_out_button')),
      );
      expect(initialCheckOutBtn.onPressed, isNull);

      // Tap Check-In
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(api.checkInCalls, 1);
      expect(find.text('على رأس العمل'), findsOneWidget);
      expect(find.text('09:05'), findsOneWidget);
      expect(find.byKey(const Key('punch_feedback_banner')), findsOneWidget);

      // Ensure action buttons remain built after feedback banner expands layout
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_out_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      // Check-In is now disabled and Check-Out is enabled
      expect(
        tester
            .widget<FilledButton>(find.byKey(const Key('check_in_button')))
            .onPressed,
        isNull,
      );
      expect(
        tester
            .widget<FilledButton>(find.byKey(const Key('check_out_button')))
            .onPressed,
        isNotNull,
      );

      // Tap Check-Out
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_out_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_out_button')));
      await tester.pumpAndSettle();

      expect(api.checkOutCalls, 1);
      expect(find.text('17:05'), findsOneWidget);
      expect(find.text('8 س'), findsOneWidget);
      expect(find.text('حاضر / مكتمل'), findsOneWidget);
    },
  );

  testWidgets(
    '6. Expired token / 401 unauthorized callback clears session and returns to Login Screen with session_expired_banner',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|expired-token');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                api.triggerUnauthorizedOnCheckIn = true;
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      expect(await storage.readToken(), '1|expired-token');
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(await storage.readToken(), isNull);
      expect(find.byKey(const Key('login_submit_button')), findsOneWidget);
      expect(
        find.text(
          'انتهت صلاحية الجلسة أو تم إلغاؤها؛ يرجى تسجيل الدخول مجددًا.',
        ),
        findsOneWidget,
      );
    },
  );

  testWidgets(
    '7. Refreshing syncs updated branch geofence coordinates and radius dynamically without app rebuild',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: '1|sync-token');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      // Update server-side branch coordinates and radius cleanly
      const updatedBranch = AuthorizedLocation(
        branchId: 1,
        branchCode: 'BR-CAI',
        branchName: 'الفرع الرئيسي - القاهرة',
        isPrimary: true,
        geofenceConfigured: true,
        locationName: 'التجمع الخامس',
        latitude: 30.00741,
        longitude: 31.49132,
        radiusMeters: 300,
        maxAccuracyMeters: 30,
        active: true,
      );
      final current = FakeAttendanceApi.buildTodayState();
      api.setTodayState(
        TodayAttendanceState(
          todayDate: current.todayDate,
          employee: current.employee,
          primaryBranch: current.primaryBranch,
          authorizedLocations: const [updatedBranch],
          currentShift: current.currentShift,
          status: current.status,
          isCheckedIn: current.isCheckedIn,
          canCheckIn: current.canCheckIn,
          canCheckOut: current.canCheckOut,
          workedMinutes: current.workedMinutes,
          lateMinutes: current.lateMinutes,
        ),
      );

      await tester.tap(find.byKey(const Key('appbar_refresh_btn')));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('view_authorized_branches_btn')));
      await tester.pumpAndSettle();

      expect(find.textContaining('30.00741, 31.49132'), findsOneWidget);
      expect(find.textContaining('300'), findsWidgets);
    },
  );

  test(
    '8. HttpAttendanceApiClient picks up runtime dev API URL override without recreating client',
    () async {
      addTearDown(() => AppConfig.setDevBaseUrlOverride(null));
      AppConfig.setDevBaseUrlOverride(null);

      final storage = FakeSessionStorage(initialToken: '1|runtime-url-token');
      final capturedUris = <Uri>[];
      final mockHttp = MockClient((request) async {
        capturedUris.add(request.url);
        return http.Response(
          jsonEncode({
            'success': true,
            'data': {'locations': []},
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      });

      final client = HttpAttendanceApiClient(
        storage: storage,
        onUnauthorized: () {},
        localeCodeProvider: () => 'ar',
        httpClient: mockHttp,
        baseUrl: null,
      );

      final defaultBaseUrl = AppConfig.apiBaseUrl;
      await client.fetchLocations();
      expect(capturedUris, hasLength(1));
      expect(
        capturedUris[0].toString(),
        startsWith('$defaultBaseUrl/api/v1/attendance/locations'),
      );

      AppConfig.setDevBaseUrlOverride('http://10.0.2.2:8008');
      await client.fetchLocations();
      expect(capturedUris, hasLength(2));
      expect(
        capturedUris[1].toString(),
        startsWith('http://10.0.2.2:8008/api/v1/attendance/locations'),
      );
    },
  );

  testWidgets(
    '9. Switching to History tab or checking in auto-refreshes attendance history without manual swipe',
    (WidgetTester tester) async {
      final storage = FakeSessionStorage(initialToken: 'tok-9');
      final location = FakeLocationSecurityService();
      late FakeAttendanceApi api;

      await tester.pumpWidget(
        ErpAttendanceApp(
          storage: storage,
          locationService: location,
          apiFactory:
              ({
                required storage,
                required onUnauthorized,
                required localeCodeProvider,
              }) {
                api = FakeAttendanceApi(
                  storage: storage,
                  onUnauthorized: onUnauthorized,
                  localeCodeProvider: localeCodeProvider,
                );
                return api;
              },
        ),
      );
      await tester.pumpAndSettle();

      // Initial mount triggers one summary/history fetch with empty records
      expect(api.fetchSummaryCalls, 1);
      expect(api.fetchHistoryCalls, 1);

      // Simulate server history reflecting the check-in once check-in executes
      api.setHistoryData(
        const [
          AttendanceDayRecord(
            scheduleId: 11,
            workDate: '2026-11-15',
            shiftName: 'الوردية الصباحية',
            workedMinutes: 0,
            lateMinutes: 0,
            missingPunch: false,
            absent: false,
            leave: false,
            status: 'checked_in',
            checkIn: '2026-11-15T07:05:00Z',
            checkInBranch: 'الفرع الرئيسي - القاهرة',
          ),
        ],
        const AttendanceMonthSummary(
          month: '2026-11',
          presentDays: 1,
          lateDays: 0,
          absentDays: 0,
          leaveDays: 0,
          missingCheckouts: 0,
          totalWorkedMinutes: 0,
          totalLateMinutes: 0,
        ),
      );

      // Tap Check-In on Home Dashboard -> increments refreshSignal
      await tester.scrollUntilVisible(
        find.byKey(const Key('check_in_button')),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('check_in_button')));
      await tester.pumpAndSettle();

      expect(api.checkInCalls, 1);
      expect(api.fetchSummaryCalls, 2);
      expect(api.fetchHistoryCalls, 2);

      // Switch to History ('السجل') tab -> increments refreshSignal again without manual swipe
      await tester.tap(find.text('السجل'));
      await tester.pumpAndSettle();

      expect(api.fetchSummaryCalls, 3);
      expect(api.fetchHistoryCalls, 3);

      final historyScrollable = find
          .descendant(
            of: find.byType(AttendanceHistoryScreen),
            matching: find.byType(Scrollable),
          )
          .first;
      await tester.scrollUntilVisible(
        find.text('2026-11-15 · الوردية الصباحية'),
        150,
        scrollable: historyScrollable,
      );
      await tester.pumpAndSettle();

      expect(find.text('2026-11-15 · الوردية الصباحية'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.text('وقت الحضور: 09:05'),
        150,
        scrollable: historyScrollable,
      );
      await tester.pumpAndSettle();
      expect(find.text('وقت الحضور: 09:05'), findsOneWidget);
    },
  );
}
