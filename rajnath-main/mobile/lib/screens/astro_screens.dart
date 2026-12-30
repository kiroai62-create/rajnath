import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import '../api/api_client.dart';
import '../state/app_state.dart';
import '../theme/app_theme.dart';
import '../util/i18n.dart';
import '../widgets/common.dart';
import 'assistant_screen.dart';
import '../widgets/tool_display.dart';
import 'consult_cta.dart';

const planetNames = {'sun': 'Sun', 'moon': 'Moon', 'mars': 'Mars', 'mercury': 'Mercury', 'jupiter': 'Jupiter', 'venus': 'Venus', 'saturn': 'Saturn', 'rahu': 'Rahu', 'ketu': 'Ketu'};

/// "jupiter" → "Jupiter".
String planetName(Object? key) => planetNames['$key'] ?? humanizeKey(key);

String humanizeKey(Object? key) {
  final s = '${key ?? ''}';
  return s.isEmpty ? '' : s[0].toUpperCase() + s.substring(1);
}

/// Place search field backed by /places (GeoNames).
class PlaceField extends StatelessWidget {
  const PlaceField({super.key, required this.api, required this.onSelected, this.initial, this.errorText, this.labelText = 'Place of birth'});
  final ApiClient api;
  final void Function(Map<String, dynamic>) onSelected;
  final String? initial;
  final String? errorText;
  final String labelText;

  @override
  Widget build(BuildContext context) => Autocomplete<Map<String, dynamic>>(
        initialValue: TextEditingValue(text: initial ?? ''),
        displayStringForOption: (p) => '${p['label']}',
        optionsBuilder: (v) async {
          if (v.text.trim().length < 2) return const [];
          try {
            return ((await api.get('/places', query: {'q': v.text.trim()}))['data'] as List).cast<Map<String, dynamic>>();
          } catch (_) {
            return const [];
          }
        },
        onSelected: onSelected,
        fieldViewBuilder: (context, c, f, _) => TextField(controller: c, focusNode: f,
            decoration: InputDecoration(labelText: trn(labelText), helperText: tr('Choose from the list. Place data © GeoNames'), errorText: trn(errorText))),
      );
}

class BirthInput {
  BirthInput();

  /// Prefilled from a saved birth profile (GET /birth-profiles).
  factory BirthInput.fromProfile(Map p) {
    final i = BirthInput()..date = DateTime.tryParse('${p['birth_date'] ?? ''}');
    final t = RegExp(r'^(\d{1,2}):(\d{2})').firstMatch('${p['birth_time'] ?? ''}');
    if (t != null) i.time = TimeOfDay(hour: int.parse(t[1]!), minute: int.parse(t[2]!));
    final place = p['place'];
    if (place is Map && place['id'] != null) i.place = {'id': place['id'], 'label': place['label']};
    return i;
  }

  DateTime? date;
  TimeOfDay? time;
  Map<String, dynamic>? place;
  bool get complete => date != null && time != null && place != null;
  Map<String, dynamic> toJson([String p = '']) => {
        '${p}birth_date': DateFormat('yyyy-MM-dd').format(date!),
        '${p}birth_time': '${time!.hour.toString().padLeft(2, '0')}:${time!.minute.toString().padLeft(2, '0')}',
        '${p}place_id': place!['id'],
      };
}

class BirthFields extends StatefulWidget {
  const BirthFields({super.key, required this.api, required this.input, this.title});
  final ApiClient api;
  final BirthInput input;
  final String? title;
  @override
  State<BirthFields> createState() => _BirthFieldsState();
}

