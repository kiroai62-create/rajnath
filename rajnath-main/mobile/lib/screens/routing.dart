import 'package:flutter/material.dart';

import '../payments/checkout.dart';
import '../state/app_state.dart';
import '../util/i18n.dart';
import '../widgets/common.dart';
import 'activity_screens.dart';
import 'call_screen.dart';
import 'palm_screens.dart';
import 'review_screens.dart';

/// Screen for an order's `next` step (`{type, ref}`), or null when there is nothing to do.
Widget? screenForNext(AppState state, Map order) {
  final next = order['next'];
  if (next is! Map) return null;
  final ref = next['ref'] == null ? null : '${next['ref']}';
  return switch (next['type']) {
    'palm_upload' when ref != null => PalmDetailScreen(state: state, ref: ref),
    'report_details' when ref != null => ReportDetailScreen(state: state, ref: ref),
    'puja_details' when ref != null => PujaDetailScreen(state: state, ref: ref),
    'booking' => BookingsScreen(state: state, highlight: ref),
    'shipment' => OrderDetailScreen(state: state, ref: '${order['ref']}'),
    _ => null,
  };
}

/// After a paid order: open the next step if there is one, otherwise confirm and go back.
/// Does nothing unless the server reported the order as paid, so an unpaid order is never called confirmed.
Future<void> afterPurchase(BuildContext context, AppState state, Map order, {bool replace = false}) async {
  if (!isPaidLike(order)) return;
  final nav = Navigator.of(context);
  final next = screenForNext(state, order);
  if (next == null) {
    showSnack(context, tr('Thank you — your order {0} is confirmed.', [order['label'] ?? '']).replaceAll('  ', ' '));
    if (replace && nav.canPop()) nav.pop();
    return;
  }
  final route = MaterialPageRoute<void>(builder: (_) => next);
  replace ? await nav.pushReplacement(route) : await nav.push(route);
}

/// Screen for a push / notification target (`kind` + `ref`). Unknown targets open Notifications.
Widget screenForTarget(AppState state, String? kind, String? ref) {
  final r = (ref == null || ref.isEmpty) ? null : ref;
  return switch (kind) {
    'booking' => BookingsScreen(state: state, highlight: r),
    // Acharya Ji is waiting in the call: open the call straight away.
    'call' when r != null => CallScreen(api: state.api, bookingRef: r, title: 'Consultation with Acharya Ji'),
    'call' => BookingsScreen(state: state),
    'report' when r != null => ReportDetailScreen(state: state, ref: r),
    // Puja notifications are about a puja request or an earlier puja booking: the list shows both.
    'puja' => PujaListScreen(state: state, highlight: r),
    'palm' when r != null => PalmDetailScreen(state: state, ref: r),
    'order' when r != null => OrderDetailScreen(state: state, ref: r),
    'review' => MyReviewsScreen(state: state),
    _ => NotificationsScreen(state: state),
  };
}
