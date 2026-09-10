# Changelog

## [13.0.1] - 2026-09-10

Hosts no longer need a local copy of the notification migrations. Filenames stay `2024_01_01_*`.

### Changed

- `LaravelNotificationServiceProvider` always calls `loadMigrationsFrom()` so hosts (and tenant DBs) migrate without publishing. `vendor:publish --tag=karnoweb-notification-migrations` copies the directory with the original filenames.

## [13.0.0] - 2026-07-08

### Added

- Laravel 13 support (dedicated release line).

### Changed

- Minimum PHP version raised to 8.3.
- Illuminate packages now require `^13.0`.

### Notes

- For Laravel 11–12, continue using the `^1.0` release line.
