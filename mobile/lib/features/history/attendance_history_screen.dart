import 'package:flutter/material.dart';
import '../../core/l10n/app_localizations.dart';
import '../../core/models/attendance_models.dart';
import '../../core/network/attendance_api_client.dart';
import '../../core/theme/erp_theme.dart';
import '../../core/time/cairo_time.dart';

class AttendanceHistoryScreen extends StatefulWidget {
  const AttendanceHistoryScreen({
    super.key,
    required this.api,
    required this.onRequestCorrection,
    this.refreshSignal = 0,
  });

  final AttendanceApi api;
  final void Function(String workDate) onRequestCorrection;
  final int refreshSignal;

  @override
  State<AttendanceHistoryScreen> createState() =>
      _AttendanceHistoryScreenState();
}

class _AttendanceHistoryScreenState extends State<AttendanceHistoryScreen> {
  late String _month;
  bool _loading = true;
  String? _error;
  AttendanceMonthSummary? _summary;
  List<AttendanceDayRecord> _records = const [];

  @override
  void initState() {
    super.initState();
    final now = CairoTime.toCairo(DateTime.now().toUtc());
    _month = '${now.year}-${now.month.toString().padLeft(2, '0')}';
    _load();
  }

  @override
  void didUpdateWidget(covariant AttendanceHistoryScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.refreshSignal != widget.refreshSignal) {
      _load();
    }
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final results = await Future.wait([
        widget.api.fetchSummary(_month),
        widget.api.fetchHistory(_month),
      ]);
      if (!mounted) return;
      setState(() {
        _summary = results[0] as AttendanceMonthSummary;
        _records = results[1] as List<AttendanceDayRecord>;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = e.toString();
      });
    }
  }

  void _shiftMonth(int delta) {
    final parts = _month.split('-');
    final dt = DateTime(int.parse(parts[0]), int.parse(parts[1]) + delta, 1);
    setState(() {
      _month = '${dt.year}-${dt.month.toString().padLeft(2, '0')}';
    });
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Row(
            children: [
              IconButton(
                onPressed: () => _shiftMonth(-1),
                icon: const Icon(Icons.chevron_left),
              ),
              Expanded(
                child: Text(
                  '${l10n.t('history_title')} · $_month',
                  textAlign: TextAlign.center,
                  style: const TextStyle(
                    fontSize: 16,
                    fontWeight: FontWeight.w800,
                    color: ErpColors.ink,
                  ),
                ),
              ),
              IconButton(
                onPressed: () => _shiftMonth(1),
                icon: const Icon(Icons.chevron_right),
              ),
            ],
          ),
          const SizedBox(height: 12),
          if (_summary != null) ...[
            GridView.count(
              crossAxisCount: 2,
              crossAxisSpacing: 10,
              mainAxisSpacing: 10,
              shrinkWrap: true,
              physics: const NeverScrollableScrollPhysics(),
              childAspectRatio: 2.0,
              children: [
                _SummaryCard(
                  label: l10n.t('present_days'),
                  value: '${_summary!.presentDays}',
                  color: ErpColors.success,
                ),
                _SummaryCard(
                  label: l10n.t('worked_hours_total'),
                  value: CairoTime.formatDuration(
                    _summary!.totalWorkedMinutes,
                    isArabic: l10n.isArabic,
                  ),
                  color: ErpColors.primaryStrong,
                ),
                _SummaryCard(
                  label: l10n.t('late_arrivals'),
                  value: '${_summary!.lateDays}',
                  color: ErpColors.warning,
                ),
                _SummaryCard(
                  label: l10n.t('missing_checkouts'),
                  value: '${_summary!.missingCheckouts}',
                  color: ErpColors.danger,
                ),
              ],
            ),
            const SizedBox(height: 16),
          ],
          if (_loading)
            const Center(
              child: Padding(
                padding: EdgeInsets.all(32),
                child: CircularProgressIndicator(),
              ),
            )
          else if (_error != null)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  children: [
                    Text(_error!, style: const TextStyle(color: ErpColors.danger)),
                    const SizedBox(height: 8),
                    OutlinedButton(
                      onPressed: _load,
                      child: Text(l10n.t('retry')),
                    ),
                  ],
                ),
              ),
            )
          else if (_records.isEmpty)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Text(
                  l10n.t('no_history'),
                  textAlign: TextAlign.center,
                  style: const TextStyle(color: ErpColors.muted),
                ),
              ),
            )
          else
            ..._records.map(
              (rec) => Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: Card(
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Expanded(
                              child: Text(
                                '${rec.workDate} · ${rec.shiftName}',
                                style: const TextStyle(
                                  fontWeight: FontWeight.w700,
                                  color: ErpColors.ink,
                                ),
                              ),
                            ),
                            Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 9,
                                vertical: 3,
                              ),
                              decoration: BoxDecoration(
                                color: rec.missingPunch || rec.absent
                                    ? ErpColors.dangerBg
                                    : (rec.lateMinutes > 0
                                          ? ErpColors.warningBg
                                          : ErpColors.successBg),
                                borderRadius: BorderRadius.circular(999),
                              ),
                              child: Text(
                                l10n.statusLabel(rec.status),
                                style: TextStyle(
                                  fontSize: 11,
                                  fontWeight: FontWeight.w700,
                                  color: rec.missingPunch || rec.absent
                                      ? ErpColors.danger
                                      : (rec.lateMinutes > 0
                                            ? ErpColors.warning
                                            : ErpColors.success),
                                ),
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 8),
                        Wrap(
                          spacing: 16,
                          runSpacing: 6,
                          children: [
                            Text(
                              '${l10n.t('check_in_time')}: ${CairoTime.formatHm(rec.checkIn)}',
                              style: const TextStyle(fontSize: 13),
                            ),
                            Text(
                              '${l10n.t('check_out_time')}: ${CairoTime.formatHm(rec.checkOut)}',
                              style: const TextStyle(fontSize: 13),
                            ),
                            Text(
                              '${l10n.t('working_hours')}: ${CairoTime.formatDuration(rec.workedMinutes, isArabic: l10n.isArabic)}',
                              style: const TextStyle(
                                fontSize: 13,
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ],
                        ),
                        if (rec.missingPunch) ...[
                          const SizedBox(height: 8),
                          Align(
                            alignment: AlignmentDirectional.centerEnd,
                            child: TextButton.icon(
                              onPressed: () =>
                                  widget.onRequestCorrection(rec.workDate),
                              icon: const Icon(Icons.edit_calendar, size: 16),
                              label: Text(l10n.t('request_correction')),
                            ),
                          ),
                        ],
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

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final String value;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(fontSize: 11, color: ErpColors.muted),
            ),
            const SizedBox(height: 4),
            Text(
              value,
              style: TextStyle(
                fontSize: 18,
                fontWeight: FontWeight.w800,
                color: color,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
