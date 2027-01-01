# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.3.0] - 2027-01-02

### Changed

- Runs and is tested on PHP 8.6 (before: 8.3) and builds with Composer 2.11

## [2.2.2] - 2027-01-02

### Changed

- Updated Doctrine (DBAL 4.6, ORM 3.8), php-jwt, php-amqplib and PHPUnit

### Fixed

- Avatar images are sent with their own content type (`image/png`, `image/jpeg`, …) instead of `application/json`

## [2.2.1] - 2027-01-01

### Changed

- CI pins the shared workflows to nexus-packages v1.0.1, which no longer needs a registry token; the image build drops the `npm-token` input (TKT-138)

### Security

- Symfony 7.4.28 and phpseclib with the fixes for the advisories published in December 2026, among them crafted multipart requests that could make an upload point to another file on the server (CVE-2026-149603)

## [2.2.0] - 2026-12-04

### Changed

- The image ships a production PHP setup: OPcache without timestamp checks plus preloading, and a PHP-FPM pool sized to the container's memory limit
- The Symfony container, routes and Doctrine proxies are built into the image, so the first request after a deploy no longer builds them
- Avatar URLs carry a version (`?v=`) and the current one is cached by the browser for a year; a new upload changes the URL
- The Keycloak admin token is reused until shortly before it expires instead of being fetched for every request, and Keycloak calls time out after 3 s
- Both containers restart unless stopped
- Usernames are unique, ignoring case and accents (`jose` and `José` clash): the migration stops if two users share one, and creating or renaming a user to a taken username is refused with 409 Conflict; a first login whose username another account already holds gets a 409 instead of a server error

## [2.1.2] - 2026-12-02

### Changed

- Releases are built once in CI and deployed by image digest: the VPS no longer builds, the migration runs before the swap, and a failed smoke test rolls back to the previous release (also by hand with the Rollback workflow)

## [2.1.1] - 2026-12-01

### Security

- Updated Symfony to 7.4.24+ and phpseclib to 4.0.4 to fix advisories (Config XXE, HTTP client credential leaks on redirects and caching, open redirect, trusted-proxy bypass, filesystem path escape, remember-me tokens after logout)

## [2.1.0] - 2026-10-18

### Added

- Published under the Apache License 2.0, with NOTICE, SECURITY.md, CONTRIBUTING.md, a README and this changelog
- `ServiceTokenAuthenticator` accepts other services' Keycloak service tokens on `/internal/*`

### Changed

- PHP-FPM only on the backend network, nginx on `nexus-edge`
- The containers run without root and capabilities, read-only in production; migrations run once as a one-off container
- CI runs the shared workflows from nexus-packages, with a blocking dependency audit
- Doctrine targets MySQL 8.4 (`serverVersion=8.4.11` in `DATABASE_URL`)

### Fixed

- At most one forced JWKS refetch per 30 seconds

### Security

- Every user request is authenticated by verifying the Keycloak access token Traefik passes on (`X-Auth-Request-Access-Token`) against the realm's keys, instead of trusting the forwarded headers
- Symfony 7.4.20 (security-http, http-kernel, mime) and a blocking dependency audit
- Service tokens need `aud`, `iss` and `exp` and grant no roles

## [2.0.1] - 2026-10-09

### Added

- Internal routes accept delegation JWTs only

### Fixed

- Compose requires APP_SECRET and the Keycloak admin client secret

## [2.0.0] - 2026-10-08

### Added

- RFC 9457 Problem Details for every error
- Align the nexus-user API with the guidelines (camelCase, bare resources, PATCH)

## [1.3.0] - 2026-10-06

### Added

- Drop role create/delete, roles are managed in Keycloak

## [1.2.1] - 2026-10-01

### Fixed

- Build the sockets extension the image needs for php-amqplib

## [1.2.0] - 2026-10-01

### Added

- Publish user.user.deleted through an outbox

## [1.1.3] - 2026-09-30

### Added

- Allow nexus-realtime to resolve display names
- Expand the role hierarchy in the users-by-role lookup

## [1.1.2] - 2026-08-17

### Fixed

- Return the Keycloak sub from the internal user lookup

## [1.1.1] - 2026-07-09

### Fixed

- Resolve internal user-by-id lookup by Keycloak sub (idp_id)

## [1.1.0] - 2026-06-12

### Added

- Authenticate via OAuth2 Proxy forward-auth headers

## [1.0.3] - 2026-06-11

### Added

- Add url field to ServiceEntry

## [1.0.2] - 2026-04-26

### Added

- Feature/user search

## [1.0.1] - 2026-04-11

### Added

- Add internal user lookup endpoint by username

## [1.0.0] - 2026-04-03

### Added

- Initial release
- Develop
- Develop
- Feature/service health
- Develop
- Fix/nginx stale dns
- Fix/nginx stale dns
- Feature/nexus user internal UUID
- Develop

### Changed

- Replace GHCR pull with build-on-VPS deploy
- Switch to tag-triggered deploy with health check and concurrency guard

### Fixed

- Lowercase image owner for Docker registry compatibility
- Restore github.repository_owner in Set lowercase owner step
- Use git reset --hard on deploy to avoid untracked file conflicts
- Force-recreate containers on deploy to pick up new image

[Unreleased]: https://github.com/JanikGeist/nexus-user-service/compare/v2.3.0...HEAD
[2.3.0]: https://github.com/JanikGeist/nexus-user-service/compare/v2.2.2...v2.3.0
[2.2.2]: https://github.com/JanikGeist/nexus-user-service/compare/v2.2.1...v2.2.2
[2.2.1]: https://github.com/JanikGeist/nexus-user-service/compare/v2.2.0...v2.2.1
[2.2.0]: https://github.com/JanikGeist/nexus-user-service/compare/v2.1.2...v2.2.0
[2.1.2]: https://github.com/JanikGeist/nexus-user-service/compare/v2.1.1...v2.1.2
[2.1.1]: https://github.com/JanikGeist/nexus-user-service/compare/v2.1.0...v2.1.1
[2.1.0]: https://github.com/JanikGeist/nexus-user-service/compare/v2.0.1...v2.1.0
[2.0.1]: https://github.com/JanikGeist/nexus-user-service/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/JanikGeist/nexus-user-service/compare/v1.3.0...v2.0.0
[1.3.0]: https://github.com/JanikGeist/nexus-user-service/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/JanikGeist/nexus-user-service/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/JanikGeist/nexus-user-service/compare/v1.1.3...v1.2.0
[1.1.3]: https://github.com/JanikGeist/nexus-user-service/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/JanikGeist/nexus-user-service/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/JanikGeist/nexus-user-service/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/JanikGeist/nexus-user-service/compare/v1.0.3...v1.1.0
[1.0.3]: https://github.com/JanikGeist/nexus-user-service/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/JanikGeist/nexus-user-service/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/JanikGeist/nexus-user-service/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/JanikGeist/nexus-user-service/releases/tag/v1.0.0
