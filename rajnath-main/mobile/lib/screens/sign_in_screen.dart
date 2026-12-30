import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../api/api_client.dart';
import '../state/app_state.dart';
import '../util/i18n.dart';

/// OTP sign-in and sign-up, matching the website. A mobile number is always asked. When the
/// server has an SMS provider the code goes by SMS; otherwise by email (then the email is
/// required). The customer chooses whether to get updates on WhatsApp.
///
/// [gate] = true when the screen is the app's first page (no guest mode): it does not pop
/// after signing in, the app simply rebuilds into the home screen.
class SignInScreen extends StatefulWidget {
  const SignInScreen({super.key, required this.state, this.gate = false});
  final AppState state;
  final bool gate;
  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> {
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _code = TextEditingController();
  final _name = TextEditingController();
  Map<String, dynamic>? _challenge;
  Map<String, dynamic>? _options;
  String _method = 'sms';
  bool _terms = false, _busy = false, _whatsapp = true;
  String? _error;
  Map<String, String> _fieldErrors = const {};
  int _resendIn = 0;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _loadOptions();
  }

  Future<void> _loadOptions() async {
    try {
      final r = await widget.state.api.get('/auth/options');
      final d = (r['data'] as Map).cast<String, dynamic>();
      if (mounted) setState(() { _options = d; _method = '${d['default_method'] ?? 'sms'}'; });
    } catch (_) {
      // Older server: fall back to email + phone, which always works.
      if (mounted) setState(() { _options = {'sms_available': false}; _method = 'email'; });
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    _phone.dispose();
    _email.dispose();
    _code.dispose();
    _name.dispose();
    super.dispose();
  }

  void _startTimer(int s) {
    _timer?.cancel();
    setState(() => _resendIn = s);
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _resendIn = _resendIn > 0 ? _resendIn - 1 : 0);
      if (_resendIn == 0) t.cancel();
    });
  }

  Future<void> _run(Future<void> Function() f) async {
    setState(() { _busy = true; _error = null; _fieldErrors = const {}; });
    try {
      await f();
    } on ApiException catch (e) {
      if (mounted) setState(() { _error = e.message; _fieldErrors = e.fieldErrors; });
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  bool get _emailRequired => _method == 'email';

  Future<void> _send() => _run(() async {
        // The server checks the number (the Google Play review account signs in by email only).
        if (_phone.text.trim().isEmpty && _method == 'sms') throw ApiException(tr('Enter your mobile number.'));
        if (_emailRequired && _email.text.trim().isEmpty) throw ApiException(tr('Enter your email address. We will send the sign-in code there.'));
        // Admin › Mobile app may have switched on maintenance or raised the minimum version since the app started.
        // The app root then shows the maintenance or update screen instead of this one.
        await widget.state.loadMeta();
        if (widget.state.gateActive) {
          throw ApiException(tr(widget.state.maintenanceMessage ?? 'Please update the app to continue.'));
        }
        final r = await widget.state.api.post('/auth/otp/start', {
          'phone': _phone.text.trim(),
          if (_email.text.trim().isNotEmpty) 'email': _email.text.trim(),
          'method': _method,
          'whatsapp': _whatsapp,
        });
        if (!mounted) return;
        setState(() => _challenge = r);
        _startTimer((r['resend_in'] as num?)?.toInt() ?? 30);
      });

  Future<void> _resend() => _run(() async {
        await widget.state.api.post('/auth/otp/resend', {'challenge': _challenge!['challenge']});
        if (mounted) _startTimer(30);
      });

  Future<void> _verify() => _run(() async {
        final isNew = _challenge!['is_new_account'] == true;
        if (isNew && !_terms) throw ApiException(tr('Please accept the Terms and Privacy Policy.'));
        final r = await widget.state.api.post('/auth/otp/verify', {
          'challenge': _challenge!['challenge'], 'code': _code.text.trim(), 'device_name': 'Android app', 'platform': 'android',
          if (isNew) 'name': _name.text.trim(), if (isNew) 'accept_terms': true,
        });
        await widget.state.completeSignIn(r['token'] as String, (r['user'] as Map).cast<String, dynamic>());
        if (mounted && !widget.gate) Navigator.of(context).pop(true);
      });

  @override
  Widget build(BuildContext context) {
    final c = _challenge;
    final smsAvailable = _options?['sms_available'] == true;
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: Text(tr(c == null ? 'Sign in' : 'Enter code')), automaticallyImplyLeading: !widget.gate),
      body: SafeArea(
        child: AutofillGroup(
          child: ListView(padding: const EdgeInsets.all(20), children: [
            Center(child: Image.asset('assets/images/logo-full.png', width: 240, semanticLabel: tr('Acharya Rajnath Jha'))),
            const SizedBox(height: 16),
            if (widget.gate && c == null)
              Padding(padding: const EdgeInsets.only(bottom: 12), child: Text(tr('Welcome! Verify your mobile number once to use the app.'), style: Theme.of(context).textTheme.titleMedium)),
            if (_options == null)
              const Center(child: Padding(padding: EdgeInsets.all(24), child: CircularProgressIndicator()))
            else if (c == null) ...[
              Text(tr(_method == 'sms'
                  ? 'Enter your mobile number. We will send a 6-digit code by SMS — no password needed.'
                  : 'Enter your mobile number and email. We will email you a 6-digit code — no password needed.')),
              const SizedBox(height: 16),
              TextField(controller: _phone, keyboardType: TextInputType.phone, autofillHints: const [AutofillHints.telephoneNumber],
                  decoration: InputDecoration(labelText: tr('Mobile number (WhatsApp)'), hintText: '98xxxxxxxx', helperText: tr('10 digits, or with country code like +44…'), errorText: _fieldErrors['phone'])),
              const SizedBox(height: 12),
              TextField(controller: _email, keyboardType: TextInputType.emailAddress, autofillHints: const [AutofillHints.email],
                  decoration: InputDecoration(labelText: tr(_emailRequired ? 'Email address' : 'Email address (optional)'), hintText: 'you@example.com',
                      helperText: tr(_emailRequired ? 'Your sign-in code is sent here.' : 'For booking confirmations and reports by email.'), errorText: _fieldErrors['email']),
                  onSubmitted: (_) => _send()),
              const SizedBox(height: 12),
              Card(
                color: Colors.green.shade50,
                child: CheckboxListTile(
                  value: _whatsapp, onChanged: (v) => setState(() => _whatsapp = v ?? false), controlAffinity: ListTileControlAffinity.leading,
                  title: Text(tr('Get updates on WhatsApp'), style: const TextStyle(fontWeight: FontWeight.w600)),
                  subtitle: Text(tr('Booking confirmations, report-ready alerts, payment links and reminders will come on WhatsApp to the mobile number above. You can stop them any time from your profile.')),
                ),
              ),
              const SizedBox(height: 16),
              FilledButton(onPressed: _busy ? null : _send, child: Text(tr(_busy ? 'Sending…' : 'Send code'))),
              if (smsAvailable)
                TextButton(
                  onPressed: _busy ? null : () => setState(() => _method = _method == 'sms' ? 'email' : 'sms'),
                  child: Text(tr(_method == 'sms' ? 'Get the code by email instead' : 'Get the code by SMS instead')),
                ),
            ] else ...[
              Text(tr('We sent a code by {0} to {1}. It is valid for 10 minutes.', [tr(c['channel'] == 'email' ? 'email' : 'SMS'), c['sent_to']])),
              const SizedBox(height: 20),
              TextField(controller: _code, keyboardType: TextInputType.number, maxLength: 6, autofillHints: const [AutofillHints.oneTimeCode],
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly], decoration: InputDecoration(labelText: tr('6-digit code'), counterText: '')),
              if (c['is_new_account'] == true) ...[
                const SizedBox(height: 16),
                TextField(controller: _name, textCapitalization: TextCapitalization.words, decoration: InputDecoration(labelText: tr('Your name'))),
                CheckboxListTile(contentPadding: EdgeInsets.zero, value: _terms, onChanged: (v) => setState(() => _terms = v ?? false),
                    title: Text(tr('I accept the Terms of use and Privacy policy')), controlAffinity: ListTileControlAffinity.leading),
              ],
              const SizedBox(height: 16),
              FilledButton(onPressed: _busy ? null : _verify, child: Text(tr(c['is_new_account'] == true ? 'Create account' : 'Sign in'))),
              const SizedBox(height: 8),
              TextButton(onPressed: _busy || _resendIn > 0 ? null : _resend, child: Text(_resendIn > 0 ? tr('Resend code in {0}s', ['$_resendIn']) : tr('Resend code'))),
              TextButton(onPressed: () => setState(() { _challenge = null; _code.clear(); }), child: Text(tr('Use a different email or number'))),
            ],
            if (_error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_error!, style: TextStyle(color: scheme.error), semanticsLabel: tr('Error: {0}', [_error]))),
          ]),
        ),
      ),
    );
  }
}
