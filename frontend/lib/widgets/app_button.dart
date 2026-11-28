import 'package:flutter/material.dart';
import '../theme/app_theme.dart';

/// What a button is for. Every colour comes from [AppColors]; screens pick a
/// variant and never style buttons themselves.
enum AppButtonVariant {
  /// Main action — the screens' gold gradient, white text. Save, Create, Collect.
  primary,

  /// Neutral action — white with a light ink border. Cancel, Retry, Call.
  secondary,

  /// Secondary brand action — soft gold fill, gold border. Manage, Upload.
  outline,

  /// Positive confirmation — green gradient. Approve, Generate receipt.
  success,

  /// Destructive action — red gradient. Delete, Empty bin, Disable.
  danger,

  /// Softer destructive action — red border and text. Deactivate, Reject.
  dangerOutline,

  /// Low-emphasis link — gold text, no box. View all, Change.
  text,

  /// Destructive link — red text, no box. Remove, Reverse.
  dangerText,

  /// On gold/blue banners — white fill, gold text. View route.
  inverse,
}

/// Height, text and icon size.
enum AppButtonSize { small, medium, large }

/// The app's one button.
///
/// Filled variants use the theme gradients ([AppColors.kGoldGradient] and
/// friends — the same gold as the hero banners and avatars) with a soft shadow in the same colour; outlined and text
/// variants use the gold/ink ramps. Hover lifts the shadow, pressing shrinks
/// the button slightly, and keyboard focus draws a gold ring. Disabled
/// buttons turn flat ink-grey so they read clearly as unavailable.
///
/// It fills whatever width its parent gives it — wrap it in `Expanded` or
/// `SizedBox(width: double.infinity)`, or set [expand], for full width.
///
/// ```dart
/// AppButton(label: 'Save', icon: Icons.check, onPressed: _save)
/// AppButton.secondary(label: 'Cancel', onPressed: () => Navigator.pop(context))
/// AppButton.danger(label: 'Delete', icon: Icons.delete_outline, onPressed: _delete)
/// AppButton(label: 'Save', onPressed: _save, loading: _saving)
/// ```
class AppButton extends StatefulWidget {
  const AppButton({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.variant = AppButtonVariant.primary,
    this.size = AppButtonSize.medium,
    this.loading = false,
    this.expand = false,
  });

  const AppButton.secondary({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.size = AppButtonSize.medium,
    this.loading = false,
    this.expand = false,
  }) : variant = AppButtonVariant.secondary;

  const AppButton.outline({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.size = AppButtonSize.medium,
    this.loading = false,
    this.expand = false,
  }) : variant = AppButtonVariant.outline;

  const AppButton.danger({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.size = AppButtonSize.medium,
    this.loading = false,
    this.expand = false,
  }) : variant = AppButtonVariant.danger;

  const AppButton.text({
    super.key,
    required this.label,
    required this.onPressed,
    this.icon,
    this.size = AppButtonSize.medium,
    this.loading = false,
    this.expand = false,
  }) : variant = AppButtonVariant.text;

  final String label;

  /// Null disables the button.
  final VoidCallback? onPressed;

  /// Optional leading icon.
  final IconData? icon;

  final AppButtonVariant variant;
  final AppButtonSize size;

  /// Shows a spinner in place of the icon and ignores taps.
  final bool loading;

  /// Stretch to the full available width.
  final bool expand;

  @override
  State<AppButton> createState() => _AppButtonState();
}

class _AppButtonState extends State<AppButton> {
  bool _hovered = false;
  bool _pressed = false;
  bool _focused = false;

  static const _duration = Duration(milliseconds: 140);

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final c = _AppButtonColors.of(widget.variant, dark: dark);
    final s = _AppButtonMetrics.of(widget.size);

    final enabled = widget.onPressed != null && !widget.loading;
    // While loading the button keeps its colours (only taps are ignored),
    // so the spinner sits on the familiar gold/green/red.
    final looksEnabled = widget.onPressed != null || widget.loading;
    final radius = BorderRadius.circular(s.radius);

    final fg = looksEnabled ? c.foreground : c.disabledForeground;
    final hovered = enabled && _hovered;

