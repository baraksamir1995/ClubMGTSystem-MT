import 'package:clby/features/gym_access/gym_suspension.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final s = GymSuspension.instance;
  setUp(s.clear);

  test('/me with a suspended gym marks suspended; active clears it', () {
    s.applyMe({'id': 'u1', 'gym_access': {'status': 'suspended', 'members_export_enabled': true}});
    expect(s.isSuspended, isTrue);
    s.applyMe({'id': 'u1', 'gym_access': {'status': 'active', 'members_export_enabled': true}});
    expect(s.isSuspended, isFalse);
  });

  test('/me without gym_access (older API) leaves state unchanged', () {
    s.markSuspended();
    s.applyMe({'id': 'u1'});
    expect(s.isSuspended, isTrue);
    s.applyMe(null);
    expect(s.isSuspended, isTrue);
  });

  test('notifies only on change', () {
    var calls = 0;
    void l() => calls++;
    s.addListener(l);
    s.markSuspended();
    s.markSuspended();
    s.clear();
    s.clear();
    s.removeListener(l);
    expect(calls, 2);
  });
}
