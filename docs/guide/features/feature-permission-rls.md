---
title: "PostgreSQL Row-Level Security (RLS)"
description: "Optional PGSQL RLS integration for defense-in-depth tenant isolation. Zero impact on existing clients — opt-in via middleware_map + command. Safe for Octane/persistent connections with OR NULL fallback."
keywords:
  - RLS
  - row-level security
  - PostgreSQL
  - PGSQL
  - tenant isolation
  - defense in depth
  - set_config
  - middleware_map
  - sp-laravel-api
  - current_setting
---

# PostgreSQL Row-Level Security (RLS)

The package provides an **optional** PostgreSQL RLS integration that adds database-level tenant isolation on top of the existing application-level permission system.

RLS is **defense-in-depth** — it guards against direct database access bypassing the app. It does **not** replace the built-in role/permission system (HasRoles, Gates, `sp_*` tables).

> **Zero breakage guarantee:** RLS is entirely opt-in. No middleware is auto-applied, no command auto-runs, and the `OR NULL` fallback in every policy prevents data from being hidden until the middleware actively sets a tenant value.

---

## Architecture

```mermaid
flowchart TB
    subgraph App["Application Layer"]
        HCH["HasControllerHelpers<br/>(auth gate check)"]
        HR["HasRoles<br/>(assignRole / hasPermissionTo)"]
    end

    subgraph RLS["Database Layer (RLS)"]
        M["SetPostgresTenantContext<br/>middleware"]
        P1["RLS Policy: tenant_isolation<br/>ON invoices"]
        P2["RLS Policy: tenant_isolation<br/>ON projects"]
    end

    subgraph Storage["PostgreSQL"]
        D1["invoices<br/>(filtered by tenant_id)"]
        D2["projects<br/>(filtered by tenant_id)"]
    end

    Request -->|"middleware_map"| M
    M -->|"set_config app.tenant_id"| PGSQL["PostgreSQL Session"]

    Request --> HCH
    HCH -->|"app-level check"| HR

    Query -->|"implicit WHERE from RLS"| P1
    Query -->|"implicit WHERE from RLS"| P2
    P1 --> D1
    P2 --> D2
```

### Two Layers of Protection

| Layer | Mechanism | Enforces |
|-------|-----------|----------|
| **Application** (existing) | `RecordService::applyTenantFilter()`, HasRoles Gates | Business logic: who can do what |
| **Database** (new) | PostgreSQL RLS policies | Tenant isolation: what rows any query can see |

Both layers work independently. Enabling RLS does not change app-level behavior.

---

## Setup

### 1. Enable Tenant ID

In `config/sp-record.php`:

```php
'enable_tenant_id' => true,
'tenant_column' => 'tenant_id',
'tenant_column_type' => 'string', // or integer, bigint, uuid
```

Set `hasTenantId: true` on each table in `config/sp-record.php`:

```php
'tables' => [
    'invoices' => new RecordTableType(
        table: 'invoices',
        hasTenantId: true,
        // ...
    ),
],
```

### 2. Add Middleware to `middleware_map`

Wire the `SetPostgresTenantContext` middleware in `config/sp-record.php`. Apply it globally or per table:

```php
'middleware_map' => [
    'default' => [
        '*' => [],
        'read' => ['pgsql.tenant'],          // set tenant context for all reads
        'write' => ['pgsql.tenant'],          // set tenant context for all writes
        'function' => ['pgsql.tenant'],
    ],
    'tables' => [
        // Or apply only to specific tables:
        // 'invoices' => [
        //     '*' => ['pgsql.tenant'],
        // ],
    ],
],
```

The middleware:
- Checks `DB::getDriverName() !== 'pgsql'` and exits immediately for non-PGSQL drivers
- Resolves the tenant ID from the request using `RecordUtils::resolveTenantIdFromRequest()` (same priority as the app-level tenant filter)
- Sets `app.tenant_id` with `SELECT set_config('app.tenant_id', '<tenant_id>', is_local)` (`is_local` is `true` only in `transaction_local` mode). With no resolved tenant it stores an empty string. A prepared `SET app.tenant_id = ?` is a PostgreSQL syntax error and `SET ... = NULL` is not valid at all, so `set_config` is the only form that works with Laravel's default PDO options

