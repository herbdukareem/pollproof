import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:uuid/uuid.dart';

import '../core/api.dart';
import '../core/app_state.dart';
import '../core/outbox.dart';
import '../core/signing.dart';
import '../core/version.dart';
import '../theme.dart';
import '../widgets/common.dart';
import '../widgets/logo.dart';

/// The steps of polling day, in order: what the agent taps as each happens.
const unitSteps = [
  ('arrived', 'I have arrived at the unit'),
  ('officials', 'INEC officials are present'),
  ('materials', 'Materials are complete'),
  ('bvas', 'The BVAS is working'),
  ('accreditation_started', 'Accreditation has started'),
  ('voting_started', 'Voting has started'),
  ('voting_ended', 'Voting has ended'),
  ('counting_started', 'Counting has started'),
  ('announced', 'The result was announced'),
  ('ec8a_pasted', 'The EC8A is pasted at the unit'),
];

/// This unit's latest answer to each step: what's still on the phone wins over the server's copy.
Map<String, bool> currentSteps(AppState app) {
  final out = <String, bool>{
    for (final e in app.unitSteps.entries)
      e.key: (e.value as Map)['answer'] == true,
  };
  for (final i in app.outbox.items.where((i) => i.kind == 'status')) {
    out[i.fields['step'] as String] = i.fields['answer'] == true;
  }
  return out;
}

/// Ten taps across the day. The command room sees each at once, so they know the unit opened
/// before any result exists. A No is not a complaint: it is the report.
class UnitStatusScreen extends StatelessWidget {
  const UnitStatusScreen({super.key});

