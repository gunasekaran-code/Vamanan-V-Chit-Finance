import 'dart:math' as math;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../../routes/app_routes.dart';
import '../../theme/app_theme.dart';
import '../../services/session_service.dart';
import '../../widgets/app_update_dialog.dart';

class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key});

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen>
    with TickerProviderStateMixin {
  // Phase 1: logo zoom-out, chit ring draws in, title + tags reveal
  late final AnimationController _introController;
  late final Animation<double> _logoOpacity;
  late final Animation<double> _logoScale; // zooms OUT: starts big -> settles
  late final Animation<double> _ringReveal;
  late final Animation<double> _titleOpacity;
  late final Animation<Offset> _titleSlide;
  late final Animation<double> _loaderOpacity;

  // Phase 2: the ring glows brighter and a gold shimmer sweeps across the
  // title.
  late final AnimationController _goldController;
  late final Animation<double> _goldOpacity; // glow intensity
  late final Animation<double> _shimmer;

  // Ambient loop: slow spin of the outer ring.
  late final AnimationController _ambientController;

  // Loader loop: the gold arc circles the ring nonstop while the splash
  // is showing.
  late final AnimationController _loopController;

  // Trend loop: the growth line draws itself across the chart, over and over.
  late final AnimationController _trendController;

  bool _exiting = false;
  bool _started = false;

  // The source PNG is 1254px; decode it at 512px so it's ready almost
  // instantly. 512px is still sharp at the largest on-screen logo size.
  static const ImageProvider _logoImage = ResizeImage(
    AssetImage('assets/images/logo.png'),
    width: 512,
  );

  // Store version check runs alongside the intro animation.
  late final Future<bool> _updateCheck = AppUpdateChecker.isUpdateAvailable();

  static const _features = [
    (Icons.account_balance_wallet_rounded, 'Loans'),
    (Icons.groups_rounded, 'Chits'),
    (Icons.payments_rounded, 'Collections'),
  ];

  @override
  void initState() {
    super.initState();

    _introController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1400),
    );

    // Logo starts zoomed-in (2x) and eases OUT down to its resting size.
    _logoOpacity = CurvedAnimation(
      parent: _introController,
      curve: const Interval(0.0, 0.5, curve: Curves.easeOut),
    );
    _logoScale = Tween<double>(begin: 2.0, end: 1.0).animate(
      CurvedAnimation(
        parent: _introController,
        curve: const Interval(0.0, 0.75, curve: Curves.easeOutCubic),
      ),
    );

    _ringReveal = CurvedAnimation(
      parent: _introController,
      curve: const Interval(0.25, 1.0, curve: Curves.easeOutCubic),
    );

    _titleOpacity = CurvedAnimation(
      parent: _introController,
      curve: const Interval(0.45, 0.85, curve: Curves.easeOut),
    );
    _titleSlide = Tween<Offset>(
      begin: const Offset(0, 0.3),
      end: Offset.zero,
    ).animate(
      CurvedAnimation(
        parent: _introController,
        curve: const Interval(0.45, 0.9, curve: Curves.easeOutCubic),
      ),
    );

    _loaderOpacity = CurvedAnimation(
      parent: _introController,
      curve: const Interval(0.8, 1.0, curve: Curves.easeOut),
    );

    _goldController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1100),
    );
    _goldOpacity = CurvedAnimation(
      parent: _goldController,
      curve: const Interval(0.0, 0.6, curve: Curves.easeIn),
    );
    _shimmer = Tween<double>(begin: -0.3, end: 1.3).animate(
      CurvedAnimation(
        parent: _goldController,
        curve: const Interval(0.2, 1.0, curve: Curves.easeInOut),
      ),
    );

    _ambientController = AnimationController(
      vsync: this,
      duration: const Duration(seconds: 10),
    )..repeat();

    _loopController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1600),
    )..repeat();

    _trendController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 2800),
    )..repeat();

    _updateCheck; // start the store lookup now
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_started) return;
    _started = true;

    // Decode the logo before the intro starts, so it never pops in
    // half-way through the zoom.
    precacheImage(_logoImage, context).whenComplete(() {
      if (!mounted) return;
      _introController.forward();
      _scheduleSequence();
    });
  }

  Future<void> _scheduleSequence() async {
    // Let the logo and ring settle first.
    await Future.delayed(const Duration(milliseconds: 1600));
    if (!mounted) return;

    // Complete the chit cycle + gold shimmer.
    await _goldController.forward();
    if (!mounted) return;

    // Sit on the finished screen for a beat.
    await Future.delayed(const Duration(milliseconds: 900));
    if (!mounted) return;

    // A newer version on the store blocks the app until the user updates.
    if (await _updateCheck) {
      if (!mounted) return;
      await AppUpdateChecker.showUpdateDialog(context);
      return;
    }
    if (!mounted) return;

    setState(() => _exiting = true);
    await Future.delayed(const Duration(milliseconds: 420));
    if (!mounted) return;

    final user = SessionService.instance.currentUser;
    final nextRoute = user == null ? AppRoutes.login : AppRoutes.dashboard;
    Navigator.of(context).pushReplacementNamed(
      nextRoute,
    );
  }

  @override
  void dispose() {
    _introController.dispose();
    _goldController.dispose();
    _ambientController.dispose();
    _loopController.dispose();
    _trendController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: AnimatedOpacity(
        opacity: _exiting ? 0.0 : 1.0,
        duration: const Duration(milliseconds: 420),
        curve: Curves.easeInOut,
        child: Scaffold(
          backgroundColor: AppColors.ink950,
          body: LayoutBuilder(
            builder: (context, constraints) {
              final w = constraints.maxWidth;
              final h = constraints.maxHeight;
              final shortest = math.min(w, h);
              final isTablet = shortest >= 600;
              final isPhoneLandscape = w > h && !isTablet;
              final scale = (shortest / 390).clamp(0.82, 1.6).toDouble();
              final ringSize = isPhoneLandscape
                  ? math.min(h * 0.6, w * 0.34)
                  : math.min(shortest * (isTablet ? 0.46 : 0.64), h * 0.40);

              return AnimatedBuilder(
                animation: Listenable.merge(
                  [
                    _introController,
                    _goldController,
                    _ambientController,
                    _loopController,
                    _trendController,
                  ],
                ),
                builder: (context, _) {
                  return Stack(
                    fit: StackFit.expand,
                    children: [
                      // ---- Base: deep blue backdrop ----
                      const DecoratedBox(
                        decoration: BoxDecoration(
                          gradient: RadialGradient(
                            center: Alignment(0, -0.25),
                            radius: 1.2,
                            colors: [
                              AppColors.ink700,
                              AppColors.ink900,
                              AppColors.ink950,
                            ],
                            stops: [0.0, 0.55, 1.0],
                          ),
                        ),
                      ),

                      // ---- Rising growth bars along the bottom ----
                      CustomPaint(
                        painter: _GrowthBarsPainter(
                          growth: _ringReveal.value,
                          glow: _goldOpacity.value,
                          trend: _trendController.value,
                        ),
                      ),

                      // ---- Content ----
                      SafeArea(
                        child: isPhoneLandscape
                            ? _buildLandscape(ringSize, scale)
                            : _buildPortrait(ringSize, scale),
                      ),
                    ],
                  );
                },
              );
            },
          ),
        ),
      ),
    );
  }

  Widget _buildPortrait(double ringSize, double scale) {
    return Column(
      children: [
        const Spacer(flex: 3),
        _buildEmblem(ringSize),
        SizedBox(height: 30 * scale),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 24),
          child: _buildTitleBlock(scale, centered: true),
        ),
        const Spacer(flex: 3),
        _buildFooter(scale),
        SizedBox(height: 28 * scale),
      ],
    );
  }

  Widget _buildLandscape(double ringSize, double scale) {
    return Column(
      children: [
        Expanded(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 32),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                _buildEmblem(ringSize),
                SizedBox(width: 44 * scale),
                Flexible(child: _buildTitleBlock(scale, centered: false)),
              ],
            ),
          ),
        ),
        _buildFooter(scale),
        const SizedBox(height: 16),
      ],
    );
  }

  /// Logo framed by the chit-cycle ring: a gold arc circles nonstop and
  /// lights each of the 12 member nodes as it passes.
  Widget _buildEmblem(double size) {
    final glow = _goldOpacity.value;
    final logoSize = size * 0.56;

    return SizedBox(
      width: size,
      height: size,
      child: Stack(
        alignment: Alignment.center,
        clipBehavior: Clip.none,
        children: [
          CustomPaint(
            size: Size.square(size),
            painter: _ChitRingPainter(
              head: _loopController.value,
              rotation: _ambientController.value,
              reveal: _ringReveal.value,
              glow: glow,
            ),
          ),
          FadeTransition(
            opacity: _logoOpacity,
            child: Transform.scale(
              scale: _logoScale.value,
              child: Container(
                width: logoSize,
                height: logoSize,
                padding: EdgeInsets.all(size * 0.014),
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  gradient: const LinearGradient(
                    begin: Alignment.topLeft,
                    end: Alignment.bottomRight,
                    colors: [
                      AppColors.gold200,
                      AppColors.gold500,
                      AppColors.gold700,
                      AppColors.gold300,
                    ],
                  ),
                  boxShadow: [
                    BoxShadow(
                      color: Colors.black.withValues(alpha: 0.35),
                      blurRadius: size * 0.08,
                      offset: Offset(0, size * 0.03),
                    ),
                    BoxShadow(
                      color: AppColors.gold400
                          .withValues(alpha: 0.25 + 0.25 * glow),
                      blurRadius: size * 0.12,
                    ),
                  ],
                ),
                child: Container(
                  padding: EdgeInsets.all(size * 0.03),
                  decoration: const BoxDecoration(
                    shape: BoxShape.circle,
                    color: Colors.white,
                  ),
                  child: const ClipOval(
                    child: Image(
                      image: _logoImage,
                      fit: BoxFit.contain,
                      filterQuality: FilterQuality.medium,
                    ),
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildTitleBlock(double scale, {required bool centered}) {
    final align =
        centered ? CrossAxisAlignment.center : CrossAxisAlignment.start;
    final rule = Container(
      width: 22 * scale,
      height: 1.2,
      decoration: BoxDecoration(
        gradient: LinearGradient(
          colors: [
            AppColors.gold400.withValues(alpha: 0.0),
            AppColors.gold300,
          ],
        ),
      ),
    );

    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: align,
      children: [
        FadeTransition(
          opacity: _titleOpacity,
          child: SlideTransition(
            position: _titleSlide,
            child: FittedBox(
              fit: BoxFit.scaleDown,
              child: _shimmerText(
                'VAMANAN V', 
                TextStyle(
                  fontSize: 28 * scale,
                  fontWeight: FontWeight.w800,
                  letterSpacing: 3.6 * scale,
                  height: 1.1,
                ),
              ),
            ),
          ),
        ),
        SizedBox(height: 10 * scale),
        FadeTransition(
          opacity: _titleOpacity,
          child: FittedBox(
            fit: BoxFit.scaleDown,
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (centered) ...[rule, SizedBox(width: 10 * scale)],
                Text(
                  'LOAN & CHIT MANAGEMENT',
                  style: TextStyle(
                    fontSize: 11.5 * scale,
                    fontWeight: FontWeight.w600,
                    letterSpacing: 2.2 * scale,
                    color: AppColors.ink200,
                  ),
                ),
                SizedBox(width: 10 * scale),
                Transform.flip(flipX: true, child: rule),
              ],
            ),
          ),
        ),
        SizedBox(height: 22 * scale),
        Wrap(
          alignment: centered ? WrapAlignment.center : WrapAlignment.start,
          spacing: 10 * scale,
          runSpacing: 8 * scale,
          children: [
            for (var i = 0; i < _features.length; i++)
              _featureTag(_features[i].$1, _features[i].$2, i, scale),
          ],
        ),
      ],
    );
  }

  Widget _featureTag(IconData icon, String label, int index, double scale) {
    final start = 0.6 + index * 0.08;
    final t = Interval(start, math.min(start + 0.3, 1.0), curve: Curves.easeOut)
        .transform(_introController.value);

    return Opacity(
      opacity: t,
      child: Transform.translate(
        offset: Offset(0, 12 * (1 - t)),
        child: Container(
          padding: EdgeInsets.symmetric(
            horizontal: 12 * scale,
            vertical: 7 * scale,
          ),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(999),
            color: Colors.white.withValues(alpha: 0.06),
            border: Border.all(
              color: AppColors.gold400.withValues(alpha: 0.45),
            ),
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 15 * scale, color: AppColors.gold300),
              SizedBox(width: 6 * scale),
              Text(
                label,
                style: TextStyle(
                  fontSize: 12 * scale,
                  fontWeight: FontWeight.w600,
                  letterSpacing: 0.4,
                  color: Colors.white.withValues(alpha: 0.9),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildFooter(double scale) {
    return FadeTransition(
      opacity: _loaderOpacity,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          _PulsingDots(color: AppColors.gold300, size: 7 * scale),
          SizedBox(height: 14 * scale),
          Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(
                Icons.verified_user_rounded,
                size: 13 * scale,
                color: AppColors.gold400.withValues(alpha: 0.85),
              ),
              SizedBox(width: 6 * scale),
              Text(
                'Secure  •  Reliable  •  Transparent',
                style: TextStyle(
                  fontSize: 10.5 * scale,
                  letterSpacing: 1.0,
                  color: AppColors.ink300,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  /// Gold title with a bright band that sweeps across during phase 2.
  Widget _shimmerText(String text, TextStyle style) {
    final p = _shimmer.value;
    double s(double v) => v.clamp(0.0, 1.0).toDouble();
    return ShaderMask(
      blendMode: BlendMode.srcIn,
      shaderCallback: (rect) => LinearGradient(
        colors: const [
          AppColors.gold300,
          AppColors.gold200,
          Colors.white,
          AppColors.gold200,
          AppColors.gold400,
        ],
        stops: [0.0, s(p - 0.18), s(p), s(p + 0.18), 1.0],
      ).createShader(rect),
      child: Text(text, style: style.copyWith(color: Colors.white)),
    );
  }
}

/// The chit cycle: a rotating dashed bezel, a track with 12 member nodes,
/// and a gold comet arc that loops around, lighting each node as it passes.
class _ChitRingPainter extends CustomPainter {
  _ChitRingPainter({
    required this.head,
    required this.rotation,
    required this.reveal,
    required this.glow,
  });

  final double head; // 0 -> 1 (repeating), arc head position around the ring
  final double rotation; // 0 -> 1, bezel spin
  final double reveal; // 0 -> 1, intro fade-in
  final double glow; // 0 -> 1, phase 2 halo boost

  static const int _members = 12;

  Offset _polar(Offset c, double r, double a) =>
      c + Offset(math.cos(a), math.sin(a)) * r;

  @override
  void paint(Canvas canvas, Size size) {
    final c = size.center(Offset.zero);
    final r = size.width / 2;
    final u = size.width / 260; // stroke unit, keeps lines proportional

    // Halo behind everything (painted beyond bounds on purpose).
    final haloR = r * 1.45;
    canvas.drawCircle(
      c,
      haloR,
      Paint()
        ..shader = RadialGradient(
          colors: [
            AppColors.gold400.withValues(alpha: (0.10 + 0.22 * glow) * reveal),
            AppColors.gold400.withValues(alpha: 0.0),
          ],
        ).createShader(Rect.fromCircle(center: c, radius: haloR)),
    );
    if (reveal <= 0) return;

    // Rotating dashed bezel.
    final dashPaint = Paint()
      ..color = AppColors.gold300.withValues(alpha: 0.35 * reveal)
      ..strokeWidth = 1.4 * u
      ..strokeCap = StrokeCap.round;
    const dashes = 72;
    final spin = rotation * 2 * math.pi;
    for (var i = 0; i < dashes; i++) {
      final a = spin + i * 2 * math.pi / dashes;
      final inner = r * (i % 6 == 0 ? 0.90 : 0.935);
      canvas.drawLine(_polar(c, r * 0.97, a), _polar(c, inner, a), dashPaint);
    }

    // Track.
    final trackR = r * 0.80;
    canvas.drawCircle(
      c,
      trackR,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 3 * u
        ..color = Colors.white.withValues(alpha: 0.10 * reveal),
    );

    // Looping comet arc: a tail that fades out behind a glowing head.
    const start = -math.pi / 2;
    final tail = (0.30 + 0.08 * glow) * reveal; // fraction of a lap
    final headAngle = start + 2 * math.pi * head;
    if (tail > 0) {
      final tailSweep = 2 * math.pi * tail;
      final rect = Rect.fromCircle(center: c, radius: trackR);
      canvas.drawArc(
        rect,
        headAngle - tailSweep,
        tailSweep,
        false,
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 4 * u
          ..strokeCap = StrokeCap.round
          ..shader = SweepGradient(
            endAngle: tailSweep,
            colors: [
              AppColors.gold500.withValues(alpha: 0.0),
              AppColors.gold400,
              AppColors.gold200,
            ],
            stops: const [0.0, 0.6, 1.0],
            transform: GradientRotation(headAngle - tailSweep),
          ).createShader(rect),
      );

      final headPos = _polar(c, trackR, headAngle);
      canvas.drawCircle(
        headPos,
        9 * u,
        Paint()
          ..color = AppColors.gold200.withValues(alpha: 0.45 * reveal)
          ..maskFilter = MaskFilter.blur(BlurStyle.normal, 6 * u),
      );
      canvas.drawCircle(
        headPos,
        3.2 * u,
        Paint()..color = Colors.white.withValues(alpha: reveal),
      );
    }

    // Member nodes.
    for (var i = 0; i < _members; i++) {
      final p = _polar(c, trackR, start + i * 2 * math.pi / _members);
      final nodeR = (i % 3 == 0 ? 6.5 : 5.0) * u;

      // Unlit base.
      canvas.drawCircle(
        p,
        nodeR,
        Paint()..color = AppColors.ink900.withValues(alpha: reveal),
      );
      canvas.drawCircle(
        p,
        nodeR,
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 1.4 * u
          ..color = AppColors.gold400.withValues(alpha: 0.45 * reveal),
      );

      // Lit by the passing head, fading out along the tail.
      final behind = (head - i / _members) % 1.0;
      if (tail <= 0 || behind > tail) continue;
      final lit = (1 - behind / tail) * reveal;
      canvas.drawCircle(
        p,
        nodeR * 1.9,
        Paint()
          ..color = AppColors.gold300.withValues(alpha: 0.35 * lit)
          ..maskFilter = MaskFilter.blur(BlurStyle.normal, 5 * u),
      );
      canvas.drawCircle(
        p,
        nodeR,
        Paint()
          ..shader = RadialGradient(
            colors: [
              AppColors.gold100.withValues(alpha: lit),
              AppColors.gold500.withValues(alpha: lit),
            ],
          ).createShader(Rect.fromCircle(center: p, radius: nodeR)),
      );
    }
  }

  @override
  bool shouldRepaint(covariant _ChitRingPainter old) =>
      old.head != head ||
      old.rotation != rotation ||
      old.reveal != reveal ||
      old.glow != glow;
}

/// Faint rising bar chart along the bottom edge, with a trend line that
/// keeps drawing itself left to right and lights each bar as it passes.
class _GrowthBarsPainter extends CustomPainter {
  _GrowthBarsPainter({
    required this.growth,
    required this.glow,
    required this.trend,
  });

  final double growth; // 0 -> 1
  final double glow; // 0 -> 1
  final double trend; // 0 -> 1 (repeating), trend line draw cycle

  static const _heights = [
    0.25,
    0.36,
    0.30,
    0.46,
    0.42,
    0.58,
    0.54,
    0.72,
    0.90
  ];

  @override
  void paint(Canvas canvas, Size size) {
    if (growth <= 0) return;
    final maxH = size.height * 0.22;
    final slot = size.width / _heights.length;
    final barW = slot * 0.55;
    final alpha = 0.07 + 0.05 * glow;

    // Each cycle: draw across (0 -> 0.75), hold, then fade out (0.82 -> 1).
    final draw = Curves.easeInOut.transform((trend / 0.75).clamp(0.0, 1.0));
    final fade = trend < 0.82 ? 1.0 : 1.0 - (trend - 0.82) / 0.18;

    // Trend line runs through the bar tops.
    final tops = [
      for (var i = 0; i < _heights.length; i++)
        Offset(
          i * slot + slot / 2,
          size.height - maxH * _heights[i] * growth - maxH * 0.08,
        ),
    ];
    final line = Path()..moveTo(tops.first.dx, tops.first.dy);
    for (final p in tops.skip(1)) {
      line.lineTo(p.dx, p.dy);
    }
    final metric = line.computeMetrics().first;
    final tip = metric.getTangentForOffset(metric.length * draw)!.position;

    for (var i = 0; i < _heights.length; i++) {
      final bh = maxH * _heights[i] * growth;
      final left = i * slot + (slot - barW) / 2;
      final rect = Rect.fromLTWH(left, size.height - bh, barW, bh);
      final lit = ((tip.dx - rect.center.dx) / slot + 0.5).clamp(0.0, 1.0);
      final barAlpha = alpha + 0.09 * lit * fade;
      canvas.drawRRect(
        RRect.fromRectAndCorners(
          rect,
          topLeft: Radius.circular(barW * 0.18),
          topRight: Radius.circular(barW * 0.18),
        ),
        Paint()
          ..shader = LinearGradient(
            begin: Alignment.topCenter,
            end: Alignment.bottomCenter,
            colors: [
              AppColors.gold300.withValues(alpha: barAlpha),
              AppColors.gold300.withValues(alpha: 0.0),
            ],
          ).createShader(rect),
      );
    }

    // Faint full line as a guide.
    canvas.drawPath(
      line,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 1.2
        ..strokeJoin = StrokeJoin.round
        ..color = AppColors.gold300.withValues(alpha: alpha * 1.2),
    );

    if (draw <= 0 || fade <= 0) return;

    // Bright segment drawn so far, with a soft glow underneath.
    final drawn = metric.extractPath(0, metric.length * draw);
    canvas.drawPath(
      drawn,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 5
        ..strokeJoin = StrokeJoin.round
        ..strokeCap = StrokeCap.round
        ..color = AppColors.gold300.withValues(alpha: 0.18 * fade * growth)
        ..maskFilter = const MaskFilter.blur(BlurStyle.normal, 4),
    );
    canvas.drawPath(
      drawn,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 2
        ..strokeJoin = StrokeJoin.round
        ..strokeCap = StrokeCap.round
        ..color = AppColors.gold300.withValues(alpha: 0.6 * fade * growth),
    );

    // Glowing tip.
    canvas.drawCircle(
      tip,
      8,
      Paint()
        ..color = AppColors.gold200.withValues(alpha: 0.45 * fade * growth)
        ..maskFilter = const MaskFilter.blur(BlurStyle.normal, 6),
    );
    canvas.drawCircle(
      tip,
      2.6,
      Paint()..color = Colors.white.withValues(alpha: 0.9 * fade * growth),
    );
  }

  @override
  bool shouldRepaint(covariant _GrowthBarsPainter old) =>
      old.growth != growth || old.glow != glow || old.trend != trend;
}

/// Three softly pulsing dots.
class _PulsingDots extends StatefulWidget {
  const _PulsingDots({required this.color, this.size = 7});
  final Color color;
  final double size;

  @override
  State<_PulsingDots> createState() => _PulsingDotsState();
}

class _PulsingDotsState extends State<_PulsingDots>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1200),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _controller,
      builder: (context, _) {
        return Row(
          mainAxisSize: MainAxisSize.min,
          children: List.generate(3, (i) {
            final t = (_controller.value - (i * 0.2)) % 1.0;
            final scale = 0.6 + 0.4 * (0.5 - (t - 0.5).abs()) * 2;
            final opacity = 0.35 + 0.65 * (0.5 - (t - 0.5).abs()) * 2;
            return Padding(
              padding: EdgeInsets.symmetric(horizontal: widget.size * 0.6),
              child: Opacity(
                opacity: opacity.clamp(0.35, 1.0),
                child: Transform.scale(
                  scale: scale.clamp(0.6, 1.0),
                  child: Container(
                    width: widget.size,
                    height: widget.size,
                    decoration: BoxDecoration(
                      color: widget.color,
                      shape: BoxShape.circle,
                    ),
                  ),
                ),
              ),
            );
          }),
        );
      },
    );
  }
}
