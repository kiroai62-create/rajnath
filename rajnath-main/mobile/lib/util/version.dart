/// Version of this build. It MUST equal the `version:` name in pubspec.yaml (without `+build`):
/// test/app_control_test.dart reads pubspec.yaml and fails when the two differ, so bump both together.
/// Admin › Mobile app compares it with the minimum and latest versions (forced update), and it is sent
/// as `X-App-Version`. A stale value would lock the current build out once the minimum is raised.
const appVersion = '1.17.2';

/// Compares dotted versions ("1.10.2" vs "1.9"): negative when [a] is older than [b].
int compareVersions(String a, String b) {
  List<int> parts(String v) => v.split('+').first.split('.').map((p) => int.tryParse(p.trim()) ?? 0).toList();
  final x = parts(a), y = parts(b);
  for (var i = 0; i < 3; i++) {
    final d = (i < x.length ? x[i] : 0) - (i < y.length ? y[i] : 0);
    if (d != 0) return d;
  }
  return 0;
}
