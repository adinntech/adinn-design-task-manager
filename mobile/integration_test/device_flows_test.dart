// Full-flow tests that run on a real Android phone (`flutter test integration_test -d <device>`).
//
// They drive the real app code (the same widgets, gestures and animations as the shipped app) against a fake in-memory
// server, so no password is ever typed and no real data is touched. Frame timings are collected while each flow runs and
// printed at the end ("PERF" lines).
import 'dart:async';
import 'dart:ui';

import 'package:adinn_tasks/core/app_lock.dart';
import 'package:adinn_tasks/core/auth.dart';
import 'package:adinn_tasks/core/models.dart';
import 'package:adinn_tasks/core/push.dart';
import 'package:adinn_tasks/features/kanban/kanban_screen.dart' show swipeHintAnimates;
import 'package:adinn_tasks/main.dart';
import 'package:flutter/material.dart';
import 'package:flutter/scheduler.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

import '../test/helpers.dart';

String _iso(Duration fromNow) => DateTime.now().add(fromNow).toUtc().toIso8601String();

const _working = ['review_analysis', 'need_clarification', 'yet_to_start', 'in_progress', 'waiting_confirmation'];

Map<String, dynamic> _card(int id, String name, String status, {Map<String, dynamic>? extra}) => {
      'id': id,
      'task_id': 'DT-2026-0000$id',
      'task_name': name,
      'display_task_name': name,
      'vertical': 'roadshow',
      'party_type': 'client',
      'party_name': 'Acme $id',
      'priority': 'medium',
      'status': status,
      'due_at': _iso(const Duration(days: 10)),
      'total_creatives': 4,
      'assigner': 'Bela BD',
      'created_at': '2026-11-01T09:00:00+00:00',
      'completed_at': null,
      'rating': null,
      'now_with': null,
      'progress': null,
      'waiting_since': null,
      'continuation_label': null,
      'continuation_event_label': null,
      'previous_month_label': null,
      'tag': null,
      'forward_to': <String>[],
      'backward_to': <String>[],
      ...?extra,
    };