  Future<void> _answer(
    BuildContext context,
    String step,
    String label,
    bool yes,
  ) async {
    final app = AppState.instance;
    String? note;
    if (!yes) {
      final c = TextEditingController();
      final ok = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('No: $label'),
          content: TextField(
            controller: c,
            maxLines: 3,
            decoration: const InputDecoration(
              hintText: 'What is happening? (optional)',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: const Text('Send'),
            ),
          ],
        ),
      );
      if (ok != true) return;
      note = c.text.trim().isEmpty ? null : c.text.trim();
    }
    await app.outbox.add(
      kind: 'status',
      path: 'unit-status',
      title: '$label: ${yes ? 'Yes' : 'No'}',
      fields: {
        'step': step,
        'answer': yes,
        'note': note,
        'captured_at': Canonical.timestamp(DateTime.now()),
        'client_id': const Uuid().v4(),
      },
    );
    if (context.mounted) {
      toast(
        context,
        yes ? 'Saved: $label.' : 'Saved. It goes to the command room.',
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final app = AppState.instance;
    return Scaffold(
      appBar: AppBar(title: const Text('Polling unit status')),
      body: ListenableBuilder(
        listenable: app,
        builder: (context, _) {
          final done = currentSteps(app);
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
            children: [
              const InfoBox(
                'Tap each step as it happens. If officials, materials or the BVAS are missing, answer No. That is the report.',
                icon: Icons.info_outline,
              ),
              const SizedBox(height: 12),
              SectionCard(
                padding: EdgeInsets.zero,
                child: Column(
                  children: [
                    for (var i = 0; i < unitSteps.length; i++) ...[
                      if (i > 0) const Divider(height: 1),
                      Padding(
                        padding: const EdgeInsets.fromLTRB(14, 10, 10, 10),
                        child: Row(
                          children: [
                            CircleAvatar(
                              radius: 15,
                              backgroundColor: done[unitSteps[i].$1] == null
                                  ? const Color(0xFFEEF0F4)
                                  : done[unitSteps[i].$1]!
                                  ? C.good
                                  : C.action,
                              child: done[unitSteps[i].$1] == null
                                  ? Text(
                                      '${i + 1}',
                                      style: const TextStyle(
                                        fontSize: 12,
                                        fontWeight: FontWeight.w800,
                                        color: C.navy,
                                      ),
                                    )
                                  : Icon(
                                      done[unitSteps[i].$1]!
                                          ? Icons.check
                                          : Icons.close,
                                      size: 16,
                                      color: Colors.white,
                                    ),
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Text(
                                unitSteps[i].$2,
                                style: const TextStyle(
                                  fontWeight: FontWeight.w700,
                                  fontSize: 14.5,
                                ),
                              ),
                            ),
                            TextButton(
                              key: Key('no-${unitSteps[i].$1}'),
                              onPressed: () => _answer(
                                context,
                                unitSteps[i].$1,
                                unitSteps[i].$2,
                                false,
                              ),
                              style: TextButton.styleFrom(
                                foregroundColor: C.action,
                              ),
                              child: const Text('No'),
                            ),
                            FilledButton(
                              key: Key('yes-${unitSteps[i].$1}'),
                              onPressed: () => _answer(
                                context,
                                unitSteps[i].$1,
                                unitSteps[i].$2,
                                true,
                              ),
                              style: FilledButton.styleFrom(
                                minimumSize: const Size(56, 40),
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 14,
                                ),
                              ),
                              child: const Text('Yes'),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(height: 10),
              const Text(
                'No signal is fine. Each tap is saved on the phone and sends itself later.',
                textAlign: TextAlign.center,
                style: TextStyle(color: C.ink2, fontSize: 12.5),
              ),
            ],
          );
        },
      ),
    );
  }
}

/// A photograph of every ballot's result sheet, sent apart from the typed figures. It is what
/// settles an argument about a figure. Photographing a sheet again keeps the first picture.
class SheetsScreen extends StatefulWidget {
  const SheetsScreen({super.key});
  @override
  State<SheetsScreen> createState() => _SheetsScreenState();
}

class _SheetsScreenState extends State<SheetsScreen> {
  final app = AppState.instance;

  List<OutboxItem> _sheetsFor(String? code) => app.outbox.items
      .where((i) => i.kind == 'sheet' && i.meta['election'] == code)
      .toList();

  Future<void> _photograph(Map<String, dynamic>? race) async {
    final code = race?['code'] as String?;
    String? reason;
    if (_sheetsFor(code).isNotEmpty) {
      reason = await showDialog<String>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: const Text('Why take it again?'),
          children: [
            for (final r in [
              'Blurred',
              'Part of the sheet missing',
              'Wrong sheet',
            ])
              SimpleDialogOption(
                onPressed: () => Navigator.pop(ctx, r),
                child: Text(r),
              ),
          ],
        ),
      );
      if (reason == null) return;
    }
    final x = await ImagePicker().pickImage(
      source: kIsWeb ? ImageSource.gallery : ImageSource.camera,
      imageQuality: 80,
      maxWidth: 2200,
    );
    if (x == null) return;
    final bytes = await x.readAsBytes();
    final name = race?['name'] as String? ?? 'Result';
    await app.outbox.add(
      kind: 'sheet',
      path: 'sheets',
      title: '$name sheet photo${reason == null ? '' : ' (retake)'}',
      fields: {
        'election': code,
        'photo_sha256': Canonical.sha256Hex(bytes),
        'captured_at': Canonical.timestamp(DateTime.now()),
        'retake_reason': reason,
      },
      files: [
        {
          'field': 'photo',
          'filename': 'sheet.jpg',
          'blob': await app.outbox.saveBlob(bytes),
        },
      ],
      meta: {'election': code},
    );
    if (mounted) setState(() {});
  }

  @override
  Widget build(BuildContext context) {
    final races = app.races.isEmpty ? <Map<String, dynamic>?>[null] : app.races;
    return Scaffold(
      appBar: AppBar(title: const Text('Photograph every sheet')),
      body: ListenableBuilder(
        listenable: app.outbox,
        builder: (context, _) => ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
          children: [
            const InfoBox(
              'Photograph the result sheet of every ballot, as well as typing the figures. Hold the phone square to the sheet and fill the frame.',
              icon: Icons.photo_camera_outlined,
            ),
            const SizedBox(height: 12),
            for (final race in races) ...[
              Builder(
                builder: (context) {
                  final mine = _sheetsFor(race?['code'] as String?);
                  final last = mine.lastOrNull;
                  final sent = mine
                      .where((i) => i.status == OutboxStatus.sent)
                      .length;
                  return SectionCard(
                    child: Row(
                      children: [
                        if (race != null)
                          RaceTag(race['type'] as String?, size: 30),
                        if (race != null) const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                race?['name'] as String? ?? 'Result sheet',
                                style: const TextStyle(
                                  fontWeight: FontWeight.w800,
                                  fontSize: 15,
                                ),
                              ),
                              Text(
                                last == null
                                    ? 'Not photographed yet'
                                    : '${mine.length} photo${mine.length == 1 ? '' : 's'} · $sent sent${last.status == OutboxStatus.waiting ? ' · the rest send when there is data' : ''}',
                                style: const TextStyle(
                                  color: C.ink2,
                                  fontSize: 12.5,
                                ),
                              ),
                            ],
                          ),
                        ),
                        last == null
                            ? FilledButton(
                                onPressed: () => _photograph(race),
                                child: const Text('Photograph'),
                              )
                            : OutlinedButton(
                                onPressed: () => _photograph(race),
                                child: const Text('Retake'),
                              ),
                      ],
                    ),
                  );
                },
              ),
              const SizedBox(height: 10),
            ],
            const Text(
              'A retake never replaces the first photo: both are kept, so a blurred photo can be told from a changed sheet.',
              textAlign: TextAlign.center,
              style: TextStyle(color: C.ink2, fontSize: 12.5),
            ),
          ],
        ),
      ),
    );
  }
}

