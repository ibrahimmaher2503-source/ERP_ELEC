import 'package:flutter/material.dart';

class AppLocalizations {
  const AppLocalizations(this.locale);

  final Locale locale;

  bool get isArabic => locale.languageCode == 'ar';

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations) ??
        const AppLocalizations(Locale('ar'));
  }

  static const LocalizationsDelegate<AppLocalizations> delegate =
      _AppLocalizationsDelegate();

  String t(String key, [Map<String, String> params = const {}]) {
    final map = isArabic ? _ar : _en;
    var text = map[key] ?? _en[key] ?? key;
    params.forEach((k, v) {
      text = text.replaceAll('{$k}', v);
    });
    return text;
  }

  String statusLabel(String status) {
    return switch (status) {
      'checked_in' => t('status_checked_in'),
      'completed' || 'present' => t('status_present'),
      'late' => t('status_late'),
      'absent' => t('status_absent'),
      'missing_checkout' || 'missing_punch' => t('status_missing_checkout'),
      'on_leave' || 'leave' => t('status_leave'),
      'not_checked_in' || 'scheduled' => t('status_not_checked_in'),
      _ => t('status_no_shift'),
    };
  }

  String exceptionKindLabel(String kind) {
    return switch (kind) {
      'correction' => t('kind_correction'),
      'leave' => t('kind_leave'),
      'overtime' => t('kind_overtime'),
      _ => kind,
    };
  }

  String exceptionStatusLabel(String status) {
    return switch (status) {
      'approved' => t('exc_approved'),
      'rejected' => t('exc_rejected'),
      _ => t('exc_pending'),
    };
  }

  static const Map<String, String> _ar = {
    'app_name': 'بوابة الحضور الذكية',
    'company_subtitle': 'نظام إدارة الأعمال الكهربائية · Technical Power',
    'login_title': 'تسجيل دخول الموظف',
    'login_subtitle': 'استخدم بيانات حسابك المربوط في نظام ERP',
    'email': 'البريد الإلكتروني',
    'password': 'كلمة المرور',
    'sign_in': 'تسجيل الدخول',
    'signing_in': 'جارٍ التحقق وتسجيل الجهاز...',
    'email_required': 'أدخل البريد الإلكتروني الصحيح.',
    'password_required': 'أدخل كلمة المرور.',
    'session_expired_banner': 'انتهت صلاحية الجلسة أو تم إلغاؤها؛ يرجى تسجيل الدخول مجددًا.',
    'nav_home': 'الرئيسية',
    'nav_history': 'السجل',
    'nav_exceptions': 'الاستثناءات',
    'nav_devices': 'الجلسة والأجهزة',
    'employee_id': 'الرقم الوظيفي',
    'assigned_branch': 'الفرع الأساسي',
    'authorized_branches': 'الفروع المصرح بها',
    'today_status': 'حالة اليوم',
    'current_shift': 'الوردية الحالية',
    'no_shift_scheduled': 'لا توجد وردية مجدولة اليوم',
    'check_in_time': 'وقت الحضور',
    'check_out_time': 'وقت الانصراف',
    'working_hours': 'ساعات العمل',
    'late_minutes': 'التأخير',
    'minutes_short': '{m} د',
    'hours_minutes': '{h} س {m} د',
    'gps_verification': 'التحقق من الموقع الجغرافي (GPS)',
    'verify_gps': 'فحص دقة GPS والموقع',
    'verifying_gps': 'جارٍ تحديد الموقع...',
    'gps_ready': 'الموقع جاهز داخل النطاق ({branch} · {dist} م)',
    'gps_outside': 'خارج النطاق المسموح ({branch}: {dist} م / الحد {radius} م)',
    'gps_poor_accuracy': 'دقة GPS غير كافية ({acc} م / الحد {max} م)',
    'gps_permission_denied': 'تم رفض إذن الموقع؛ فعّل إذن الموقع للمتابعة.',
    'gps_permission_forever': 'تم حظر إذن الموقع نهائيًا؛ افتح إعدادات التطبيق لتفعيله.',
    'gps_service_disabled': 'خدمة الموقع (GPS) مغلقة على الهاتف.',
    'gps_mock_detected': 'تحذير أمني: تم رصد موقع وهمي (Mock Location).',
    'gps_privacy_note': 'لا يتم تتبع موقعك في الخلفية؛ يُقرأ الموقع فقط عند تسجيل الحضور أو الانصراف.',
    'check_in_btn': 'تسجيل الحضور',
    'check_out_btn': 'تسجيل الانصراف',
    'submitting': 'جارٍ التنفيذ...',
    'check_in_success': 'تم تسجيل الحضور بنجاح في {branch} الساعة {time}',
    'check_out_success': 'تم تسجيل الانصراف بنجاح في {branch} الساعة {time}',
    'view_branches': 'عرض الفروع المصرح بها ({n})',
    'authorized_branches_title': 'مواقع العمل المصرح بها',
    'radius_and_acc': 'نصف القطر: {r} م · أقصى خطأ مسموح: {a} م',
    'branch_coords': 'الإحداثيات: {lat}, {lng}',
    'dev_api_endpoint': 'عنوان الخادم المحلي للتطوير',
    'apply': 'تطبيق',
    'primary_badge': 'أساسي',
    'configured_badge': 'مفعّل',
    'not_configured_badge': 'غير مهيأ',
    'status_checked_in': 'على رأس العمل',
    'status_present': 'حاضر / مكتمل',
    'status_late': 'حضور متأخر',
    'status_absent': 'غائب',
    'status_missing_checkout': 'انصراف مفقود',
    'status_leave': 'إجازة معتمدة',
    'status_not_checked_in': 'لم يسجل حضور بعد',
    'status_no_shift': 'بدون وردية',
    'history_title': 'سجل الحضور الشهري',
    'present_days': 'أيام الحضور',
    'worked_hours_total': 'إجمالي ساعات العمل',
    'late_arrivals': 'أيام التأخير',
    'missing_checkouts': 'انصراف مفقود',
    'no_history': 'لا توجد سجلات حضور لهذا الشهر',
    'request_correction': 'طلب تصحيح',
    'exceptions_title': 'طلبات الاستثناء والتصحيح',
    'new_exception': 'تقديم طلب جديد',
    'work_date': 'تاريخ العمل',
    'exception_kind': 'نوع الطلب',
    'kind_correction': 'تصحيح حضور وانصراف',
    'kind_leave': 'طلب إجازة',
    'kind_overtime': 'اعتماد وقت إضافي',
    'check_in_clock': 'وقت الحضور المقترح (HH:mm)',
    'check_out_clock': 'وقت الانصراف المقترح (HH:mm)',
    'break_minutes': 'دقائق الراحة',
    'overtime_minutes': 'دقائق الوقت الإضافي',
    'reason': 'السبب والمبرر (5 أحرف فأكثر)',
    'submit_exception': 'إرسال للموارد البشرية',
    'exception_submitted': 'تم إرسال الطلب بنجاح للمراجعة المستقلة.',
    'exc_pending': 'قيد المراجعة',
    'exc_approved': 'معتمد',
    'exc_rejected': 'مرفوض',
    'no_exceptions': 'لم تقدم طلبات استثناء بعد',
    'devices_title': 'إدارة الجهاز والجلسة',
    'current_device': 'الجهاز الحالي',
    'security_status': 'حالة أمان الجهاز',
    'device_trusted': 'جهاز موثوق',
    'device_risk': 'تنبيه أمان (Root / Jailbreak)',
    'registered_devices': 'الأجهزة المسجلة',
    'revoke_device': 'إلغاء الجهاز',
    'logout': 'تسجيل الخروج',
    'logout_confirm': 'هل تريد تسجيل الخروج وإنهاء الجلسة الحالية؟',
    'cancel': 'إلغاء',
    'confirm': 'تأكيد',
    'retry': 'إعادة المحاولة',
    'open_settings': 'الإعدادات',
    'language_label': 'English',
    'refresh': 'تحديث',
    'branch_selection_locked': 'يتم التحقق من الفرع المصرح به تلقائيًا عبر الخادم',
  };

  static const Map<String, String> _en = {
    'app_name': 'TP Attendance',
    'company_subtitle': 'Technical Power Electrical ERP',
    'login_title': 'Employee Sign In',
    'login_subtitle': 'Sign in using your linked ERP account credentials',
    'email': 'Email Address',
    'password': 'Password',
    'sign_in': 'Sign In',
    'signing_in': 'Verifying credentials & device...',
    'email_required': 'Enter a valid email address.',
    'password_required': 'Enter your password.',
    'session_expired_banner': 'Your session expired or was revoked. Please sign in again.',
    'nav_home': 'Home',
    'nav_history': 'History',
    'nav_exceptions': 'Exceptions',
    'nav_devices': 'Session',
    'employee_id': 'Employee ID',
    'assigned_branch': 'Assigned Branch',
    'authorized_branches': 'Authorized Branches',
    'today_status': "Today's Status",
    'current_shift': 'Current Shift',
    'no_shift_scheduled': 'No shift scheduled today',
    'check_in_time': 'Check-In',
    'check_out_time': 'Check-Out',
    'working_hours': 'Working Hours',
    'late_minutes': 'Late',
    'minutes_short': '{m}m',
    'hours_minutes': '{h}h {m}m',
    'gps_verification': 'GPS Geofence Verification',
    'verify_gps': 'Verify GPS & Geofence',
    'verifying_gps': 'Acquiring GPS fix...',
    'gps_ready': 'Inside geofence ({branch} · {dist}m)',
    'gps_outside': 'Outside radius ({branch}: {dist}m / max {radius}m)',
    'gps_poor_accuracy': 'GPS accuracy too low ({acc}m / max {max}m)',
    'gps_permission_denied': 'Location permission denied. Grant access to punch in/out.',
    'gps_permission_forever': 'Location permission permanently denied. Enable it in app settings.',
    'gps_service_disabled': 'Device GPS / Location services are turned off.',
    'gps_mock_detected': 'Security alert: Mock location provider detected.',
    'gps_privacy_note': 'No background tracking: GPS is read only during check-in or check-out.',
    'check_in_btn': 'Check In',
    'check_out_btn': 'Check Out',
    'submitting': 'Submitting...',
    'check_in_success': 'Checked in at {branch} ({time})',
    'check_out_success': 'Checked out at {branch} ({time})',
    'view_branches': 'Authorized Branches ({n})',
    'authorized_branches_title': 'Authorized Geofence Locations',
    'radius_and_acc': 'Radius: {r}m · Max accuracy: {a}m',
    'primary_badge': 'Primary',
    'configured_badge': 'Active',
    'not_configured_badge': 'Not Configured',
    'status_checked_in': 'Checked In',
    'status_present': 'Present',
    'status_late': 'Late',
    'status_absent': 'Absent',
    'status_missing_checkout': 'Missing Check-Out',
    'status_leave': 'Approved Leave',
    'status_not_checked_in': 'Not Checked In',
    'status_no_shift': 'No Shift',
    'history_title': 'Attendance History',
    'present_days': 'Present Days',
    'worked_hours_total': 'Total Hours',
    'late_arrivals': 'Late Arrivals',
    'missing_checkouts': 'Missing Check-Outs',
    'no_history': 'No attendance records found for this month',
    'request_correction': 'Request Correction',
    'exceptions_title': 'Attendance Exceptions',
    'new_exception': 'New Exception Request',
    'work_date': 'Work Date',
    'exception_kind': 'Request Type',
    'kind_correction': 'Time Correction',
    'kind_leave': 'Leave Request',
    'kind_overtime': 'Overtime Approval',
    'check_in_clock': 'Corrected Check-In (HH:mm)',
    'check_out_clock': 'Corrected Check-Out (HH:mm)',
    'break_minutes': 'Break Minutes',
    'overtime_minutes': 'Overtime Minutes',
    'reason': 'Reason (minimum 5 characters)',
    'submit_exception': 'Submit to HR',
    'exception_submitted': 'Exception request submitted for HR review.',
    'exc_pending': 'Pending',
    'exc_approved': 'Approved',
    'exc_rejected': 'Rejected',
    'no_exceptions': 'No exception requests submitted yet',
    'devices_title': 'Session & Device Security',
    'current_device': 'Current Device',
    'security_status': 'Device Integrity',
    'device_trusted': 'Trusted Device',
    'device_risk': 'Security Warning (Root/Jailbreak)',
    'registered_devices': 'Registered Devices',
    'revoke_device': 'Revoke Device',
    'logout': 'Log Out',
    'logout_confirm': 'Log out and revoke your active mobile session token?',
    'cancel': 'Cancel',
    'confirm': 'Confirm',
    'retry': 'Retry',
    'open_settings': 'App Settings',
    'language_label': 'العربية',
    'refresh': 'Refresh',
    'branch_selection_locked': 'Authorized branch verified automatically by server',
    'branch_coords': 'Coordinates: {lat}, {lng}',
    'dev_api_endpoint': 'Local Development API URL',
    'apply': 'Apply',
  };
}

class _AppLocalizationsDelegate
    extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  bool isSupported(Locale locale) => ['ar', 'en'].contains(locale.languageCode);

  @override
  Future<AppLocalizations> load(Locale locale) async =>
      AppLocalizations(locale);

  @override
  bool shouldReload(covariant LocalizationsDelegate<AppLocalizations> old) =>
      false;
}
