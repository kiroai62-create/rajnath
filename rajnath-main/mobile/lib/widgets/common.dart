export 'brand.dart';

import 'dart:ui' show ImageFilter;

import 'package:flutter/material.dart';

import 'brand.dart';

import '../api/api_client.dart';
import '../theme/app_theme.dart';
import '../util/i18n.dart';

/// Loads data with loading / error (with retry) / empty states.
class AsyncView<T> extends StatefulWidget {
  const AsyncView({super.key, required this.load, required this.builder, this.isEmpty, this.emptyText = 'Nothing here yet.'});
  final Future<T> Function() load;
  final Widget Function(BuildContext, T, Future<void> Function() reload) builder;
  final bool Function(T)? isEmpty;
  final String emptyText;

  @override
  State<AsyncView<T>> createState() => _AsyncViewState<T>();
}

class _AsyncViewState<T> extends State<AsyncView<T>> {
  late Future<T> _f = widget.load();

  Future<void> _reload() async {
    final f = widget.load();
    if (!mounted) return;
    setState(() {
      _f = f; // a block, not `=> _f = f`: setState must not be given a callback that returns a Future
    });
    try {
      await f;
    } catch (_) {/* the FutureBuilder shows the error with a retry button */}
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<T>(
      future: _f,
      builder: (context, s) {
        if (s.connectionState != ConnectionState.done) {
          return Center(child: Padding(padding: EdgeInsets.all(32), child: CircularProgressIndicator(semanticsLabel: tr('Loading'))));
        }
        if (s.hasError) {
          final e = s.error;
          return ErrorPanel(message: e is ApiException ? e.message : 'Something went wrong.', onRetry: _reload, offline: e is ApiException && e.isOffline, code: e is ApiException ? e.code : null);
        }
        final data = s.data as T;
        if (widget.isEmpty?.call(data) ?? false) {
          return StatePanel(icon: Icons.inbox_outlined, message: widget.emptyText);
        }
        return RefreshIndicator(onRefresh: _reload, child: widget.builder(context, data, _reload));
      },
    );
  }
}

class ErrorPanel extends StatelessWidget {
  const ErrorPanel({super.key, required this.message, required this.onRetry, this.offline = false, this.code});
  final String message;
  final VoidCallback onRetry;

  /// True only when the phone really has no internet (see [ApiClient.classify]).
  final bool offline;
  final String? code;

  @override
  Widget build(BuildContext context) => StatePanel(
        icon: offline ? Icons.wifi_off_rounded : (code == 'server_unreachable' || code == 'timeout' ? Icons.cloud_off_rounded : Icons.error_outline_rounded),
        iconColor: ArjColors.danger700,
        title: offline ? 'You are offline' : (code == 'server_unreachable' ? 'Server not reachable' : (code == 'timeout' ? 'Taking longer than usual' : null)),
        message: message,
        action: OutlinedButton.icon(onPressed: onRetry, icon: const Icon(Icons.refresh_rounded, size: 18), label: Text(tr('Try again'))),
      );
}

/// Centred empty / error state: icon in a soft gold circle, optional title, message and action.
class StatePanel extends StatelessWidget {
  const StatePanel({super.key, required this.icon, required this.message, this.title, this.action, this.iconColor = ArjColors.gold700});
  final IconData icon;
  final String message;
  final String? title;
  final Widget? action;
  final Color iconColor;

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 32, vertical: 32),
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 380),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Container(
              width: 88,
              height: 88,
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                gradient: const RadialGradient(colors: [Colors.white, ArjColors.gold50], radius: 0.9),
                border: Border.all(color: ArjColors.gold200, width: 1.5),
                boxShadow: ArjStyle.softShadow,
              ),
              child: Icon(icon, size: 38, color: iconColor),
            ),
            const SizedBox(height: 20),
            if (title != null) ...[
              Text(tr(title!), textAlign: TextAlign.center, style: tt.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
              const SizedBox(height: 6),
            ],
            Text(tr(message), textAlign: TextAlign.center, style: tt.bodyMedium?.copyWith(color: ArjColors.ink600, height: 1.5)),
            if (action != null) ...[const SizedBox(height: 20), action!],
          ]),
        ),
      ),
    );
  }
}

