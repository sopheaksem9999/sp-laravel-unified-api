---
title: "Commands"
description: "Package CLI commands reference for development, testing, and static analysis."
keywords:
  - commands
  - artisan
  - composer
  - phpunit
  - phpstan
  - rector
---

# Commands (Shared)

## Install
```bash
composer install
```

## Test
```bash
composer test                    # vendor/bin/phpunit
composer test-coverage           # vendor/bin/phpunit --coverage-html coverage
```

PostgreSQL-only tests (row-level security, `pgsql.tenant`) are skipped unless a scratch database is configured. Use a throwaway cluster, never one with real data; the tests create and drop their own tables and a role:
```bash
SP_TEST_PGSQL_HOST=/path/to/socket-or-host SP_TEST_PGSQL_ADMIN_USER=postgres \
  vendor/bin/phpunit --filter PostgresTenantContextIntegrationTest
# optional: SP_TEST_PGSQL_PORT, SP_TEST_PGSQL_DATABASE, SP_TEST_PGSQL_ADMIN_PASSWORD
```

## Static Analysis
```bash
composer analyse                 # vendor/bin/phpstan analyse src tests
```

## Format and lint

Install Pun 0.4.7 using [CONTRIBUTING.md](../../CONTRIBUTING.md).

```bash
composer format                  # Apply Pun PSR-12 formatting
composer format-check            # pun format --test --no-cache
composer lint                    # pun lint --no-cache
composer rector:check            # Preview Rector refactors
composer rector:fix              # Apply Rector refactors
```

## Quality (order matters)
```bash
composer quality                 # format-check -> lint -> rector:check -> analyse -> test
```

## Docs
```bash
composer docs:validate           # php bin/validate-docs.php
```

## Artisan Commands (in `src/Console/`)
- `php artisan sp-api:setup` — publish configs + migrations
- `php artisan sp-api:agent` — set up AI agent skill, rules, and MCP
- `php artisan sp-api:record {name}` — scaffold a table config
- `php artisan sp-api:validate` — validate current config
- `php artisan sp-api:export-openapi` — generate OpenAPI spec
- `php artisan sp-api:clean-audit-logs` / `sp-api:clean-webhook-deliveries` / `sp-api:clean-temp-attachments` — retention cleanups (`--dry-run`, `--force`)
- `php artisan sp-api:export-bruno` / `sp-api:export-postman` — API client collections

> Note: there is no `composer serve` or `composer build` script. Test within a Laravel app that consumes this package.
