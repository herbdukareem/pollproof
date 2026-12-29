/// This build's version, sent to the server on every request as X-App-Version so it can tell 2.0
/// from older builds. Keep it in step with `version:` in pubspec.yaml.
const appVersion = '2.0.0';

/// The CI build number (`--dart-define=BUILD_NUMBER=...`), compared with the newest published
/// build to offer an update. 0 for a local build.
const appBuild = int.fromEnvironment('BUILD_NUMBER');
