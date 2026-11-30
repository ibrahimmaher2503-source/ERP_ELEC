import DeviceCheck
import Flutter
import UIKit

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)

    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "AttendanceSecurity") {
      let channel = FlutterMethodChannel(
        name: "com.technicalpower.erp.attendance/security",
        binaryMessenger: registrar.messenger()
      )
      channel.setMethodCallHandler { call, result in
        if call.method == "getSecurityAssessment" {
          result(Self.assessDeviceSecurity())
        } else {
          result(FlutterMethodNotImplemented)
        }
      }
    }
  }

  private static func assessDeviceSecurity() -> [String: Any?] {
    var indicators: [String] = []

    #if !targetEnvironment(simulator)
    let suspiciousPaths = [
      "/Applications/Cydia.app",
      "/Library/MobileSubstrate/MobileSubstrate.dylib",
      "/bin/bash",
      "/usr/sbin/sshd",
      "/etc/apt",
      "/private/var/lib/apt/",
      "/private/var/stash",
    ]
    for path in suspiciousPaths where FileManager.default.fileExists(atPath: path) {
      indicators.append("jailbreak_artifact:\(path)")
    }

    let testWritePath = "/private/tp_jb_check_\(UUID().uuidString).txt"
    do {
      try "check".write(toFile: testWritePath, atomically: true, encoding: .utf8)
      try FileManager.default.removeItem(atPath: testWritePath)
      indicators.append("sandbox_write_escape")
    } catch {
      // Expected on non-jailbroken iOS devices.
    }
    #endif

    let appAttestSupported: Bool
    if #available(iOS 14.0, *) {
      appAttestSupported = DCAppAttestService.shared.isSupported
    } else {
      appAttestSupported = false
    }

    return [
      "platform": "ios",
      "is_rooted_or_jailbroken": !indicators.isEmpty,
      "root_indicators": indicators,
      "legacy_mock_setting": false,
      "attestation_provider": appAttestSupported ? "app_attest" : "unverified",
      "app_attest_supported": appAttestSupported,
      "attestation_token": nil,
    ]
  }
}
