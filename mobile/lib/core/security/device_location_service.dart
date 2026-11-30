import 'dart:math' as math;
import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart';
import '../models/attendance_models.dart';

class DeviceMetadata {
  const DeviceMetadata({
    required this.deviceName,
    required this.platform,
    required this.osVersion,
    required this.appVersion,
  });

  final String deviceName;
  final String platform;
  final String osVersion;
  final String appVersion;
}

class SecurityAssessment {
  const SecurityAssessment({
    required this.isRootedOrJailbroken,
    required this.legacyMockSetting,
    required this.attestationProvider,
    this.attestationToken,
    this.indicators = const [],
  });

  final bool isRootedOrJailbroken;
  final bool legacyMockSetting;
  final String attestationProvider;
  final String? attestationToken;
  final List<String> indicators;
}

enum GpsCaptureOutcome {
  success,
  serviceDisabled,
  permissionDenied,
  permissionDeniedForever,
  mockLocationDetected,
  error,
}

class GpsVerificationReading {
  const GpsVerificationReading({
    required this.outcome,
    required this.securityAssessment,
    this.latitude,
    this.longitude,
    this.accuracyMeters,
    this.isMockLocation = false,
    this.nearestAuthorizedBranch,
    this.previewDistanceMeters,
    this.isWithinPreviewRadius = false,
    this.isPreviewAccuracyAcceptable = false,
    this.errorDetail,
  });

  final GpsCaptureOutcome outcome;
  final SecurityAssessment securityAssessment;
  final double? latitude;
  final double? longitude;
  final double? accuracyMeters;
  final bool isMockLocation;
  final AuthorizedLocation? nearestAuthorizedBranch;
  final double? previewDistanceMeters;
  final bool isWithinPreviewRadius;
  final bool isPreviewAccuracyAcceptable;
  final String? errorDetail;
}

abstract class LocationSecurityService {
  Future<DeviceMetadata> getDeviceMetadata();
  Future<SecurityAssessment> assessDeviceSecurity();
  Future<GpsVerificationReading> captureGpsForAttendance(
    List<AuthorizedLocation> authorizedLocations,
  );
  Future<void> openAppLocationSettings();
}

class PlatformLocationSecurityService implements LocationSecurityService {
  static const MethodChannel _securityChannel = MethodChannel(
    'com.technicalpower.erp.attendance/security',
  );

  static double haversineMeters(
    double lat1,
    double lon1,
    double lat2,
    double lon2,
  ) {
    const earthRadiusMeters = 6371000.0;
    final dLat = (lat2 - lat1) * math.pi / 180.0;
    final dLon = (lon2 - lon1) * math.pi / 180.0;
    final a =
        math.pow(math.sin(dLat / 2), 2) +
        math.cos(lat1 * math.pi / 180.0) *
            math.cos(lat2 * math.pi / 180.0) *
            math.pow(math.sin(dLon / 2), 2);
    final c = 2 * math.atan2(math.sqrt(a), math.sqrt(math.max(0.0, 1.0 - a)));
    return ((earthRadiusMeters * c) * 100).roundToDouble() / 100;
  }

  @override
  Future<DeviceMetadata> getDeviceMetadata() async {
    final plugin = DeviceInfoPlugin();
    if (defaultTargetPlatform == TargetPlatform.iOS) {
      final ios = await plugin.iosInfo;
      return DeviceMetadata(
        deviceName: '${ios.name} (${ios.utsname.machine})',
        platform: 'ios',
        osVersion: 'iOS ${ios.systemVersion}',
        appVersion: '1.0.0+1',
      );
    }
    if (defaultTargetPlatform == TargetPlatform.android) {
      final android = await plugin.androidInfo;
      return DeviceMetadata(
        deviceName: '${android.manufacturer} ${android.model}'.trim(),
        platform: 'android',
        osVersion: 'Android ${android.version.release}',
        appVersion: '1.0.0+1',
      );
    }
    return const DeviceMetadata(
      deviceName: 'Flutter Client',
      platform: 'android',
      osVersion: 'Unknown',
      appVersion: '1.0.0+1',
    );
  }

  @override
  Future<SecurityAssessment> assessDeviceSecurity() async {
    try {
      final raw = await _securityChannel.invokeMethod<Map<dynamic, dynamic>>(
        'getSecurityAssessment',
      );
      if (raw != null) {
        final indicators = (raw['root_indicators'] as List<dynamic>? ?? const [])
            .map((e) => e.toString())
            .toList();
        return SecurityAssessment(
          isRootedOrJailbroken: raw['is_rooted_or_jailbroken'] == true,
          legacyMockSetting: raw['legacy_mock_setting'] == true,
          attestationProvider: (raw['attestation_provider'] ?? 'unverified')
              .toString(),
          attestationToken: raw['attestation_token']?.toString(),
          indicators: indicators,
        );
      }
    } catch (_) {
      // Fallback safely when running on desktop/web test harness.
    }
    return const SecurityAssessment(
      isRootedOrJailbroken: false,
      legacyMockSetting: false,
      attestationProvider: 'unverified',
    );
  }

  @override
  Future<GpsVerificationReading> captureGpsForAttendance(
    List<AuthorizedLocation> authorizedLocations,
  ) async {
    final security = await assessDeviceSecurity();

    final serviceEnabled = await Geolocator.isLocationServiceEnabled();
    if (!serviceEnabled) {
      return GpsVerificationReading(
        outcome: GpsCaptureOutcome.serviceDisabled,
        securityAssessment: security,
      );
    }

    var permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) {
      permission = await Geolocator.requestPermission();
    }

    if (permission == LocationPermission.denied) {
      return GpsVerificationReading(
        outcome: GpsCaptureOutcome.permissionDenied,
        securityAssessment: security,
      );
    }

    if (permission == LocationPermission.deniedForever) {
      return GpsVerificationReading(
        outcome: GpsCaptureOutcome.permissionDeniedForever,
        securityAssessment: security,
      );
    }

    try {
      final position = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.best,
          timeLimit: Duration(seconds: 15),
        ),
      );

      final isMock = position.isMocked || security.legacyMockSetting;

      AuthorizedLocation? nearest;
      double? nearestDist;
      for (final loc in authorizedLocations) {
        if (!loc.geofenceConfigured ||
            loc.latitude == null ||
            loc.longitude == null) {
          continue;
        }
        final d = haversineMeters(
          position.latitude,
          position.longitude,
          loc.latitude!,
          loc.longitude!,
        );
        if (nearestDist == null || d < nearestDist) {
          nearestDist = d;
          nearest = loc;
        }
      }

      final withinRadius =
          nearest != null &&
          nearestDist != null &&
          nearestDist <= nearest.radiusMeters;
      final accOk =
          nearest != null && position.accuracy <= nearest.maxAccuracyMeters;

      return GpsVerificationReading(
        outcome: isMock
            ? GpsCaptureOutcome.mockLocationDetected
            : GpsCaptureOutcome.success,
        securityAssessment: security,
        latitude: position.latitude,
        longitude: position.longitude,
        accuracyMeters: position.accuracy,
        isMockLocation: isMock,
        nearestAuthorizedBranch: nearest,
        previewDistanceMeters: nearestDist,
        isWithinPreviewRadius: withinRadius,
        isPreviewAccuracyAcceptable: accOk,
      );
    } catch (e) {
      return GpsVerificationReading(
        outcome: GpsCaptureOutcome.error,
        securityAssessment: security,
        errorDetail: e.toString(),
      );
    }
  }

  @override
  Future<void> openAppLocationSettings() async {
    await Geolocator.openAppSettings();
  }
}
