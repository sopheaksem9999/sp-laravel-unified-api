---
name: sp-laravel-api-development
description: Work with sp-laravel-api dynamic CRUD tables, functions, permissions, tenancy, triggers, caching, and tests.
---

# sp-laravel-api Development

## When to use this skill

Use this skill when you are adding or modifying:

- Dynamic CRUD tables (`RecordTableType`)
- Table functions and global functions
- Permission mapping / auth flags
- Tenancy behavior
- Triggers, validators, audit logging
- Query caching and invalidation

## Read the docs FIRST — before reading source

The package ships a docs guide under `vendor/sopheak/sp-laravel-api/docs/`.
It documents features, config keys, auth flows, and gotchas that reading source
alone can miss (or misread). **Always check the matching doc page before
opening `src/` to debug or implement.**

Routing map (task → doc to read first):

| Task | Doc |
|---|---|
| Any attachment work (upload, view, download, folders, visibility, temp) | `docs/features/attachments.md` + `docs/guide/features/feature-attachments-*.md` |
| Permissions / roles / auth flags / own-records scoping | `docs/guide/features/feature-permission.md` |
| `created_by` / `updated_by` / userstamps | `docs/guide/features/feature-userstamps.md` |
| Audit logging | `docs/features/audit-logging.md` + `docs/guide/features/feature-audit-*.md` |
| Table/type config reference (`RecordTableType`, relationships) | `docs/guide/api/api-type-reference-and-examples.md` |
| CRUD / filter / select / pagination behavior | `docs/guide/api/api-crud-operations.md` + `docs/guide/api/api-index.md` |
| Tenancy | `docs/guide/records/record-tenancy.md` (if present) or grep docs for tenant |
| Caching / invalidation | `docs/guide/records/record-cache.md` |
| Triggers / hooks / validators | `docs/guide/records/record-hooks.md` + `docs/guide/api/api-config-validation-triggers.md` |
| Response envelope / errors / rate limits | `docs/guide/api/api-errors-rate-security.md` |
| MCP: hide tables, custom tools, key scopes, RPC tools, drivers | `docs/guide/modules/module-mcp.md` |
| AI SDK tools (`RecordTools`, function tools) | `docs/guide/modules/module-ai-sdk.md` |
| Version conflicts (`versionColumn`), JSON merge, `announce()` | `docs/guide/api/api-crud-operations.md` + `docs/guide/api/api-type-reference-and-examples.md` |
| Tenant RLS check, tenant-scope test trait | `docs/guide/records/record-tenancy.md` |

Rules:

- If the doc exists for the task, read it before `src/` — it is the faster,
  authoritative answer. Go to source only for what the doc doesn't cover.
- If the doc and source disagree, **flag it** — docs should match the code.
- When your change alters behavior, config keys, or endpoints, update the doc
  in the same change (frontmatter + per `docs/docs-authoring-guide.md`).

## Key rules

- Do not create standard CRUD routes or controllers. Configure tables/functions via `RecordTableType`.
- Do not create custom endpoints for listing/filtering records. Use `GET /api/v1/{table}`.
- Keep backward compatibility unless explicitly asked to break.
- Filters are `{column}={operator}.{value}` query params (e.g. `status=eq.open`) — never `filter[column]=value` or `column[operator]=value` bracket syntax; those aren't supported.
- Every create/update payload key must be a real column or declared relationship alias, or the API returns `422` naming it — don't guess field names.
- A `hasMany`/`belongsToMany`/`hasManyThrough`/`morphMany`/`morphToMany`/`morphByMany`/`spatiePermission` relationship can be written in the same request as its parent (see "Nested relationship writes" below) instead of a separate create call per child table.

## Nested relationship writes (single request)

Write a parent record and its related rows in one call instead of one request per table:

