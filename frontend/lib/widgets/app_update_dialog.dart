import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:upgrader/upgrader.dart';
import 'package:url_launcher/url_launcher.dart';

import '../screens/Promotional Popup/promotional_popup.dart';
import '../theme/app_theme.dart';
import '../theme/glass_toast.dart';

/// Mandatory app update.
///
/// When the Play Store / App Store has a newer build than the one installed,
/// a popup that cannot be dismissed (no barrier tap, no back button, no
/// swipe) covers the app until the user updates. It is checked:
///   - on launch, by the splash screen ([isUpdateAvailable] +
///     [showUpdateDialog]), before the user reaches login or the dashboard;
///   - every time the app comes back to the foreground, by [AppUpdateWatcher]
///     — so someone who keeps the app open still gets blocked once a new
///     version is published.
///
/// Test it anywhere (including Chrome, which has no store) with
/// `flutter run --dart-define=APP_STATUS=update`.
class AppUpdateChecker {
  AppUpdateChecker._();

  /// Fallback when the store lookup gives no listing URL. Must match
  /// `applicationId` in android/app/build.gradle.kts.
  static const String _playStoreUrl =
      'https://play.google.com/store/apps/details?id=com.cloudhawk.vamanan.loan';

  static final Upgrader _upgrader = Upgrader();

  static const String _appStatus = String.fromEnvironment('APP_STATUS');

  static bool _initialized = false;
  static bool _dialogOpen = false;
  static bool _checking = false;
  static DateTime? _lastCheck;

  /// Re-checks on resume at most this often, so flipping between apps does
  /// not hit the store every time.
  static const Duration _recheckInterval = Duration(minutes: 10);

  /// The rocket shown on the popup, decoded small so it appears instantly.
  static const ImageProvider rocketImage = ResizeImage(
    AssetImage('assets/images/rocket.png'),
    height: 420, // 3x the 140px it is drawn at
  );

  /// Version on the store and installed version, once a lookup has run.
  static String? get storeVersion => _upgrader.currentAppStoreVersion;
  static String? get installedVersion => _upgrader.currentInstalledVersion;

  /// Returns true when a newer version is published on the store.
  /// Any failure (offline, web, store lookup error) counts as "no update"
  /// so the user is never locked out of the app by a network problem.
  static Future<bool> isUpdateAvailable() async {
    if (_appStatus == 'update') return true;
    if (kIsWeb) return false;
    try {
      if (_initialized) {
        // initialize() only looks up the store once per run; this refreshes.
        await _upgrader.updateVersionInfo().timeout(const Duration(seconds: 8));
      } else {
        await _upgrader.initialize().timeout(const Duration(seconds: 8));
        _initialized = true;
      }
      _lastCheck = DateTime.now();
      return _upgrader.isUpdateAvailable();
    } catch (_) {
      return false;
    }
  }

  static Future<void> _openStore() async {
    final url = _upgrader.currentAppStoreListingURL;
    final uri = Uri.parse(url == null || url.isEmpty ? _playStoreUrl : url);
    try {
      final opened =
          await launchUrl(uri, mode: LaunchMode.externalApplication);
      if (!opened) await launchUrl(uri);
    } catch (_) {
      try {
        await launchUrl(Uri.parse(_playStoreUrl));
      } catch (_) {}
    }
  }

  /// Shows the blocking update popup. Never shows a second copy, and never
  /// returns while the app is out of date — the popup has no way to close.
  static Future<void> showUpdateDialog(BuildContext context) async {
    if (_dialogOpen) return;
    _dialogOpen = true;
    // Decode the rocket before the sheet slides in, so it never pops in.
    try {
      await precacheImage(rocketImage, context);
    } catch (_) {}
    if (!context.mounted) {
      _dialogOpen = false;
      return;
    }
    try {
      await showGeneralDialog<void>(
        context: context,
        useRootNavigator: true,
        barrierDismissible: false,
        barrierLabel: 'Update Notice',
        barrierColor: Colors.black.withValues(alpha: 0.65),
        transitionDuration: const Duration(milliseconds: 600),
        pageBuilder: (context, _, __) {
          final isMobile = MediaQuery.sizeOf(context).width < 600;
          return PopScope(
            canPop: false, // Android back / iOS swipe do nothing
            child: SafeArea(
              // Mobile sheet sits flush on the bottom edge.
              bottom: !isMobile,
              child: Align(
                alignment:
                    isMobile ? Alignment.bottomCenter : Alignment.center,
                child: SingleChildScrollView(
                  padding: isMobile
                      ? const EdgeInsets.only(top: 24)
                      : const EdgeInsets.all(24),
                  child: _UpdateDialogCard(
                    onUpdate: _openStore,
                    isMobile: isMobile,
                    storeVersion: storeVersion,
                    installedVersion: installedVersion,
                  ),
                ),
              ),
            ),
          );
        },
        transitionBuilder: (context, animation, _, child) {
          final slide = Tween<Offset>(
            begin: const Offset(0, 1),
            end: Offset.zero,
          ).animate(CurvedAnimation(
            parent: animation,
            curve: Curves.easeOutQuart,
            reverseCurve: Curves.easeInQuart,
          ));
          return FadeTransition(
            opacity: animation,
            child: SlideTransition(position: slide, child: child),
          );
        },
      );
    } finally {
      _dialogOpen = false;
    }
  }

