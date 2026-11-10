# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package adheres to
[Semantic Versioning](https://semver.org/).

## [2.7.0] - 2026-11-10

### Added

- `DepartmentList()` and `GetDepartment()` for the departments endpoints.
- `CodeList()`, `GetCode()`, `AddCodes()`, `EditCode()` and `DeactivateCode()` for the discount codes endpoints.
- Second constructor argument `$collaborators`, passed on to the provider, so an HTTP client can be injected
  the League way: `new Lockme($options, ['httpClient' => $client])`.
- PHP CS Fixer and PHPStan (level max) configuration with `composer check` and `composer cs:fix` scripts.
- This changelog.

### Changed

- Requires `lustmored/oauth2-lockme` ^1.6.0: the API refusals arrive as its status-specific exceptions
  (`NotFoundException`, `ConflictException`, ...) with the API's description of the error as the message,
  and the default API version is 2.7. See the [provider's changelog](https://github.com/lockmepl/oauth2-lockme/blob/master/CHANGELOG.md).
- `league/oauth2-client` (`^2.2`) is declared as a direct dependency.
- The API calls verify the shape of the response and throw `UnexpectedValueException` instead of a `TypeError`
  when the API answers with something else than the method promises.
- The API calls throw `RuntimeException` when no access token is given and none is loaded, instead of sending
  an empty bearer token.
- The API calls throw `InvalidArgumentException` when the data cannot be JSON encoded, instead of `JsonException`.
- `refreshToken()` throws `RuntimeException` when there is no token to refresh.
- `loadAccessToken()` releases the refresh lock when the refresh throws.
- `loadAccessToken()` and `setDefaultAccessToken()` throw `RuntimeException` (with the cause as the previous
  exception) when the stored token is not a valid JSON token, instead of a `TypeError` or `JsonException`.
- The `provider` option must be an instance of `Lockme\OAuth2\Client\Provider\Lockme`; `InvalidArgumentException`
  otherwise.
- `AddReservation()` requires a positive integer `roomid`.
- The date parameters accept any `DateTimeInterface`, not only `DateTime`.
- Strict types, full parameter and return types and PER-CS 2.0 code style throughout.
- README documents the PHP 8.2 requirement, the exception hierarchy, the constructor options and the
  development tooling.

### Fixed

- `getResourceOwner()` accepts a plain string access token, like the other API calls do, instead of failing
  with a `TypeError`.

## [2.6.0] - 2026-05-08

Last release before this changelog was introduced.

[2.7.0]: https://github.com/lockmepl/lockme-sdk/compare/2.6.0...2.7.0
[2.6.0]: https://github.com/lockmepl/lockme-sdk/releases/tag/2.6.0