    // ---- surface ----
    final Gradient? gradient = looksEnabled ? c.gradient : null;
    final Color? fill = looksEnabled
        ? (hovered && c.hoverFill != null ? c.hoverFill : c.fill)
        : c.disabledFill;
    final Color? borderColor =
        looksEnabled ? c.border : c.border?.withValues(alpha: 0.4);

    final List<BoxShadow> shadow = [
      if (_focused && enabled)
        BoxShadow(
          color: AppColors.kGoldLight.withValues(alpha: 0.9),
          spreadRadius: 2.5,
        ),
      if (looksEnabled && c.shadow != null && !_pressed)
        BoxShadow(
          color: c.shadow!.withValues(alpha: hovered ? 0.38 : 0.24),
          blurRadius: hovered ? 16 : 10,
          offset: Offset(0, hovered ? 6 : 3),
        ),
    ];

    // ---- content ----
    final leading = widget.loading
        ? SizedBox(
            width: s.iconSize,
            height: s.iconSize,
            child: CircularProgressIndicator(strokeWidth: 2, color: fg),
          )
        : (widget.icon == null
            ? null
            : Icon(widget.icon, size: s.iconSize, color: fg));

    final text = Text(
      widget.label,
      maxLines: 1,
      overflow: TextOverflow.ellipsis,
      textAlign: TextAlign.center,
      style: TextStyle(
        color: fg,
        fontSize: s.fontSize,
        fontWeight: FontWeight.w600,
        letterSpacing: 0.2,
        height: 1.2,
      ),
    );

    // Flexible with a loose fit is safe in an unbounded Row (it is laid out
    // like a normal child), and ellipsizes the label when space is tight.
    final content = leading == null
        ? text
        : Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              leading,
              SizedBox(width: s.gap),
              Flexible(child: text),
            ],
          );

    Widget button = AnimatedScale(
      scale: _pressed ? 0.97 : 1,
      duration: _duration,
      curve: Curves.easeOut,
      child: AnimatedContainer(
        duration: _duration,
        curve: Curves.easeOut,
        decoration: BoxDecoration(
          gradient: gradient,
          color: gradient == null ? fill : null,
          borderRadius: radius,
          border: borderColor == null
              ? null
              : Border.all(color: borderColor, width: 1.2),
          boxShadow: shadow,
        ),
        child: Material(
          type: MaterialType.transparency,
          child: InkWell(
            onTap: enabled ? widget.onPressed : null,
            borderRadius: radius,
            onHover: (v) => setState(() => _hovered = v),
            onHighlightChanged: (v) => setState(() => _pressed = v),
            onFocusChange: (v) => setState(() => _focused = v),
            splashColor: c.foreground.withValues(alpha: 0.14),
            highlightColor: Colors.transparent,
            // Gradients darken on hover through this overlay; flat
            // variants switch to their own hover fill instead.
            hoverColor: c.gradient != null
                ? Colors.black.withValues(alpha: 0.06)
                : Colors.transparent,
            focusColor: Colors.transparent,
            child: ConstrainedBox(
              constraints: BoxConstraints(minHeight: s.height),
              child: Padding(
                padding: EdgeInsets.symmetric(
                  horizontal: c.boxed ? s.hPadding : s.hPadding * 0.6,
                  vertical: 6,
                ),
                child: Center(widthFactor: 1, heightFactor: 1, child: content),
              ),
            ),
          ),
        ),
      ),
    );

    button = Semantics(
      button: true,
      enabled: enabled,
      child: button,
    );

    return widget.expand
        ? SizedBox(width: double.infinity, child: button)
        : button;
  }
}

/// Colours for one variant, all from [AppColors].
class _AppButtonColors {
  const _AppButtonColors({
    required this.foreground,
    this.gradient,
    this.fill,
    this.hoverFill,
    this.border,
    this.shadow,
    this.disabledFill,
    required this.disabledForeground,
    this.boxed = true,
  });

  final Color foreground;
  final Gradient? gradient;
  final Color? fill;
  final Color? hoverFill;
  final Color? border;

  /// Coloured drop shadow for raised (filled) variants.
  final Color? shadow;

  final Color? disabledFill;
  final Color disabledForeground;

  /// False for text-only variants, which get tighter side padding.
  final bool boxed;

