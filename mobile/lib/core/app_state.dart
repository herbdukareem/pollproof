import 'dart:async';
import 'dart:convert';

import 'package:cryptography/cryptography.dart';
import 'package:flutter/foundation.dart';

import 'api.dart';
import 'outbox.dart';
import 'secrets.dart';
import 'signing.dart';
import 'store.dart';

/// Signed-in person, their assignment and the phone's signing key. One instance for the app.
class AppState extends ChangeNotifier {
  AppState._(this.store) {
    outbox = Outbox(store, () => api);
    outbox.addListener(notifyListeners);
  }

  static final AppState instance = AppState._(Store.create());

  static const defaultApiUrl = String.fromEnvironment(
    'API_URL',
    defaultValue: 'https://app.pollproof.online',
  );

  final Store store;
  late final Outbox outbox;
  Api api = Api(defaultApiUrl);
  Map<String, dynamic>? me;
  DeviceKey? key;
  int? deviceId;
  int unread = 0;
  bool ready = false;
  Timer? _poll;

  String get role => me?['role'] ?? '';
  bool get signedIn => api.token != null && me != null;
  Map<String, dynamic>? get unit =>
      me?['polling_unit'] as Map<String, dynamic>?;
  Map<String, dynamic> get rules =>
      (me?['rules'] as Map?)?.cast<String, dynamic>() ?? {};
  Map<String, dynamic>? get supervisor =>
      (me?['supervisor'] as Map?)?.cast<String, dynamic>();
  Map<String, dynamic> get today =>
      (me?['today'] as Map?)?.cast<String, dynamic>() ?? {};

  /// Features from the 2.0 plan the campaign has turned on (Admin, Campaign, New features).
  bool hasFeature(String key) =>
      (me?['features'] as List?)?.contains(key) ?? false;

  /// This unit's latest answer to each polling-day step: {step: {answer, at}}.
  Map<String, dynamic> get unitSteps =>
      (me?['unit_steps'] as Map?)?.cast<String, dynamic>() ?? {};

  /// Minutes the phone may sit untouched before it locks; null when the campaign hasn't set it.
  int? get sessionMinutes => me?['session_minutes'] as int?;
  int get tasksOpen => me?['tasks_open'] as int? ?? 0;
  Map<String, dynamic>? get latestBuild =>
      (me?['latest_build'] as Map?)?.cast<String, dynamic>();

  // --- Idle lock ----------------------------------------------------------------------------
  // After [sessionMinutes] untouched the app locks. The account stays on the phone, so the
  // agent unlocks with their own password even with no signal; nothing captured is lost.
  DateTime _lastTouch = DateTime.now();
  bool locked = false;
  void touched() => _lastTouch = DateTime.now();

  /// Locks when the phone has sat untouched too long. Without a password on the phone (signed
  /// in by SMS code) there is nothing to unlock with, so it signs out instead; the outbox stays.
  Future<void> checkIdle() async {
    final m = sessionMinutes;
    if (m == null || !signedIn || locked) return;
    if (DateTime.now().difference(_lastTouch).inMinutes < m) return;
    if (await hasLocalPassword) {
      locked = true;
      notifyListeners();
    } else {
      await signOut(force: true);
    }
  }

  static final _kdf = Pbkdf2(
    macAlgorithm: Hmac.sha256(),
    iterations: 20000,
    bits: 256,
  );

  Future<String> _hash(String password, List<int> salt) async {
    final key = await _kdf.deriveKeyFromPassword(
      password: password,
      nonce: salt,
    );
    return base64Encode(await key.extractBytes());
  }

  /// Remembers the password on the phone as a salted hash, so it can be checked offline later.
  Future<void> rememberPassword(String password) async {
    final salt = SecretKeyData.random(length: 16).bytes;
    await Secrets.write(
      'pw',
      '${base64Encode(salt)}:${await _hash(password, salt)}',
    );
  }

  Future<bool> get hasLocalPassword async => await Secrets.read('pw') != null;

  /// Unlocks after an idle lock, checking the password on the phone (no network needed).
  Future<bool> unlock(String password) async {
    final stored = await Secrets.read('pw');
    if (stored == null) return false;
    final parts = stored.split(':');
    final ok = await _hash(password, base64Decode(parts[0])) == parts[1];
    if (ok) {
      locked = false;
      touched();
      notifyListeners();
    }
    return ok;
  }

  // --- Sign in with a code or a password (app 2.0) -------------------------------------------