/// Incidents the command room sent this person to check, with an instruction. Somebody is
/// waiting on the answer to decide whether to send anyone.
class TasksScreen extends StatefulWidget {
  const TasksScreen({super.key});
  @override
  State<TasksScreen> createState() => _TasksScreenState();
}

class _TasksScreenState extends State<TasksScreen> {
  final app = AppState.instance;
  List<Map<String, dynamic>>? tasks;
  String? error;
  final answers = <int, TextEditingController>{};

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final res = await app.api.get('me/tasks');
      setState(
        () => tasks = [
          for (final t in res['data'] as List) Map<String, dynamic>.from(t),
        ],
      );
    } on NetworkException {
      setState(
        () => error = 'No connection. Your tasks load when there is data.',
      );
    } on ApiException catch (e) {
      setState(() => error = e.first);
    }
  }

  Future<void> _answer(Map<String, dynamic> t) async {
    final text = answers[t['id']]!.text.trim();
    if (text.isEmpty) return;
    await app.outbox.add(
      kind: 'task',
      path: 'incidents/${t['id']}/respond',
      title: 'Answer: ${t['instruction']}',
      fields: {'response': text},
    );
    setState(() => t['response'] = text);
    if (mounted) toast(context, 'Saved. It sends when there is data.');
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Assigned to me')),
    body: RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
        children: [
          if (error != null) InfoBox(error!, tone: 'warn'),
          if (tasks == null && error == null)
            const Center(
              child: Padding(
                padding: EdgeInsets.all(24),
                child: CircularProgressIndicator(),
              ),
            ),
          if (tasks != null && tasks!.isEmpty)
            const InfoBox(
              'Nothing has been sent to you to check.',
              icon: Icons.check_circle_outline,
            ),
          for (final t in tasks ?? <Map<String, dynamic>>[]) ...[
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    t['instruction'] as String? ?? '',
                    style: const TextStyle(
                      fontWeight: FontWeight.w800,
                      fontSize: 15.5,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    '${t['unit']?['code'] ?? ''} · ${t['description']}',
                    style: const TextStyle(color: C.ink2, fontSize: 13),
                  ),
                  const SizedBox(height: 10),
                  if (t['response'] != null)
                    Pill('Answered: ${t['response']}')
                  else ...[
                    TextField(
                      controller: answers.putIfAbsent(
                        t['id'] as int,
                        TextEditingController.new,
                      ),
                      maxLines: 3,
                      decoration: const InputDecoration(
                        hintText: 'What did you find?',
                      ),
                    ),
                    const SizedBox(height: 8),
                    FilledButton(
                      onPressed: () => _answer(t),
                      child: const Text('Send my answer'),
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 10),
          ],
        ],
      ),
    ),
  );
}