/// Section heading like the website's: optional gold eyebrow above a bold title.
class SectionTitle extends StatelessWidget {
  const SectionTitle(this.text, {super.key, this.eyebrow});
  final String text;
  final String? eyebrow;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.fromLTRB(4, 26, 4, 12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          if (eyebrow != null) ...[Eyebrow(eyebrow!), const SizedBox(height: 6)],
          Row(children: [
            if (eyebrow == null) ...[
              Container(
                width: 4,
                height: 20,
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(2),
                  gradient: const LinearGradient(begin: Alignment.topCenter, end: Alignment.bottomCenter, colors: [ArjColors.gold300, ArjColors.saffron500]),
                ),
              ),
              const SizedBox(width: 10),
            ],
            Expanded(
              child: Text(tr(text), style: Theme.of(context).textTheme.titleLarge?.copyWith(fontSize: 19, fontWeight: FontWeight.w700, letterSpacing: -0.3)),
            ),
          ]),
        ]),
      );
}

/// Gold pill for prices ("From ₹1,100", "₹2,500").
class PriceChip extends StatelessWidget {
  const PriceChip(this.text, {super.key});
  final String text;
  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
        decoration: BoxDecoration(color: ArjColors.gold50, borderRadius: BorderRadius.circular(99), border: Border.all(color: ArjColors.gold200)),
        child: Text(tr(text), style: const TextStyle(color: ArjColors.gold700, fontWeight: FontWeight.w700, fontSize: 13.5, letterSpacing: 0.1)),
      );
}

String formatPaise(int? minor) {
  if (minor == null) return 'Price on request';
  final rupees = minor ~/ 100;
  final s = rupees.toString();
  String grouped;
  if (s.length <= 3) {
    grouped = s;
  } else {
    final last3 = s.substring(s.length - 3);
    var rest = s.substring(0, s.length - 3);
    final parts = <String>[];
    while (rest.length > 2) {
      parts.insert(0, rest.substring(rest.length - 2));
      rest = rest.substring(0, rest.length - 2);
    }
    if (rest.isNotEmpty) parts.insert(0, rest);
    grouped = '${parts.join(',')},$last3';
  }
  final paise = minor % 100;
  return '₹$grouped${paise != 0 ? '.${paise.toString().padLeft(2, '0')}' : ''}';
}

void showSnack(BuildContext context, String text) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr(text))));

/// Small coloured pill for an API status code.
class StatusChip extends StatelessWidget {
  const StatusChip(this.status, {super.key});
  final Object? status;

  static Color colorFor(String s) => switch (s) {
        'paid' || 'completed' || 'confirmed' || 'performed' || 'scheduled' || 'accepted' => ArjColors.success700,
        'cancelled' || 'failed' || 'needs_new_photos' || 'no_show' || 'rejected' => ArjColors.danger700,
        'pending_payment' || 'awaiting_details' || 'awaiting_photos' || 'submitted' => ArjColors.gold700,
        _ => ArjColors.ink600,
      };

  @override
  Widget build(BuildContext context) {
    final s = '${status ?? ''}';
    final label = s.replaceAll('_', ' ');
    final c = colorFor(s);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(color: c.withValues(alpha: 0.08), borderRadius: BorderRadius.circular(99), border: Border.all(color: c.withValues(alpha: 0.4))),
      child: Text(tr(label.isEmpty ? '' : label[0].toUpperCase() + label.substring(1)), style: TextStyle(color: c, fontSize: 12, fontWeight: FontWeight.w600)),
    );
  }
}

/// Small coloured pill with a fixed label (e.g. "Favourable", "Good").
class ToneChip extends StatelessWidget {
  const ToneChip(this.text, this.color, {super.key});
  final String text;
  final Color color;
  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(color: color.withValues(alpha: 0.08), borderRadius: BorderRadius.circular(99), border: Border.all(color: color.withValues(alpha: 0.4))),
        child: Text(tr(text), style: TextStyle(color: color, fontSize: 12, fontWeight: FontWeight.w600)),
      );
}

