import 'dart:math' as math;
import 'package:flutter/material.dart';

class ErpColors {
  static const Color primary = Color(0xFF2563EB);
  static const Color primaryStrong = Color(0xFF1D4ED8);
  static const Color accentTeal = Color(0xFF14B8A6);
  static const Color tint = Color(0xFFEEF4FF);
  static const Color canvas = Color(0xFFF3F8FC);
  static const Color surface = Color(0xFFFFFFFF);
  static const Color ink = Color(0xFF172B4D);
  static const Color muted = Color(0xFF526780);
  static const Color border = Color(0xFFDFE7F2);

  static const Color success = Color(0xFF166534);
  static const Color successBg = Color(0xFFF0FDF4);
  static const Color successBorder = Color(0xFFBBF7D0);

  static const Color warning = Color(0xFF92400E);
  static const Color warningBg = Color(0xFFFFFBEB);
  static const Color warningBorder = Color(0xFFFDE68A);

  static const Color danger = Color(0xFF991B1B);
  static const Color dangerBg = Color(0xFFFEF2F2);
  static const Color dangerBorder = Color(0xFFFECACA);
}

class ErpTheme {
  static ThemeData build() {
    final scheme = ColorScheme.fromSeed(
      seedColor: ErpColors.primary,
      primary: ErpColors.primary,
      secondary: ErpColors.accentTeal,
      surface: ErpColors.surface,
      error: ErpColors.danger,
    );

    return ThemeData(
      useMaterial3: true,
      colorScheme: scheme,
      scaffoldBackgroundColor: ErpColors.canvas,
      appBarTheme: const AppBarTheme(
        backgroundColor: ErpColors.surface,
        foregroundColor: ErpColors.ink,
        elevation: 0,
        scrolledUnderElevation: 1,
        centerTitle: false,
      ),
      cardTheme: CardThemeData(
        color: ErpColors.surface,
        elevation: 0,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(14),
          side: const BorderSide(color: ErpColors.border),
        ),
        margin: EdgeInsets.zero,
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: ErpColors.surface,
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(10),
          borderSide: const BorderSide(color: ErpColors.border),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(10),
          borderSide: const BorderSide(color: ErpColors.border),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(10),
          borderSide: const BorderSide(color: ErpColors.primary, width: 1.6),
        ),
        contentPadding: const EdgeInsets.symmetric(
          horizontal: 14,
          vertical: 14,
        ),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: ErpColors.primary,
          foregroundColor: Colors.white,
          minimumSize: const Size(0, 48),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(10),
          ),
          textStyle: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: ErpColors.primaryStrong,
          side: const BorderSide(color: ErpColors.border),
          minimumSize: const Size(0, 46),
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(10),
          ),
        ),
      ),
    );
  }
}

class ErpBrandLogo extends StatelessWidget {
  const ErpBrandLogo({super.key, this.size = 44});

  final double size;

  @override
  Widget build(BuildContext context) {
    return CustomPaint(
      size: Size.square(size),
      painter: _ErpHexBoltPainter(),
    );
  }
}

class _ErpHexBoltPainter extends CustomPainter {
  @override
  void paint(Canvas canvas, Size size) {
    final cx = size.width / 2;
    final cy = size.height / 2;
    final radius = size.width * 0.46;

    final hexPath = Path();
    for (var i = 0; i < 6; i++) {
      final angle = (60 * i - 90) * math.pi / 180;
      final px = cx + radius * math.cos(angle);
      final py = cy + radius * math.sin(angle);
      if (i == 0) {
        hexPath.moveTo(px, py);
      } else {
        hexPath.lineTo(px, py);
      }
    }
    hexPath.close();

    canvas.drawPath(
      hexPath,
      Paint()
        ..color = ErpColors.primaryStrong
        ..style = PaintingStyle.fill,
    );

    canvas.drawPath(
      hexPath,
      Paint()
        ..color = ErpColors.accentTeal
        ..style = PaintingStyle.stroke
        ..strokeWidth = size.width * 0.05,
    );

    final sx = size.width / 44;
    final sy = size.height / 48;
    final boltPath = Path()
      ..moveTo(24 * sx, 8 * sy)
      ..lineTo(11 * sx, 27 * sy)
      ..lineTo(21 * sx, 27 * sy)
      ..lineTo(19 * sx, 40 * sy)
      ..lineTo(33 * sx, 19 * sy)
      ..lineTo(22 * sx, 19 * sy)
      ..close();

    canvas.drawPath(
      boltPath,
      Paint()
        ..color = Colors.white
        ..style = PaintingStyle.fill,
    );
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
