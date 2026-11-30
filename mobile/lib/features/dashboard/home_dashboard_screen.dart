import 'package:flutter/material.dart';
import 'package:uuid/uuid.dart';
import '../../core/l10n/app_localizations.dart';
import '../../core/models/attendance_models.dart';
import '../../core/network/attendance_api_client.dart';
import '../../core/security/device_location_service.dart';
import '../../core/theme/erp_theme.dart';
import '../../core/time/cairo_time.dart';

class HomeDashboardScreen extends StatefulWidget {
  const HomeDashboardScreen({
    super.key,
    required this.todayState,
    required this.api,
    required this.locationService,
    required this.onStateUpdated,
    required this.onRefresh,
  });

  final TodayAttendanceState todayState;
  final AttendanceApi api;
  final LocationSecurityService locationService;
  final ValueChanged<TodayAttendanceState> onStateUpdated;
  final Future<void> Function() onRefresh;

  @override
  State<HomeDashboardScreen> createState() => _HomeDashboardScreenState();
}

class _HomeDashboardScreenState extends State<HomeDashboardScreen> {
  GpsVerificationReading? _lastGpsReading;
  bool _checkingGps = false;
  bool _submittingPunch = false;
  String? _feedbackMessage;
  bool _feedbackIsError = false;
  String? _activeActionKey;
  String? _activeActionType;

  Future<void> _verifyGpsOnly() async {
    setState(() {
      _checkingGps = true;
      _feedbackMessage = null;
    });
    var latestLocations = widget.todayState.authorizedLocations;
    try {
      latestLocations = await widget.api.fetchLocations();
      await widget.onRefresh();
    } catch (_) {
      // Keep cached authorized locations if offline.
    }
    final reading = await widget.locationService.captureGpsForAttendance(
      latestLocations,
    );
    if (!mounted) return;
    setState(() {
      _lastGpsReading = reading;
      _checkingGps = false;
    });
  }