```php
// POST /api/v1/invoices
[
    'customer_id' => 10,               // belongsTo: root FK field, not a nested object
    'status' => 'draft',
    'items' => [                       // hasMany: array of id / {fields} / {id, _delete}
        1,                              // attach/reference existing item id
        ['name' => 'Line A', 'qty' => 1],   // create a new item
        ['id' => 5, '_delete' => true],     // remove an existing item
    ],
]
```

- `allowCreate`/`allowUpdate`/`allowDelete` on the relationship (default `true`) gate which of those are permitted. A disallowed operation (e.g. `_delete` when `allowDelete: false`) returns `422` and rolls back the whole request — it does not silently drop just that item.
- `belongsTo`/`hasOne`/`hasOneThrough`/`morphTo`/`morphOne` are not nested-array writes; use the root FK/discriminator column instead.

## MCP and agents (1.1.0)

```php
// Hide a table from agents (HTTP routes unchanged), or limit its actions
new RecordTableType(table: 'sp_roles', mcp: false);
new RecordTableType(table: 'invoices', mcpActions: ['list', 'read']);
// config/sp-record.php: 'mcp' => ['mode' => 'allowlist']  // only tables with mcp: true appear

// Key scopes + per-key rate limit, set in the MCP auth middleware after the key is verified
$request->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read'], rateLimitKey: (string) $key->id));

// RPC function as a tool: rpc_{table}_{function}
new RecordFunctionType(class: ..., functionName: 'preview', mcp: true, mcpDescription: 'Preview a template');
```

- Custom tool, resource or prompt: `php artisan sp-laravel-api:make-mcp-tool|make-mcp-resource|make-mcp-prompt {name}` generates a working class under `app/Mcp` (`--write`, `--resource=` for tools); or implement `Sopheak\Core\Mcp\Contracts\McpTool` / `McpResource` / `McpPrompt`, then list the class in `record.mcp.tools` / `resources` / `prompts`. Same read-only, scope, permission and error handling as generated tools. **You own tenant scoping** inside it (`RecordUtils::resolveTenantIdFromRequest(request())`); `permission()` returns `['resource' => 'invoices', 'action' => 'read']` or `null`.
- Scopes: read tools need `mcp:read` (or write), write tools need `mcp:write`, a principal with neither sees nothing, no principal means no restriction. Names live in `record.mcp.scopes`; the limit is `SP_MCP_RATE_LIMIT_PER_MINUTE`.
- Function tools run through the same service call as HTTP (pmsName, user, tenant), but the function's own `middleware` does **not** run. A path parameter (`details/{id}`) becomes a required string argument, checked before it goes into the route. Declare `payloadSchema` / `querySchema`. In the AI SDK: `RecordTools::functions('document_templates')->only(['variables', 'preview'])`; a non-GET function asks for approval.
- The `legacy` driver is deprecated and remains the default in 2.0.0. `SP_MCP_DRIVER=laravel` needs `laravel/mcp` in the app's own `require`.

## Concurrency, JSON merge, announce (1.1.0)

```php
new RecordTableType(table: 'tasks', versionColumn: 'version');
// PUT body: {"title": "x", "expected_version": 3}
// stale -> HTTP 409, error_code 10016, errors.current_record = stored row (reload, re-apply, retry)

'settings' => new RecordColumnType(type: RecordColumnTypeEnum::JSONB, writeMode: 'merge'),
// update body {"settings": {"theme": "dark", "old_key": null}} merges; null removes a key; a list replaces

app(RecordService::class)->announce($request, 'sprints', 'update', ['id' => $id, 'status' => 'active']);
```

- `versionColumn` covers update and bulk update (and MCP/AI update tools), not delete or upsert. The version is bumped in the same statement that checks it.
- `writeMode: 'merge'` is RFC 7386, run under a row lock. A string for that column must be valid JSON.
- `announce()` is for RPC functions that write with `DB::table()`: it runs the after-write hooks and the `RecordMutated` broadcast the gateway would have run.
- `applyRequestFilters(..., ignore: ['workspace_code'])` skips request keys that are not columns.
- Cursor pagination pages on the sort column with an automatic primary-key tie-break: `sortby=created_at`, pass `meta.cursor` back verbatim.

