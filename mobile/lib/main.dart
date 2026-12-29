import 'dart:async';
import 'dart:ui';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import 'core/app_state.dart';
import 'core/signing.dart';
import 'core/version.dart';
import 'screens/agent_home.dart';
import 'screens/collation_home.dart';
import 'screens/field_two.dart';
import 'screens/login.dart';
import 'screens/supervisor_home.dart';
import 'theme.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  // A crash is written down as the app closes and sent the next time there is signal; nothing the
  // agent typed is included. The server keeps it only when the campaign has crash reports on.
  FlutterError.onError = (details) {
    FlutterError.presentError(details);
    _reportCrash(details.exception, details.stack);
  };
  PlatformDispatcher.instance.onError = (error, stack) {
    _reportCrash(error, stack);
    return true;
  };
  AppState.instance.start();
  runApp(const PollProofApp());
}

String _screen = 'start';

void _reportCrash(Object error, StackTrace? stack) {
  final app = AppState.instance;
  if (!app.ready || !app.signedIn || kDebugMode) return;
  unawaited(
    app.outbox.add(
      kind: 'crash',
      path: 'crash-reports',
      title: 'Crash report',
      fields: {
        'error': error.toString().split('\n').first,
        'stack': stack?.toString().split('\n').take(25).join('\n'),
        'screen': _screen,
        'build': '$appVersion+$appBuild',
        'offline': !app.outbox.online,
        'occurred_at': Canonical.timestamp(DateTime.now()),
      },
    ),
  );
}

class PollProofApp extends StatefulWidget {
  const PollProofApp({super.key});
  @override
  State<PollProofApp> createState() => _PollProofAppState();
}

class _PollProofAppState extends State<PollProofApp>
    with WidgetsBindingObserver {
  final app = AppState.instance;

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
    // Coming back to the app is a good moment to send anything waiting.
    if (state == AppLifecycleState.resumed && app.signedIn) {
      app.checkIdle();
      app.refresh();
    }
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'PollProof',
    debugShowCheckedModeBanner: false,
    theme: buildTheme(),
    // Every touch counts as use, for the idle lock.
    builder: (context, child) => Listener(
      behavior: HitTestBehavior.translucent,
      onPointerDown: (_) => app.touched(),
      child: child,
    ),
    home: ListenableBuilder(
      listenable: app,
      builder: (context, _) {
        if (!app.ready) {
          return const Scaffold(
            body: Center(child: CircularProgressIndicator()),
          );
        }
        if (!app.signedIn) {
          _screen = 'login';
          return const LoginScreen();
        }
        if (app.locked) {
          _screen = 'locked';
          return const LockScreen();
        }
        _screen = app.role;
        return switch (app.role) {
          'ward_supervisor' || 'lga_supervisor' => const SupervisorHome(),
          'collation_agent' => const CollationHome(),
          _ => const AgentHome(),
        };
      },
    ),
  );
}
