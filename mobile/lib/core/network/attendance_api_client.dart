import 'dart:convert';
import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;
import '../config/app_config.dart';
import '../models/attendance_models.dart';
import '../security/device_location_service.dart';
import '../storage/session_storage.dart';

class ApiException implements Exception {
  const ApiException({
    required this.code,
    required this.message,
    required this.statusCode,
    this.details = const {},
  });

  final String code;
  final String message;
  final int statusCode;
  final Map<String, dynamic> details;

  bool get isUnauthorized => statusCode == 401;

  @override
  String toString() => 'ApiException($statusCode, $code): $message';
}

abstract class AttendanceApi {
  Future<TodayAttendanceState> login({
    required String email,
    required String password,
    required DeviceMetadata device,
    required SecurityAssessment security,
  });

  Future<void> logout();
  Future<TodayAttendanceState> fetchToday();
  Future<List<AuthorizedLocation>> fetchLocations();

  Future<PunchActionResult> checkIn({
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  });

  Future<PunchActionResult> checkOut({
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  });

  Future<List<AttendanceDayRecord>> fetchHistory(String month);
  Future<AttendanceMonthSummary> fetchSummary(String month);
  Future<List<AttendanceExceptionItem>> fetchExceptions();

  Future<void> submitException({
    required String workDate,
    required String kind,
    required String reason,
    required String idempotencyKey,
    String? checkInIso,
    String? checkOutIso,
    int? breakMinutes,
    int? overtimeMinutes,
  });

  Future<List<RegisteredDevice>> fetchDevices();
  Future<void> revokeDevice(int deviceId);
}

class HttpAttendanceApiClient implements AttendanceApi {
  HttpAttendanceApiClient({
    required SessionStorage storage,
    required VoidCallback onUnauthorized,
    required String Function() localeCodeProvider,
    http.Client? httpClient,
    String? baseUrl,
  }) : _storage = storage,
       _onUnauthorized = onUnauthorized,
       _localeCodeProvider = localeCodeProvider,
       _client = httpClient ?? http.Client(),
       _explicitBaseUrl = baseUrl;

  final SessionStorage _storage;
  final VoidCallback _onUnauthorized;
  final String Function() _localeCodeProvider;
  final http.Client _client;
  final String? _explicitBaseUrl;

  String get _baseUrl => _explicitBaseUrl ?? AppConfig.apiV1AttendanceBase;

  Future<Map<String, String>> _headers({
    bool authenticated = true,
    String? idempotencyKey,
  }) async {
    final deviceUid = await _storage.getOrCreateDeviceUid();
    final headers = <String, String>{
      'Accept': 'application/json',
      'Content-Type': 'application/json',
      'Accept-Language': _localeCodeProvider(),
      'X-Device-Uid': deviceUid,
    };
    if (idempotencyKey != null) {
      headers['Idempotency-Key'] = idempotencyKey;
    }
    if (authenticated) {
      final token = await _storage.readToken();
      if (token == null || token.isEmpty) {
        _onUnauthorized();
        throw const ApiException(
          code: 'UNAUTHENTICATED',
          message: 'Session missing',
          statusCode: 401,
        );
      }
      headers['Authorization'] = 'Bearer $token';
    }
    return headers;
  }

  Future<Map<String, dynamic>> _decodeResponse(http.Response response) async {
    Map<String, dynamic> body;
    try {
      body = jsonDecode(response.body) as Map<String, dynamic>;
    } catch (_) {
      throw ApiException(
        code: 'INVALID_SERVER_RESPONSE',
        message: 'Unexpected server response (${response.statusCode})',
        statusCode: response.statusCode,
      );
    }

    if (response.statusCode == 401) {
      await _storage.clearToken();
      _onUnauthorized();
    }

    if (response.statusCode < 200 ||
        response.statusCode >= 300 ||
        body['success'] == false) {
      final err = (body['error'] as Map<String, dynamic>?) ?? const {};
      final rawDetails = err['details'];
      throw ApiException(
        code: (err['code'] ?? 'API_ERROR').toString(),
        message: (err['message'] ?? 'Request failed').toString(),
        statusCode: response.statusCode,
        details: rawDetails is Map<String, dynamic> ? rawDetails : const {},
      );
    }

    return body;
  }

  @override
  Future<TodayAttendanceState> login({
    required String email,
    required String password,
    required DeviceMetadata device,
    required SecurityAssessment security,
  }) async {
    final deviceUid = await _storage.getOrCreateDeviceUid();
    final response = await _client
        .post(
          Uri.parse('$_baseUrl/auth/login'),
          headers: await _headers(authenticated: false),
          body: jsonEncode({
            'email': email.trim(),
            'password': password,
            'device_uid': deviceUid,
            'device_name': device.deviceName,
            'platform': device.platform,
            'os_version': device.osVersion,
            'app_version': device.appVersion,
            'attestation_provider': security.attestationProvider,
            'attestation_token': security.attestationToken,
            'is_rooted_or_jailbroken': security.isRootedOrJailbroken,
          }),
        )
        .timeout(const Duration(seconds: 20));

    final body = await _decodeResponse(response);
    final data = body['data'] as Map<String, dynamic>;
    final token = (data['token'] ?? '').toString();
    await _storage.saveToken(token);
    return fetchToday();
  }

