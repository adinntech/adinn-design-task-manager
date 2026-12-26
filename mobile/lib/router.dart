import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'core/auth.dart';
import 'features/auth/forgot_password_screen.dart';
import 'features/auth/login_screen.dart';
import 'features/create/create_task_screen.dart';
import 'features/home/home_shell.dart';
import 'features/operations/submission_detail_screen.dart';
import 'features/splash/splash_screen.dart' show AdinnWordmark;
import 'features/tasks/task_detail_screen.dart';

/// Redirects purely from auth state: unknown → splash, signed out → login, signed in → app.
final routerProvider = Provider<GoRouter>((ref) {
  final refresh = ValueNotifier<int>(0);
  ref.listen(authProvider.select((s) => s.status), (_, _) => refresh.value++);
  ref.onDispose(refresh.dispose);

  return GoRouter(
    refreshListenable: refresh,
    redirect: (context, state) {
      final status = ref.read(authProvider).status;
      final here = state.matchedLocation;

      if (status == AuthStatus.unknown) return here == '/splash' ? null : '/splash';
      if (status == AuthStatus.signedOut) return (here == '/login' || here == '/forgot-password') ? null : '/login';
      return (here == '/login' || here == '/forgot-password' || here == '/splash') ? '/' : null;
    },
    routes: [
      GoRoute(
        path: '/splash',
        // Shown while the saved session is checked: the finished logo with a small spinner, never a blank screen.
        builder: (_, _) => Scaffold(
          backgroundColor: Colors.white,
          body: Center(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              FractionallySizedBox(widthFactor: 0.6, child: AdinnWordmark(t: 99, tagline: 'DESIGNER TASK TOOL')),
              SizedBox(height: 28),
              SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: Color(0xFFE30613))),
            ]),
          ),
        ),
      ),
      GoRoute(path: '/login', builder: (_, _) => const LoginScreen()),
      GoRoute(path: '/forgot-password', builder: (_, _) => const ForgotPasswordScreen()),
      GoRoute(path: '/', builder: (_, _) => const HomeShell()),
      GoRoute(path: '/create', builder: (_, _) => const CreateTaskScreen()),
      GoRoute(
        path: '/task/:id',
        builder: (_, state) => TaskDetailScreen(taskId: int.parse(state.pathParameters['id']!)),
      ),
      GoRoute(
        path: '/operations/submission/:id',
        builder: (_, state) => SubmissionDetailScreen(printJobId: state.pathParameters['id']!),
      ),
    ],
  );
});
