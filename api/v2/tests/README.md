# API v2 — Tests

Tests run via PHPUnit. Production code stays autoloader-free
(`require_once`); the autoloader is only loaded for tests.

## Install

```bash
cd web/api/v2
php composer.phar install --dev      # or: composer install --dev
```

This drops `phpunit/phpunit` under `tests/vendor/` (out of the way of the
production app, which is `require_once`-only).

## Run

```bash
cd web/api/v2
./tests/vendor/bin/phpunit
# or:
php composer.phar test
```

## Layout

- `tests/bootstrap.php` — registers stubs for `Response`, `Logger`, `Config`
  so that production helpers can be loaded without the full HTTP bootstrap.
- `tests/unit/` — pure unit tests (no DB, no HTTP).
- `tests/contracts/` — contract tests asserting the shape of API responses
  (smoke tests against a live local backend; gated by `API_BASE` env var).

## Contract tests

Set `API_BASE` and a valid PAT before running contract tests:

```bash
API_BASE=https://api.groupeverlaine.com API_TOKEN=gvk_xxx \
  ./tests/vendor/bin/phpunit --testsuite contracts
```