class _BirthFieldsState extends State<BirthFields> {
  @override
  Widget build(BuildContext context) {
    final i = widget.input;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (widget.title != null) SectionTitle(widget.title!),
      OutlinedButton.icon(
        icon: const Icon(Icons.calendar_today),
        label: Text(tr(i.date == null ? 'Date of birth' : DateFormat('d MMM yyyy').format(i.date!))),
        onPressed: () async {
          final d = await showDatePicker(context: context, firstDate: DateTime(1800), lastDate: DateTime.now(), initialDate: i.date ?? DateTime(1990));
          if (d != null && mounted) setState(() => i.date = d);
        },
      ),
      const SizedBox(height: 8),
      OutlinedButton.icon(
        icon: const Icon(Icons.schedule),
        label: Text(tr(i.time == null ? 'Time of birth' : i.time!.format(context))),
        onPressed: () async {
          final t = await showTimePicker(context: context, initialTime: i.time ?? const TimeOfDay(hour: 6, minute: 0));
          if (t != null && mounted) setState(() => i.time = t);
        },
      ),
      const SizedBox(height: 8),
      PlaceField(api: widget.api, initial: i.place == null ? null : '${i.place!['label'] ?? ''}', onSelected: (p) => setState(() => i.place = p)),
    ]);
  }
}

class KundliScreen extends StatefulWidget {
  const KundliScreen({super.key, required this.state, this.matching = false});
  final AppState state;
  final bool matching;
  @override
  State<KundliScreen> createState() => _KundliScreenState();
}

class _KundliScreenState extends State<KundliScreen> {
  final _a = BirthInput(), _b = BirthInput();
  Map<String, dynamic>? _result;
  String? _error;
  bool _busy = false;

  Future<void> _calc() async {
    if (!_a.complete || (widget.matching && !_b.complete)) {
      setState(() => _error = 'Please fill date, time and place.');
      return;
    }
    setState(() { _busy = true; _error = null; });
    try {
      final body = widget.matching ? {..._a.toJson('a_'), ..._b.toJson('b_')} : _a.toJson();
      final r = await widget.state.api.post('/tools/${widget.matching ? 'kundli-matching' : 'kundli'}', body);
      if (mounted) setState(() => _result = r['data'] as Map<String, dynamic>);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final r = _result;
    return Scaffold(
      appBar: AppBar(title: Text(tr(widget.matching ? 'Kundli Matching' : 'Free Kundli'))),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.all(16), children: [
          BirthFields(api: widget.state.api, input: _a, title: widget.matching ? 'Boy / groom' : null),
          if (widget.matching) BirthFields(api: widget.state.api, input: _b, title: 'Girl / bride'),
          const SizedBox(height: 16),
          FilledButton(onPressed: _busy ? null : _calc, child: Text(tr(_busy ? 'Calculating…' : 'Calculate'))),
          if (_error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(tr(_error!), style: TextStyle(color: Theme.of(context).colorScheme.error))),
          if (r != null && !widget.matching) ..._kundli(context, r['chart'] as Map),
          if (r != null && widget.matching) ..._match(context, r),
          if (r != null && r['display'] is Map)
            ExpansionTile(
              tilePadding: EdgeInsets.zero,
              title: Text(tr('All details')),
              subtitle: Text(tr(widget.matching ? 'Koota table and Manglik check' : 'Navamsa, Manglik check and full tables')),
              children: [ToolDisplayView(r['display'] as Map)],
            ),
          if (r != null)
            ConsultCta(state: widget.state, printed: !widget.matching,
                text: widget.matching ? 'Want Acharya Ji to check this match in detail?' : 'Want Acharya Ji to read your Kundli in detail?'),
        ]),
      ),
    );
  }

  List<Widget> _kundli(BuildContext context, Map c) => [
        const SectionTitle('Summary'),
        Card(child: Padding(padding: const EdgeInsets.all(16), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(tr('Lagna: ${c['lagna']['sign_name']} ${c['lagna']['degree']}')),
          Text(tr('Moon sign: {0}', [c['moon_sign']['name']])),
          Text(tr('Nakshatra: {0}, pada {1}', [c['nakshatra']['name'], c['nakshatra']['pada']])),
        ]))),
        const SectionTitle('Planets'),
        for (final e in (c['planets'] as Map).entries.where((e) => e.value['classical'] == true))
          ListTile(dense: true, title: Text(tr('${e.value['name']}${e.value['retro'] == true && !['rahu', 'ketu'].contains(e.key) ? ' (R)' : ''}')),
              subtitle: Text(tr('{0} {1} · house {2} · {3}', [e.value['sign_name'], e.value['degree'], e.value['house'], e.value['nakshatra']]))),
        const SectionTitle('Vimshottari Mahadasha'),
        for (final p in c['dasha']['periods'] as List) ListTile(dense: true, title: Text(tr('${p['lord']}'.toUpperCase())), trailing: Text(tr('${p['start']} – ${p['end']}'))),
        Text(tr('Method: ${c['method']['ephemeris']}, ${c['method']['ayanamsha']}'), style: const TextStyle(fontSize: 12, color: ArjColors.ink600)),
      ];

  List<Widget> _match(BuildContext context, Map r) {
    final m = r['match'] as Map;
    return [
      const SectionTitle('Guna Milan'),
      Card(child: Padding(padding: const EdgeInsets.all(16), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(tr('${m['total']} / 36'), style: Theme.of(context).textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w600)),
        Text(tr('Traditionally {0}.', [m['band']])),
        if ((m['doshas'] as List).isNotEmpty) Text(tr('Doshas: ${(m['doshas'] as List).join(', ')}')),
      ]))),
      for (final e in (m['kootas'] as Map).entries) ListTile(dense: true, title: Text(tr(e.key.replaceAll('_', ' '))), subtitle: Text(tr('${e.value['detail']}')), trailing: Text(tr('${e.value['score']} / ${e.value['max']}'))),
      Text(tr('Guna milan is one traditional input; exceptions and the full charts should be reviewed by an astrologer.'), style: TextStyle(fontSize: 12, color: ArjColors.ink600)),
    ];
  }
}