/// "A newer version is ready": offered, never forced.
class UpdateBanner extends StatelessWidget {
  const UpdateBanner({super.key});
  @override
  Widget build(BuildContext context) {
    final b = AppState.instance.latestBuild;
    final build = b?['build'] as int?;
    if (b == null || build == null || appBuild == 0 || build <= appBuild) {
      return const SizedBox.shrink();
    }
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          InfoBox(
            'Install it over this one when you have data. Nothing you have captured is lost.',
            title: 'A newer version of the app is ready (${b['version']})',
            icon: Icons.system_update_outlined,
            tone: 'navy',
          ),
          if (b['url'] != null)
            TextButton(
              onPressed: () => launchUrl(
                Uri.parse(b['url'] as String),
                mode: LaunchMode.externalApplication,
              ),
              child: const Text('Get the new version'),
            ),
        ],
      ),
    );
  }
}

/// After the phone sits untouched the app locks; the agent unlocks with their own password,
/// checked on the phone, so no signal is needed. Nothing captured is lost.
class LockScreen extends StatefulWidget {
  const LockScreen({super.key});
  @override
  State<LockScreen> createState() => _LockScreenState();
}

class _LockScreenState extends State<LockScreen> {
  final password = TextEditingController();
  String? error;
  bool busy = false;

  Future<void> _unlock() async {
    setState(() {
      busy = true;
      error = null;
    });
    final ok = await AppState.instance.unlock(password.text);
    if (!ok && mounted) setState(() => error = "That password isn't right.");
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    backgroundColor: C.navy,
    body: SafeArea(
      child: ListView(
        padding: const EdgeInsets.fromLTRB(22, 40, 22, 22),
        children: [
          const Row(
            children: [
              PinLogo(size: 34),
              SizedBox(width: 10),
              Wordmark(size: 26),
            ],
          ),
          const SizedBox(height: 32),
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(20),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const Text(
                  'Locked',
                  style: TextStyle(fontSize: 26, fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 4),
                const Text(
                  "The phone wasn't used for a while, so it locked to protect your name. Nothing you captured is lost.",
                  style: TextStyle(color: C.ink2, fontSize: 14.5),
                ),
                const SizedBox(height: 18),
                const Label('Your password'),
                TextField(
                  controller: password,
                  obscureText: true,
                  onSubmitted: (_) => _unlock(),
                ),
                if (error != null) ...[
                  const SizedBox(height: 10),
                  InfoBox(error!, tone: 'bad'),
                ],
                const SizedBox(height: 16),
                FilledButton(
                  onPressed: busy ? null : _unlock,
                  child: Text(busy ? 'Checking…' : 'Unlock'),
                ),
                TextButton(
                  onPressed: () => AppState.instance.signOut(force: true),
                  child: const Text('Sign out instead'),
                ),
              ],
            ),
          ),
        ],
      ),
    ),
  );
}

/// Sign in with the code on your slip, by scanning its square or typing it, or with your own
/// password. A new code kills the old one: always use the newest you were given.
class CodeLoginScreen extends StatefulWidget {
  const CodeLoginScreen({super.key});
  @override
  State<CodeLoginScreen> createState() => _CodeLoginScreenState();
}

class _CodeLoginScreenState extends State<CodeLoginScreen> {
  final phone = TextEditingController();
  final secret = TextEditingController();
  bool usePassword = false, busy = false, choosing = false;
  String? error;
  final newPassword = TextEditingController();

  Future<void> _scan() async {
    final value = await Navigator.push<String>(
      context,
      MaterialPageRoute(builder: (_) => const _ScanScreen()),
    );
    if (value == null) return;
    final uri = Uri.tryParse(
      value.replaceFirst('pollproof:', 'pollproof://x/'),
    );
    final u = uri?.queryParameters['u'], c = uri?.queryParameters['c'];
    if (u == null || c == null) {
      setState(() => error = "That square isn't a PollProof sign-in code.");
      return;
    }
    phone.text = u;
    secret.text = c;
    setState(() => usePassword = false);
    await _submit();
  }

