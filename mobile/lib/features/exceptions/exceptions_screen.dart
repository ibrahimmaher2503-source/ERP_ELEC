import 'package:flutter/material.dart';
import 'package:uuid/uuid.dart';
import '../../core/l10n/app_localizations.dart';
import '../../core/models/attendance_models.dart';
import '../../core/network/attendance_api_client.dart';
import '../../core/theme/erp_theme.dart';
import '../../core/time/cairo_time.dart';

class ExceptionsScreen extends StatefulWidget {
  const ExceptionsScreen({
    super.key,
    required this.api,
    this.initialWorkDate,
    this.refreshSignal = 0,
  });

  final AttendanceApi api;
  final String? initialWorkDate;
  final int refreshSignal;

  @override
  State<ExceptionsScreen> createState() => _ExceptionsScreenState();
}

class _ExceptionsScreenState extends State<ExceptionsScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _dateController;
  final _checkInController = TextEditingController(text: '09:00');
  final _checkOutController = TextEditingController(text: '17:00');
  final _breakController = TextEditingController(text: '30');
  final _overtimeController = TextEditingController(text: '60');
  final _reasonController = TextEditingController();

  String _kind = 'correction';
  bool _submitting = false;
  bool _loading = true;
  String? _feedback;
  bool _feedbackError = false;
  List<AttendanceExceptionItem> _items = const [];

  @override
  void initState() {
    super.initState();
    final cairoToday = CairoTime.toCairo(DateTime.now().toUtc());
    final defaultDate =
        widget.initialWorkDate ??
        '${cairoToday.year}-${cairoToday.month.toString().padLeft(2, '0')}-${cairoToday.day.toString().padLeft(2, '0')}';
    _dateController = TextEditingController(text: defaultDate);
    _load();
  }

  @override
  void didUpdateWidget(covariant ExceptionsScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.initialWorkDate != null &&
        widget.initialWorkDate != oldWidget.initialWorkDate) {
      _dateController.text = widget.initialWorkDate!;
      setState(() => _kind = 'correction');
    }
    if (oldWidget.refreshSignal != widget.refreshSignal) {
      _load();
    }
  }

  @override
  void dispose() {
    _dateController.dispose();
    _checkInController.dispose();
    _checkOutController.dispose();
    _breakController.dispose();
    _overtimeController.dispose();
    _reasonController.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final list = await widget.api.fetchExceptions();
      if (!mounted) return;
      setState(() {
        _items = list;
        _loading = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() => _loading = false);
    }
  }

  Future<void> _submit() async {
    if (!(_formKey.currentState?.validate() ?? false)) return;
    final l10n = AppLocalizations.of(context);
    setState(() {
      _submitting = true;
      _feedback = null;
      _feedbackError = false;
    });
    try {
      final workDate = _dateController.text.trim();
      await widget.api.submitException(
        workDate: workDate,
        kind: _kind,
        reason: _reasonController.text.trim(),
        idempotencyKey: const Uuid().v4(),
        checkInIso: _kind == 'correction'
            ? CairoTime.toIsoWithCairoOffset(
                workDate,
                _checkInController.text.trim(),
              )
            : null,
        checkOutIso: _kind == 'correction'
            ? CairoTime.toIsoWithCairoOffset(
                workDate,
                _checkOutController.text.trim(),
              )
            : null,
        breakMinutes: _kind == 'correction'
            ? int.tryParse(_breakController.text.trim()) ?? 0
            : null,
        overtimeMinutes: _kind == 'overtime'
            ? int.tryParse(_overtimeController.text.trim()) ?? 0
            : null,
      );
      if (!mounted) return;
      _reasonController.clear();
      setState(() {
        _submitting = false;
        _feedback = l10n.t('exception_submitted');
        _feedbackError = false;
      });
      await _load();
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _submitting = false;
        _feedback = e.message;
        _feedbackError = true;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _submitting = false;
        _feedback = e.toString();
        _feedbackError = true;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Form(
                key: _formKey,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      l10n.t('new_exception'),
                      style: const TextStyle(
                        fontSize: 16,
                        fontWeight: FontWeight.w800,
                        color: ErpColors.ink,
                      ),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _dateController,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText: l10n.t('work_date'),
                        hintText: 'YYYY-MM-DD',
                      ),
                      validator: (v) =>
                          RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(
                            (v ?? '').trim(),
                          )
                          ? null
                          : 'YYYY-MM-DD',
                    ),
                    const SizedBox(height: 12),
                    DropdownButtonFormField<String>(
                      initialValue: _kind,
                      decoration: InputDecoration(
                        labelText: l10n.t('exception_kind'),
                      ),
                      items: [
                        DropdownMenuItem(
                          value: 'correction',
                          child: Text(l10n.t('kind_correction')),
                        ),
                        DropdownMenuItem(
                          value: 'leave',
                          child: Text(l10n.t('kind_leave')),
                        ),
                        DropdownMenuItem(
                          value: 'overtime',
                          child: Text(l10n.t('kind_overtime')),
                        ),
                      ],
                      onChanged: (v) {
                        if (v != null) setState(() => _kind = v);
                      },
                    ),
                    if (_kind == 'correction') ...[
                      const SizedBox(height: 12),
                      Row(
                        children: [
                          Expanded(
                            child: TextFormField(
                              controller: _checkInController,
                              textDirection: TextDirection.ltr,
                              decoration: InputDecoration(
                                labelText: l10n.t('check_in_clock'),
                              ),
                              validator: (v) =>
                                  RegExp(r'^\d{2}:\d{2}$').hasMatch(
                                    (v ?? '').trim(),
                                  )
                                  ? null
                                  : 'HH:mm',
                            ),
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: TextFormField(
                              controller: _checkOutController,
                              textDirection: TextDirection.ltr,
                              decoration: InputDecoration(
                                labelText: l10n.t('check_out_clock'),
                              ),
                              validator: (v) =>
                                  RegExp(r'^\d{2}:\d{2}$').hasMatch(
                                    (v ?? '').trim(),
                                  )
                                  ? null
                                  : 'HH:mm',
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _breakController,
                        keyboardType: TextInputType.number,
                        decoration: InputDecoration(
                          labelText: l10n.t('break_minutes'),
                        ),
                      ),
                    ] else if (_kind == 'overtime') ...[
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _overtimeController,
                        keyboardType: TextInputType.number,
                        decoration: InputDecoration(
                          labelText: l10n.t('overtime_minutes'),
                        ),
                      ),
                    ],
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _reasonController,
                      maxLines: 3,
                      decoration: InputDecoration(labelText: l10n.t('reason')),
                      validator: (v) =>
                          (v ?? '').trim().length < 5 ? l10n.t('reason') : null,
                    ),
                    if (_feedback != null) ...[
                      const SizedBox(height: 12),
                      Text(
                        _feedback!,
                        style: TextStyle(
                          color: _feedbackError
                              ? ErpColors.danger
                              : ErpColors.success,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ],
                    const SizedBox(height: 14),
                    FilledButton(
                      onPressed: _submitting ? null : _submit,
                      child: Text(
                        _submitting
                            ? l10n.t('submitting')
                            : l10n.t('submit_exception'),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
          const SizedBox(height: 16),
          Text(
            l10n.t('exceptions_title'),
            style: const TextStyle(
              fontSize: 15,
              fontWeight: FontWeight.w800,
              color: ErpColors.ink,
            ),
          ),
          const SizedBox(height: 10),
          if (_loading)
            const Center(child: CircularProgressIndicator())
          else if (_items.isEmpty)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(20),
                child: Text(
                  l10n.t('no_exceptions'),
                  textAlign: TextAlign.center,
                  style: const TextStyle(color: ErpColors.muted),
                ),
              ),
            )
          else
            ..._items.map(
              (item) => Padding(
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
                                '${item.workDate} · ${l10n.exceptionKindLabel(item.kind)}',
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
                                color: item.status == 'approved'
                                    ? ErpColors.successBg
                                    : (item.status == 'rejected'
                                          ? ErpColors.dangerBg
                                          : ErpColors.warningBg),
                                borderRadius: BorderRadius.circular(999),
                              ),
                              child: Text(
                                l10n.exceptionStatusLabel(item.status),
                                style: TextStyle(
                                  fontSize: 11,
                                  fontWeight: FontWeight.w700,
                                  color: item.status == 'approved'
                                      ? ErpColors.success
                                      : (item.status == 'rejected'
                                            ? ErpColors.danger
                                            : ErpColors.warning),
                                ),
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 6),
                        Text(
                          item.reason,
                          style: const TextStyle(
                            fontSize: 13,
                            color: ErpColors.muted,
                          ),
                        ),
                        if (item.reviewReason != null &&
                            item.reviewReason!.isNotEmpty) ...[
                          const SizedBox(height: 4),
                          Text(
                            'HR: ${item.reviewReason}',
                            style: const TextStyle(
                              fontSize: 12,
                              color: ErpColors.ink,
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
