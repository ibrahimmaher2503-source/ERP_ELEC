import 'package:flutter/foundation.dart';

class AppConfig {
  static const String appEnv = String.fromEnvironment(
    'APP_ENV',
    defaultValue: 'development',
  );

  static const String rawApiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: '',
  );

  static String? _devBaseUrlOverride;

  static bool get isDevelopment => appEnv.toLowerCase() == 'development';

  static void setDevBaseUrlOverride(String? url) {
    if (!isDevelopment) {
      _devBaseUrlOverride = null;
      return;
    }
    final trimmed = url?.trim() ?? '';
    if (trimmed.isEmpty) {
      _devBaseUrlOverride = null;
      return;
    }
    final cleaned = trimmed.replaceAll(RegExp(r'/+$'), '');
    final uri = Uri.tryParse(cleaned);
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      throw StateError('Invalid local development API URL: $url');
    }
    if (!['http', 'https'].contains(uri.scheme.toLowerCase())) {
      throw StateError('Local development API URL must use HTTP or HTTPS.');
    }
    _devBaseUrlOverride = cleaned;
  }

  static String get _defaultDevelopmentUrl {
    if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
      return 'http://10.0.2.2:8000';
    }
    return 'http://127.0.0.1:8000';
  }

  static String get apiBaseUrl {
    final selected = (isDevelopment && _devBaseUrlOverride != null)
        ? _devBaseUrlOverride!
        : (rawApiBaseUrl.trim().isNotEmpty
              ? rawApiBaseUrl
              : (isDevelopment ? _defaultDevelopmentUrl : ''));

    final normalized = selected.trim().replaceAll(RegExp(r'/+$'), '');
    final uri = Uri.tryParse(normalized);
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      throw StateError('Invalid API_BASE_URL configuration: $selected');
    }
    if (!isDevelopment && uri.scheme.toLowerCase() != 'https') {
      throw StateError(
        'HTTPS is mandatory for API_BASE_URL when APP_ENV=$appEnv.',
      );
    }
    return normalized;
  }

  static String get apiV1AttendanceBase => '$apiBaseUrl/api/v1/attendance';
}
