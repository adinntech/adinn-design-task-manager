import 'package:adinn_tasks/core/auth.dart';
import 'package:adinn_tasks/core/models.dart';
import 'package:adinn_tasks/features/home/navigation.dart';
import 'package:adinn_tasks/features/operations/incoming_submissions_screen.dart';
import 'package:adinn_tasks/features/operations/submissions_data.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

import 'helpers.dart';

Map<String, dynamic> _row(int id, {String status = 'received', String label = 'New', String tone = 'blue'}) => {
      'id': id,
      'print_job_id': 'DP-2026-010$id',
      'zoho_project_number': '2206784$id',
      'task_name': 'Mall Front Signage $id',
      'client': 'Client $id',
      'vertical': 'signage',
      'vertical_label': 'Signage',
      'designer': {'id': 9, 'name': 'Designer A'},
      'print_type': 'uv',
      'print_type_label': 'UV PRINTING',
      'material': 'Backlit Star Flex',
      'sq_ft': 120,
      'material_and_area': 'Backlit Star Flex / 120 Sq. Ft.',
      'requested_delivery_at': '2026-12-16T14:00:00+05:30',
      'requested_delivery_label': '16-Dec-2026 2:00 PM',
      'status': status,
      'status_label': label,
      'status_tone': tone,
    };

Future<FakeAdapter> _pump(WidgetTester tester, Map<String, Handler> routes) async {
  final api = FakeAdapter(routes);
  await tester.pumpWidget(ProviderScope(
    retry: (_, _) => null, // as in main.dart: no automatic retries
    overrides: [
      sessionStoreProvider.overrideWithValue(MemoryStore(token: 'tok', user: AppUser.fromJson(userJson(role: 'operations')))),
      apiClientProvider.overrideWith((ref) => fakeClient(api, token: () => 'tok')),
    ],
    child: const MaterialApp(home: IncomingSubmissionsScreen()),
  ));
  await tester.pumpAndSettle();
  return api;
}

void main() {
  test('operations users get the Submissions tab first', () {
    expect(tabsFor('operations'), [HomeTab.submissions, HomeTab.alerts, HomeTab.profile]);
    expect(tabsFor('bd'), isNot(contains(HomeTab.submissions)));
    expect(AppUser.fromJson(userJson(role: 'operations')).roleLabel, 'Operation');
  });

  test('filters become query parameters; empty values are left out', () {
    const f = OpsFilters(status: 'received', vertical: 'signage', zoho: ' 2206 ', dateFrom: '2026-12-01', search: '  ');
    expect(f.toQuery(), {'status': 'received', 'vertical': 'signage', 'zoho': '2206', 'date_from': '2026-12-01'});
    expect(f.activeCount, 4);
    expect(const OpsFilters().isEmpty, isTrue);
    expect(f == f.copyWith(), isTrue);
  });

  testWidgets('lists submissions as cards with the total count', (tester) async {
    final api = await _pump(tester, {
      'GET /operations/submissions': (_) => (status: 200, body: {
            'data': [_row(1), _row(2, status: 'under_review', label: 'Under Review', tone: 'orange')],
            'meta': {'total': 2, 'current_page': 1, 'last_page': 1, 'per_page': 10, 'from': 1, 'to': 2},
          }),
    });

    expect(find.text('DP-2026-0101'), findsOneWidget);
    expect(find.text('DP-2026-0102'), findsOneWidget);
    expect(find.text('Under Review'), findsOneWidget);
    expect(find.text('UV PRINTING'), findsWidgets);
    expect(find.text('Backlit Star Flex / 120 Sq. Ft.'), findsWidgets);
    expect(find.textContaining('submissions', findRichText: true), findsWidgets);
    expect(find.text('View'), findsNWidgets(2));
    expect(find.textContaining('Flex Ready'), findsNothing);
    expect(api.requests.first.queryParameters['per_page'], 10);
  });

  testWidgets('search is sent to the API after typing stops', (tester) async {
    final api = await _pump(tester, {
      'GET /operations/submissions': (o) => (status: 200, body: {
            'data': o.queryParameters['search'] == 'DP-2026-0102' ? [_row(2)] : [_row(1), _row(2)],
            'meta': {'total': o.queryParameters['search'] == 'DP-2026-0102' ? 1 : 2, 'current_page': 1, 'last_page': 1},
          }),
    });

    await tester.enterText(find.byKey(const Key('ops-search')), 'DP-2026-0102');
    await tester.pump(const Duration(milliseconds: 450));
    await tester.pumpAndSettle();

    expect(api.requests.last.queryParameters['search'], 'DP-2026-0102');
    expect(find.text('DP-2026-0101'), findsNothing);
    expect(find.byKey(const Key('ops-clear')), findsOneWidget);

    await tester.tap(find.byKey(const Key('ops-clear')));
    await tester.pumpAndSettle();
    expect(api.requests.last.queryParameters.containsKey('search'), isFalse);
    expect(find.text('DP-2026-0101'), findsOneWidget);
  });

  testWidgets('shows the empty state', (tester) async {
    await _pump(tester, {
      'GET /operations/submissions': (_) => (status: 200, body: {'data': [], 'meta': {'total': 0, 'current_page': 1, 'last_page': 1}}),
    });

    expect(find.text('No incoming submissions yet'), findsOneWidget);
  });

  testWidgets('shows an error with retry', (tester) async {
    var fail = true;
    await _pump(tester, {
      'GET /operations/submissions': (_) => fail
          ? (status: 500, body: {'message': 'Server error'})
          : (status: 200, body: {'data': [_row(1)], 'meta': {'total': 1, 'current_page': 1, 'last_page': 1}}),
    });

    expect(find.text('Could not load submissions'), findsOneWidget);
    fail = false;
    await tester.tap(find.text('Retry'));
    await tester.pumpAndSettle();
    expect(find.text('DP-2026-0101'), findsOneWidget);
  });

  testWidgets('filter sheet lists only the options from the server and applies them', (tester) async {
    final api = await _pump(tester, {
      'GET /operations/submissions': (_) => (status: 200, body: {'data': [_row(1)], 'meta': {'total': 1, 'current_page': 1, 'last_page': 1}}),
      'GET /operations/submissions/filters': (_) => (status: 200, body: {
            'statuses': [{'key': 'received', 'label': 'New'}, {'key': 'approved', 'label': 'Approved'}],
            'verticals': [{'key': 'signage', 'label': 'Signage'}],
            'print_types': [{'key': 'uv', 'label': 'UV PRINTING'}, {'key': 'other', 'label': 'OTHER'}],
            'designers': [{'id': 9, 'name': 'Designer A'}],
          }),
    });

    await tester.tap(find.byKey(const Key('ops-filters')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('All Verticals'));
    await tester.pumpAndSettle();
    expect(find.text('Outdoor'), findsNothing, reason: 'Only the user\'s own verticals are offered.');
    await tester.tap(find.widgetWithText(ListTile, 'Signage'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('ops-sheet-apply')));
    await tester.pumpAndSettle();

    expect(api.requests.last.queryParameters['vertical'], 'signage');
    expect(find.text('Filters (1)'), findsOneWidget);
  });
}