  static _AppButtonColors of(AppButtonVariant v, {required bool dark}) {
    // Disabled filled buttons go flat ink-grey; others just fade.
    final disabledFill = dark ? AppColors.ink800 : AppColors.ink100;
    final disabledText = dark ? AppColors.ink500 : AppColors.ink400;
    final neutralText = dark ? AppColors.kTextOnDark : AppColors.kTextDark;
    // Gold text on white needs gold700 to stay readable (gold600 is 4.2:1,
    // just under the 4.5:1 guideline); the bright gold is for fills/borders.
    final goldText = dark ? AppColors.kGoldLight : AppColors.gold700;

    switch (v) {
      case AppButtonVariant.primary:
        return _AppButtonColors(
          gradient: AppColors.kGoldGradient,
          foreground: Colors.white,
          shadow: AppColors.kGold,
          disabledFill: disabledFill,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.success:
        return _AppButtonColors(
          gradient: AppColors.kSuccessGradient,
          foreground: Colors.white,
          shadow: AppColors.kSuccess,
          disabledFill: disabledFill,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.danger:
        return _AppButtonColors(
          gradient: AppColors.kDangerGradient,
          foreground: Colors.white,
          shadow: AppColors.kDanger,
          disabledFill: disabledFill,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.inverse:
        return _AppButtonColors(
          fill: Colors.white,
          hoverFill: AppColors.gold50,
          foreground: AppColors.gold700,
          shadow: AppColors.ink900,
          disabledFill: Colors.white.withValues(alpha: 0.6),
          disabledForeground: AppColors.gold300,
        );
      case AppButtonVariant.secondary:
        return _AppButtonColors(
          fill: dark ? Colors.transparent : AppColors.kSurface,
          hoverFill: dark ? AppColors.ink800 : AppColors.ink50,
          border: dark ? AppColors.kPanelDarkBorder : AppColors.kBorder,
          foreground: neutralText,
          disabledFill: dark ? Colors.transparent : AppColors.kSurface,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.outline:
        return _AppButtonColors(
          fill: dark ? Colors.transparent : AppColors.gold50,
          hoverFill: dark ? AppColors.gold900 : AppColors.gold100,
          border: dark ? AppColors.gold500 : AppColors.kGold.withValues(alpha: 0.55),
          // gold700 on the pale gold50 fill stays readable.
          foreground: dark ? AppColors.kGoldLight : AppColors.gold700,
          disabledFill: Colors.transparent,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.dangerOutline:
        return _AppButtonColors(
          fill: dark ? Colors.transparent : AppColors.kSurface,
          hoverFill: AppColors.kDanger.withValues(alpha: 0.06),
          border: AppColors.kDanger.withValues(alpha: 0.45),
          foreground: AppColors.kDanger,
          disabledFill: Colors.transparent,
          disabledForeground: disabledText,
        );
      case AppButtonVariant.text:
        return _AppButtonColors(
          fill: Colors.transparent,
          hoverFill: dark
              ? AppColors.gold900.withValues(alpha: 0.5)
              : AppColors.gold50,
          foreground: goldText,
          disabledFill: Colors.transparent,
          disabledForeground: disabledText,
          boxed: false,
        );
      case AppButtonVariant.dangerText:
        return _AppButtonColors(
          fill: Colors.transparent,
          hoverFill: AppColors.kDanger.withValues(alpha: 0.06),
          foreground: AppColors.kDanger,
          disabledFill: Colors.transparent,
          disabledForeground: disabledText,
          boxed: false,
        );
    }
  }
}

class _AppButtonMetrics {
  const _AppButtonMetrics({
    required this.height,
    required this.hPadding,
    required this.fontSize,
    required this.iconSize,
    required this.gap,
    required this.radius,
  });

  final double height;
  final double hPadding;
  final double fontSize;
  final double iconSize;
  final double gap;
  final double radius;

  static _AppButtonMetrics of(AppButtonSize size) => switch (size) {
        AppButtonSize.small => const _AppButtonMetrics(
            height: 34, hPadding: 12, fontSize: 12.5, iconSize: 15, gap: 6, radius: 10),
        AppButtonSize.medium => const _AppButtonMetrics(
            height: 44, hPadding: 18, fontSize: 14, iconSize: 18, gap: 8, radius: 12),
        AppButtonSize.large => const _AppButtonMetrics(
            height: 52, hPadding: 22, fontSize: 15, iconSize: 20, gap: 8, radius: 14),
      };
}
