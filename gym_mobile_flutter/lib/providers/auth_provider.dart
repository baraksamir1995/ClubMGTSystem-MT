import '../features/gym_access/gym_suspension.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import '../models/gym_model.dart';
import '../models/member_model.dart';
import '../services/notification_service.dart';
import '../services/api_service.dart';
import '../services/analytics_service.dart';
import '../utils/env.dart';
import '../utils/error_utils.dart';
import '../features/offline/offline_logic.dart';

const _storage = FlutterSecureStorage();
const _gymLogoKey  = 'cached_gym_logo_url';
const _gymNameKey  = 'cached_gym_name';
const _fcmTokenKey = 'cached_fcm_token';

class AuthProvider extends ChangeNotifier with WidgetsBindingObserver {
  final ApiService _service;

  String? _userId;
  Profile? _profile;
  Gym? _gym;
  bool _isLoading = false;
  bool _isGuest = false;
  bool _isPasswordRecovery = false;
  String? _recoveryToken;
  String? _error;
  /// Why the last profile load failed (null after a success). Read by the
  /// offline-mode controller; does not change any existing behaviour.
  LoadErrorKind? _profileError;

  /// Callbacks fired before the local auth state is cleared on signOut() /
  /// deleteAccount(). Used to fan out clear() to MemberProvider, BannerProvider,
  /// BranchProvider, PopupProvider, RatingReminderProvider so user-A's data
  /// doesn't survive a user-B sign-in on the same device.
  final List<VoidCallback> _signOutCallbacks = [];

  void addSignOutCallback(VoidCallback cb) {
    if (!_signOutCallbacks.contains(cb)) _signOutCallbacks.add(cb);
  }

  void removeSignOutCallback(VoidCallback cb) {
    _signOutCallbacks.remove(cb);
  }

  /// Invoked once a signed-in session has a user + gym (login or cold-start
  /// restore). main.dart opens the scoped offline store here. Sign-out /
  /// revocation reuse the sign-out callbacks above.
  void Function(String userId, String gymId)? onSessionReady;

  void _notifySessionReady() {
    final uid = _userId, gid = _profile?.gymId;
    if (uid == null || gid == null || gid.isEmpty || _isGuest) return;
    try {
      onSessionReady?.call(uid, gid);
    } catch (_) {/* offline support is best-effort */}
  }

  void _runSignOutCallbacks() {
    for (final cb in List<VoidCallback>.from(_signOutCallbacks)) {
      try { cb(); } catch (_) { /* one provider's failure shouldn't block others */ }
    }
  }

  AuthProvider(this._service) {
    WidgetsBinding.instance.addObserver(this);
    ApiService.onSessionRevoked = _onSessionRevoked;
    _init();
  }

  /// The server rejected our token (logged out elsewhere, password reset).
  /// ApiService has already cleared storage; drop local state so the router
  /// sends the member to /login instead of leaving them on empty screens.
  void _onSessionRevoked() {
    if (_userId == null) return;
    _runSignOutCallbacks();
    GymSuspension.instance.clear();
    _userId = null;
    _profile = null;
    _gym = null;
    _isGuest = false;
    notifyListeners();
  }

  String? get userId => _userId;
  Profile? get profile => _profile;
  Gym? get gym => _gym;
  bool get isLoading => _isLoading;
  String? get error => _error;
  LoadErrorKind? get profileError => _profileError;
  bool get isAuthenticated => _userId != null;
  bool get isGuest => _isGuest;
  bool get isPasswordRecovery => _isPasswordRecovery;
  String? get recoveryToken => _recoveryToken;

  Future<void> _init() async {
    // Flip isLoading synchronously so anything listening (e.g. AppBootstrap
    // waiting for auth) knows a session check is in flight. Without this,
    // fire-and-forget init would let _waitForAuth return immediately and
    // bootstrap would skip all preloads.
    _isLoading = true;
    try {
      final hasToken = await _service.hasSession();
      if (hasToken) {
        await _service.loadCachedUserId();
        _userId = _service.currentUserId;
        if (_userId != null) {
          await _loadProfileAndGym();
          return;
        }
      }
    } finally {
      if (_userId == null) {
        _isLoading = false;
        notifyListeners();
      }
    }
  }

  Future<void> _loadProfileAndGym() async {
    _isLoading = true;
    _error = null;
    notifyListeners();

    try {
      _profile = await _service.getMemberProfile();
      _profileError = null;

      // Register FCM token
      if (_userId != null) {
        final token = await NotificationService().getFcmToken();
        if (token != null) {
          final cachedToken = await _storage.read(key: _fcmTokenKey);
          if (token != cachedToken) {
            try {
              await _service.updateFcmToken(token);
            } catch (_) {
              // Best-effort — FCM token update is non-critical
            }
            await _storage.write(key: _fcmTokenKey, value: token);
          }
        }
      }

      _notifySessionReady();

      if (_profile?.gymId != null) {
        _gym = await _service.getGymInfo(_profile!.gymId!);
        // Cache gym branding for splash screen
        if (_gym?.logoUrl != null) {
          await _storage.write(key: _gymLogoKey, value: _gym!.logoUrl);
        }
        if (_gym?.name != null) {
          await _storage.write(key: _gymNameKey, value: _gym!.name);
        }
      }
    } on ApiException catch (e) {
      if (_profile == null) _profileError = classifyLoadError(e);
      if (e.statusCode == 401 && !await _service.hasSession()) {
        // Token revoked server-side and ApiService cleared it; drop local
        // state so the router sends us to /login. A 401 that didn't clear
        // the token (request went out without it) is treated as a normal
        // error — never a logout.
        _userId = null;
        _profile = null;
        _gym = null;
        _isGuest = false;
      } else {
        _error = friendlyError(e);
      }
    } catch (e) {
      if (_profile == null) _profileError = classifyLoadError(e);
      _error = friendlyError(e);
    } finally {
      _isLoading = false;
      notifyListeners();
    }
  }