  Future<void> _performPunch(bool isCheckIn) async {
    final l10n = AppLocalizations.of(context);
    final actionType = isCheckIn ? 'in' : 'out';
    if (_activeActionType != actionType || _activeActionKey == null) {
      _activeActionType = actionType;
      _activeActionKey = const Uuid().v4();
    }
    final idempotencyKey = _activeActionKey!;

    setState(() {
      _submittingPunch = true;
      _feedbackMessage = null;
      _feedbackIsError = false;
    });

    try {
      final reading = await widget.locationService.captureGpsForAttendance(
        widget.todayState.authorizedLocations,
      );
      if (!mounted) return;
      setState(() => _lastGpsReading = reading);

      if (reading.outcome == GpsCaptureOutcome.serviceDisabled) {
        _setError(l10n.t('gps_service_disabled'));
        return;
      }
      if (reading.outcome == GpsCaptureOutcome.permissionDenied) {
        _setError(l10n.t('gps_permission_denied'));
        return;
      }
      if (reading.outcome == GpsCaptureOutcome.permissionDeniedForever) {
        _setError(l10n.t('gps_permission_forever'));
        return;
      }
      if (reading.outcome == GpsCaptureOutcome.error ||
          reading.latitude == null ||
          reading.longitude == null ||
          reading.accuracyMeters == null) {
        _setError(reading.errorDetail ?? l10n.t('gps_permission_denied'));
        return;
      }

      final result = isCheckIn
          ? await widget.api.checkIn(
              latitude: reading.latitude!,
              longitude: reading.longitude!,
              accuracyMeters: reading.accuracyMeters!,
              idempotencyKey: idempotencyKey,
              isMockLocation: reading.isMockLocation,
              security: reading.securityAssessment,
            )
          : await widget.api.checkOut(
              latitude: reading.latitude!,
              longitude: reading.longitude!,
              accuracyMeters: reading.accuracyMeters!,
              idempotencyKey: idempotencyKey,
              isMockLocation: reading.isMockLocation,
              security: reading.securityAssessment,
            );

      if (!mounted) return;
      _activeActionKey = null;
      _activeActionType = null;
      widget.onStateUpdated(result.today);

      final localClock = CairoTime.formatHm(result.occurredAt);
      setState(() {
        _submittingPunch = false;
        _feedbackIsError = false;
        _feedbackMessage = l10n.t(
          isCheckIn ? 'check_in_success' : 'check_out_success',
          {'branch': result.branchName, 'time': localClock},
        );
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      _activeActionKey = null;
      _activeActionType = null;
      _setError(e.message);
    } catch (e) {
      if (!mounted) return;
      _setError(e.toString());
    }
  }

  void _setError(String message) {
    setState(() {
      _submittingPunch = false;
      _feedbackIsError = true;
      _feedbackMessage = message;
    });
  }

  Future<void> _showAuthorizedBranchesSheet() async {
    try {
      await widget.onRefresh();
    } catch (_) {
      // Fall back to currently loaded state if offline.
    }
    if (!mounted) return;
    final l10n = AppLocalizations.of(context);
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (context) {
        return SafeArea(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(20, 8, 20, 24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  l10n.t('authorized_branches_title'),
                  style: const TextStyle(
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: ErpColors.ink,
                  ),
                ),
                const SizedBox(height: 4),
                Text(
                  l10n.t('branch_selection_locked'),
                  style: const TextStyle(fontSize: 12, color: ErpColors.muted),
                ),
                const SizedBox(height: 14),
                ...widget.todayState.authorizedLocations.map(
                  (loc) => Padding(
                    padding: const EdgeInsets.only(bottom: 10),
                    child: Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: ErpColors.canvas,
                        borderRadius: BorderRadius.circular(10),
                        border: Border.all(color: ErpColors.border),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              Expanded(
                                child: Text(
                                  loc.branchName,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                    color: ErpColors.ink,
                                  ),
                                ),
                              ),
                              if (loc.isPrimary)
                                _PillBadge(
                                  label: l10n.t('primary_badge'),
                                  bg: ErpColors.tint,
                                  fg: ErpColors.primaryStrong,
                                ),
                              const SizedBox(width: 6),
                              _PillBadge(
                                label: loc.geofenceConfigured
                                    ? l10n.t('configured_badge')
                                    : l10n.t('not_configured_badge'),
                                bg: loc.geofenceConfigured
                                    ? ErpColors.successBg
                                    : ErpColors.warningBg,
                                fg: loc.geofenceConfigured
                                    ? ErpColors.success
                                    : ErpColors.warning,
                              ),
                            ],
                          ),
                          const SizedBox(height: 6),
                          Text(
                            l10n.t('radius_and_acc', {
                              'r': loc.radiusMeters.toString(),
                              'a': loc.maxAccuracyMeters.toStringAsFixed(0),
                            }),
                            style: const TextStyle(
                              fontSize: 12,
                              color: ErpColors.muted,
                            ),
                          ),
                          if (loc.latitude != null &&
                              loc.longitude != null) ...[
                            const SizedBox(height: 3),
                            Text(
                              l10n.t('branch_coords', {
                                'lat': loc.latitude!.toStringAsFixed(5),
                                'lng': loc.longitude!.toStringAsFixed(5),
                              }),
                              textDirection: TextDirection.ltr,
                              style: const TextStyle(
                                fontSize: 11,
                                color: ErpColors.muted,
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final state = widget.todayState;
    final statusPalette = _statusColors(state.status);

    return RefreshIndicator(
      onRefresh: widget.onRefresh,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          // Employee profile header card
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      CircleAvatar(
                        radius: 26,
                        backgroundColor: ErpColors.tint,
                        child: Text(
                          state.employee.name.isNotEmpty
                              ? state.employee.name.characters.first
                              : 'E',
                          style: const TextStyle(
                            color: ErpColors.primaryStrong,
                            fontWeight: FontWeight.w800,
                            fontSize: 20,
                          ),
                        ),
                      ),
                      const SizedBox(width: 14),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              state.employee.name,
                              style: const TextStyle(
                                fontSize: 17,
                                fontWeight: FontWeight.w800,
                                color: ErpColors.ink,
                              ),
                            ),
                            if (state.employee.jobTitle != null &&
                                state.employee.jobTitle!.isNotEmpty)
                              Text(
                                state.employee.jobTitle!,
                                style: const TextStyle(
                                  fontSize: 13,
                                  color: ErpColors.muted,
                                ),
                              ),
                            const SizedBox(height: 4),
                            Wrap(
                              spacing: 8,
                              runSpacing: 4,
                              children: [
                                Text(
                                  '${l10n.t('employee_id')}: ${state.employee.code}',
                                  style: const TextStyle(
                                    fontSize: 12,
                                    fontWeight: FontWeight.w600,
                                    color: ErpColors.primaryStrong,
                                  ),
                                ),
                                Text(
                                  '· ${state.primaryBranch.name}',
                                  style: const TextStyle(
                                    fontSize: 12,
                                    color: ErpColors.muted,
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      _PillBadge(
                        label: l10n.statusLabel(state.status),
                        bg: statusPalette.$1,
                        fg: statusPalette.$2,
                      ),
                      const Spacer(),
                      TextButton.icon(
                        key: const Key('view_authorized_branches_btn'),
                        onPressed: _showAuthorizedBranchesSheet,
                        icon: const Icon(Icons.location_city_outlined, size: 17),
                        label: Text(
                          l10n.t('view_branches', {
                            'n': state.authorizedLocations.length.toString(),
                          }),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 12),

          // Today's metrics & shift card
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      const Icon(
                        Icons.schedule_outlined,
                        size: 18,
                        color: ErpColors.primary,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          state.currentShift != null
                              ? '${l10n.t('current_shift')}: ${state.currentShift!.name} (${state.currentShift!.startTime} – ${state.currentShift!.endTime})'
                              : l10n.t('no_shift_scheduled'),
                          style: const TextStyle(
                            fontSize: 14,
                            fontWeight: FontWeight.w700,
                            color: ErpColors.ink,
                          ),
                        ),
                      ),
                    ],
                  ),
                  const Divider(height: 22),
                  Row(
                    children: [
                      Expanded(
                        child: _MetricTile(
                          label: l10n.t('check_in_time'),
                          value: CairoTime.formatHm(state.checkInAt),
                          icon: Icons.login,
                          color: ErpColors.success,
                        ),
                      ),
                      Expanded(
                        child: _MetricTile(
                          label: l10n.t('check_out_time'),
                          value: CairoTime.formatHm(state.checkOutAt),
                          icon: Icons.logout,
                          color: ErpColors.primaryStrong,
                        ),
                      ),
                      Expanded(
                        child: _MetricTile(
                          label: l10n.t('working_hours'),
                          value: CairoTime.formatDuration(
                            state.workedMinutes,
                            isArabic: l10n.isArabic,
                          ),
                          icon: Icons.timer_outlined,
                          color: ErpColors.ink,
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 12),

          // On-demand GPS verification card
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      const Icon(
                        Icons.gps_fixed,
                        size: 20,
                        color: ErpColors.primary,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          l10n.t('gps_verification'),
                          style: const TextStyle(
                            fontSize: 15,
                            fontWeight: FontWeight.w700,
                            color: ErpColors.ink,
                          ),
                        ),
                      ),
                      TextButton(
                        key: const Key('verify_gps_button'),
                        onPressed: _checkingGps ? null : _verifyGpsOnly,
                        child: Text(
                          _checkingGps
                              ? l10n.t('verifying_gps')
                              : l10n.t('verify_gps'),
                        ),
                      ),
                    ],
                  ),
                  if (_lastGpsReading != null) ...[
                    const SizedBox(height: 8),
                    _GpsStatusBanner(
                      reading: _lastGpsReading!,
                      onOpenSettings:
                          widget.locationService.openAppLocationSettings,
                    ),
                  ] else
                    Text(
                      l10n.t('gps_privacy_note'),
                      style: const TextStyle(
                        fontSize: 12,
                        color: ErpColors.muted,
                      ),
                    ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 14),

          if (_feedbackMessage != null) ...[
            Container(
              key: const Key('punch_feedback_banner'),
              padding: const EdgeInsets.all(13),
              decoration: BoxDecoration(
                color: _feedbackIsError
                    ? ErpColors.dangerBg
                    : ErpColors.successBg,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(
                  color: _feedbackIsError
                      ? ErpColors.dangerBorder
                      : ErpColors.successBorder,
                ),
              ),
              child: Row(
                children: [
                  Icon(
                    _feedbackIsError
                        ? Icons.warning_amber_rounded
                        : Icons.check_circle_outline,
                    color: _feedbackIsError
                        ? ErpColors.danger
                        : ErpColors.success,
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(
                      _feedbackMessage!,
                      style: TextStyle(
                        color: _feedbackIsError
                            ? ErpColors.danger
                            : ErpColors.success,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
          ],

          // Check-In / Check-Out action buttons
          Row(
            children: [
              Expanded(
                child: FilledButton.icon(
                  key: const Key('check_in_button'),
                  onPressed: (_submittingPunch || !state.canCheckIn)
                      ? null
                      : () => _performPunch(true),
                  icon: _submittingPunch && _activeActionType == 'in'
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : const Icon(Icons.login),
                  label: Text(
                    _submittingPunch && _activeActionType == 'in'
                        ? l10n.t('submitting')
                        : l10n.t('check_in_btn'),
                  ),
                  style: FilledButton.styleFrom(
                    backgroundColor: ErpColors.success,
                    minimumSize: const Size(0, 54),
                  ),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: FilledButton.icon(
                  key: const Key('check_out_button'),
                  onPressed: (_submittingPunch || !state.canCheckOut)
                      ? null
                      : () => _performPunch(false),
                  icon: _submittingPunch && _activeActionType == 'out'
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : const Icon(Icons.logout),
                  label: Text(
                    _submittingPunch && _activeActionType == 'out'
                        ? l10n.t('submitting')
                        : l10n.t('check_out_btn'),
                  ),
                  style: FilledButton.styleFrom(
                    backgroundColor: ErpColors.primaryStrong,
                    minimumSize: const Size(0, 54),
                  ),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  (Color, Color) _statusColors(String status) {
    return switch (status) {
      'checked_in' || 'completed' || 'present' => (
        ErpColors.successBg,
        ErpColors.success,
      ),
      'late' || 'missing_checkout' => (ErpColors.warningBg, ErpColors.warning),
      'absent' => (ErpColors.dangerBg, ErpColors.danger),
      _ => (ErpColors.tint, ErpColors.primaryStrong),
    };
  }
}

class _MetricTile extends StatelessWidget {
  const _MetricTile({
    required this.label,
    required this.value,
    required this.icon,
    required this.color,
  });

  final String label;
  final String value;
  final IconData icon;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Icon(icon, size: 14, color: color),
            const SizedBox(width: 4),
            Flexible(
              child: Text(
                label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 11, color: ErpColors.muted),
              ),
            ),
          ],
        ),
        const SizedBox(height: 6),
        Text(
          value,
          style: TextStyle(
            fontSize: 17,
            fontWeight: FontWeight.w800,
            color: color,
          ),
        ),
      ],
    );
  }
}

class _PillBadge extends StatelessWidget {
  const _PillBadge({required this.label, required this.bg, required this.fg});

  final String label;
  final Color bg;
  final Color fg;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        label,
        style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: fg),
      ),
    );
  }
}

class _GpsStatusBanner extends StatelessWidget {
  const _GpsStatusBanner({
    required this.reading,
    required this.onOpenSettings,
  });

  final GpsVerificationReading reading;
  final Future<void> Function() onOpenSettings;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);

    late String text;
    late Color bg;
    late Color fg;
    bool showSettings = false;

    switch (reading.outcome) {
      case GpsCaptureOutcome.serviceDisabled:
        text = l10n.t('gps_service_disabled');
        bg = ErpColors.warningBg;
        fg = ErpColors.warning;
        showSettings = true;
      case GpsCaptureOutcome.permissionDenied:
        text = l10n.t('gps_permission_denied');
        bg = ErpColors.dangerBg;
        fg = ErpColors.danger;
      case GpsCaptureOutcome.permissionDeniedForever:
        text = l10n.t('gps_permission_forever');
        bg = ErpColors.dangerBg;
        fg = ErpColors.danger;
        showSettings = true;
      case GpsCaptureOutcome.mockLocationDetected:
        text = l10n.t('gps_mock_detected');
        bg = ErpColors.dangerBg;
        fg = ErpColors.danger;
      case GpsCaptureOutcome.error:
        text = reading.errorDetail ?? l10n.t('gps_permission_denied');
        bg = ErpColors.dangerBg;
        fg = ErpColors.danger;
      case GpsCaptureOutcome.success:
        final branch = reading.nearestAuthorizedBranch;
        if (branch != null && !reading.isPreviewAccuracyAcceptable) {
          text = l10n.t('gps_poor_accuracy', {
            'acc': (reading.accuracyMeters ?? 0).toStringAsFixed(1),
            'max': branch.maxAccuracyMeters.toStringAsFixed(0),
          });
          bg = ErpColors.warningBg;
          fg = ErpColors.warning;
        } else if (branch != null && reading.isWithinPreviewRadius) {
          text = l10n.t('gps_ready', {
            'branch': branch.branchName,
            'dist': (reading.previewDistanceMeters ?? 0).toStringAsFixed(1),
          });
          bg = ErpColors.successBg;
          fg = ErpColors.success;
        } else if (branch != null) {
          text = l10n.t('gps_outside', {
            'branch': branch.branchName,
            'dist': (reading.previewDistanceMeters ?? 0).toStringAsFixed(1),
            'radius': branch.radiusMeters.toString(),
          });
          bg = ErpColors.warningBg;
          fg = ErpColors.warning;
        } else {
          text = l10n.t('not_configured_badge');
          bg = ErpColors.warningBg;
          fg = ErpColors.warning;
        }
    }

    return Container(
      key: const Key('gps_status_banner'),
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Row(
        children: [
          Icon(Icons.info_outline, size: 18, color: fg),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              text,
              style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: fg),
            ),
          ),
          if (showSettings)
            TextButton(
              onPressed: onOpenSettings,
              child: Text(l10n.t('open_settings')),
            ),
        ],
      ),
    );
  }
}