/// Previous / label / next row for stepping through years or months.
class PeriodStepper extends StatelessWidget {
  const PeriodStepper({super.key, required this.label, required this.onPrevious, required this.onNext, this.unit = 'year'});
  final String label;
  final VoidCallback? onPrevious, onNext;
  final String unit;
  @override
  Widget build(BuildContext context) => Row(children: [
        IconButton(tooltip: tr('Previous {0}', [unit]), onPressed: onPrevious, icon: const Icon(Icons.chevron_left)),
        Expanded(child: Text(tr(label), textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w600))),
        IconButton(tooltip: tr('Next {0}', [unit]), onPressed: onNext, icon: const Icon(Icons.chevron_right)),
      ]);
}

/// Titled body sections (reports, palmistry readings).
class SectionsView extends StatelessWidget {
  const SectionsView(this.sections, {super.key});
  final List sections;
  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        for (final s in sections.whereType<Map>()) ...[
          SectionTitle('${s['title'] ?? ''}'),
          SelectableText('${s['body'] ?? ''}', style: const TextStyle(height: 1.5)),
        ],
      ]);
}

/// Network image with a quiet placeholder while loading and when it fails (or [fallback] instead,
/// e.g. a bundled asset). Failed loads always go through errorBuilder, so they never throw.
class NetImage extends StatelessWidget {
  const NetImage(this.url, {super.key, this.fit = BoxFit.cover, this.alignment = Alignment.center, this.fallback, this.semanticLabel, this.dark = false, this.framed = false});
  final String? url;

  /// Shows the whole photo (never cuts faces) on a soft blurred copy of itself, like the website's photo frames.
  final bool framed;
  final BoxFit fit;
  final Alignment alignment;
  final Widget? fallback;
  final String? semanticLabel;

  /// Black placeholder for the full-screen photo viewer.
  final bool dark;

  Widget _placeholder(IconData icon) =>
      fallback ??
      Semantics(
        label: semanticLabel,
        image: semanticLabel != null,
        child: ColoredBox(color: dark ? Colors.black : ArjColors.ivory200, child: Center(child: Icon(icon, color: dark ? Colors.white54 : ArjColors.ink600))),
      );

  @override
  Widget build(BuildContext context) {
    final u = url?.trim() ?? '';
    if (u.isEmpty) return _placeholder(Icons.image_outlined);
    if (framed) {
      return Stack(fit: StackFit.expand, children: [
        ColoredBox(
          color: ArjColors.ink900,
          child: ImageFiltered(
            imageFilter: ImageFilter.blur(sigmaX: 18, sigmaY: 18),
            child: Opacity(opacity: 0.75, child: Image.network(u, fit: BoxFit.cover, excludeFromSemantics: true, errorBuilder: (_, _, _) => const SizedBox.shrink())),
          ),
        ),
        NetImage(u, fit: BoxFit.contain, alignment: alignment, fallback: fallback, semanticLabel: semanticLabel),
      ]);
    }
    return Image.network(
      u,
      fit: fit,
      alignment: alignment,
      semanticLabel: semanticLabel,
      frameBuilder: (_, child, frame, sync) => sync || frame != null ? child : _placeholder(Icons.image_outlined),
      errorBuilder: (_, _, _) => _placeholder(Icons.broken_image_outlined),
    );
  }
}

/// Error line under a form.
class FormError extends StatelessWidget {
  const FormError(this.text, {super.key});
  final String? text;
  @override
  Widget build(BuildContext context) => text == null
      ? const SizedBox.shrink()
      : Padding(padding: const EdgeInsets.only(top: 8), child: Text(tr(text!), style: TextStyle(color: Theme.of(context).colorScheme.error), semanticsLabel: tr('Error: {0}', [tr(text!)])));
}