  Future<void> continueAsGuest() async {
    assert(Env.gymId.isNotEmpty, 'GYM_ID must be set via --dart-define at build time');

    _isGuest = true;
    _isLoading = true;
    notifyListeners();
    try {
      _gym = await _service.getGymInfo(Env.gymId);
      AnalyticsService.instance.logGuestModeEntered();
    } catch (e) {
      _error = 'Failed to load gym: ${friendlyError(e)}';
    }
    _isLoading = false;
    notifyListeners();
  }

  void exitGuestMode() {
    _isGuest = false;
    _gym = null;
    notifyListeners();
  }

  Future<String?> signIn(String email, String password) async {
    _isLoading = true;
    _error = null;
    notifyListeners();

    try {
      final result = await _service.signIn(email, password);
      _userId = result.userId;
      if (_userId != null) {
        await _loadProfileAndGym();
        AnalyticsService.instance.logLogin();
        AnalyticsService.instance.setUserId(_userId);
      }
      return null;
    } on ApiException catch (e) {
      _error = e.message;
      _isLoading = false;
      notifyListeners();
      return e.message;
    } catch (e) {
      _error = friendlyError(e);
      _isLoading = false;
      notifyListeners();
      return friendlyError(e);
    }
  }

  Future<void> signOut() async {
    await _service.signOut();
    AnalyticsService.instance.logEvent('logout');
    AnalyticsService.instance.setUserId(null);
    _runSignOutCallbacks();
    GymSuspension.instance.clear();
    _userId = null;
    _profile = null;
    _gym = null;
    _error = null;
    _isGuest = false;
    _isPasswordRecovery = false;
    notifyListeners();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _profile?.gymId != null) {
      refreshGym();
      // Picks up a gym suspension (or its lifting) made while the app was
      // in the background, even if the next screen makes no API call.
      refreshProfileQuietly();
    }
  }

  /// Re-fetch the gym (branding, feature flags, app layout). Called on app
  /// resume and from Home/Explore pull-to-refresh.
  Future<void> refreshGym() async {
    final gymId = _currentGymId;
    if (gymId == null) return;
    final gym = await _service.getGymInfo(gymId);
    // getGymInfo returns null on any failure — keep the gym we have rather
    // than wiping branding + layout on an offline refresh. Also drop the
    // result if the session changed mid-flight (sign-out, exit guest mode,
    // account switch) so a stale gym can't be restored.
    if (gym == null || _currentGymId != gymId) return;
    _gym = gym;
    notifyListeners();
  }

  /// Gym for the current session: the member's gym, or the build's GYM_ID
  /// in guest mode.
  String? get _currentGymId {
    final id = _profile?.gymId ?? (_isGuest ? Env.gymId : null);
    return (id == null || id.isEmpty) ? null : id;
  }

  Future<void> refreshProfile() async {
    await _loadProfileAndGym();
  }

  /// Re-read just the profile from the server, without the loading flag or
  /// the gym/FCM work `_loadProfileAndGym` does. Used by pull-to-refresh so
  /// changes made elsewhere — e.g. an admin setting the member's photo from
  /// the dashboard — show up without restarting the app.
  Future<void> refreshProfileQuietly() async {
    if (_userId == null || _isGuest) return;
    try {
      final fresh = await _service.getMemberProfile();
      if (fresh != null) {
        _profile = fresh;
        notifyListeners();
      }
    } catch (_) {
      // Best-effort — keep showing the cached profile on failure.
    }
  }

  Future<String?> updateProfile(
      String fullName, String phone, DateTime? dateOfBirth) async {
    try {
      await _service.updateProfile(fullName, phone, dateOfBirth);
      _profile = _profile?.copyWith(
          fullName: fullName, phone: phone, dateOfBirth: dateOfBirth);
      notifyListeners();
      return null;
    } catch (e) {
      return friendlyError(e);
    }
  }

  Future<String?> uploadAvatar(String filePath) async {
    try {
      final url = await _service.uploadAvatar(filePath);
      _profile = _profile?.copyWith(avatarUrl: url);
      notifyListeners();
      return null;
    } catch (e) {
      return friendlyError(e);
    }
  }

  Future<String?> deleteAccount() async {
    try {
      await _service.deleteAccount();
      _runSignOutCallbacks();
      GymSuspension.instance.clear();
      _userId = null;
      _profile = null;
      _gym = null;
      _error = null;
      _isGuest = false;
      _isPasswordRecovery = false;
      notifyListeners();
      return null;
    } catch (e) {
      return friendlyError(e);
    }
  }

  Future<String?> changePassword(String newPassword) async {
    try {
      await _service.changePassword(newPassword);
      return null;
    } on ApiException catch (e) {
      return e.message;
    } catch (e) {
      return friendlyError(e);
    }
  }

  void startPasswordRecovery(String token) {
    _recoveryToken = token;
    _isPasswordRecovery = true;
    notifyListeners();
  }

  void clearPasswordRecovery() {
    _isPasswordRecovery = false;
    _recoveryToken = null;
    notifyListeners();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }
}