  Future<void> _submit() async {
    setState(() {
      busy = true;
      error = null;
    });
    final app = AppState.instance;
    try {
      if (usePassword) {
        await app.signInWithPassword(phone.text.trim(), secret.text);
        if (mounted) Navigator.pop(context);
      } else {
        final needsPassword = await app.signInWithCode(
          phone.text.trim(),
          secret.text.trim(),
        );
        if (needsPassword) {
          setState(() => choosing = true);
        } else if (mounted) {
          Navigator.pop(context);
        }
      }
    } on ApiException catch (e) {
      setState(() => error = e.first);
    } on NetworkException {
      setState(
        () => error = 'No connection. The first sign-in must reach the server: go where there is signal.',
      );
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _choose() async {
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await AppState.instance.choosePassword(newPassword.text);
      if (mounted) Navigator.pop(context);
    } on ApiException catch (e) {
      setState(() => error = e.first);
    } on NetworkException {
      setState(() => error = 'No connection. Try again where there is signal.');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(choosing ? 'Choose your password' : 'Sign in with your code'),
    ),
    body: ListView(
      padding: const EdgeInsets.fromLTRB(20, 12, 20, 24),
      children: choosing
          ? [
              const Text(
                'Eight characters or more, with a capital, a small letter and a number. Write it down somewhere only you can see: nobody can read it back to you.',
                style: TextStyle(color: C.ink2, fontSize: 14.5),
              ),
              const SizedBox(height: 14),
              TextField(
                controller: newPassword,
                obscureText: true,
                decoration: const InputDecoration(hintText: 'New password'),
              ),
              if (error != null) ...[
                const SizedBox(height: 10),
                InfoBox(error!, tone: 'bad'),
              ],
              const SizedBox(height: 16),
              FilledButton(
                onPressed: busy ? null : _choose,
                child: const Text('Save my password'),
              ),
            ]
          : [
              if (!kIsWeb) ...[
                FilledButton.icon(
                  onPressed: busy ? null : _scan,
                  icon: const Icon(Icons.qr_code_scanner),
                  label: const Text('SCAN MY CODE'),
                ),
                const SizedBox(height: 6),
                const Text(
                  'Point the camera at the square on your slip.',
                  textAlign: TextAlign.center,
                  style: TextStyle(color: C.ink2, fontSize: 13),
                ),
                const SizedBox(height: 18),
              ],
              const Label('Username (your phone number)'),
              TextField(
                controller: phone,
                keyboardType: TextInputType.phone,
                decoration: const InputDecoration(hintText: '0803 123 4567'),
              ),
              const SizedBox(height: 14),
              Label(
                usePassword ? 'Your password' : 'Six-digit code from your slip',
              ),
              TextField(
                controller: secret,
                obscureText: usePassword,
                keyboardType: usePassword
                    ? TextInputType.visiblePassword
                    : TextInputType.number,
                maxLength: usePassword ? null : 6,
                decoration: const InputDecoration(counterText: ''),
              ),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                value: usePassword,
                onChanged: (v) => setState(() => usePassword = v),
                title: const Text('I have already chosen my own password'),
              ),
              if (error != null) ...[
                InfoBox(error!, tone: 'bad'),
                const SizedBox(height: 10),
              ],
              FilledButton(
                onPressed: busy ? null : _submit,
                child: Text(busy ? 'Please wait…' : 'Sign in'),
              ),
            ],
    ),
  );
}

class _ScanScreen extends StatefulWidget {
  const _ScanScreen();
  @override
  State<_ScanScreen> createState() => _ScanScreenState();
}

class _ScanScreenState extends State<_ScanScreen> {
  bool done = false;
  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Scan your code')),
    body: MobileScanner(
      onDetect: (capture) {
        final v = capture.barcodes.firstOrNull?.rawValue;
        if (done || v == null || !v.startsWith('pollproof:signin')) return;
        done = true;
        Navigator.pop(context, v);
      },
    ),
  );
}
