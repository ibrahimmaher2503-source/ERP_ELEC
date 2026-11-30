package com.technicalpower.erp.erp_attendance

import android.content.pm.PackageManager
import android.os.Build
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.io.File

class MainActivity : FlutterActivity() {
    companion object {
        private const val SECURITY_CHANNEL = "com.technicalpower.erp.attendance/security"
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)

        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, SECURITY_CHANNEL)
            .setMethodCallHandler { call, result ->
                if (call.method == "getSecurityAssessment") {
                    result.success(assessDeviceSecurity())
                } else {
                    result.notImplemented()
                }
            }
    }

    private fun assessDeviceSecurity(): Map<String, Any?> {
        val rootIndicators = mutableListOf<String>()

        val suPaths = listOf(
            "/system/app/Superuser.apk",
            "/sbin/su",
            "/system/bin/su",
            "/system/xbin/su",
            "/data/local/xbin/su",
            "/data/local/bin/su",
            "/system/sd/xbin/su",
            "/system/bin/failsafe/su",
            "/data/local/su",
            "/su/bin/su",
        )
        if (suPaths.any { File(it).exists() }) {
            rootIndicators.add("su_binary_present")
        }

        val buildTags = Build.TAGS
        if (buildTags != null && buildTags.contains("test-keys")) {
            rootIndicators.add("test_keys_build")
        }

        val knownRootPackages = listOf(
            "com.topjohnwu.magisk",
            "eu.chainfire.supersu",
            "com.koushikdutta.superuser",
            "com.noshufou.android.su",
        )
        for (pkg in knownRootPackages) {
            if (isPackageInstalled(pkg)) {
                rootIndicators.add("root_manager:$pkg")
            }
        }

        @Suppress("DEPRECATION")
        val legacyMockSetting = try {
            Settings.Secure.getString(contentResolver, Settings.Secure.ALLOW_MOCK_LOCATION) == "1"
        } catch (_: Throwable) {
            false
        }

        val playStoreAvailable = isPackageInstalled("com.android.vending")

        return mapOf(
            "platform" to "android",
            "is_emulator" to isRunningOnEmulator(),
            "is_rooted_or_jailbroken" to rootIndicators.isNotEmpty(),
            "root_indicators" to rootIndicators,
            "legacy_mock_setting" to legacyMockSetting,
            "attestation_provider" to if (playStoreAvailable) "play_integrity" else "unverified",
            "play_integrity_ready" to playStoreAvailable,
            "attestation_token" to null,
        )
    }

    private fun isRunningOnEmulator(): Boolean {
        val fingerprint = Build.FINGERPRINT ?: ""
        val model = Build.MODEL ?: ""
        val manufacturer = Build.MANUFACTURER ?: ""
        val brand = Build.BRAND ?: ""
        val device = Build.DEVICE ?: ""
        val product = Build.PRODUCT ?: ""
        return fingerprint.startsWith("generic") ||
            fingerprint.startsWith("unknown") ||
            model.contains("google_sdk") ||
            model.contains("Emulator") ||
            model.contains("Android SDK built for x86") ||
            manufacturer.contains("Genymotion") ||
            (brand.startsWith("generic") && device.startsWith("generic")) ||
            product == "google_sdk" ||
            product.contains("sdk_gphone")
    }

    private fun isPackageInstalled(packageName: String): Boolean {
        return try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                packageManager.getPackageInfo(packageName, PackageManager.PackageInfoFlags.of(0))
            } else {
                @Suppress("DEPRECATION")
                packageManager.getPackageInfo(packageName, 0)
            }
            true
        } catch (_: PackageManager.NameNotFoundException) {
            false
        }
    }
}
