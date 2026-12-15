import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/l10n.dart';
import '../../providers/auth_provider.dart';
import 'gym_suspension.dart';

/// Wraps the whole app (MaterialApp.router `builder`). While the signed-in
/// member's gym is suspended it covers every route with a blocking screen:
/// the app underneath stays mounted (so state survives a reactivation) but
/// gets no taps, no semantics and no animations. Being above the Navigator,
/// no route, deep link or back gesture can surface past it, and it has no
/// close affordance — only "Try again" (re-checks the server) and "Sign out".
/// The backend rejects the gym's API calls independently.
class GymSuspensionGate extends StatelessWidget {
  const GymSuspensionGate({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    final suspension = GymSuspension.instance;
    return ListenableBuilder(
      listenable: suspension,
      builder: (context, _) {
        final signedIn = context.select<AuthProvider, bool>(
          (a) => a.isAuthenticated && !a.isGuest,
        );
        final blocked = suspension.isSuspended && signedIn;
        return Stack(
          fit: StackFit.expand,
          children: [
            TickerMode(
              enabled: !blocked,
              child: ExcludeSemantics(
                excluding: blocked,
                child: AbsorbPointer(absorbing: blocked, child: child),
              ),
            ),
            if (blocked) const _SuspendedScreen(),
          ],
        );
      },
    );
  }
}

class _SuspendedScreen extends StatefulWidget {
  const _SuspendedScreen();

  @override
  State<_SuspendedScreen> createState() => _SuspendedScreenState();
}

class _SuspendedScreenState extends State<_SuspendedScreen> {
  bool _busy = false;

  Future<void> _retry() async {
    setState(() => _busy = true);
    // /api/me updates GymSuspension either way; if the gym is active again
    // the gate drops this screen on its own.
    await context.read<AuthProvider>().refreshProfileQuietly();
    if (mounted) setState(() => _busy = false);
  }

  Future<void> _signOut() async {
    setState(() => _busy = true);
    await context.read<AuthProvider>().signOut();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final l10n = context.l10n;
    return Material(
      color: theme.scaffoldBackgroundColor,
      child: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(32),
            child: Semantics(
              scopesRoute: true,
              namesRoute: true,
              explicitChildNodes: true,
              label: l10n.gymSuspendedTitle,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    width: 72,
                    height: 72,
                    decoration: BoxDecoration(
                      color: theme.colorScheme.error.withValues(alpha: 0.12),
                      borderRadius: BorderRadius.circular(20),
                    ),
                    child: Icon(Icons.lock_clock_outlined, size: 36, color: theme.colorScheme.error),
                  ),
                  const SizedBox(height: 24),
                  Text(
                    l10n.gymSuspendedTitle,
                    textAlign: TextAlign.center,
                    style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
                  ),
                  const SizedBox(height: 12),
                  Text(
                    l10n.gymSuspendedMessage,
                    textAlign: TextAlign.center,
                    style: theme.textTheme.bodyMedium?.copyWith(height: 1.5),
                  ),
                  const SizedBox(height: 32),
                  SizedBox(
                    width: double.infinity,
                    child: FilledButton(
                      onPressed: _busy ? null : _retry,
                      child: _busy
                          ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                          : Text(l10n.commonRetry),
                    ),
                  ),
                  const SizedBox(height: 8),
                  SizedBox(
                    width: double.infinity,
                    child: TextButton(
                      onPressed: _busy ? null : _signOut,
                      child: Text(l10n.profileSignOut),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
