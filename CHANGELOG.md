# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.13.0-beta.3] - 2026-12-12

### Added

- Public GitHub Actions workflow validating the plugin on Moodle 5.3
  (phplint, codechecker, validate, savepoints, mustache, grunt, JS tests and
  PHPUnit).

### Changed

- Declare the opaque `run_key` in the privacy metadata sent to EthicLens.
- Document the `run_key` restore semantics in the restore and execution code.

### Fixed

- Refuse dashboard redirects whose scheme, host or port differ from the
  configured frontend URL.

## [0.13.0-beta.2] - 2026-12-11

First public release.

### Added

- Live human supervision for Moodle quizzes: students join from the browser
  and a supervisor follows each session in real time.
- Webcam and screen sharing, plus a phone paired via QR code as a second camera
  for 360-degree views and room tours.
- Supervisor dashboard with class and focus views for up to 30 students per
  supervisor.
- Chat and audio between the supervisor and students.
- Deterministic proctoring signals (for example tab switches and
  disconnections) with evidence clips captured only when needed.
- Moodle-native quiz access rule integration with real-time audio and video.
- Automatic site registration and organisation linking, with 50 free proctoring
  credits per month during prelaunch.
- Privacy by design: just-in-time name handling, an anonymous mode, no biometric
  identification or emotion inference, and evidence retained for up to 7 days.
- Privacy API metadata provider declaring the external EthicLens service.

[Unreleased]: https://github.com/EthicLensLabs/moodle-quizaccess_ethiclens/compare/v0.13.0-beta.2...HEAD
[0.13.0-beta.2]: https://github.com/EthicLensLabs/moodle-quizaccess_ethiclens/releases/tag/v0.13.0-beta.2
