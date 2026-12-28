import 'package:integration_test/integration_test_driver.dart';

/// Host side of `flutter drive` (used to run the on-device flows in profile or release mode).
Future<void> main() => integrationDriver();
