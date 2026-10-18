# nexus-user

User profiles, roles and the service catalog for
[Nexus of Constructs](https://nexusofconstructs.de): the signed-in user's
profile and avatar, the admin API for users and roles, and the service entries
shown on the dashboard.
Symfony 7.4 (PHP-FPM + nginx) with Doctrine (MySQL), served behind Traefik at
`/api/user`.

## How it fits the platform

Nexus of Constructs is a set of independent services behind one sign-in.
Keycloak is the identity provider; Traefik routes `/api/user/*` here only after
oauth2-proxy has checked the browser session, and passes the user's Keycloak
access token on as `X-Auth-Request-Access-Token`.

- **Authentication:** `ForwardedIdentityAuthenticator` verifies that token
  against the realm's JWKS and takes the user id (the Keycloak `sub`) and the
  `ROLE_*` roles from it. `ServiceTokenAuthenticator` accepts other services'
  Keycloak service tokens on `/internal/*` (only for callers in
  `ALLOWED_CALLERS`).
- **Users:** the Keycloak `sub` is the user id everywhere in the platform. This
  service keeps a local profile per user, created on the first `GET /me` after
  sign-in.
- **Roles:** this service owns the role registry and keeps users and role
  assignments in sync with Keycloak through its Admin API (client
  `nexus-user-admin`).
- **Other services** look up users here: by id, by username, or by role
  (`/internal/users/*`).
- **Events:** deleting a user publishes `user.user.deleted` on RabbitMQ (through
  an outbox), so every service removes that user's data.

Infrastructure (Traefik, Keycloak, MySQL, RabbitMQ, networks) comes from
[nexus-infra](https://github.com/JanikGeist/nexus-infra).

## Features

- **Me** (`/api/user/me`): profile, profile updates, avatar upload
  (`POST /me/avatar`, the only multipart request), and the services the user
  may see (`/me/services`).
- **Users** (`/api/user/users`, `ROLE_ADMIN` only): list, create, update,
  delete. `GET /users/{id}/avatar` serves avatars to any signed-in user.
- **Roles** (`/api/user/roles`, `ROLE_ADMIN` only).
- **Service entries** (`/api/user/service-entries`): the dashboard's service
  cards, each with an optional URL, health URL and minimum role; changes are
  `ROLE_ADMIN` only.
- `php bin/console nexus:bootstrap-admin`, run once on a fresh deployment,
  seeds `ROLE_ADMIN` and `ROLE_USER` and makes an existing Keycloak account the
  first admin.

Request bodies must be `application/json` (except the avatar upload). Errors are
RFC 9457 Problem Details (`application/problem+json`).

## Run locally

Start [nexus-infra](https://github.com/JanikGeist/nexus-infra) first (see its
README): it creates the Docker networks, MySQL with this service's database,
RabbitMQ and Keycloak with the `nexus-user-admin` client. Then:

```bash
cp .env.example .env    # passwords from the nexus-infra .env
docker compose build
docker compose run --rm --no-deps nexus-user-app php bin/console doctrine:migrations:migrate --no-interaction   # the container doesn't migrate on start
docker compose up -d
curl http://nexus.localhost/api/user/health
```

`nexus-user-app` is PHP-FPM, `nexus-user-web` the nginx in front of it.

## Tests

```bash
composer install
touch .env && php vendor/bin/phpunit
```

The same checks run in CI on every pull request. Tests sign real tokens with
`TestOidc` and need no Keycloak.

## Configuration

Environment variables (see `.env.example`):

| Variable                                                   | Purpose                                                                                                                |
| ---------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `APP_SECRET`                                               | Symfony secret; generate one with `openssl rand -hex 32`                                                               |
| `DATABASE_URL` (`USER_DB`, `USER_DB_USER`, `USER_DB_PW`)   | MySQL connection for the `nexus_user` schema                                                                           |
| `OIDC_ISSUER`                                              | Keycloak realm issuer the access tokens carry                                                                          |
| `OIDC_JWKS_URL`                                            | Where the realm's signing keys are fetched (in-network)                                                                |
| `JWT_LEEWAY_SECONDS`                                       | Clock skew allowed when checking token times                                                                           |
| `ALLOWED_CALLERS`                                          | Services allowed on `/internal/*`; required                                                                            |
| `KEYCLOAK_BASE_URL`, `KEYCLOAK_REALM`                      | Keycloak Admin API                                                                                                     |
| `KEYCLOAK_ADMIN_CLIENT_ID`, `KEYCLOAK_ADMIN_CLIENT_SECRET` | The service account that manages users and roles                                                                       |
| `AVATAR_STORAGE_PATH`                                      | Where avatars are stored (a Docker volume)                                                                             |
| `AMQP_URL`                                                 | RabbitMQ connection as broker user `user`; optional, events then wait in the outbox (`bin/console nexus:outbox:relay`) |
| `DEFAULT_URI`                                              | Base URL for URLs generated outside a request                                                                          |

## License

[Apache License 2.0](LICENSE), see also [NOTICE](NOTICE). Provided as is,
without support. Contributions are not accepted
([CONTRIBUTING.md](CONTRIBUTING.md)); security issues go through
[SECURITY.md](SECURITY.md).