  /// Checks the store and, if a newer build exists, shows the update popup.
  /// Safe to call often: does nothing while a check is running or the popup
  /// is already up. With [force] false it also skips if the store was
  /// checked within [_recheckInterval].
  static Future<void> checkAndPrompt({bool force = false}) async {
    if (_checking || _dialogOpen) return;
    final last = _lastCheck;
    if (!force &&
        last != null &&
        DateTime.now().difference(last) < _recheckInterval) {
      return;
    }
    _checking = true;
    try {
      if (!await isUpdateAvailable()) return;
      final context = _hostContext;
      if (context == null || !context.mounted) return;
      await showActivePromoPopup(context);
      final again = _hostContext;
      if (again == null || !again.mounted) return;
      // Not awaited: the popup stays up for good.
      unawaited(showUpdateDialog(again));
    } finally {
      _checking = false;
    }
  }

  /// A context under the app's root Navigator, wherever the user is.
  static BuildContext? get _hostContext =>
      ToastService.navigatorKey.currentState?.overlay?.context;
}

/// Put once around the whole app (MaterialApp.builder). Re-checks the store
/// whenever the app returns to the foreground, so the update stays
/// mandatory even for users who never close the app.
class AppUpdateWatcher extends StatefulWidget {
  const AppUpdateWatcher({super.key, required this.child});

  final Widget child;

  @override
  State<AppUpdateWatcher> createState() => _AppUpdateWatcherState();
}

class _AppUpdateWatcherState extends State<AppUpdateWatcher>
    with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      AppUpdateChecker.checkAndPrompt();
    }
  }

  @override
  Widget build(BuildContext context) => widget.child;
}

class _UpdateDialogCard extends StatelessWidget {
  const _UpdateDialogCard({
    required this.onUpdate,
    required this.isMobile,
    this.storeVersion,
    this.installedVersion,
  });

  final VoidCallback onUpdate;
  final bool isMobile;
  final String? storeVersion;
  final String? installedVersion;