Map<String, dynamic> _board() => {
      'columns': [
        {'key': 'pending_bd_approval', 'label': 'Awaiting BD Approval', 'type': 'status'},
        {'key': 'bd_rejected', 'label': 'Rejected by BD', 'type': 'status'},
        {'key': 'assigned_tasks', 'label': 'New Assignments', 'type': 'status'},
        {'key': 'review_analysis', 'label': 'Requirement Review', 'type': 'status'},
        {'key': 'need_clarification', 'label': 'Clarification Needed', 'type': 'status'},
        {'key': 'yet_to_start', 'label': 'Ready to Start', 'type': 'status'},
        {'key': 'in_progress', 'label': 'In Progress', 'type': 'status'},
        {'key': 'waiting_confirmation', 'label': 'Waiting for BD Review', 'type': 'status'},
        {'key': 'rework', 'label': 'Rework', 'type': 'status'},
        {'key': 'prepare_printing_file', 'label': 'Prepare Printing File', 'type': 'status'},
        {'key': 'completed', 'label': 'Completed', 'type': 'status'},
        {'key': 'split_log', 'label': 'Split Tasks (Nov 2026)', 'type': 'split_log'},
        {'key': 'swap_tasks', 'label': 'Swapped Tasks', 'type': 'status'},
        {'key': 'self_declined', 'label': 'Self Declined', 'type': 'status'},
      ],
      'tasks': [
        _card(1, 'Awaiting card', 'pending_bd_approval'),
        _card(2, 'Fresh brief', 'assigned_tasks', extra: {
          'priority': 'urgent',
          'party_type': 'agency',
          'party_name': 'Zebra Agency',
          'due_at': _iso(const Duration(hours: -5)),
          'forward_to': _working,
          'tag': {'label': 'Decline · Pending', 'title': 'Decline · Pending', 'tone': 'pending'},
          'previous_month_label': 'Previous Month Task • Oct 2026',
        }),
        _card(3, 'Highway hoarding', 'in_progress', extra: {
          'priority': 'high',
          'due_at': _iso(const Duration(hours: 30)),
          'progress': {'completed': 1, 'remaining': 3, 'percentage': 25},
          'forward_to': ['waiting_confirmation'],
          'backward_to': ['assigned_tasks', 'review_analysis', 'need_clarification', 'yet_to_start'],
          'continuation_label': 'Continued to Dec 2026',
          'continuation_event_label': 'Completed 3 Dec',
        }),
        _card(4, 'Awaiting review', 'waiting_confirmation', extra: {
          'due_at': _iso(const Duration(hours: 3)),
          'progress': {'completed': 4, 'remaining': 0, 'percentage': 100},
          'waiting_since': _iso(const Duration(hours: -3, minutes: -20)),
          'backward_to': ['assigned_tasks'],
        }),
        _card(5, 'Festive creative', 'completed', extra: {
          'rating': 4.5,
          'completed_at': '2026-11-10T10:00:00+00:00',
          'due_at': _iso(const Duration(days: -3)),
        }),
        _card(6, 'Handed over', 'self_declined', extra: {'now_with': 'Meera'}),
        _card(7, 'Due today', 'yet_to_start', extra: {'due_at': DateTime.now().add(const Duration(minutes: 1)).toUtc().toIso8601String(), 'forward_to': ['in_progress']}),
      ],
      'split_log': [
        {
          'id': 20, 'request_id': 90, 'task_id': 'DT-2026-00020', 'name': 'Big job (split)', 'has_child': true,
          'status': {'key': 'approved', 'label': 'Split approved'}, 'split_from': 'DT-2026-00009', 'designer': 'Meera', 'creatives': 2,
          'requested_split': 2, 'approved_at': '2026-11-12T10:00:00+00:00', 'requested_at': '2026-11-11T10:00:00+00:00',
        },
        {
          'id': 21, 'request_id': 91, 'task_id': 'DT-2026-00021', 'name': 'Waiting split', 'has_child': false,
          'status': {'key': 'pending', 'label': 'Pending approval'}, 'split_from': 'DT-2026-00021', 'designer': null, 'creatives': 6,
          'requested_split': 3, 'approved_at': null, 'requested_at': '2026-11-13T10:00:00+00:00',
        },
        {
          'id': 22, 'request_id': 92, 'task_id': 'DT-2026-00022', 'name': 'Refused split', 'has_child': false,
          'status': {'key': 'rejected', 'label': 'Split rejected'}, 'split_from': 'DT-2026-00022', 'designer': null, 'creatives': 4,
          'requested_split': 1, 'approved_at': null, 'requested_at': '2026-11-09T10:00:00+00:00',
        },
        {
          'id': 23, 'request_id': 93, 'task_id': 'DT-2026-00023', 'name': 'Finished first', 'has_child': false,
          'status': {'key': 'completed_all', 'label': 'You completed all'}, 'split_from': 'DT-2026-00023', 'designer': null, 'creatives': 2,
          'requested_split': 1, 'approved_at': null, 'requested_at': '2026-11-08T10:00:00+00:00',
        },
      ],
      'stats': {'total': 7, 'active': 5, 'waiting': 1, 'completed': 1},
      'active_breakdown': [
        {'label': 'In Progress', 'count': 1},
        {'label': 'Rework', 'count': 0},
        {'label': 'New Assignments', 'count': 1},
      ],
      'period_label': 'Nov 2026',
      'bds': [
        {'id': 5, 'name': 'Bela BD'},
        {'id': 6, 'name': 'Chetan BD'},
      ],
    };


