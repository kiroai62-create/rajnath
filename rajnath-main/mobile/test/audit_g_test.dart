import 'package:app/api/api_client.dart';
import 'package:app/main.dart';
import 'package:app/payments/checkout.dart';
import 'package:app/screens/activity_screens.dart';
import 'package:app/screens/assistant_screen.dart';
import 'package:app/screens/call_screen.dart';
import 'package:app/screens/routing.dart';
import 'package:app/screens/sign_in_screen.dart';
import 'package:app/state/app_state.dart';
import 'package:app/widgets/common.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

import 'widget_test.dart' show FakeStorage;

/// Like widget_test.dart's fakeApi, but the routes can change during a test and every request is recorded.
ApiClient _api(Map<String, Object> routes, FakeStorage s, [List<String>? calls]) {
  final dio = Dio(BaseOptions(baseUrl: 'https://test/api/v1'));
  dio.interceptors.add(InterceptorsWrapper(onRequest: (o, h) {
    final key = '${o.method} ${o.path}';
    calls?.add(key);
    final r = routes[key];
    if (r is int) {
      h.reject(DioException(requestOptions: o, response: Response(requestOptions: o, statusCode: r, data: {'error': {'code': 'x', 'message': 'Failed $r'}}), type: DioExceptionType.badResponse));
    } else if (r == null) {
      h.reject(DioException(requestOptions: o, type: DioExceptionType.connectionError));
    } else {
      h.resolve(Response(requestOptions: o, statusCode: 200, data: r));
    }
  }));
  return ApiClient(dio: dio, storage: s);
}

/// Secure storage whose Keystore key is gone (e.g. restored from an Android backup): every read throws.
class _BrokenStorage extends FakeStorage {
  bool wiped = false;
  @override
  Future<String?> read({required String key, AppleOptions? iOptions, AndroidOptions? aOptions, LinuxOptions? lOptions, WebOptions? webOptions, AppleOptions? mOptions, WindowsOptions? wOptions}) async {
    if (!wiped) throw Exception('java.security.InvalidKeyException: Failed to unwrap key');
    return data[key];
  }

  @override
  Future<void> deleteAll({AppleOptions? iOptions, AndroidOptions? aOptions, LinuxOptions? lOptions, WebOptions? webOptions, AppleOptions? mOptions, WindowsOptions? wOptions}) async {
    wiped = true;
    data.clear();
  }
}

