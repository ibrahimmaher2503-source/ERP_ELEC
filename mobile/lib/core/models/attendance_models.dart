class AuthorizedLocation {
  const AuthorizedLocation({
    required this.branchId,
    required this.branchCode,
    required this.branchName,
    required this.isPrimary,
    required this.geofenceConfigured,
    required this.locationName,
    required this.radiusMeters,
    required this.maxAccuracyMeters,
    required this.active,
    this.address,
    this.latitude,
    this.longitude,
  });

  final int branchId;
  final String branchCode;
  final String branchName;
  final String? address;
  final bool isPrimary;
  final bool geofenceConfigured;
  final String locationName;
  final double? latitude;
  final double? longitude;
  final int radiusMeters;
  final double maxAccuracyMeters;
  final bool active;

  factory AuthorizedLocation.fromJson(Map<String, dynamic> json) {
    return AuthorizedLocation(
      branchId: (json['branch_id'] as num).toInt(),
      branchCode: (json['branch_code'] ?? '').toString(),
      branchName: (json['branch_name'] ?? '').toString(),
      address: json['address']?.toString(),
      isPrimary: json['is_primary'] == true,
      geofenceConfigured: json['geofence_configured'] == true,
      locationName: (json['location_name'] ?? '').toString(),
      latitude: (json['latitude'] as num?)?.toDouble(),
      longitude: (json['longitude'] as num?)?.toDouble(),
      radiusMeters: (json['radius_meters'] as num?)?.toInt() ?? 150,
      maxAccuracyMeters:
          (json['max_accuracy_meters'] as num?)?.toDouble() ?? 30.0,
      active: json['active'] == true,
    );
  }
}

class EmployeeProfile {
  const EmployeeProfile({
    required this.id,
    required this.code,
    required this.name,
    required this.branchId,
    this.jobTitle,
  });

  final int id;
  final String code;
  final String name;
  final int branchId;
  final String? jobTitle;

  factory EmployeeProfile.fromJson(Map<String, dynamic> json) {
    return EmployeeProfile(
      id: (json['id'] as num).toInt(),
      code: (json['code'] ?? '').toString(),
      name: (json['name'] ?? '').toString(),
      branchId: (json['branch_id'] as num).toInt(),
      jobTitle: json['job_title']?.toString(),
    );
  }
}

class BranchSummary {
  const BranchSummary({
    required this.id,
    required this.code,
    required this.name,
    this.address,
  });

  final int id;
  final String code;
  final String name;
  final String? address;

  factory BranchSummary.fromJson(Map<String, dynamic> json) {
    return BranchSummary(
      id: (json['id'] as num).toInt(),
      code: (json['code'] ?? '').toString(),
      name: (json['name'] ?? '').toString(),
      address: json['address']?.toString(),
    );
  }
}

class ShiftSummary {
  const ShiftSummary({
    required this.id,
    required this.name,
    required this.workDate,
    required this.startTime,
    required this.endTime,
    required this.graceMinutes,
    this.scheduleId,
  });

  final int id;
  final int? scheduleId;
  final String name;
  final String workDate;
  final String startTime;
  final String endTime;
  final int graceMinutes;

  factory ShiftSummary.fromJson(Map<String, dynamic> json) {
    return ShiftSummary(
      id: (json['id'] as num).toInt(),
      scheduleId: (json['schedule_id'] as num?)?.toInt(),
      name: (json['name'] ?? '').toString(),
      workDate: (json['work_date'] ?? '').toString(),
      startTime: (json['start_time'] ?? '').toString(),
      endTime: (json['end_time'] ?? '').toString(),
      graceMinutes: (json['grace_minutes'] as num?)?.toInt() ?? 0,
    );
  }
}

class TodayAttendanceState {
  const TodayAttendanceState({
    required this.todayDate,
    required this.employee,
    required this.primaryBranch,
    required this.authorizedLocations,
    required this.status,
    required this.isCheckedIn,
    required this.canCheckIn,
    required this.canCheckOut,
    required this.workedMinutes,
    required this.lateMinutes,
    this.currentShift,
    this.checkInAt,
    this.checkOutAt,
  });