## Where things live

- Table configs: `config/records/tables/*.php` (or `config/sp-record.php`; an unmigrated project may still have `config/record.php` instead — edit whichever exists, never create both)
- Global function configs: `config/records/globalFunctions/*.php`
- CRUD orchestration: `Sopheak\Core\Services\RecordService`
- Responses: `Sopheak\Core\Services\RecordApiResponseService`
- Caching: `Sopheak\Core\Services\RecordCacheService` + `Sopheak\Core\Services\QueryCacheService`
- Permission enforcement: `Sopheak\Core\Http\Controllers\Concerns\HasControllerHelpers::authorizeAction()`

## Columns

Declare columns with `Sopheak\Core\Types\RecordColumnType` and a standard `Sopheak\Core\Enums\RecordColumnTypeEnum` type (driver-independent: `STRING`, `TEXT`, `INTEGER`, `BIGINT`, `DECIMAL`, `BOOLEAN`, `DATETIME`, `TIMESTAMPTZ`, `UUID`, `JSON`, `JSONB`, `ENUM`, `VECTOR`, …). Only these parameters exist: `type`, `nullable`, `default`, `primary`, `autoIncrement`, `enum` (list or backed enum class), `cast`, `maxLength`, `description`, `example`, `compositeType`, `compositeFields`, `nativeType`, `meta`.

```php
'id'     => new RecordColumnType(type: RecordColumnTypeEnum::UUID, nullable: false, primary: true),
'status' => new RecordColumnType(type: RecordColumnTypeEnum::ENUM, nullable: false, enum: BookingStatus::class),
'total'  => new RecordColumnType(type: RecordColumnTypeEnum::DECIMAL, nullable: false, default: 0, description: 'Grand total'),
```

Prefer `sp-laravel-api:sync-record-columns` over writing columns by hand: it reads the real schema, inserts `columns:` in `RecordTableType`'s canonical constructor parameter order, reuses existing matching backed enums in `app/Enums/`, generates new enum classes in `app/Enums/Records/` (never overwriting them), and keeps `nativeType` where a standard type would change behaviour.

## Typed Table Options (`permissions`, `attributes`, `searchable`)

- **Per-action permissions**: Use `Sopheak\Core\Types\RecordTablePermissionType` (`permissions: new RecordTablePermissionType(read: 'view_invoice', create: 'create_invoice', ...)`).
- **Computed attributes**: Use `Sopheak\Core\Types\RecordComputedAttributeType` (`attributes: ['full_label' => new RecordComputedAttributeType(class: ..., functionName: ..., type: 'string')]`) for `config:cache` safety and OpenAPI schema generation.
- **Configured search (`?search=`)**: Declare `searchable: ['ref_number', 'vendor.display_name', 'items.name', 'items.description']` on `RecordTableType` to search root columns and 1-level relationship fields via tenant-scoped `WHERE EXISTS` subqueries. For 2+ level deep joins or workflow scenarios, use a `beforeRead` hook to set `or=(...)` or `id=in.(...)`.

## Function schemas

Write `querySchema` / `payloadSchema` / `responseSchema` of `RecordFunctionType` with `Sopheak\Core\Types\RecordSchemaType` (OpenAPI 3.0, validated when the config loads): `RecordSchemaType::object([...], required: [...])`, `RecordSchemaType::array(RecordSchemaType::string())`, `RecordSchemaType::string(enum: [...])`, `RecordSchemaType::integer(minimum: 1)`, `RecordSchemaType::number()`, `RecordSchemaType::boolean()`, `RecordSchemaType::uuid()`, `RecordSchemaType::date()`, `RecordSchemaType::dateTime()`. Every name in `required` must be a declared property; formats come from `RecordSchemaFormatEnum`.

## Commands