void main() {
  group('H2 unreadable secure storage', () {
    test('token() wipes unreadable storage and reports no session', () async {
      final s = _BrokenStorage()..data['arj_token'] = 't';
      final api = _api({}, s);
      expect(await api.token(), isNull);
      expect(s.wiped, isTrue);
    });

    testWidgets('the splash gives way to sign-in instead of hanging', (tester) async {
      final state = AppState(_api({}, _BrokenStorage()..data['arj_token'] = 't'));
      await state.bootstrap();
      expect(state.ready, isTrue);
      expect(state.signedIn, isFalse);
      await tester.pumpWidget(ArjApp(state: state));
      await tester.pump();
      expect(find.byType(SignInScreen), findsOneWidget);
      expect(find.text('Welcome! Verify your mobile number once to use the app.'), findsOneWidget);
      await tester.pumpAndSettle(); // let GET /auth/options finish
    });
  });

  group('M1 offline launch', () {
    test('keeps the saved session and loads the profile when the server answers again', () async {
      final s = FakeStorage()..data['arj_token'] = 't';
      final routes = <String, Object>{'GET /notifications': {'data': [], 'unread': 0}}; // no /me: offline
      final state = AppState(_api(routes, s));
      await state.bootstrap();
      expect(state.ready, isTrue);
      expect(state.signedIn, isTrue, reason: 'a network error is not a sign-out');
      expect(state.user, isNull);
      expect(s.data['arj_token'], 't');

      routes['GET /me'] = {'data': {'name': 'Asha'}};
      await state.onResume();
      expect(state.user?['name'], 'Asha');
      state.dispose();
    });

    test('a 401 on /me still ends the session', () async {
      final s = FakeStorage()..data['arj_token'] = 't';
      final state = AppState(_api({'GET /me': 401}, s));
      await state.bootstrap();
      expect(state.signedIn, isFalse);
      expect(s.data.containsKey('arj_token'), isFalse);
    });

    testWidgets('offline with a session opens the app, not the sign-in screen', (tester) async {
      tester.view.physicalSize = const Size(1200, 9000);
      addTearDown(tester.view.reset);
      final s = FakeStorage()..data['arj_token'] = 't';
      final state = AppState(_api({}, s));
      await tester.runAsync(state.bootstrap); // Dio needs real async; the /me retry timer is a real timer
      await tester.pumpWidget(ArjApp(state: state));
      await tester.pump();
      expect(find.byType(HomeShell), findsOneWidget);
      await tester.tap(find.text('Account'));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull, reason: 'the account tab copes with a profile that has not loaded');
      expect(find.text('Sign out'), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 31)); // AppAnalytics flushes every 30 s
      state.dispose(); // cancels the /me retry timer
    });
  });

  group('M2 maintenance and forced update', () {
    testWidgets('are rechecked when the app comes back to the foreground (signed in)', (tester) async {
      final s = FakeStorage()..data['arj_token'] = 't';
      final routes = <String, Object>{'GET /me': {'data': {'name': 'Asha'}}, 'GET /notifications': {'data': [], 'unread': 0}};
      final state = AppState(_api(routes, s));
      await tester.runAsync(state.bootstrap);
      await tester.pumpWidget(ArjApp(state: state));
      await tester.pump();
      expect(find.byType(HomeShell), findsOneWidget);

      routes['GET /meta'] = {'app': {'maintenance': {'on': true, 'message': 'Back at 6 pm'}}};
      await tester.runAsync(state.onResume);
      await tester.pump();
      expect(find.text('Back at 6 pm'), findsOneWidget);
      expect(find.byType(HomeShell), findsNothing);

      routes['GET /meta'] = {'app': {'update': {'min_version': '99.0.0'}}};
      await tester.runAsync(state.onResume);
      await tester.pump();
      expect(find.text('Please update the app'), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 31)); // AppAnalytics flushes every 30 s
    });

    testWidgets('are rechecked before an OTP is sent', (tester) async {
      tester.view.physicalSize = const Size(1200, 4000);
      addTearDown(tester.view.reset);
      final calls = <String>[];
      final routes = <String, Object>{'GET /auth/options': {'data': {'sms_available': true, 'default_method': 'sms'}}};
      final state = AppState(_api(routes, FakeStorage(), calls));
      await state.bootstrap();
      await tester.pumpWidget(ArjApp(state: state));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).first, '9876543210');
      routes['GET /meta'] = {'app': {'maintenance': {'on': true, 'message': 'Back at 6 pm'}}};
      await tester.tap(find.text('Send code'));
      await tester.pumpAndSettle();
      expect(find.text('We will be back soon'), findsOneWidget);
      expect(calls, isNot(contains('POST /auth/otp/start')));
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 31)); // AppAnalytics flushes every 30 s
    });
  });

  group('M3 / L5 every end of the session', () {
    testWidgets('a 401 runs the signed-out listeners and closes screens of the previous account', (tester) async {
      final s = FakeStorage()..data['arj_token'] = 't';
      final routes = <String, Object>{'GET /me': {'data': {'name': 'Asha'}}, 'GET /notifications': {'data': [], 'unread': 0}};
      final state = AppState(_api(routes, s));
      final nav = GlobalKey<NavigatorState>();
      var forgotten = 0;
      state.addSignedOutListener(() => forgotten++); // PushService.forget in the app
      state.addSignedOutListener(() => nav.currentState?.popUntil((r) => r.isFirst)); // as in main()
      await tester.runAsync(state.bootstrap);
      await tester.pumpWidget(ArjApp(state: state, navigatorKey: nav));
      await tester.pump();
      nav.currentState!.push(MaterialPageRoute<void>(builder: (_) => const Scaffold(body: Text('Old orders'))));
      await tester.pumpAndSettle();
      expect(find.text('Old orders'), findsOneWidget);

      routes['GET /wallet'] = 401; // signed out from another device
      await tester.runAsync(() => expectLater(state.api.get('/wallet'), throwsA(isA<ApiException>())));
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50))); // signOutLocal runs unawaited
      await tester.pumpAndSettle();
      expect(forgotten, 1);
      expect(state.signedIn, isFalse);
      expect(s.data.containsKey('arj_token'), isFalse);
      expect(find.text('Old orders'), findsNothing);
      expect(find.text('Welcome! Verify your mobile number once to use the app.'), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 31)); // AppAnalytics flushes every 30 s
    });

    test('signing out while offline still ends the session and runs the listeners', () async {
      final s = FakeStorage()..data['arj_token'] = 't';
      final state = AppState(_api({'GET /me': {'data': {'name': 'Asha'}}}, s));
      var forgotten = 0;
      state.addSignedOutListener(() => forgotten++);
      await state.bootstrap();
      await state.signOut(); // POST /auth/logout fails: offline
      expect(state.signedIn, isFalse);
      expect(forgotten, 1);
    });
  });

  group('H3 assistant Pay button', () {
    Future<void> pay(WidgetTester tester, Map order) async {
      final api = _api({
        'POST /assistant/chat': {
          'conversation': 'c1',
          'reply': 'Your puja is ready to pay.',
          'actions': [{'type': 'pay', 'label': 'Pay securely ₹11,000', 'order_ref': 'o1'}],
        },
        'POST /orders/o1/pay': {'order': order, 'razorpay': null},
      }, FakeStorage());
      await tester.pumpWidget(MaterialApp(home: AssistantScreen(state: AppState(api))));
      await tester.enterText(find.byType(TextField), 'Book the puja');
      await tester.tap(find.byTooltip('Send'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Pay securely ₹11,000'));
      await tester.pumpAndSettle();
    }

    testWidgets('an unpaid order is never called confirmed', (tester) async {
      await pay(tester, {'ref': 'o1', 'status': 'pending_payment', 'label': 'Griha Pravesh Puja'});
      expect(find.textContaining('is confirmed'), findsNothing);
      expect(find.text('Your order is saved. You can pay for it any time from Account › Orders.'), findsOneWidget);
    });

    testWidgets('a cancelled order shows nothing as confirmed', (tester) async {
      await pay(tester, {'ref': 'o1', 'status': 'cancelled', 'label': 'Griha Pravesh Puja'});
      expect(find.textContaining('is confirmed'), findsNothing);
    });

    testWidgets('a paid order is confirmed', (tester) async {
      await pay(tester, {'ref': 'o1', 'status': 'paid', 'label': 'Griha Pravesh Puja'});
      expect(find.text('Thank you — your order Griha Pravesh Puja is confirmed.'), findsOneWidget);
    });

    testWidgets('afterPurchase ignores unpaid orders', (tester) async {
      late BuildContext ctx;
      await tester.pumpWidget(MaterialApp(home: Scaffold(body: Builder(builder: (c) {
        ctx = c;
        return const SizedBox();
      }))));
      await afterPurchase(ctx, AppState(_api({}, FakeStorage())), {'ref': 'o1', 'status': 'pending_payment', 'label': 'X'});
      await tester.pump();
      expect(find.textContaining('is confirmed'), findsNothing);
    });
  });

  test('M4 changed purchase details give a new idempotency key', () {
    final a = PurchaseAttempt();
    final f1 = {'with_details': '1', 'question': 'Career?', 'birth_profile': 'P1'};
    final k1 = a.keyFor('V1|true||${fieldsFingerprint(f1)}|');
    expect(a.keyFor('V1|true||${fieldsFingerprint({...f1})}|'), k1, reason: 'same details: same order');
    expect(a.keyFor('V1|true||${fieldsFingerprint({...f1, 'question': 'Marriage?'})}|'), isNot(k1));
    expect(fieldsFingerprint({'b': 2, 'a': 1}), fieldsFingerprint({'a': 1, 'b': 2}), reason: 'order of fields does not matter');
    expect(fieldsFingerprint({'left': MultipartFile.fromBytes([1, 2], filename: 'left.jpg')}),
        isNot(fieldsFingerprint({'left': MultipartFile.fromBytes([1, 2, 3], filename: 'left.jpg')})));
    expect(fieldsFingerprint(null), '');
  });

  testWidgets('L1 home greeting shows the tithi and nakshatra from GET /panchang angas', (tester) async {
    tester.view.physicalSize = const Size(1200, 6000);
    addTearDown(tester.view.reset);
    final api = _api({
      'GET /panchang': {
        'data': {
          'angas': {
            'tithi': [{'name': 'Shukla Panchami', 'index': 4, 'ends': null}],
            'nakshatra': [{'name': 'Rohini', 'index': 3, 'ends': null}],
          },
        },
      },
    }, FakeStorage());
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: HomeTab(state: AppState(api), onOpenServices: () {}))));
    await tester.pumpAndSettle();
    expect(find.textContaining('Shukla Panchami · Rohini'), findsOneWidget);
  });

  testWidgets('L3 a failed pull-to-refresh does not throw', (tester) async {
    var n = 0;
    late Future<void> Function() reload;
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: AsyncView<List<Map<String, dynamic>>>(
      load: () async {
        if (n++ > 0) throw ApiException('No internet connection. Please check and try again.', code: 'offline');
        return [<String, dynamic>{'a': 1}];
      },
      builder: (_, _, r) {
        reload = r;
        return const Text('loaded');
      },
    ))));
    await tester.pumpAndSettle();
    expect(find.text('loaded'), findsOneWidget);
    await reload(); // used to throw a TypeError ("null as T")
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.textContaining('No internet connection'), findsOneWidget);
  });

  test('L4 call-log details are cut to the server limit of 200 characters', () {
    expect(callEventDetail(null), isNull);
    expect(callEventDetail('short'), 'short');
    expect(callEventDetail('x' * 500)!.length, 200);
    expect(callEventDetail('😀' * 300)!.runes.length, 200);
  });

  test('L6 only https, tel, mailto and whatsapp links leave the app', () {
    for (final ok in ['https://astrorajnathjha.com/x', 'tel:+919876543210', 'mailto:a@b.com', 'whatsapp://send?phone=91']) {
      expect(allowedExternalUri(ok), isNotNull, reason: ok);
    }
    for (final bad in ['http://example.com', 'intent://scan/#Intent;scheme=zxing;end', 'file:///sdcard/x', 'sms:123', 'javascript:alert(1)', 'myapp://x', 'https:///nohost', '', null]) {
      expect(allowedExternalUri(bad), isNull, reason: '$bad');
    }
  });

  test('L7 API_BASE must be https in release builds', () {
    expect(apiBaseAllowed('https://astrorajnathjha.com/api/v1', release: true), isTrue);
    expect(apiBaseAllowed('http://astrorajnathjha.com/api/v1', release: true), isFalse);
    expect(apiBaseAllowed('http://10.0.2.2:8000/api/v1', release: false), isTrue);
    expect(apiBaseAllowed('not a url', release: false), isFalse);
    expect(apiBaseAllowed(apiBase, release: true), isTrue, reason: 'the default must work in release');
  });
}
