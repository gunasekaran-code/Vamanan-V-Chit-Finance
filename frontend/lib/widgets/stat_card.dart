import 'package:flutter/material.dart';
import '../theme/app_theme.dart';

/// A metric tile: the icon pinned to the top-end corner, and the value
/// directly above the label at the bottom.
///
///   ┌──────────────────────────┐
///   │                   [icon] │
///   │                          │
///   │ ₹1,14,92,971.00          │
///   │ +12% (optional trend)    │
///   │ Interest Revenue         │
///   │ this month (optional)    │
///   └──────────────────────────┘
///
/// Use this for every KPI card in the app, inside a [ResponsiveStatGrid];
/// screens should not build their own stat-card styles.
///
/// The value has the card's full width (it does not share a row with the
/// icon), so long amounts stay large. Sizes follow the screen width
/// (mobile / tablet / web). The card does not use a LayoutBuilder because
/// [ResponsiveStatGrid] measures every row with IntrinsicHeight, which
/// LayoutBuilder does not support.
class StatCard extends StatelessWidget {
  final String label;
  final String value;
  final String? trend;
  final bool trendUp; // Determines trend text color (green for true, red for false)
  final IconData icon;
  final Color iconColor;
  final Color iconBackground;

  /// Optional small line under the label, e.g. "3 still to collect".
  final String? subtitle;

  /// Colour of [subtitle]; muted grey when null.
  final Color? subtitleColor;

  const StatCard({
    super.key,
    required this.label,
    required this.value,
    this.trend,
    this.trendUp = true,
    required this.icon,
    required this.iconColor,
    required this.iconBackground,
    this.subtitle,
    this.subtitleColor,
  });

  /// Figures (counts, ₹ amounts) stay on one line and shrink only if wider
  /// than the card. Values with words (a name, "12 Dec 2026", "14 days")
  /// wrap onto a second line instead, so they never shrink to unreadable.
  static final _hasLetters = RegExp(r'[A-Za-z]');

  @override
  Widget build(BuildContext context) {
    final m = _StatCardMetrics.of(context);
    final valueStyle = TextStyle(
      fontSize: m.valueSize,
      fontWeight: FontWeight.bold,
      height: 1.15,
      color: AppColors.ink800,
    );

    return Container(
      padding: EdgeInsets.all(m.padding),
      decoration: BoxDecoration(
        color: AppColors.kGlass,
        borderRadius: BorderRadius.circular(m.radius),
        border: Border.all(color: Colors.grey.shade200, width: 1.0),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          // Top: icon in the top-end corner.
          Align(
            alignment: AlignmentDirectional.topEnd,
            child: Container(
              width: m.iconBox,
              height: m.iconBox,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: iconBackground,
                borderRadius: BorderRadius.circular(m.iconRadius),
              ),
              child: Icon(icon, color: iconColor, size: m.iconSize),
            ),
          ),

          SizedBox(height: m.gap),

          // Bottom: value, optional trend, then label.
          Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (_hasLetters.hasMatch(value))
                Text(
                  value,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: valueStyle,
                )
              else
                FittedBox(
                  fit: BoxFit.scaleDown,
                  alignment: AlignmentDirectional.centerStart,
                  child: Text(value, maxLines: 1, style: valueStyle),
                ),
              if (trend != null) ...[
                const SizedBox(height: 2),
                Text(
                  trend!,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    fontSize: m.trendSize,
                    fontWeight: FontWeight.bold,
                    color:
                        trendUp ? Colors.green.shade700 : Colors.red.shade700,
                  ),
                ),
              ],
              const SizedBox(height: 4),
              // Two lines so longer translations are not cut off.
              Text(
                label,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  fontSize: m.labelSize,
                  height: 1.25,
                  color: Colors.grey.shade600,
                  fontWeight: FontWeight.w500,
                ),
              ),
              if (subtitle != null) ...[
                const SizedBox(height: 2),
                Text(
                  subtitle!,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    fontSize: m.trendSize,
                    height: 1.25,
                    color: subtitleColor ?? AppColors.kTextMuted,
                  ),
                ),
              ],
            ],
          ),
        ],
      ),
    );
  }
}

/// Card sizes for each screen class.
class _StatCardMetrics {
  const _StatCardMetrics({
    required this.padding,
    required this.radius,
    required this.gap,
    required this.valueSize,
    required this.trendSize,
    required this.labelSize,
    required this.iconBox,
    required this.iconSize,
    required this.iconRadius,
  });

  final double padding;
  final double radius;
  final double gap;
  final double valueSize;
  final double trendSize;
  final double labelSize;
  final double iconBox;
  final double iconSize;
  final double iconRadius;

  static const _mobile = _StatCardMetrics(
    padding: 14,
    radius: 16,
    gap: 8,
    valueSize: 24,
    trendSize: 11,
    labelSize: 13,
    iconBox: 40,
    iconSize: 22,
    iconRadius: 12,
  );

  static const _tablet = _StatCardMetrics(
    padding: 18,
    radius: 18,
    gap: 10,
    valueSize: 28,
    trendSize: 12,
    labelSize: 14,
    iconBox: 46,
    iconSize: 26,
    iconRadius: 14,
  );

  static const _web = _StatCardMetrics(
    padding: 20,
    radius: 20,
    gap: 12,
    valueSize: 30,
    trendSize: 13,
    labelSize: 15,
    iconBox: 50,
    iconSize: 28,
    iconRadius: 14,
  );

  static _StatCardMetrics of(BuildContext context) {
    final width = MediaQuery.sizeOf(context).width;
    if (width >= 1024) return _web;
    if (width >= 600) return _tablet;
    return _mobile;
  }
}
