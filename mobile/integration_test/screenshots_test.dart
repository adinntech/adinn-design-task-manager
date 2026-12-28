// Takes the app screenshots used in the release notes (flutter drive, see test_driver/screenshots_driver.dart).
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
import 'package:adinn_tasks/features/tasks/task_actions.dart' show RatingSheet;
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
        'id': 1, 'name': role == 'bd' ? 'Bela BD' : 'Meera Nair', 'username': role == 'bd' ? 'bela.bd' : 'meera.nair', 'employee_code': '1042', 'role': role, 'role_name': role == 'bd' ? 'Business development' : 'Senior designer',
        'email': role == 'bd' ? 'bela@adinn.com' : 'meera@adinn.com', 'phone_number': '9874563214', 'last_login_at': '2026-11-07T09:25:00+00:00', 'web_push_enabled': true,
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
      'GET /me': (_) => (status: 200, body: {'user': {...{...userJson(role: role), 'name': role == 'bd' ? 'Bela BD' : 'Meera Nair', 'email': role == 'bd' ? 'bela@adinn.com' : 'meera@adinn.com'}, 'is_request_approver': role == 'designer'}}),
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
      'GET /designer/tasks/3': (_) => (status: 200, body: _detail(3, 'in_progress')..['task'] = {...taskJson(id: 3, status: 'in_progress', name: 'Highway hoarding'), 'due_at': '2026-11-20T12:00:00+00:00', 'task_nature': 'new_creative_design', 'party_name': 'Acme Industries'}),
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
        sessionStoreProvider.overrideWithValue(MemoryStore(token: 'tok', user: AppUser.fromJson({...{...userJson(role: role), 'name': role == 'bd' ? 'Bela BD' : 'Meera Nair', 'email': role == 'bd' ? 'bela@adinn.com' : 'meera@adinn.com'}, 'is_request_approver': role == 'designer'}))),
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


  setUp(() async => binding.convertFlutterSurfaceToImage());

  /// For screens that animate forever (the welcome tour, the lock screen): let it run a moment instead of waiting for it to settle.
  Future<void> shotLive(WidgetTester tester, String name) async {
    await tester.pump(const Duration(seconds: 2));
    await binding.takeScreenshot(name);
  }

  Future<void> shot(WidgetTester tester, String name) async {
    await tester.pumpAndSettle();
    await binding.takeScreenshot(name);
  }

  Map<String, dynamic> row(int id, String name, String status, {String priority = 'medium', bool overdue = false, Map<String, dynamic>? extra}) => {
        'id': id, 'task_id': 'DT-2026-0000$id', 'project_number': 'ZP-$id', 'name': name, 'party': 'Acme $id', 'vertical': 'outdoor',
        'task_nature': 'new_creative_design', 'assigned_by': 'Bela BD', 'status': status, 'priority': priority,
        'assigned_at': '2026-11-01T09:00:00+00:00', 'due_at': '2026-11-20T12:00:00+00:00', 'total_creatives': 4, 'done': 1, 'remaining': 3,
        'percentage': 25, 'rework_count': 0, 'rework_creatives': 0, 'completed_at': null, 'overdue': overdue,
        'completion': {'status': overdue ? 'overdue' : 'in_progress', 'days': overdue ? 3 : 0}, 'rating': null, ...?extra,
      };

  Map<String, dynamic> designerDash() {
    final base = emptyDashboardJson(
      recent: [
        row(1, 'Highway hoarding', 'in_progress', priority: 'high'),
        row(2, 'Mall standee', 'assigned_tasks', overdue: true),
        row(3, 'Festive creative', 'completed', priority: 'low', extra: {'percentage': 100, 'done': 4, 'remaining': 0, 'rating': 4.5, 'completed_at': '2026-11-10T10:00:00+00:00', 'completion': {'status': 'on_time', 'days': 0}}),
      ],
      stats: {'total': 12, 'assigned': 3, 'in_progress': 4, 'completed': 5, 'waiting_bd_review': 1, 'rework': 1},
    );
    return {
      ...base,
      'user': {'name': 'Meera Nair', 'last_login_at': '2026-11-12T08:30:00+00:00'},
      'completion_rate': 62,
      'overall_rating': {'average': 4.6, 'rated': 5, 'total': 12},
      'overall_rework': {'cycles': 2, 'creatives': 3},
      'trend': {
        ...(base['trend'] as Map<String, dynamic>),
        'cards': [
          {'label': 'Assigned Tasks', 'value': 9, 'color': '#2970ff'},
          {'label': 'In Progress', 'value': 4, 'color': '#7c3aed'},
          {'label': 'Completed', 'value': 7, 'color': '#027a48'},
          {'label': 'Overdue & Completed', 'value': 1, 'color': '#f79009'},
          {'label': 'Declined', 'value': 1, 'color': '#c01048'},
        ],
        'line': [
          {'label': 'Jun 26', 'assigned': 2, 'in_progress': 0, 'completed': 1, 'overdue_completed': 0, 'declined': 0},
          {'label': 'Jul 26', 'assigned': 4, 'in_progress': 1, 'completed': 3, 'overdue_completed': 0, 'declined': 0},
          {'label': 'Aug 26', 'assigned': 5, 'in_progress': 1, 'completed': 4, 'overdue_completed': 1, 'declined': 1},
          {'label': 'Sep 26', 'assigned': 3, 'in_progress': 0, 'completed': 3, 'overdue_completed': 0, 'declined': 0},
          {'label': 'Oct 26', 'assigned': 6, 'in_progress': 2, 'completed': 5, 'overdue_completed': 1, 'declined': 0},
          {'label': 'Nov 26', 'assigned': 9, 'in_progress': 4, 'completed': 7, 'overdue_completed': 1, 'declined': 0},
        ],
      },
    };
  }

  testWidgets('SCREENSHOTS: sign-in', timeout: const Timeout(Duration(minutes: 3)), (tester) async {
    // Sign-in (no saved session).
    api = FakeAdapter({'GET /app-update': (_) => (status: 200, body: {'min_build': 0, 'latest_build': 0})});
    await tester.pumpWidget(ProviderScope(
      retry: (_, _) => null,
      overrides: [
        sessionStoreProvider.overrideWithValue(MemoryStore()),
        apiClientProvider.overrideWith((ref) => fakeClient(api, token: () => ref.read(authProvider).token)),
        appLockStoreProvider.overrideWithValue(_MemLockStore()),
        biometricServiceProvider.overrideWithValue(_NoBiometrics()),
        pushServiceProvider.overrideWithValue(_NoPush()),
      ],
      child: const AdinnApp(),
    ));
    await tester.pump(const Duration(milliseconds: 4200));
    await binding.takeScreenshot('00-splash');
    await tester.pump(const Duration(milliseconds: 6800));
    final skip = find.text('Skip');
    if (skip.evaluate().isNotEmpty) {
      await tester.tap(skip);
      await tester.pump(const Duration(seconds: 2));
    }
    await shotLive(tester, '01-sign-in');
  });

  testWidgets('SCREENSHOTS: lock screen', timeout: const Timeout(Duration(minutes: 3)), (tester) async {
    final store = _MemLockStore(LockConfig(salt: 's', hash: LockConfig.hashPin('2468', 's'), biometric: false, failed: 0));
    await boot(tester, 'designer', lock: store);
    await shotLive(tester, '02-mpin-lock');
  });

  testWidgets('SCREENSHOTS: designer', timeout: const Timeout(Duration(minutes: 6)), (tester) async {
    await boot(tester, 'designer', routes: {'GET /designer/dashboard': (_) => (status: 200, body: designerDash())});
    await shot(tester, '10-designer-dashboard');

    await tab(tester, 'My Tasks');
    await shot(tester, '11-designer-my-tasks');
    await tester.fling(find.byKey(const Key('card-pager')), const Offset(0, -160), 900);
    await tester.pumpAndSettle();
    await shot(tester, '12-designer-stages');
    await tester.tap(find.byKey(const Key('tile-in_progress')));
    await tester.pumpAndSettle();
    await shot(tester, '13-designer-stage-tickets');
    await tester.tap(find.text('Highway hoarding'));
    await tester.pumpAndSettle();
    await shot(tester, '14-task-detail');
    await tester.tap(find.text('History'));
    await tester.pumpAndSettle();
    await shot(tester, '15-task-history');
    await tester.tap(find.byKey(const Key('open-chat')));
    await tester.pumpAndSettle();
    await shot(tester, '16-task-chat');
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();

    await tab(tester, 'Alerts');
    await shot(tester, '17-alerts');
    await tab(tester, 'Approvals');
    await shot(tester, '18-approvals');
    await tab(tester, 'Profile');
    await shot(tester, '19-profile');
  });

  testWidgets('SCREENSHOTS: BD', timeout: const Timeout(Duration(minutes: 6)), (tester) async {
    final bd = {
      ...emptyBdDashboardJson(),
      'user': {'name': 'Bela BD', 'last_login_at': '2026-11-12T08:30:00+00:00'},
      'stats': {'total_tasks': 18, 'pending': 3, 'ready_to_start': 2, 'in_progress': 6, 'waiting': 2, 'completed': 7, 'pending_bd_approval': 1, 'clarification_needed': 1, 'rework_tasks': 1, 'prepare_printing_file': 1, 'overdue': 1, 'declined': 1, 'split': 1, 'swapped': 0, 'designers_assigned': 5},
      'rework': [for (var i = 1; i <= 3; i++) {'id': i, 'task_id': 'DT-2026-0001$i', 'name': 'Rework task $i', 'status': 'rework', 'designer': 'Aarav', 'rework_number': 1, 'rework_assigned_at': '2026-11-05T10:00:00+00:00', 'rework_creatives': 2, 'rework_spent': '1d'}],
      'ratings': [for (var i = 1; i <= 3; i++) {'task_db_id': 40 + i, 'task_id': 'DT-2026-0002$i', 'task_name': 'Festive creative $i', 'designer': 'Meera', 'reviewer': 'Bela BD', 'rating': 4.5, 'comment': 'Great work, on time.', 'reviewed_at': '2026-11-06T10:00:00+00:00'}],
      'completions': [for (var i = 1; i <= 4; i++) {'id': 20 + i, 'task_id': 'DT-2026-0003$i', 'name': 'Highway hoarding $i', 'designer': 'Thilak', 'completed_at': '2026-11-06T10:00:00+00:00', 'duration': '2d', 'rating': 4.5, 'rework_count': 0}],
    };
    await boot(tester, 'bd', routes: {'GET /bd/dashboard': (_) => (status: 200, body: bd)});
    await shot(tester, '20-bd-dashboard');
    final list = find.byType(Scrollable).first;
    await tester.drag(list, const Offset(0, -700));
    await tester.pumpAndSettle();
    await shot(tester, '21-bd-dashboard-sections');

    await tab(tester, 'Assigned Tasks');
    await shot(tester, '22-bd-assigned-tasks');

    // The "Rate the designer" sheet, as opened by Complete & rate.
    final ctx = tester.element(find.byType(Scaffold).first);
    showModalBottomSheet<void>(context: ctx, isScrollControlled: true, builder: (_) => const RatingSheet());
    await tester.pumpAndSettle();
    await shot(tester, '23-bd-rate-designer');
  });

  testWidgets('SCREENSHOTS: update required', timeout: const Timeout(Duration(minutes: 3)), (tester) async {
    await boot(tester, 'designer', routes: {
      'GET /app-update': (_) => (status: 200, body: {'min_build': 999, 'latest_build': 999, 'latest_version': '1.0.7', 'url': 'https://example.test/a.apk', 'notes': 'The sign-in screen no longer shows the server address button'}),
    });
    await shot(tester, '30-update-required');
  });

}