  final String todayDate;
  final EmployeeProfile employee;
  final BranchSummary primaryBranch;
  final List<AuthorizedLocation> authorizedLocations;
  final ShiftSummary? currentShift;
  final String status;
  final bool isCheckedIn;
  final bool canCheckIn;
  final bool canCheckOut;
  final String? checkInAt;
  final String? checkOutAt;
  final int workedMinutes;
  final int lateMinutes;

  factory TodayAttendanceState.fromJson(Map<String, dynamic> json) {
    final att = (json['attendance'] as Map<String, dynamic>?) ?? const {};
    final locs = (json['authorized_locations'] as List<dynamic>? ?? const [])
        .map((e) => AuthorizedLocation.fromJson(e as Map<String, dynamic>))
        .toList();
    return TodayAttendanceState(
      todayDate: (json['today_date'] ?? '').toString(),
      employee: EmployeeProfile.fromJson(
        json['employee'] as Map<String, dynamic>,
      ),
      primaryBranch: BranchSummary.fromJson(
        json['primary_branch'] as Map<String, dynamic>,
      ),
      authorizedLocations: locs,
      currentShift: json['current_shift'] is Map<String, dynamic>
          ? ShiftSummary.fromJson(json['current_shift'] as Map<String, dynamic>)
          : null,
      status: (att['status'] ?? 'no_shift').toString(),
      isCheckedIn: att['is_checked_in'] == true,
      canCheckIn: att['can_check_in'] == true,
      canCheckOut: att['can_check_out'] == true,
      checkInAt: att['check_in_at']?.toString(),
      checkOutAt: att['check_out_at']?.toString(),
      workedMinutes: (att['worked_minutes'] as num?)?.toInt() ?? 0,
      lateMinutes: (att['late_minutes'] as num?)?.toInt() ?? 0,
    );
  }
}

class AttendanceDayRecord {
  const AttendanceDayRecord({
    required this.scheduleId,
    required this.workDate,
    required this.shiftName,
    required this.workedMinutes,
    required this.lateMinutes,
    required this.missingPunch,
    required this.absent,
    required this.leave,
    required this.status,
    this.checkIn,
    this.checkOut,
    this.checkInBranch,
    this.checkOutBranch,
  });

  final int scheduleId;
  final String workDate;
  final String shiftName;
  final String? checkIn;
  final String? checkOut;
  final int workedMinutes;
  final int lateMinutes;
  final bool missingPunch;
  final bool absent;
  final bool leave;
  final String status;
  final String? checkInBranch;
  final String? checkOutBranch;

  factory AttendanceDayRecord.fromJson(Map<String, dynamic> json) {
    return AttendanceDayRecord(
      scheduleId: (json['schedule_id'] as num).toInt(),
      workDate: (json['work_date'] ?? '').toString(),
      shiftName: (json['shift_name'] ?? '').toString(),
      checkIn: json['check_in']?.toString(),
      checkOut: json['check_out']?.toString(),
      workedMinutes: (json['worked_minutes'] as num?)?.toInt() ?? 0,
      lateMinutes: (json['late_minutes'] as num?)?.toInt() ?? 0,
      missingPunch: json['missing_punch'] == true,
      absent: json['absent'] == true,
      leave: json['leave'] == true,
      status: (json['status'] ?? '').toString(),
      checkInBranch: json['check_in_branch']?.toString(),
      checkOutBranch: json['check_out_branch']?.toString(),
    );
  }
}

class AttendanceMonthSummary {
  const AttendanceMonthSummary({
    required this.month,
    required this.presentDays,
    required this.lateDays,
    required this.absentDays,
    required this.leaveDays,
    required this.missingCheckouts,
    required this.totalWorkedMinutes,
    required this.totalLateMinutes,
  });

  final String month;
  final int presentDays;
  final int lateDays;
  final int absentDays;
  final int leaveDays;
  final int missingCheckouts;
  final int totalWorkedMinutes;
  final int totalLateMinutes;

