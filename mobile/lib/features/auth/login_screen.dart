import 'package:flutter/material.dart';
import '../../core/config/app_config.dart';
import '../../core/l10n/app_localizations.dart';
import '../../core/theme/erp_theme.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({
    super.key,
    required this.onSignIn,
    required this.onToggleLanguage,
    this.sessionExpiredNotice = false,
    this.onDevApiBaseUrlChanged,
  });

  final Future<void> Function(String email, String password) onSignIn;
  final VoidCallback onToggleLanguage;
  final bool sessionExpiredNotice;
  final Future<void> Function(String? url)? onDevApiBaseUrlChanged;

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _emailController = TextEditingController();
  final _passwordController = TextEditingController();
  final _devUrlController = TextEditingController();
  bool _submitting = false;
  bool _obscurePassword = true;
  bool _showDevUrlEditor = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    if (AppConfig.isDevelopment) {
      _devUrlController.text = AppConfig.apiBaseUrl;
    }
  }

  @override
  void dispose() {
    _emailController.dispose();
    _passwordController.dispose();
    _devUrlController.dispose();
    super.dispose();
  }

  Future<void> _applyDevUrl(String url) async {
    final handler = widget.onDevApiBaseUrlChanged;
    if (handler == null) return;
    try {
      await handler(url);
      if (mounted) {
        setState(() {
          _devUrlController.text = AppConfig.apiBaseUrl;
          _errorMessage = null;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() => _errorMessage = e.toString());
      }
    }
  }

  Future<void> _submit() async {
    if (!(_formKey.currentState?.validate() ?? false)) {
      return;
    }
    setState(() {
      _submitting = true;
      _errorMessage = null;
    });
    try {
      await widget.onSignIn(
        _emailController.text.trim(),
        _passwordController.text,
      );
    } catch (e) {
      if (mounted) {
        setState(() {
          _errorMessage = e.toString().replaceFirst(
            RegExp(r'^ApiException\([^)]*\):\s*'),
            '',
          );
        });
      }
    } finally {
      if (mounted) {
        setState(() => _submitting = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Align(
                    alignment: AlignmentDirectional.centerEnd,
                    child: TextButton.icon(
                      key: const Key('login_language_toggle'),
                      onPressed: widget.onToggleLanguage,
                      icon: const Icon(Icons.translate, size: 18),
                      label: Text(l10n.t('language_label')),
                    ),
                  ),
                  const SizedBox(height: 8),
                  Center(child: const ErpBrandLogo(size: 64)),
                  const SizedBox(height: 16),
                  Text(
                    l10n.t('app_name'),
                    textAlign: TextAlign.center,
                    style: const TextStyle(
                      fontSize: 24,
                      fontWeight: FontWeight.w800,
                      color: ErpColors.ink,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    l10n.t('company_subtitle'),
                    textAlign: TextAlign.center,
                    style: const TextStyle(
                      fontSize: 13,
                      color: ErpColors.muted,
                    ),
                  ),
                  const SizedBox(height: 24),
                  if (widget.sessionExpiredNotice) ...[
                    _BannerBox(
                      color: ErpColors.warningBg,
                      borderColor: ErpColors.warningBorder,
                      textColor: ErpColors.warning,
                      icon: Icons.lock_clock,
                      text: l10n.t('session_expired_banner'),
                    ),
                    const SizedBox(height: 14),
                  ],
                  if (_errorMessage != null) ...[
                    _BannerBox(
                      color: ErpColors.dangerBg,
                      borderColor: ErpColors.dangerBorder,
                      textColor: ErpColors.danger,
                      icon: Icons.error_outline,
                      text: _errorMessage!,
                    ),
                    const SizedBox(height: 14),
                  ],
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(20),
                      child: Form(
                        key: _formKey,
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Text(
                              l10n.t('login_title'),
                              style: const TextStyle(
                                fontSize: 18,
                                fontWeight: FontWeight.w700,
                                color: ErpColors.ink,
                              ),
                            ),
                            const SizedBox(height: 4),
                            Text(
                              l10n.t('login_subtitle'),
                              style: const TextStyle(
                                fontSize: 13,
                                color: ErpColors.muted,
                              ),
                            ),
                            const SizedBox(height: 18),
                            TextFormField(
                              key: const Key('login_email_field'),
                              controller: _emailController,
                              keyboardType: TextInputType.emailAddress,
                              textDirection: TextDirection.ltr,
                              autofillHints: const [AutofillHints.email],
                              decoration: InputDecoration(
                                labelText: l10n.t('email'),
                                prefixIcon: const Icon(Icons.email_outlined),
                              ),
                              validator: (v) {
                                final value = (v ?? '').trim();
                                if (value.isEmpty || !value.contains('@')) {
                                  return l10n.t('email_required');
                                }
                                return null;
                              },
                            ),
                            const SizedBox(height: 14),
                            TextFormField(
                              key: const Key('login_password_field'),
                              controller: _passwordController,
                              obscureText: _obscurePassword,
                              textDirection: TextDirection.ltr,
                              autofillHints: const [AutofillHints.password],
                              onFieldSubmitted: (_) => _submit(),
                              decoration: InputDecoration(
                                labelText: l10n.t('password'),
                                prefixIcon: const Icon(Icons.lock_outline),
                                suffixIcon: IconButton(
                                  onPressed: () => setState(
                                    () => _obscurePassword = !_obscurePassword,
                                  ),
                                  icon: Icon(
                                    _obscurePassword
                                        ? Icons.visibility_outlined
                                        : Icons.visibility_off_outlined,
                                  ),
                                ),
                              ),
                              validator: (v) => (v == null || v.isEmpty)
                                  ? l10n.t('password_required')
                                  : null,
                            ),
                            const SizedBox(height: 20),
                            FilledButton(
                              key: const Key('login_submit_button'),
                              onPressed: _submitting ? null : _submit,
                              child: _submitting
                                  ? Row(
                                      mainAxisAlignment:
                                          MainAxisAlignment.center,
                                      children: [
                                        const SizedBox(
                                          width: 18,
                                          height: 18,
                                          child: CircularProgressIndicator(
                                            strokeWidth: 2,
                                            color: Colors.white,
                                          ),
                                        ),
                                        const SizedBox(width: 10),
                                        Text(l10n.t('signing_in')),
                                      ],
                                    )
                                  : Text(l10n.t('sign_in')),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                  if (AppConfig.isDevelopment) ...[
                    const SizedBox(height: 12),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Row(
                              children: [
                                Expanded(
                                  child: Text(
                                    'ENV: ${AppConfig.appEnv} · ${AppConfig.apiBaseUrl}',
                                    key: const Key('dev_api_url_banner'),
                                    textDirection: TextDirection.ltr,
                                    style: const TextStyle(
                                      fontSize: 11,
                                      color: ErpColors.muted,
                                    ),
                                  ),
                                ),
                                if (widget.onDevApiBaseUrlChanged != null)
                                  TextButton(
                                    onPressed: () => setState(() {
                                      _showDevUrlEditor = !_showDevUrlEditor;
                                      _devUrlController.text =
                                          AppConfig.apiBaseUrl;
                                    }),
                                    child: Text(
                                      _showDevUrlEditor ? 'Hide' : 'API',
                                      style: const TextStyle(fontSize: 11),
                                    ),
                                  ),
                              ],
                            ),
                            if (_showDevUrlEditor &&
                                widget.onDevApiBaseUrlChanged != null) ...[
                              const SizedBox(height: 8),
                              Wrap(
                                spacing: 6,
                                runSpacing: 6,
                                children: [
                                  ActionChip(
                                    label: const Text(
                                      'Emulator 10.0.2.2',
                                      style: TextStyle(fontSize: 11),
                                    ),
                                    onPressed: () =>
                                        _applyDevUrl('http://10.0.2.2:8000'),
                                  ),
                                  ActionChip(
                                    label: const Text(
                                      'iOS 127.0.0.1',
                                      style: TextStyle(fontSize: 11),
                                    ),
                                    onPressed: () =>
                                        _applyDevUrl('http://127.0.0.1:8000'),
                                  ),
                                ],
                              ),
                              const SizedBox(height: 8),
                              Row(
                                children: [
                                  Expanded(
                                    child: TextField(
                                      controller: _devUrlController,
                                      textDirection: TextDirection.ltr,
                                      decoration: InputDecoration(
                                        isDense: true,
                                        labelText: l10n.t('dev_api_endpoint'),
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: 8),
                                  FilledButton(
                                    onPressed: () =>
                                        _applyDevUrl(_devUrlController.text),
                                    child: Text(l10n.t('apply')),
                                  ),
                                ],
                              ),
                            ],
                          ],
                        ),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _BannerBox extends StatelessWidget {
  const _BannerBox({
    required this.color,
    required this.borderColor,
    required this.textColor,
    required this.icon,
    required this.text,
  });

  final Color color;
  final Color borderColor;
  final Color textColor;
  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: color,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: borderColor),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, color: textColor, size: 20),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              text,
              style: TextStyle(color: textColor, fontSize: 13),
            ),
          ),
        ],
      ),
    );
  }
}
