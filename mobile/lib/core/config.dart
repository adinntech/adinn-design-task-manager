/// Build-time configuration. Override with:
///   flutter run --dart-define=API_BASE_URL=https://example.com/design-workflow/api/v1
///
/// Without an override the app is a development build: it talks to the computer running
/// `php artisan serve --host=0.0.0.0 --port=8000`, at whichever of [devServers] answers.
class AppConfig {
  static const apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: _devServer,
  );

  /// The Android emulator's alias for the computer running `php artisan serve`.
  //static const _devServer = 'http://10.0.2.2:8000/api/v1';
  static const _devServer = 'http://192.168.1.55:8000/api/v1';

  /// The development computer's address on each network it is used on (office Wi-Fi, phone hotspot).
  /// At startup a development build uses the first one that answers (see ServerUrlController.load).
  static const devServers = [
    _devServer,
    'http://10.14.247.218:8000/api/v1',
  ];

  /// The "Server address" button on the sign-in screen is for developers. A release build made for the live server
  /// (the pipeline passes API_BASE_URL) does not show it, so people cannot point the app somewhere else by mistake.
  static const showServerSettings = apiBaseUrl == _devServer;
}