```bash
php artisan sp-laravel-api:record {name}
php artisan sp-laravel-api:sync-record-columns --force
php artisan sp-laravel-api:generate-record-tables-from-db
php artisan sp-laravel-api:validate
php artisan sp-laravel-api:export-openapi
php artisan sp-laravel-api:export-bruno
php artisan sp-laravel-api:export-postman
vendor/bin/phpunit
```

## Live schema lookups (MCP)

Prefer the `sp-laravel-api` MCP tools over guessing at schema/endpoints:

- `sp_api_list_endpoints` — all registered table/function endpoints
- `sp_api_get_endpoint` — live schema for one endpoint (columns, relationships, auth flags); pass `actions: ["list", "create"]` to keep it small, and follow any `{"$ref": "#/…"}` it contains
- `sp_api_list_permissions` — permission map (pmsName + can* flags + custom permissions)
- `sp_api_get_api_guidance` — headers, query syntax, operators for the current database, paging, errors, rate limits, nested-write rules and recipes for the enabled modules; read it once

## Debug a failing record request

Follow this loop in order — **docs before source**:

1. **Reproduce the exact request** — method, path, query params, tenant headers (`X-Tenant-ID`), payload.
2. **Read the doc for the failing area first** (see the routing map above). The doc usually names the config key, auth order, or gotcha directly; source diving without it wastes cycles and can mislead.
3. Run `php artisan sp-laravel-api:validate` and fix any reported config issues.
4. Confirm the table is registered — `php artisan sp-laravel-api:list-tables` (or `cache-status` if present); stale schema registry caches are a common cause.
5. Inspect the endpoint's live schema via `sp_api_get_endpoint` (columns, relationship aliases, `isAuthRead`/`isAuthWrite`, `can*` flags).
6. Replay via the exported collection (`sp-laravel-api:export-bruno` / `:export-postman`).
7. Check the response against the `RecordApiResponseService` contract (`success`, `error_code`, `data`, `meta`).
8. For auth/tenant 403s: walk the permission flow (`HasControllerHelpers::authorizeAction()` order), check `sp_api_list_permissions`, verify tenant resolution precedence (request attr → `record_context.tenant_id` → `X-Tenant-ID` header).
9. **Only now read `src/`** — for whatever the doc + schema inspection didn't answer.

## Tenant-scope test (1.1.0)

Every RPC function must stay tenant-scoped. Add the trait once per app:

```php
use Sopheak\Core\Testing\AssertsTenantScopedFunctions;

$this->assertFunctionsAreTenantScoped(
    fn (array $endpoint) => ['id' => $idOfAnotherTenantsRow],
    ['X-Tenant-ID' => $tenantA],
);
```

`sp-laravel-api:validate` also reports tenant tables missing RLS or the `tenant_isolation` policy (only when other tenant tables have it), the deprecated legacy MCP driver, and opted-in functions that declare `middleware`.

## Quality gates before done

Before claiming a change works, run in order and add tests for any behavior change (tenant, auth, filters, permission, triggers, response wrapper):

```bash
composer format-check   # Pun PSR-12 format check
composer lint           # Pun lint check
composer rector:check   # Rector dry-run
composer analyse        # phpstan
composer test           # phpunit
```

Fix any failures, then add/adjust tests and re-run until green.

If behavior, config keys, or endpoints changed, update the matching docs page
in the same change and run `composer docs:validate` — see the routing map
above and `docs/docs-authoring-guide.md`.

## Caching mental model

- Cache keys are versioned using namespace tokens so invalidation works across all cache drivers.
- Tenant-aware invalidation should be preferred to avoid cross-tenant cache stampedes.
- Manual clear should call `RecordCacheService` methods (table / table function / global function).

## Example: new table config

```php
<?php

use Sopheak\Core\Types\RecordTableType;

return new RecordTableType(
    pmsName: 'invoice',
    table: 'invoices',
    isAuthRead: true,
    isAuthWrite: true,
    softDeletes: true,
    hasTenantId: true,
    relationships: [],
    functions: [],
    triggers: [],
);
```