  @override
  Future<void> logout() async {
    try {
      final token = await _storage.readToken();
      if (token != null && token.isNotEmpty) {
        await _client
            .post(
              Uri.parse('$_baseUrl/auth/logout'),
              headers: await _headers(authenticated: true),
            )
            .timeout(const Duration(seconds: 15));
      }
    } finally {
      await _storage.clearToken();
    }
  }

  @override
  Future<TodayAttendanceState> fetchToday() async {
    final response = await _client
        .get(
          Uri.parse('$_baseUrl/today'),
          headers: await _headers(authenticated: true),
        )
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    return TodayAttendanceState.fromJson(body['data'] as Map<String, dynamic>);
  }

  @override
  Future<List<AuthorizedLocation>> fetchLocations() async {
    final response = await _client
        .get(
          Uri.parse('$_baseUrl/locations'),
          headers: await _headers(authenticated: true),
        )
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    final data = body['data'] as Map<String, dynamic>;
    return (data['locations'] as List<dynamic>? ?? const [])
        .map((e) => AuthorizedLocation.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  @override
  Future<PunchActionResult> checkIn({
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  }) async {
    return _submitPunch(
      endpoint: 'check-in',
      latitude: latitude,
      longitude: longitude,
      accuracyMeters: accuracyMeters,
      idempotencyKey: idempotencyKey,
      isMockLocation: isMockLocation,
      security: security,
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
    return _submitPunch(
      endpoint: 'check-out',
      latitude: latitude,
      longitude: longitude,
      accuracyMeters: accuracyMeters,
      idempotencyKey: idempotencyKey,
      isMockLocation: isMockLocation,
      security: security,
    );
  }

  Future<PunchActionResult> _submitPunch({
    required String endpoint,
    required double latitude,
    required double longitude,
    required double accuracyMeters,
    required String idempotencyKey,
    required bool isMockLocation,
    required SecurityAssessment security,
  }) async {
    final response = await _client
        .post(
          Uri.parse('$_baseUrl/$endpoint'),
          headers: await _headers(
            authenticated: true,
            idempotencyKey: idempotencyKey,
          ),
          body: jsonEncode({
            'latitude': latitude,
            'longitude': longitude,
            'accuracy_meters': accuracyMeters,
            'idempotency_key': idempotencyKey,
            'is_mock_location': isMockLocation,
            'is_rooted_or_jailbroken': security.isRootedOrJailbroken,
            'attestation_provider': security.attestationProvider,
            'attestation_token': security.attestationToken,
          }),
        )
        .timeout(const Duration(seconds: 25));

    final body = await _decodeResponse(response);
    return PunchActionResult.fromJson(body['data'] as Map<String, dynamic>);
  }

  @override
  Future<List<AttendanceDayRecord>> fetchHistory(String month) async {
    final uri = Uri.parse(
      '$_baseUrl/history',
    ).replace(queryParameters: {'month': month});
    final response = await _client
        .get(uri, headers: await _headers(authenticated: true))
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    final data = body['data'] as Map<String, dynamic>;
    return (data['records'] as List<dynamic>? ?? const [])
        .map((e) => AttendanceDayRecord.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  @override
  Future<AttendanceMonthSummary> fetchSummary(String month) async {
    final uri = Uri.parse(
      '$_baseUrl/summary',
    ).replace(queryParameters: {'month': month});
    final response = await _client
        .get(uri, headers: await _headers(authenticated: true))
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    return AttendanceMonthSummary.fromJson(
      body['data'] as Map<String, dynamic>,
    );
  }

  @override
  Future<List<AttendanceExceptionItem>> fetchExceptions() async {
    final response = await _client
        .get(
          Uri.parse('$_baseUrl/exceptions'),
          headers: await _headers(authenticated: true),
        )
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    final data = body['data'] as Map<String, dynamic>;
    return (data['exceptions'] as List<dynamic>? ?? const [])
        .map(
          (e) => AttendanceExceptionItem.fromJson(e as Map<String, dynamic>),
        )
        .toList();
  }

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
  }) async {
    final payload = <String, dynamic>{
      'work_date': workDate,
      'kind': kind,
      'reason': reason,
      'idempotency_key': idempotencyKey,
    };
    if (kind == 'correction') {
      payload['check_in'] = checkInIso;
      payload['check_out'] = checkOutIso;
      payload['break_minutes'] = breakMinutes ?? 0;
    } else if (kind == 'overtime') {
      payload['minutes'] = overtimeMinutes;
    }

    final response = await _client
        .post(
          Uri.parse('$_baseUrl/exception'),
          headers: await _headers(
            authenticated: true,
            idempotencyKey: idempotencyKey,
          ),
          body: jsonEncode(payload),
        )
        .timeout(const Duration(seconds: 20));

    await _decodeResponse(response);
  }

  @override
  Future<List<RegisteredDevice>> fetchDevices() async {
    final response = await _client
        .get(
          Uri.parse('$_baseUrl/devices'),
          headers: await _headers(authenticated: true),
        )
        .timeout(const Duration(seconds: 20));
    final body = await _decodeResponse(response);
    final data = body['data'] as Map<String, dynamic>;
    return (data['devices'] as List<dynamic>? ?? const [])
        .map((e) => RegisteredDevice.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  @override
  Future<void> revokeDevice(int deviceId) async {
    final response = await _client
        .delete(
          Uri.parse('$_baseUrl/devices/$deviceId'),
          headers: await _headers(authenticated: true),
        )
        .timeout(const Duration(seconds: 20));
    await _decodeResponse(response);
  }
}