Map<String, dynamic> _detail(int id, String status) => {
      'task': taskJson(id: id, status: status, name: 'Highway hoarding'),
      'access': {'current': true, 'read_only': false, 'reason': null},
      'progress': {'completed': 1, 'total': 4, 'remaining': 3, 'percentage': 25},
      'next_status': 'waiting_confirmation',
      'history': [
        {'kind': 'status', 'from_status': null, 'to_status': 'assigned_tasks', 'note': 'Task Created', 'created_at': '2026-11-01T09:00:00+00:00'},
        {'kind': 'comment', 'note': 'Please use the new logo', 'by': 'Bela BD', 'role': 'bd', 'attachments': 0, 'created_at': '2026-11-01T10:00:00+00:00'},
        {'kind': 'status', 'from_status': 'assigned_tasks', 'to_status': 'in_progress', 'note': null, 'created_at': '2026-11-02T09:00:00+00:00'},
      ],
      'edit_history': [
        {'editor': 'Bela BD', 'created_at': '2026-11-03T10:00:00+00:00', 'changes': [{'field': 'Priority', 'old': 'medium', 'new': 'high'}]},
      ],
      'requests': [],
    };

Map<String, dynamic> _profile(String role) => {
      'profile': {
        'id': 1, 'name': 'Demo Person', 'username': 'demo.person', 'employee_code': '123', 'role': role, 'role_name': 'Senior designer',
        'email': 't@example.test', 'phone_number': '9874563214', 'last_login_at': '2026-11-07T09:25:00+00:00', 'web_push_enabled': true,
        'has_verticals': role == 'designer' || role == 'bd', 'has_skills': role == 'designer',
        'experienced_verticals': ['outdoor'], 'skills': ['Photoshop'],
      },
      'vertical_options': {'outdoor': 'Outdoor', 'roadshow': 'Road Show', 'signage': 'Signage'},
    };

/// Frame timings while a flow runs: how many frames, how long the slowest took, and how many missed 16 / 33 ms.
class _Perf {
  final _frames = <FrameTiming>[];
  void _on(List<FrameTiming> t) => _frames.addAll(t);

  void start() => SchedulerBinding.instance.addTimingsCallback(_on);

  void stop(String flow) {
    SchedulerBinding.instance.removeTimingsCallback(_on);
    if (_frames.isEmpty) {
      // ignore: avoid_print
      print('PERF $flow: no frames recorded');
      return;
    }
    final ms = [for (final f in _frames) f.totalSpan.inMicroseconds / 1000]..sort();
    final avg = ms.reduce((a, b) => a + b) / ms.length;
    final p95 = ms[(ms.length * 0.95).floor().clamp(0, ms.length - 1)];
    // ignore: avoid_print
    print('PERF $flow: frames=${ms.length} avg=${avg.toStringAsFixed(1)}ms p95=${p95.toStringAsFixed(1)}ms worst=${ms.last.toStringAsFixed(1)}ms >16ms=${ms.where((m) => m > 16.7).length} >33ms=${ms.where((m) => m > 33.4).length}');
    _frames.clear();
  }
}

class _MemLockStore implements AppLockStore {
  _MemLockStore([this.config]);
  LockConfig? config;
  @override
  Future<LockConfig?> read() async => config;
  @override
  Future<void> write(LockConfig c) async => config = c;
  @override
  Future<void> clear() async => config = null;
}

/// No Firebase and no permission pop-up on the phone while the flows run.
class _NoPush implements PushService {
  @override
  Future<bool> init() async => false;
  @override
  Future<bool> requestPermission() async => false;
  @override
  Future<String?> token() async => null;
  @override
  Stream<String> get tokenRefreshes => const Stream.empty();
  @override
  Stream<PushEvent> get opened => const Stream.empty();
  @override
  Future<PushEvent?> initialMessage() async => null;
  @override
  Stream<PushEvent> get foreground => const Stream.empty();
  @override
  Future<void> deleteToken() async {}
}

class _NoBiometrics implements BiometricService {
  @override
  Future<bool> isSupported() async => false;
  @override
  Future<bool> hasEnrolled() async => false;
  @override
  Future<bool> authenticate(String reason) async => false;
}

