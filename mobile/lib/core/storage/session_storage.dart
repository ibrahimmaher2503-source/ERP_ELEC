import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';

abstract class SessionStorage {
  Future<String?> readToken();
  Future<void> saveToken(String token);
  Future<void> clearToken();
  Future<String> getOrCreateDeviceUid();
  Future<String> readLanguageCode();
  Future<void> saveLanguageCode(String code);
  Future<String?> readDevApiBaseUrl();
  Future<void> saveDevApiBaseUrl(String? url);
}

class SecureSessionStorage implements SessionStorage {
  SecureSessionStorage({FlutterSecureStorage? secureStorage})
    : _secureStorage =
          secureStorage ??
          const FlutterSecureStorage(
            aOptions: AndroidOptions(encryptedSharedPreferences: true),
            iOptions: IOSOptions(
              accessibility: KeychainAccessibility.first_unlock_this_device,
            ),
          );

  static const _tokenKey = 'erp_attendance_bearer_token';
  static const _deviceUidKey = 'erp_attendance_device_uid';
  static const _languageKey = 'erp_attendance_language';
  static const _devApiUrlKey = 'erp_attendance_dev_api_base_url';

  final FlutterSecureStorage _secureStorage;

  @override
  Future<String?> readToken() => _secureStorage.read(key: _tokenKey);

  @override
  Future<void> saveToken(String token) =>
      _secureStorage.write(key: _tokenKey, value: token);

  @override
  Future<void> clearToken() => _secureStorage.delete(key: _tokenKey);

  @override
  Future<String> getOrCreateDeviceUid() async {
    final existing = await _secureStorage.read(key: _deviceUidKey);
    if (existing != null && existing.trim().length >= 8) {
      return existing;
    }
    final generated = 'tp-${const Uuid().v4()}';
    await _secureStorage.write(key: _deviceUidKey, value: generated);
    return generated;
  }

  @override
  Future<String> readLanguageCode() async {
    final prefs = await SharedPreferences.getInstance();
    final saved = prefs.getString(_languageKey);
    return (saved == 'en' || saved == 'ar') ? saved! : 'ar';
  }

  @override
  Future<void> saveLanguageCode(String code) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_languageKey, code == 'en' ? 'en' : 'ar');
  }

  @override
  Future<String?> readDevApiBaseUrl() async {
    final prefs = await SharedPreferences.getInstance();
    final value = prefs.getString(_devApiUrlKey)?.trim();
    return (value == null || value.isEmpty) ? null : value;
  }

  @override
  Future<void> saveDevApiBaseUrl(String? url) async {
    final prefs = await SharedPreferences.getInstance();
    final value = url?.trim() ?? '';
    if (value.isEmpty) {
      await prefs.remove(_devApiUrlKey);
    } else {
      await prefs.setString(_devApiUrlKey, value);
    }
  }
}
