import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'core/config/app_config.dart';
import 'core/l10n/app_localizations.dart';
import 'core/models/attendance_models.dart';
import 'core/network/attendance_api_client.dart';
import 'core/security/device_location_service.dart';
import 'core/storage/session_storage.dart';
import 'core/theme/erp_theme.dart';
import 'features/auth/login_screen.dart';
import 'features/dashboard/home_dashboard_screen.dart';
import 'features/devices/devices_screen.dart';
import 'features/exceptions/exceptions_screen.dart';
import 'features/history/attendance_history_screen.dart';

class ErpAttendanceApp extends StatefulWidget {
  const ErpAttendanceApp({
    super.key,
    SessionStorage? storage,
    LocationSecurityService? locationService,
    AttendanceApi Function({
      required SessionStorage storage,
      required VoidCallback onUnauthorized,
      required String Function() localeCodeProvider,
    })?
    apiFactory,
  }) : _storage = storage,
       _locationService = locationService,
       _apiFactory = apiFactory;

  final SessionStorage? _storage;
  final LocationSecurityService? _locationService;
  final AttendanceApi Function({
    required SessionStorage storage,
    required VoidCallback onUnauthorized,
    required String Function() localeCodeProvider,
  })?
  _apiFactory;

  @override
  State<ErpAttendanceApp> createState() => _ErpAttendanceAppState();
}