void main() {
  final binding = IntegrationTestWidgetsFlutterBinding.ensureInitialized();
  // The swipe-up hint on My Tasks flows forever by design; switched off here, as in the host tests, so pumpAndSettle can settle.
  swipeHintAnimates = false;
  final perf = _Perf();

  late FakeAdapter api;
  late List<Map<String, dynamic>> sent; // comments posted by the app

  Future<void> boot(WidgetTester tester, String role, {Map<String, Handler> routes = const {}, _MemLockStore? lock}) async {
    sent = [];
    final board = _board();
    api = FakeAdapter({
      'GET /me': (_) => (status: 200, body: {'user': {...userJson(role: role), 'is_request_approver': role == 'designer'}}),
      'POST /devices': (_) => (status: 200, body: {}),
      'GET /notifications': (_) => (status: 200, body: {
            'unread_count': 1,
            'data': [
              {'id': 'n1', 'read': false, 'created_at': '2026-11-10T10:00:00+00:00', 'data': {'title': 'New Task Assigned', 'message': 'DT-2026-00003 was assigned to you', 'task_id': 3}},
              {'id': 'n2', 'read': true, 'created_at': '2026-11-09T10:00:00+00:00', 'data': {'title': 'New Comment', 'message': 'Bela BD: please check', 'task_id': 3}},
            ],
          }),
      'GET /designer/tasks': (_) => (status: 200, body: board),
      'GET /bd/tasks': (_) => (status: 200, body: board),
      'GET /designer/tasks/3': (_) => (status: 200, body: _detail(3, 'in_progress')),
      'GET /bd/tasks/3': (_) => (status: 200, body: _detail(3, 'in_progress')),
      'GET /designer/tasks/3/comments': (_) => (status: 200, body: {'data': []}),
      'POST /designer/tasks/3/comments': (o) {
        sent.add(Map<String, dynamic>.from(o.data as Map));
        return (status: 200, body: {'comment': {'id': 1}});
      },
      'GET /designer/approvals': (_) => (status: 200, body: {
            'data': [
              {'id': 7, 'request_type': 'swap', 'overall_status': 'pending_designer_head', 'reason': 'Out of office', 'split_details': null, 'task': taskJson(), 'requester': {'id': 9, 'name': 'Dee Signer'}, 'target_designer': null},
            ],
            'designers': [{'id': 21, 'name': 'Priya'}],
          }),
      'GET /profile': (_) => (status: 200, body: _profile(role)),
      'PATCH /profile/notifications': (o) => (status: 200, body: {'web_push_enabled': (o.data as Map)['web_push_enabled']}),
      ...routes,
    });

    await tester.pumpWidget(ProviderScope(
      retry: (_, _) => null,
      overrides: [
        sessionStoreProvider.overrideWithValue(MemoryStore(token: 'tok', user: AppUser.fromJson({...userJson(role: role), 'is_request_approver': role == 'designer'}))),
        apiClientProvider.overrideWith((ref) => fakeClient(api, token: () => ref.read(authProvider).token)),
        appLockStoreProvider.overrideWithValue(lock ?? _MemLockStore()),
        biometricServiceProvider.overrideWithValue(_NoBiometrics()),
        pushServiceProvider.overrideWithValue(_NoPush()),
      ],
      child: const AdinnApp(),
    ));
    await tester.pumpAndSettle();
    // A brand-new install is offered the lock once: "Do it later".
    final later = find.byKey(const Key('lock-offer-later'));
    if (later.evaluate().isNotEmpty) {
      await tester.tap(later);
      await tester.pumpAndSettle();
    }
  }

  /// Waits (up to 6 s) for something that arrives after a short async step; a fast phone is not a slow computer.
  Future<void> until(WidgetTester tester, Finder f) async {
    for (var i = 0; i < 60 && f.evaluate().isEmpty; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  /// Types into a field by setting its controller and calling its onChanged, exactly what a keystroke does. (On a real phone with
  /// a real keyboard attached, the harness's simulated `enterText` does not always reach the field.)
  Future<void> typeInto(WidgetTester tester, Finder field, String text) async {
    final tf = tester.widget<TextField>(field);
    tf.controller?.text = text; // some fields (the alerts search) have no controller, only onChanged
    tf.onChanged?.call(text);
    await tester.pump();
  }

  Future<void> tab(WidgetTester tester, String label) async {
    await tester.tap(find.text(label).last); // the bottom bar is last in the tree
    await tester.pumpAndSettle();
  }

  testWidgets('DESIGNER: dashboard → My Tasks cards → stage → ticket → history → chat → alerts → approvals → profile', timeout: const Timeout(Duration(minutes: 4)), (tester) async {
    await boot(tester, 'designer');
    perf.start();

    expect(find.text('Designer Dashboard'), findsWidgets);

    // My Tasks: the man holds the cards; swipe one away, then bring the stages up and tap a tile (one tap opens it).
    await tab(tester, 'My Tasks');
    expect(find.byKey(const Key('held-card-all')), findsOneWidget);
    await tester.fling(find.byKey(const Key('card-pager')), const Offset(-400, 0), 1500);
    await tester.pumpAndSettle();
    await tester.fling(find.byKey(const Key('card-pager')), const Offset(0, -160), 900);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('tile-in_progress')));
    await tester.pumpAndSettle();
    expect(tester.widget<Text>(find.byKey(const Key('stage-title'))).data, 'In Progress');

    // A ticket → its task page.
    await tester.tap(find.text('Highway hoarding'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Progress —'), findsOneWidget);
    expect(find.text('Overview'), findsOneWidget);

    // History: newest first, switch to Edit History and back.
    await tester.tap(find.text('History'));
    await tester.pumpAndSettle();
    expect(find.text('Current step'), findsOneWidget);
    await tester.tap(find.byKey(const Key('history-edits')));
    await tester.pumpAndSettle();
    expect(find.text('Priority'), findsOneWidget);
    await tester.tap(find.byKey(const Key('history-pipeline')));
    await tester.pumpAndSettle();

    // Chat: send a message.
    await tester.tap(find.byKey(const Key('open-chat')));
    await tester.pumpAndSettle();
    await typeInto(tester, find.byKey(const Key('chat-input')), 'Hello from the phone');
    await until(tester, find.byKey(const Key('chat-send')));
    await tester.tap(find.byKey(const Key('chat-send')));
    await tester.pumpAndSettle();
    expect(sent.single['comment'], 'Hello from the phone');
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();

    // Alerts: tabs and search.
    await tab(tester, 'Alerts');
    expect(find.text('New Task Assigned'), findsOneWidget);
    await tester.tap(find.byKey(const Key('alerts-tab-unread')));
    await tester.pumpAndSettle();
    expect(find.text('New Comment'), findsNothing);
    await tester.tap(find.byKey(const Key('alerts-tab-all')));
    await tester.pumpAndSettle();
    await typeInto(tester, find.byKey(const Key('alerts-search')), 'comment');
    await tester.pumpAndSettle();
    expect(find.text('New Task Assigned'), findsNothing);

    // Approvals (this designer has the right).
    await tab(tester, 'Approvals');
    expect(find.text('by Dee Signer'), findsOneWidget);
    expect(find.byKey(const Key('approve-7')), findsOneWidget);

    // Profile: details loaded, push bell turns off and is saved.
    await tab(tester, 'Profile');
    expect(tester.widget<TextField>(find.byKey(const Key('profile-name'))).controller!.text, 'Demo Person');
    await tester.tap(find.byKey(const Key('push-toggle')));
    await tester.pumpAndSettle();
    expect((api.requests.lastWhere((r) => r.path == '/profile/notifications').data as Map)['web_push_enabled'], false);

    perf.stop('designer-flow');
  });

  testWidgets('BD: dashboard sections, pinned headings, Assigned Tasks tab', timeout: const Timeout(Duration(minutes: 4)), (tester) async {
    final bd = {
      ...emptyBdDashboardJson(),
      'rework': [for (var i = 1; i <= 7; i++) {'id': i, 'task_id': 'MOCK-$i', 'name': 'Rework task $i', 'status': 'rework', 'designer': 'Aarav', 'rework_number': 1, 'rework_assigned_at': '2026-11-05T10:00:00+00:00', 'rework_creatives': 2, 'rework_spent': '1d'}],
      'ratings': [for (var i = 1; i <= 4; i++) {'task_db_id': 40 + i, 'task_id': 'RATE-$i', 'task_name': 'Rated $i', 'designer': 'sk_designer', 'reviewer': 'Demo BD', 'rating': 4.0, 'comment': 'Comment $i', 'reviewed_at': '2026-11-06T10:00:00+00:00'}],
      'completions': [for (var i = 1; i <= 7; i++) {'id': 20 + i, 'task_id': 'DONE-$i', 'name': 'Finished $i', 'designer': 'thilak', 'completed_at': '2026-11-06T10:00:00+00:00', 'duration': '2d', 'rating': 4.5, 'rework_count': 0}],
    };
    await boot(tester, 'bd', routes: {'GET /bd/dashboard': (_) => (status: 200, body: bd)});
    perf.start();

    expect(find.text('BD Dashboard'), findsWidgets);
    expect(find.text('Assigned Tasks'), findsWidgets); // the tab's new name

    final list = find.byType(Scrollable).first;
    await tester.scrollUntilVisible(find.byKey(const Key('rework-more')), 300, scrollable: list);
    await tester.ensureVisible(find.byKey(const Key('rework-more')));
    await tester.pumpAndSettle();
    expect(find.text('MOCK-6'), findsNothing); // five rows, the rest behind "View 2 more"
    await tester.tap(find.byKey(const Key('rework-more')));
    await tester.pumpAndSettle();

    await tester.scrollUntilVisible(find.byKey(const Key('ratings-view-all')), 300, scrollable: list);
    await tester.ensureVisible(find.byKey(const Key('ratings-view-all')));
    await tester.pumpAndSettle();
    await tester.drag(find.byKey(const Key('ratings-pager')), const Offset(-500, 0));
    await tester.pumpAndSettle();
    expect(find.text('RATE-2'), findsOneWidget);
    await tester.tap(find.byKey(const Key('ratings-view-all')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('ratings-all')), findsOneWidget);
    Navigator.of(tester.element(find.byKey(const Key('ratings-all')))).pop(); // it is a sheet, not a page
    await tester.pumpAndSettle();

    await tab(tester, 'Assigned Tasks');
    expect(find.text('Assigned Tasks'), findsWidgets);
    expect(find.byKey(const Key('held-card-all')), findsOneWidget);

    perf.stop('bd-flow');
  });

  testWidgets('MPIN LOCK: opens locked, wrong MPIN shakes and counts down, right MPIN opens the app', timeout: const Timeout(Duration(minutes: 3)), (tester) async {
    final store = _MemLockStore(LockConfig(salt: 's', hash: LockConfig.hashPin('2468', 's'), biometric: false, failed: 0));
    await boot(tester, 'designer', lock: store);
    perf.start();

    expect(find.text('Enter your MPIN'), findsOneWidget);
    await typeInto(tester, find.byKey(const Key('pin-input')), '1111');
    await until(tester, find.textContaining('Wrong MPIN'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Wrong MPIN'), findsOneWidget);

    await typeInto(tester, find.byKey(const Key('pin-input')), '2468');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(find.text('Enter your MPIN'), findsNothing);
    expect(find.text('Designer Dashboard'), findsWidgets);

    perf.stop('lock-flow');
  });

  tearDownAll(() => binding.reportData = <String, dynamic>{'done': true});
}
