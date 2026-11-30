class CairoTime {
  static bool isEgyptDst(DateTime utc) {
    final year = utc.year;
    // Egypt DST runs from last Friday of April 00:00 EET (22:00Z Thu) to last Thursday of October 24:00 EEST (21:00Z Thu).
    final aprilEnd = DateTime.utc(year, 4, 30);
    final lastFridayAprilOffset = (aprilEnd.weekday - DateTime.friday + 7) % 7;
    final dstStartUtc = DateTime.utc(
      year,
      4,
      30 - lastFridayAprilOffset,
    ).subtract(const Duration(hours: 2));

    final octEnd = DateTime.utc(year, 10, 31);
    final lastThursdayOctOffset = (octEnd.weekday - DateTime.thursday + 7) % 7;
    final dstEndUtc = DateTime.utc(
      year,
      10,
      31 - lastThursdayOctOffset,
    ).add(const Duration(hours: 21));

    return !utc.isBefore(dstStartUtc) && utc.isBefore(dstEndUtc);
  }

  static DateTime toCairo(DateTime dt) {
    final utc = dt.toUtc();
    final offsetHours = isEgyptDst(utc) ? 3 : 2;
    return utc.add(Duration(hours: offsetHours));
  }

  static String formatHm(String? iso) {
    if (iso == null || iso.isEmpty) {
      return '—';
    }
    final parsed = DateTime.tryParse(iso);
    if (parsed == null) {
      return '—';
    }
    final cairo = toCairo(parsed);
    final hh = cairo.hour.toString().padLeft(2, '0');
    final mm = cairo.minute.toString().padLeft(2, '0');
    return '$hh:$mm';
  }

  static String toIsoWithCairoOffset(String workDate, String hhMm) {
    final parts = workDate.split('-');
    final hmParts = hhMm.split(':');
    final year = int.parse(parts[0]);
    final month = int.parse(parts[1]);
    final day = int.parse(parts[2]);
    final hour = int.parse(hmParts[0]);
    final minute = int.parse(hmParts[1]);
    final approxUtc = DateTime.utc(year, month, day, hour, minute);
    final offset = isEgyptDst(approxUtc) ? '+03:00' : '+02:00';
    return '${workDate}T${hour.toString().padLeft(2, '0')}:${minute.toString().padLeft(2, '0')}:00$offset';
  }

  static String formatDuration(
    int totalMinutes, {
    required bool isArabic,
  }) {
    if (totalMinutes <= 0) {
      return isArabic ? '0 د' : '0m';
    }
    final h = totalMinutes ~/ 60;
    final m = totalMinutes % 60;
    if (isArabic) {
      if (h > 0 && m > 0) return '$h س $m د';
      if (h > 0) return '$h س';
      return '$m د';
    } else {
      if (h > 0 && m > 0) return '${h}h ${m}m';
      if (h > 0) return '${h}h';
      return '${m}m';
    }
  }
}