### 3. Enable RLS on Tables

Run the command with `--dry-run` first to review:

```bash
php artisan sp-laravel-api:enable-pgsql-rls --dry-run
```

Review the generated SQL, then apply:

```bash
php artisan sp-laravel-api:enable-pgsql-rls
```

Apply to specific tables only:

```bash
php artisan sp-laravel-api:enable-pgsql-rls --table=invoices --table=projects
```

---

## Command: `sp-laravel-api:enable-pgsql-rls`

### Signature

```bash
php artisan sp-laravel-api:enable-pgsql-rls
    {--connection= : PGSQL connection name}
    {--dry-run : Print SQL instead of executing}
    {--table=* : Specific tables only (repeatable)}
```

### What It Does

For each tenant-scoped table (configs with `hasTenantId: true`), the command:

1. **Enables RLS** on the table
2. **Creates a policy** `tenant_isolation` with the `OR NULL` fallback pattern:

```sql
ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;

CREATE POLICY tenant_isolation ON invoices
    USING (NULLIF(current_setting('app.tenant_id', true), '') IS NULL
           OR tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint);
```

`current_setting('app.tenant_id', true)` returns `NULL` instead of throwing an error only while the setting has never been defined on the connection. After any `SET`, `set_config` or `RESET` it returns an **empty string**, and casting `''` to `bigint` or `uuid` raises `invalid input syntax` (`22P02`); on a `text` column `tenant_id = ''` matches no row. `NULLIF(..., '')` makes the unset and the empty case the same "no tenant" case and keeps the cast away from `''`. This means:
- **Middleware not installed, or never ran on this connection** → no RLS filtering (all rows visible)
- **Middleware installed, tenant resolved** → RLS filters by tenant
- **Middleware installed, no tenant** → no RLS filtering (all rows visible), also on a connection that served a tenant earlier

A policy created by an older release (without `NULLIF`) fails on a reused connection. Re-run `php artisan sp-laravel-api:enable-pgsql-rls` to replace it; the command drops and recreates the `tenant_isolation` policy.

### RLS only protects a role that is not the table owner

The command runs `ENABLE ROW LEVEL SECURITY`, not `FORCE`. PostgreSQL does not apply policies to superusers or to the owner of the table, so an application that connects as the role that owns the tables (or as a superuser) is never filtered, whatever the middleware sets. For RLS to protect anything, run migrations as one role and let the application connect as another role that owns nothing and has only the grants it needs.

### Column Type Casting

The cast type is derived from `config('record.tenant_column_type')`:

| Config Value | SQL Cast |
|-------------|----------|
| `'string'` (default) | `::text` |
| `'integer'` | `::bigint` |
| `'bigint'` | `::bigint` |
| `'uuid'` | `::uuid` |

### Checking coverage with `sp-laravel-api:validate`

On PostgreSQL, `php artisan sp-laravel-api:validate` checks that every tenant-scoped table is covered. A table counts as covered when RLS is switched on **and** the `tenant_isolation` policy exists, so a table with only one of the two is reported.

| Situation | Result |
|-----------|--------|
| Some tenant tables covered, some not | One error per uncovered table, with the `enable-pgsql-rls --table=...` command to fix it. `validate` exits with code 1 |
| No tenant table covered | One informational line. RLS is opt-in, so this is not an error |
| All tenant tables covered | One passed check |

The partial case is the one worth catching: a table added after you last ran `enable-pgsql-rls`. The check does not run on MySQL, MariaDB or SQLite.

---

## Safe for Octane / Persistent Connections

In `session` and `session_once` mode the middleware sets the value for the whole session (`set_config(..., false)`), which persists for the database connection's lifetime. In Laravel Octane or with persistent connections, multiple requests may share the same connection.

The `OR NULL` fallback in every policy ensures safety:

```sql
NULLIF(current_setting('app.tenant_id', true), '') IS NULL
```

If a previous request set `app.tenant_id = 'abc'` and the next request does not run the middleware (e.g., a public route), the session variable still holds `'abc'`. However, the policy would still filter correctly because:

1. All API routes that need tenant isolation should have the middleware applied
2. Public routes with `hasTenantId: true` would be a configuration error
3. The `OR NULL` fallback only applies when the session variable is unset, not when it holds a stale value