  factory AttendanceMonthSummary.fromJson(Map<String, dynamic> json) {
    return AttendanceMonthSummary(
      month: (json['month'] ?? '').toString(),
      presentDays: (json['present_days'] as num?)?.toInt() ?? 0,
      lateDays: (json['late_days'] as num?)?.toInt() ?? 0,
      absentDays: (json['absent_days'] as num?)?.toInt() ?? 0,
      leaveDays: (json['leave_days'] as num?)?.toInt() ?? 0,
      missingCheckouts: (json['missing_checkouts'] as num?)?.toInt() ?? 0,
      totalWorkedMinutes: (json['total_worked_minutes'] as num?)?.toInt() ?? 0,
      totalLateMinutes: (json['total_late_minutes'] as num?)?.toInt() ?? 0,
    );
  }
}

class AttendanceExceptionItem {
  const AttendanceExceptionItem({
    required this.id,
    required this.scheduleId,
    required this.workDate,
    required this.kind,
    required this.status,
    required this.reason,
    this.reviewReason,
  });

  final int id;
  final int scheduleId;
  final String workDate;
  final String kind;
  final String status;
  final String reason;
  final String? reviewReason;

  factory AttendanceExceptionItem.fromJson(Map<String, dynamic> json) {
    return AttendanceExceptionItem(
      id: (json['id'] as num).toInt(),
      scheduleId: (json['schedule_id'] as num).toInt(),
      workDate: (json['work_date'] ?? '').toString(),
      kind: (json['kind'] ?? '').toString(),
      status: (json['status'] ?? '').toString(),
      reason: (json['reason'] ?? '').toString(),
      reviewReason: json['review_reason']?.toString(),
    );
  }
}

class RegisteredDevice {
  const RegisteredDevice({
    required this.id,
    required this.deviceUid,
    required this.deviceName,
    required this.platform,
    required this.attestationProvider,
    required this.attestationStatus,
    required this.isTrusted,
    required this.status,
    required this.isCurrent,
    required this.lastSeenAt,
    this.osVersion,
  });

  final int id;
  final String deviceUid;
  final String deviceName;
  final String platform;
  final String? osVersion;
  final String attestationProvider;
  final String attestationStatus;
  final bool isTrusted;
  final String status;
  final bool isCurrent;
  final String lastSeenAt;

  factory RegisteredDevice.fromJson(Map<String, dynamic> json) {
    return RegisteredDevice(
      id: (json['id'] as num).toInt(),
      deviceUid: (json['device_uid'] ?? '').toString(),
      deviceName: (json['device_name'] ?? '').toString(),
      platform: (json['platform'] ?? '').toString(),
      osVersion: json['os_version']?.toString(),
      attestationProvider: (json['attestation_provider'] ?? 'unverified')
          .toString(),
      attestationStatus: (json['attestation_status'] ?? 'unverified')
          .toString(),
      isTrusted: json['is_trusted'] == true,
      status: (json['status'] ?? '').toString(),
      isCurrent: json['is_current'] == true,
      lastSeenAt: (json['last_seen_at'] ?? '').toString(),
    );
  }
}

class PunchActionResult {
  const PunchActionResult({
    required this.punchId,
    required this.kind,
    required this.occurredAt,
    required this.branchName,
    required this.distanceMeters,
    required this.idempotentReplay,
    required this.today,
  });

  final int punchId;
  final String kind;
  final String occurredAt;
  final String branchName;
  final double distanceMeters;
  final bool idempotentReplay;
  final TodayAttendanceState today;

  factory PunchActionResult.fromJson(Map<String, dynamic> json) {
    return PunchActionResult(
      punchId: (json['punch_id'] as num).toInt(),
      kind: (json['kind'] ?? '').toString(),
      occurredAt: (json['occurred_at'] ?? '').toString(),
      branchName: (json['branch_name'] ?? '').toString(),
      distanceMeters: (json['distance_meters'] as num?)?.toDouble() ?? 0.0,
      idempotentReplay: json['idempotent_replay'] == true,
      today: TodayAttendanceState.fromJson(
        json['today'] as Map<String, dynamic>,
      ),
    );
  }
}