/// "Kartika (amanta) · Margashirsha (purnimanta)" from Panchang's `masa` map, or a plain
/// month name from a string. Null when there is nothing to show.
String? lunarMonthText(Object? masa, [Object? purnimanta]) {
  String? amanta, purni;
  if (masa is Map) {
    amanta = masa['amanta'] == null ? null : '${masa['amanta']}';
    purni = masa['purnimanta'] == null ? null : '${masa['purnimanta']}';
  } else if (masa != null && '$masa'.isNotEmpty) {
    amanta = '$masa';
    purni = purnimanta == null ? null : '$purnimanta';
  }
  if (amanta == null) return null;
  final a = amanta; // the server already prefixes "Adhik"
  if (purni == null || purni == amanta) return masa is Map ? 'Lunar month: $a' : a;
  return '${masa is Map ? 'Lunar month: ' : ''}$a (amanta) · $purni (purnimanta)';
}

class PanchangScreen extends StatefulWidget {
  const PanchangScreen({super.key, required this.state});
  final AppState state;
  @override
  State<PanchangScreen> createState() => _PanchangScreenState();
}

class _PanchangScreenState extends State<PanchangScreen> {
  DateTime _date = DateTime.now();
  Map<String, dynamic> _place = {'id': 1260086, 'label': 'Patna, Bihar, India'};

  /// Day-part timings; empty on polar days, where the server sends an empty list instead of a map.
  static Map _intervals(Map p) => p['intervals'] is Map ? p['intervals'] as Map : const {};

  String _t(String? iso) => iso == null ? '—' : DateFormat('h:mm a').format(DateTime.parse(iso).toLocal());

