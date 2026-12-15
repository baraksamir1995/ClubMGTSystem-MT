import 'package:flutter/foundation.dart';

/// App-wide "this member's gym is suspended by CLBY" state.
///
/// Set from two places in [ApiService]: any gym-scoped call answered with
/// `403 {code: GYM_SUSPENDED}`, and every `/api/me` read (which carries
/// `gym_access.status` and stays reachable while suspended). `/api/me` is
/// also the only thing that clears it — re-read on app resume and from the
/// blocking screen's "Try again" — so a reactivated gym unblocks without a
/// restart. Never persisted: a cold start re-learns the state from the
/// server.
class GymSuspension extends ChangeNotifier {
  GymSuspension._();
  static final GymSuspension instance = GymSuspension._();

  static const code = 'GYM_SUSPENDED';

  bool _suspended = false;
  bool get isSuspended => _suspended;

  void markSuspended() {
    if (_suspended) return;
    _suspended = true;
    notifyListeners();
  }

  void clear() {
    if (!_suspended) return;
    _suspended = false;
    notifyListeners();
  }

  /// Apply the `gym_access` block of an `/api/me` response. Missing block
  /// (older API, user without a gym) leaves the state unchanged.
  void applyMe(Object? me) {
    if (me is! Map) return;
    final access = me['gym_access'];
    if (access is! Map) return;
    if (access['status']?.toString() == 'suspended') {
      markSuspended();
    } else {
      clear();
    }
  }
}