class _ErpAttendanceAppState extends State<ErpAttendanceApp>
    with WidgetsBindingObserver {
  late final SessionStorage _storage;
  late final LocationSecurityService _locationService;
  late final AttendanceApi _api;

  Locale _locale = const Locale('ar');
  bool _bootstrapping = true;
  bool _sessionExpired = false;
  TodayAttendanceState? _todayState;
  int _navIndex = 0;
  int _syncRevision = 0;
  String? _pendingExceptionDate;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _storage = widget._storage ?? SecureSessionStorage();
    _locationService =
        widget._locationService ?? PlatformLocationSecurityService();
    _api =
        widget._apiFactory?.call(
          storage: _storage,
          onUnauthorized: _handleUnauthorized,
          localeCodeProvider: () => _locale.languageCode,
        ) ??
        HttpAttendanceApiClient(
          storage: _storage,
          onUnauthorized: _handleUnauthorized,
          localeCodeProvider: () => _locale.languageCode,
        );
    _bootstrap();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _todayState != null) {
      _silentRefreshOnResume();
    }
  }

  Future<void> _silentRefreshOnResume() async {
    try {
      await _refreshToday();
    } catch (_) {
      // Ignore transient network errors on background resume.
    }
  }

  Future<void> _bootstrap() async {
    if (AppConfig.isDevelopment) {
      final savedDevUrl = await _storage.readDevApiBaseUrl();
      if (savedDevUrl != null && savedDevUrl.isNotEmpty) {
        try {
          AppConfig.setDevBaseUrlOverride(savedDevUrl);
        } catch (_) {
          await _storage.saveDevApiBaseUrl(null);
        }
      }
    }
    final lang = await _storage.readLanguageCode();
    final token = await _storage.readToken();
    TodayAttendanceState? loaded;
    if (token != null && token.isNotEmpty) {
      try {
        loaded = await _api.fetchToday();
      } on ApiException {
        loaded = null;
      } catch (_) {
        loaded = null;
      }
    }
    if (!mounted) return;
    setState(() {
      _locale = Locale(lang);
      _todayState = loaded;
      _bootstrapping = false;
    });
  }

  void _handleUnauthorized() {
    if (!mounted) return;
    setState(() {
      _todayState = null;
      _sessionExpired = true;
      _navIndex = 0;
    });
  }

  Future<void> _toggleLanguage() async {
    final next = _locale.languageCode == 'ar' ? 'en' : 'ar';
    await _storage.saveLanguageCode(next);
    if (!mounted) return;
    setState(() => _locale = Locale(next));
  }

  Future<void> _signIn(String email, String password) async {
    final device = await _locationService.getDeviceMetadata();
    final security = await _locationService.assessDeviceSecurity();
    final today = await _api.login(
      email: email,
      password: password,
      device: device,
      security: security,
    );
    if (!mounted) return;
    setState(() {
      _todayState = today;
      _sessionExpired = false;
      _navIndex = 0;
    });
  }

  Future<void> _refreshToday() async {
    final updated = await _api.fetchToday();
    if (!mounted) return;
    setState(() {
      _todayState = updated;
      _syncRevision++;
    });
  }

  Future<void> _logout() async {
    await _api.logout();
    if (!mounted) return;
    setState(() {
      _todayState = null;
      _sessionExpired = false;
      _navIndex = 0;
    });
  }

  Future<void> _updateDevApiBaseUrl(String? url) async {
    AppConfig.setDevBaseUrlOverride(url);
    await _storage.saveDevApiBaseUrl(url);
    if (mounted) {
      setState(() {});
    }
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      debugShowCheckedModeBanner: false,
      title: 'Technical Power Attendance',
      theme: ErpTheme.build(),
      locale: _locale,
      supportedLocales: const [Locale('ar'), Locale('en')],
      localizationsDelegates: const [
        AppLocalizations.delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      home: _buildHome(),
    );
  }

  Widget _buildHome() {
    if (_bootstrapping) {
      return const Scaffold(
        body: Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ErpBrandLogo(size: 64),
              SizedBox(height: 16),
              CircularProgressIndicator(),
            ],
          ),
        ),
      );
    }

    if (_todayState == null) {
      return LoginScreen(
        onSignIn: _signIn,
        onToggleLanguage: _toggleLanguage,
        sessionExpiredNotice: _sessionExpired,
        onDevApiBaseUrlChanged: AppConfig.isDevelopment
            ? _updateDevApiBaseUrl
            : null,
      );
    }

    return Builder(
      builder: (context) {
        final l10n = AppLocalizations.of(context);
        final pages = [
          HomeDashboardScreen(
            todayState: _todayState!,
            api: _api,
            locationService: _locationService,
            onStateUpdated: (next) => setState(() {
              _todayState = next;
              _syncRevision++;
            }),
            onRefresh: _refreshToday,
          ),
          AttendanceHistoryScreen(
            api: _api,
            refreshSignal: _syncRevision,
            onRequestCorrection: (workDate) {
              setState(() {
                _pendingExceptionDate = workDate;
                _navIndex = 2;
              });
            },
          ),
          ExceptionsScreen(
            api: _api,
            initialWorkDate: _pendingExceptionDate,
            refreshSignal: _syncRevision,
          ),
          DevicesScreen(
            api: _api,
            locationService: _locationService,
            onLogout: _logout,
            onToggleLanguage: _toggleLanguage,
            refreshSignal: _syncRevision,
          ),
        ];

        return Scaffold(
          appBar: AppBar(
            title: Row(
              children: [
                const ErpBrandLogo(size: 28),
                const SizedBox(width: 10),
                Flexible(
                  child: Text(
                    l10n.t('app_name'),
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontWeight: FontWeight.w800,
                      fontSize: 17,
                    ),
                  ),
                ),
              ],
            ),
            actions: [
              IconButton(
                key: const Key('appbar_language_toggle'),
                tooltip: l10n.t('language_label'),
                onPressed: _toggleLanguage,
                icon: const Icon(Icons.translate),
              ),
              IconButton(
                key: const Key('appbar_refresh_btn'),
                tooltip: l10n.t('refresh'),
                onPressed: _refreshToday,
                icon: const Icon(Icons.refresh),
              ),
            ],
          ),
          body: IndexedStack(index: _navIndex, children: pages),
          bottomNavigationBar: NavigationBar(
            selectedIndex: _navIndex,
            onDestinationSelected: (idx) => setState(() {
              if (idx != _navIndex && idx != 0) {
                _syncRevision++;
              }
              _navIndex = idx;
            }),
            destinations: [
              NavigationDestination(
                icon: const Icon(Icons.home_outlined),
                selectedIcon: const Icon(Icons.home),
                label: l10n.t('nav_home'),
              ),
              NavigationDestination(
                icon: const Icon(Icons.calendar_month_outlined),
                selectedIcon: const Icon(Icons.calendar_month),
                label: l10n.t('nav_history'),
              ),
              NavigationDestination(
                icon: const Icon(Icons.assignment_late_outlined),
                selectedIcon: const Icon(Icons.assignment_late),
                label: l10n.t('nav_exceptions'),
              ),
              NavigationDestination(
                icon: const Icon(Icons.verified_user_outlined),
                selectedIcon: const Icon(Icons.verified_user),
                label: l10n.t('nav_devices'),
              ),
            ],
          ),
        );
      },
    );
  }
}