For maximum safety, apply the middleware to **all** route groups that access tenant-scoped tables, or use the default group wildcard:

```php
'default' => [
    '*' => ['pgsql.tenant'],
],
```

---

## MCP and AI SDK Tools

`pgsql.tenant` runs only where you attach it, and `record.middleware_map` is not applied to the Data MCP routes:

- **HTTP MCP:** add it to `record.mcp.middleware` after the middleware that resolves the tenant: `'middleware' => ['api', 'auth:sanctum', \App\Http\Middleware\ResolveTenantContext::class, 'pgsql.tenant']`.
- **stdio (`sp-laravel-api:mcp --tenant=…`) and queued AI agents (`->forTenant()`):** no HTTP middleware runs. The application-level tenant filter applies, but `app.tenant_id` is whatever the connection holds — unset means RLS does not filter (`OR … IS NULL`). Set it in your command or job if you need the database layer too.
- **AI SDK tools inside a request** share that request's connection, so they inherit what `pgsql.tenant` set for the route that prompted the agent.

## Limitations

| Concern | Handled By | Why Not RLS |
|---------|-----------|-------------|
| Permission checks (`can view invoice?`) | HasRoles + Gate | RLS policies cannot evaluate polymorphic joins efficiently |
| CRUD route authorization | HasControllerHelpers | RLS operates at the row level, not the route level |
| Cache invalidation | PermissionRegistrar (version counter) | RLS has no concept of app-level caching |
| Permission table access (`sp_*`) | Gate + API middleware | RLS on polymorphic pivot tables would break auth queries |

---

## Verifying RLS is Working

Run a direct database query to confirm RLS enforces tenant isolation:

```bash
# Connect as the application user
psql -d yourdb

# Without setting tenant_id — all rows visible (no-tenant fallback)
SELECT COUNT(*) FROM invoices;

# Simulate tenant A — only tenant A rows visible
SELECT set_config('app.tenant_id', 'tenant_a', false);
SELECT COUNT(*) FROM invoices;

# Simulate tenant B — only tenant B rows visible
SELECT set_config('app.tenant_id', 'tenant_b', false);
SELECT COUNT(*) FROM invoices;

# Clear the tenant — all rows visible again, no cast error
SELECT set_config('app.tenant_id', '', false);
SELECT COUNT(*) FROM invoices;
```

Use `set_config` here as well: it is what the middleware sends, and unlike `SET` it accepts a bound value. Connect as the role the application uses, and check that it is not the table owner or a superuser (`SELECT rolsuper FROM pg_roles WHERE rolname = current_user;`), or every query above returns all rows.

---

## Troubleshooting

### `current_setting('app.tenant_id', true)` Returns Null or an Empty String

Null means the setting was never set on this connection; an empty string means it was set or reset at least once (the middleware stores an empty string for a request with no tenant). Both mean "no tenant": the policy applies no filtering and all rows are visible. This is safe for requests that bypass the middleware.

### Every Query Returns All Rows

The application connects as a superuser or as the table owner, which PostgreSQL exempts from row-level security. See "RLS only protects a role that is not the table owner".

### `invalid input syntax for type bigint: ""`

The tables still have the policy from before `NULLIF` was added, and the connection was reused after the setting had been set once. Re-run `php artisan sp-laravel-api:enable-pgsql-rls` to recreate the policy. A tenant value that is not a number on a `bigint` tenant column (for example `abc`) still fails with the same error: the request fails instead of reading another tenant's rows.

### Policy Not Applied

Verify with:

```sql
SELECT tablename, policyname, permissive
FROM pg_policies
WHERE tablename = 'invoices';
```

### Cast Error

If the tenant column type doesn't match the `tenant_column_type` config:

```sql
ERROR:  cannot cast type uuid to text
```

Fix: update `config('record.tenant_column_type')` to match the actual column type, then re-run the command (it overwrites existing policies with `CREATE OR REPLACE` or you can drop and recreate).

---

## Related Docs

- [Built-in Role/Permission System](/guide/feature-permission) — built-in role/permission system
- [Record Tenancy](/guide/record-tenancy) — tenant configuration and resolution
- [Relationships](/core-concepts/relationships) — polymorphic relationship handling