  /// Day rows, then night rows, each under a small heading.
  List<Widget> _byPeriod(Iterable<Map> items, Widget Function(Map) row) => [
        for (final period in const ['day', 'night']) ...[
          if (items.any((i) => i['period'] == period))
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(tr(period == 'day' ? 'Day' : 'Night'), style: const TextStyle(color: ArjColors.ink600, fontWeight: FontWeight.w600)),
            ),
          for (final i in items.where((i) => i['period'] == period)) row(i),
        ],
        for (final i in items.where((i) => i['period'] != 'day' && i['period'] != 'night')) row(i),
      ];

  Widget _quality(Object? q) => switch (q) {
        'good' => const ToneChip('Good', ArjColors.success700),
        'bad' => const ToneChip('Avoid', ArjColors.danger700),
        _ => const ToneChip('Neutral', ArjColors.ink600),
      };

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Panchang'))),
      body: SafeArea(
        child: Column(children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Row(children: [
              Expanded(child: OutlinedButton(onPressed: () async {
                final d = await showDatePicker(context: context, firstDate: DateTime(1800), lastDate: DateTime(2399, 12, 31), initialDate: _date);
                if (d != null && mounted) setState(() => _date = d);
              }, child: Text(tr(DateFormat('d MMM yyyy').format(_date))))),
            ]),
          ),
          Padding(padding: const EdgeInsets.symmetric(horizontal: 16), child: PlaceField(api: widget.state.api, initial: '${_place['label']}', onSelected: (p) => setState(() => _place = p))),
          Expanded(
            child: AsyncView<Map<String, dynamic>>(
              key: ValueKey('${_place['id']}-${DateFormat('yyyy-MM-dd').format(_date)}'),
              load: () async => (await widget.state.api.get('/panchang', query: {'date': DateFormat('yyyy-MM-dd').format(_date), 'place_id': _place['id']}))['data'] as Map<String, dynamic>,
              builder: (context, p, _) => ListView(padding: const EdgeInsets.all(16), children: [
                if (p['polar'] == true) Text(tr('${p['polar_note']}')),
                Text(tr('${p['vara']}'), style: Theme.of(context).textTheme.titleLarge),
                if (lunarMonthText(p['masa']) != null) Text(tr(lunarMonthText(p['masa'])!)),
                Text(tr('Times shown in the place\'s local time (UTC{0}).', [p['place']['utc_offset']]), style: const TextStyle(color: ArjColors.ink600, fontSize: 12)),
                AskAiCard(state: widget.state, page: '/panchang', question: 'Explain today\'s Panchang in simple words: is today good for new work?', suggestions: const ['What is Rahu Kaal today?', 'Best Choghadiya today?']),
                ConsultCta(state: widget.state, text: 'Need a muhurat for something important?'),
                const SectionTitle('Sun & Moon'),
                Wrap(spacing: 16, runSpacing: 8, children: [
                  Text(tr('Sunrise {0}', [_t(p['sunrise'])])), Text(tr('Sunset {0}', [_t(p['sunset'])])), Text(tr('Moonrise {0}', [_t(p['moonrise'])])), Text(tr('Moonset {0}', [_t(p['moonset'])])),
                ]),
                const SectionTitle('Panchang'),
                for (final k in ['tithi', 'nakshatra', 'yoga', 'karana'])
                  ListTile(contentPadding: EdgeInsets.zero, title: Text(tr(k[0].toUpperCase() + k.substring(1))),
                      subtitle: Text(tr([for (final a in p['angas'][k] as List) '${a['name']}${a['ends'] != null ? ' until ${_t(a['ends'])}' : ''}'].join('\n')))),
                // Polar days: the server sends `intervals: []` (an empty JSON list, not a map).
                if (_intervals(p).isNotEmpty) ...[
                  const SectionTitle('Timings'),
                  for (final e in {'abhijit': 'Abhijit muhurta', 'rahu_kaal': 'Rahu Kaal', 'yamaganda': 'Yamaganda', 'gulika': 'Gulika'}.entries)
                    if (_intervals(p)[e.key] is Map)
                      ListTile(dense: true, contentPadding: EdgeInsets.zero, title: Text(tr(e.value)), trailing: Text(tr('${_t((_intervals(p)[e.key] as Map)['start'])} – ${_t((_intervals(p)[e.key] as Map)['end'])}'))),
                ],
                if (p['choghadiya'] is List && (p['choghadiya'] as List).isNotEmpty) ...[
                  const SectionTitle('Choghadiya'),
                  ..._byPeriod((p['choghadiya'] as List).whereType<Map>(), (c) => ListTile(
                        dense: true,
                        contentPadding: EdgeInsets.zero,
                        title: Text(tr('${c['name']}')),
                        subtitle: Text(tr('${_t(c['start'])} – ${_t(c['end'])}')),
                        trailing: _quality(c['quality']),
                      )),
                ],
                if (p['hora'] is List && (p['hora'] as List).isNotEmpty) ...[
                  const SectionTitle('Hora'),
                  ..._byPeriod((p['hora'] as List).whereType<Map>(), (h) => ListTile(
                        dense: true,
                        contentPadding: EdgeInsets.zero,
                        title: Text(tr(planetName(h['lord']))),
                        trailing: Text(tr('${_t(h['start'])} – ${_t(h['end'])}')),
                      )),
                ],
              ]),
            ),
          ),
        ]),
      ),
    );
  }
}
