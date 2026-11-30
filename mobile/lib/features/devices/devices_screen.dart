import 'package:flutter/material.dart';
import '../../core/l10n/app_localizations.dart';
import '../../core/models/attendance_models.dart';
import '../../core/network/attendance_api_client.dart';
import '../../core/security/device_location_service.dart';
import '../../core/theme/erp_theme.dart';

class DevicesScreen extends StatefulWidget {
  const DevicesScreen({
    super.key,
    required this.api,
    required this.locationService,
    required this.onLogout,
    required this.onToggleLanguage,
    this.refreshSignal = 0,
  });

  final AttendanceApi api;
  final LocationSecurityService locationService;
  final Future<void> Function() onLogout;
  final VoidCallback onToggleLanguage;
  final int refreshSignal;

  @override
  State<DevicesScreen> createState() => _DevicesScreenState();
}

class _DevicesScreenState extends State<DevicesScreen> {
  bool _loading = true;
  List<RegisteredDevice> _devices = const [];
  SecurityAssessment? _security;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void didUpdateWidget(covariant DevicesScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.refreshSignal != widget.refreshSignal) {
      _load();
    }
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final results = await Future.wait([
        widget.api.fetchDevices(),
        widget.locationService.assessDeviceSecurity(),
      ]);
      if (!mounted) return;
      setState(() {
        _devices = results[0] as List<RegisteredDevice>;
        _security = results[1] as SecurityAssessment;
        _loading = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  Future<void> _confirmLogout() async {
    final l10n = AppLocalizations.of(context);
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(l10n.t('logout')),
        content: Text(l10n.t('logout_confirm')),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(l10n.t('cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: Text(l10n.t('confirm')),
          ),
        ],
      ),
    );
    if (confirmed == true) {
      await widget.onLogout();
    }
  }

  Future<void> _revokeDevice(RegisteredDevice device) async {
    await widget.api.revokeDevice(device.id);
    if (device.isCurrent) {
      await widget.onLogout();
    } else {
      await _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final compromised = _security?.isRootedOrJailbroken ?? false;

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Icon(
                        compromised ? Icons.gpp_bad : Icons.verified_user,
                        color: compromised
                            ? ErpColors.danger
                            : ErpColors.success,
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              l10n.t('security_status'),
                              style: const TextStyle(
                                fontSize: 12,
                                color: ErpColors.muted,
                              ),
                            ),
                            Text(
                              compromised
                                  ? l10n.t('device_risk')
                                  : l10n.t('device_trusted'),
                              style: TextStyle(
                                fontSize: 15,
                                fontWeight: FontWeight.w700,
                                color: compromised
                                    ? ErpColors.danger
                                    : ErpColors.success,
                              ),
                            ),
                          ],
                        ),
                      ),
                      OutlinedButton.icon(
                        onPressed: widget.onToggleLanguage,
                        icon: const Icon(Icons.translate, size: 17),
                        label: Text(l10n.t('language_label')),
                      ),
                    ],
                  ),
                  const SizedBox(height: 14),
                  FilledButton.icon(
                    key: const Key('logout_button'),
                    onPressed: _confirmLogout,
                    icon: const Icon(Icons.logout),
                    label: Text(l10n.t('logout')),
                    style: FilledButton.styleFrom(
                      backgroundColor: ErpColors.danger,
                    ),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 16),
          Text(
            l10n.t('registered_devices'),
            style: const TextStyle(
              fontSize: 15,
              fontWeight: FontWeight.w800,
              color: ErpColors.ink,
            ),
          ),
          const SizedBox(height: 10),
          if (_loading)
            const Center(child: CircularProgressIndicator())
          else
            ..._devices.map(
              (dev) => Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: Card(
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Row(
                      children: [
                        Icon(
                          dev.platform == 'ios'
                              ? Icons.phone_iphone
                              : Icons.phone_android,
                          color: ErpColors.primaryStrong,
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                dev.deviceName,
                                style: const TextStyle(
                                  fontWeight: FontWeight.w700,
                                  color: ErpColors.ink,
                                ),
                              ),
                              Text(
                                '${dev.platform.toUpperCase()} ${dev.osVersion ?? ''} · ${dev.attestationProvider} (${dev.attestationStatus})',
                                style: const TextStyle(
                                  fontSize: 12,
                                  color: ErpColors.muted,
                                ),
                              ),
                              if (dev.isCurrent)
                                Text(
                                  l10n.t('current_device'),
                                  style: const TextStyle(
                                    fontSize: 11,
                                    fontWeight: FontWeight.w700,
                                    color: ErpColors.primary,
                                  ),
                                ),
                            ],
                          ),
                        ),
                        if (dev.status == 'active')
                          TextButton(
                            onPressed: () => _revokeDevice(dev),
                            child: Text(
                              l10n.t('revoke_device'),
                              style: const TextStyle(color: ErpColors.danger),
                            ),
                          ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}