  @override
  Widget build(BuildContext context) {
    final size = MediaQuery.sizeOf(context);
    final safeBottom = isMobile ? MediaQuery.paddingOf(context).bottom : 0.0;

    // Mobile takes full width (no gap). Web/Tablet is max 420px centered.
    final w = isMobile ? size.width : 420.0.clamp(240.0, size.width - 48.0);

    const rocketHeight = 140.0;
    const rocketRise = 60.0;
    const headerHeight = 110.0;
    final radius = isMobile ? 32.0 : 24.0;

    final borderRadius = isMobile
        ? BorderRadius.vertical(top: Radius.circular(radius))
        : BorderRadius.circular(radius);

    final hasVersions = storeVersion != null &&
        storeVersion!.isNotEmpty &&
        installedVersion != null &&
        installedVersion!.isNotEmpty;

    return SizedBox(
      width: w,
      child: Stack(
        clipBehavior: Clip.none,
        alignment: Alignment.topCenter,
        children: [
          Padding(
            padding: const EdgeInsets.only(top: rocketRise),
            child: DecoratedBox(
              decoration: BoxDecoration(
                borderRadius: borderRadius,
                boxShadow: [
                  BoxShadow(
                    color: AppColors.gold900.withValues(alpha: 0.2),
                    blurRadius: 40,
                    offset: const Offset(0, 16),
                  ),
                ],
              ),
              child: Material(
                color: Colors.white,
                borderRadius: borderRadius,
                clipBehavior: Clip.antiAlias,
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const SizedBox(
                      width: double.infinity,
                      height: headerHeight,
                      child: CustomPaint(painter: _HeaderPainter()),
                    ),
                    Padding(
                      padding: const EdgeInsets.fromLTRB(32, 28, 32, 28),
                      child: Column(
                        children: [
                          const Text(
                            'Update Notice',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              fontSize: 24.0,
                              fontWeight: FontWeight.w800,
                              color: AppColors.gold900,
                              letterSpacing: 0.2,
                            ),
                          ),
                          const SizedBox(height: 16),
                          const Text(
                            'A new version of the app is available. '
                            'Please update to keep using it — this '
                            'update is required.',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              fontSize: 16.0,
                              height: 1.45,
                              color: AppColors.gold800,
                            ),
                          ),
                          if (hasVersions) ...[
                            const SizedBox(height: 14),
                            Container(
                              padding: const EdgeInsets.symmetric(
                                  horizontal: 12, vertical: 6),
                              decoration: BoxDecoration(
                                color: AppColors.gold50,
                                borderRadius: BorderRadius.circular(20),
                                border: Border.all(color: AppColors.gold200),
                              ),
                              child: Text(
                                'v$installedVersion  →  v$storeVersion',
                                style: const TextStyle(
                                  fontSize: 13,
                                  fontWeight: FontWeight.w700,
                                  color: AppColors.gold700,
                                ),
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                    const Divider(
                        height: 1, thickness: 1, color: AppColors.gold100),
                    Semantics(
                      button: true,
                      label: 'Go to update',
                      excludeSemantics: true,
                      child: InkWell(
                        onTap: onUpdate,
                        child: SizedBox(
                          width: double.infinity,
                          height: 64.0 + safeBottom, // includes the notch
                          child: Padding(
                            padding: EdgeInsets.only(bottom: safeBottom),
                            child: const Center(
                              child: Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Icon(Icons.system_update_alt_rounded,
                                      color: AppColors.gold600, size: 22),
                                  SizedBox(width: 10),
                                  Text(
                                    'Go to update',
                                    style: TextStyle(
                                      fontSize: 18.0,
                                      fontWeight: FontWeight.w700,
                                      color: AppColors.gold600,
                                      letterSpacing: 0.3,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
          Positioned(
            top: 0,
            child: ExcludeSemantics(
              child: Image(
                image: AppUpdateChecker.rocketImage,
                height: rocketHeight,
                fit: BoxFit.contain,
                // If the image ever fails to load, the popup still works.
                errorBuilder: (_, __, ___) => Container(
                  width: rocketHeight * 0.8,
                  height: rocketHeight * 0.8,
                  margin: const EdgeInsets.only(top: rocketHeight * 0.1),
                  decoration: const BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: AppColors.kGoldGradient,
                  ),
                  child: const Icon(Icons.rocket_launch_rounded,
                      color: Colors.white, size: 52),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Gold header with a glowing dome and white clouds along the bottom edge.
class _HeaderPainter extends CustomPainter {
  const _HeaderPainter();

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;
    final rect = Offset.zero & size;
    canvas.clipRect(rect);

    canvas.drawRect(
      rect,
      Paint()
        ..shader = const LinearGradient(
          begin: Alignment.topCenter,
          end: Alignment.bottomCenter,
          colors: [AppColors.gold600, AppColors.gold400],
        ).createShader(rect),
    );

    final domeRadius = w * 0.6;
    final domeCenter = Offset(w / 2, h * 0.42 + domeRadius);
    canvas.drawCircle(
      domeCenter,
      domeRadius,
      Paint()
        ..shader = const RadialGradient(
          colors: [AppColors.gold200, AppColors.gold400],
        ).createShader(Rect.fromCircle(center: domeCenter, radius: domeRadius)),
    );

    const puffs = [
      [0.20, 0.000, 0.055],
      [0.30, 0.015, 0.085],
      [0.42, 0.000, 0.065],
      [0.50, 0.000, 0.060],
      [0.60, 0.020, 0.095],
      [0.72, 0.000, 0.075],
      [0.81, 0.000, 0.045],
    ];
    final white = Paint()..color = Colors.white;
    for (final p in puffs) {
      canvas.drawCircle(Offset(p[0] * w, h - p[1] * w), p[2] * w, white);
    }
    canvas.drawCircle(Offset(0.335 * w, h - 0.135 * w), 0.02 * w, white);
    canvas.drawCircle(Offset(0.69 * w, h - 0.12 * w), 0.011 * w, white);
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