  /// First sign-in with the code from the slip. Returns true when a password must be chosen next.
  Future<bool> signInWithCode(String phone, String code) async {
    final res = await api.post('auth/code', {
      'phone': phone,
      'code': code,
      'device_name': 'PollProof agent app',
    });
    await _signedIn(res['token']);
    return res['needs_password'] == true;
  }

  Future<void> signInWithPassword(String phone, String password) async {
    final res = await api.post('auth/agent-login', {
      'phone': phone,
      'password': password,
      'device_name': 'PollProof agent app',
    });
    await _signedIn(res['token']);
    await rememberPassword(password);
  }

  Future<void> choosePassword(String password) async {
    await api.post('me/field-password', {'password': password});
    await rememberPassword(password);
  }

  Future<void> _signedIn(String token) async {
    api.token = token;
    locked = false;
    touched();
    await Secrets.write('token', api.token);
    await refresh();
    await ensureDevice();
    _startPolling();
  }

  /// The races on this person's ballot today, each with its own parties. Empty from a server
  /// that predates races, where [parties] is the one ballot.
  List<Map<String, dynamic>> get races => [
    for (final r in (me?['races'] as List? ?? [])) Map<String, dynamic>.from(r),
  ];

  /// The ballot for a race, or the one ballot when there are no races.
  List<Map<String, dynamic>> ballotFor(Map? race) => race == null
      ? parties
      : [
          for (final p in (race['parties'] as List? ?? []))
            Map<String, dynamic>.from(p),
        ];

  List<Map<String, dynamic>> get parties => [
    for (final p in (me?['parties'] as List? ?? []))
      Map<String, dynamic>.from(p),
  ];

  Future<void> start() async {
    api = Api(
      await store.read('api_url') ?? defaultApiUrl,
      token: await Secrets.read('token'),
    );
    final cached = await store.read('me');
    if (cached != null) me = jsonDecode(cached);
    final id = await store.read('device_id');
    deviceId = id == null ? null : int.tryParse(id);
    final seed = await Secrets.read('seed');
    if (seed != null) key = await DeviceKey.fromSeed(base64Decode(seed));
    await outbox.load();
    ready = true;
    notifyListeners();
    if (api.token != null) {
      unawaited(refresh());
      _startPolling();
    }
  }

  Future<void> setServer(String url) async {
    await store.write('api_url', url.trim());
    api.baseUrl = url.trim();
    notifyListeners();
  }

  Future<void> requestCode(String phone) =>
      api.post('auth/otp/request', {'phone': phone});

  Future<void> verifyCode(String phone, String code) async {
    final res = await api.post('auth/otp/verify', {
      'phone': phone,
      'code': code,
      'device_name': 'PollProof agent app',
    });
    api.token = res['token'];
    await Secrets.write('token', api.token);
    await refresh();
    await ensureDevice();
    _startPolling();
  }

  /// Fetches the profile, assignment and today's progress. Works offline from the cached copy.
  Future<void> refresh() async {
    try {
      me = await api.get('me');
      await store.write('me', jsonEncode(me));
      final n = await api.get('me/notices');
      unread = n['unread'] ?? 0;
      notifyListeners();
      unawaited(outbox.flush());
    } on ApiException catch (e) {
      if (e.status == 401) await signOut(force: true);
    } on NetworkException {
      // Keep the cached profile.
    }
  }

  /// The phone's signing key is made once and registered with the server.
  Future<void> ensureDevice() async {
    if (key == null) {
      final seed = DeviceKey.newSeed();
      await Secrets.write('seed', base64Encode(seed));
      key = await DeviceKey.fromSeed(seed);
    }
    if (deviceId == null) {
      final res = await api.post('devices', {
        'public_key': key!.publicKeyB64,
        'label': 'PollProof agent app',
      });
      deviceId = res['id'];
      await store.write('device_id', '$deviceId');
    }
    notifyListeners();
  }

  Future<bool> signOut({bool force = false}) async {
    if (!force && outbox.waiting.isNotEmpty) return false;
    try {
      if (!force) await api.post('auth/logout');
    } catch (_) {}
    _poll?.cancel();
    api.token = null;
    me = null;
    locked = false;
    await Secrets.write('token', null);
    await Secrets.write('pw', null);
    await store.delete('me');
    notifyListeners();
    return true;
  }

  void _startPolling() {
    _poll?.cancel();
    _poll = Timer.periodic(const Duration(minutes: 1), (_) {
      checkIdle();
      refresh();
    });
  }
}
