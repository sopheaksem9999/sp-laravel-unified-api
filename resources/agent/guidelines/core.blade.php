## sp-laravel-api (Sopheak\Core)

This package provides a config-driven dynamic CRUD API for database tables and custom RPC functions.

### Core Rules

- Do not create normal CRUD routes in `routes/api.php`. Standard endpoints are automatically provided via the package runtime.
- Do not create standard CRUD controllers. Use `RecordTableType` configuration.
- Do not create custom RPC endpoints just to list/filter records. Use `GET /api/v1/{table}` with filters, pagination, and relationship loading.

### Where to Configure Endpoints

- Table CRUD endpoints: `config/sp-record.php` and/or `config/records/tables/*.php` returning `RecordTableType`. A project that has not migrated yet may still have `config/record.php`; edit whichever file is already there and do not create the other.
- Table-specific function endpoints: `RecordTableType::$functions`
- Global function endpoints: `config/records/globalFunctions/*.php`

### Auth / Permissions Mental Model

- Auth flags: `RecordTableType::$isAuthRead` and `RecordTableType::$isAuthWrite`
- Per-action permission overrides: `RecordTableType::$permissions` using `new RecordTablePermissionType(read: '...', create: '...', ...)` (or array map)
- Permission enforcement: `HasControllerHelpers::authorizeAction()` (table public/auth check, resolve user, map permission, optional custom authorizer, Gate fallback)
- Tenancy: resolved in request attributes first, then record_context, then tenant header (`record.tenant_header`)

### Caching (Important)

- Request caching is controlled by `RecordCacheService::isCacheableRequest()` and table config (`disableCache`) plus per-table overrides.
- Invalidation uses namespace versioning (no Redis `KEYS`, no DB `LIKE`, no cache tags) so it works across all Laravel cache drivers:
  - CRUD write or manual clear bumps a small namespace version key.
  - Reads automatically use the latest namespace token.
  - Old cached entries expire by TTL.

### Filtering

- Filters are top-level query parameters in the form `{column}={operator}.{value}` (e.g. `status=eq.open`, `created_at=gte.2026-08-01T00:00:00.000`). Do not wrap filters in a `filter[...]` key or use bracket syntax like `column[operator]=value` — that shape is rejected (or silently ignored), not supported.
- Combine filters on the same column with grouped logic: `and=(created_at.gte.X,created_at.lte.Y)`.
- Keyword search across root columns and 1-level relationships uses `?search=keyword` with `RecordTableType::$searchable` (e.g. `searchable: ['ref_number', 'vendor.display_name', 'items.name', 'items.description']`). For multi-level joins or workflow scenario subqueries, use a `beforeRead` trigger to set `or=(...)` or `id=in.(...)`.
- Computed attributes (`RecordTableType::$attributes`) use `RecordComputedAttributeType` (`new RecordComputedAttributeType(class: ..., functionName: ..., type: ...)`) so configs remain `config:cache`-safe and documented in OpenAPI.

### Create/Update Payloads

- Every top-level payload key must be a real column or a declared relationship alias for that table. An unknown key (typo or invented field) returns `422` naming it and listing every valid column/relationship, instead of being silently dropped and the write succeeding anyway.
- Nested relationship writes (single request): a relationship declared `hasMany`, `belongsToMany`, `hasManyThrough`, `morphMany`, `morphToMany`, `morphByMany`, or `spatiePermission` can be written in the *same* create/update payload as the parent — no separate request per child table. Send an array mixing plain ids (`1`, attach/reference), objects (`{"name": "..."}`, create), and `{"id": 5, "_delete": true}` (remove).
- `belongsTo`/`hasOne`/`hasOneThrough`/`morphTo`/`morphOne` are **not** nested-array writes — set the root FK/discriminator field instead (e.g. `"customer_id": 10`, not `"customer": {"id": 10}`).
- `allowCreate`/`allowUpdate`/`allowDelete` (default `true` each) on a relationship gate which nested operations are permitted. Sending a disallowed one (e.g. a `_delete` item when `allowDelete: false`) returns `422` and rolls back the entire request — it does not silently skip just that item.

### Triggers / Validators

You can attach triggers and validators using either:

- `RecordTableType` hook properties (`beforeCreate`, `afterUpdate`, etc.)
- or a `RecordTableType::$triggers` array of handler classes that use attributes:
  - `#[RecordTrigger('beforeCreate')]`
  - `#[RecordValidator('create')]`

### MCP and AI Agents (1.1.0)

- Hide a table from agents only: `new RecordTableType(table: 'sp_roles', mcp: false)`. Its HTTP routes still work. Limit agents to some actions with `mcpActions: ['list', 'read']`. To expose nothing by default, set `record.mcp.mode` to `allowlist` and give each table agents may use `mcp: true`.
- Custom tools, resources and prompts: implement `Sopheak\Core\Mcp\Contracts\McpTool`, `McpResource` or `McpPrompt` and list the class in `record.mcp.tools`, `record.mcp.resources` or `record.mcp.prompts`. `record.mcp.instructions` takes text or an invokable class. You own tenant scoping inside a custom tool: use `RecordUtils::resolveTenantIdFromRequest(request())`. `permission()` returns `['resource' => 'invoices', 'action' => 'read']` or `null`.
- Key scopes and rate limit: after the MCP auth middleware verifies a key, set `new McpPrincipal(scopes: [...], rateLimitKey: (string) $key->id)` on `$request->attributes` under `McpPrincipal::ATTRIBUTE`. Read tools need `mcp:read` (or write), write tools need `mcp:write`, and a principal with neither sees nothing. No principal means no restriction. The limit is `SP_MCP_RATE_LIMIT_PER_MINUTE`.
- RPC functions as tools: `mcp: true` (and `mcpDescription`) on `RecordFunctionType`, or `#[RecordFunction(mcp: true)]`. The tool is `rpc_{table}_{function}` (`rpc_global_{function}` for global ones). Declare `payloadSchema` / `querySchema` so agents know what to send. The function's own `middleware` does not run for the tool. A path parameter (`details/{id}`) becomes a required string argument.
- The `legacy` MCP driver is deprecated and remains the default in 2.0.0. `SP_MCP_DRIVER=laravel` needs `laravel/mcp` in the app's own `require`.

### Writes: Concurrency, JSON Merge, Announce (1.1.0)

- Optimistic concurrency: `versionColumn: 'version'` on `RecordTableType`. Send `expected_version` in the update body. A stale value answers `409`, `error_code` `10016`, and `errors.current_record` holds the stored row. It covers update and bulk update (and the MCP/AI update tools), not delete or upsert.
- Partial JSON updates: `new RecordColumnType(type: RecordColumnTypeEnum::JSONB, writeMode: 'merge')`. An update is an RFC 7386 JSON Merge Patch: objects merge, `null` removes a key, a list replaces. A string sent for that column must be valid JSON.
- A write made by an RPC function through `DB::table()` does not run hooks or broadcast. Call `app(RecordService::class)->announce($request, 'sprints', 'update', ['id' => $id, ...])` afterwards so after-write hooks and the `RecordMutated` broadcast run.
- `applyRequestFilters` reads every request key as a column filter. Pass `ignore: ['workspace_code']` for keys that are not columns.
- `RecordApiResponseService::unauthorized()`, `forbidden()` and `notFound()` return the standard envelope; `success(..., message: 'Saved')` accepts a top-level `message`.

### Tests and Validation (1.1.0)

- Every RPC function must be tenant-scoped: `use Sopheak\Core\Testing\AssertsTenantScopedFunctions;` then `assertFunctionsAreTenantScoped(fn (array $endpoint) => ['id' => $idOfAnotherTenantsRow], ['X-Tenant-ID' => $tenantA])`.
- `php artisan sp-laravel-api:validate` reports a tenant table without RLS or the `tenant_isolation` policy when other tenant tables have it, warns about the legacy MCP driver, and warns about opted-in functions that declare `middleware`.

### Common Workflows

#### Add a New Table

1. Create config:
   - `php artisan sp-laravel-api:record users --table=users --pms-name=user --tenant`
2. Sync columns:
   - `php artisan sp-laravel-api:sync-record-columns --force`
   - Writes each column as `new RecordColumnType(type: RecordColumnTypeEnum::…)` in `RecordTableType`'s canonical constructor parameter order, reuses any matching backed enum already under `app/Enums/`, and otherwise generates a backed enum in `app/Enums/Records/` for enum columns (`enum: BookingStatus::class`). Existing enum files are never overwritten. `--no-enums` keeps value lists.
   - Hand-written columns: use `RecordColumnType` with only these parameters — `type` (a `RecordColumnTypeEnum` case), `nullable`, `default`, `primary`, `autoIncrement`, `enum` (list or backed enum class), `cast`, `maxLength`, `description`, `example`, `compositeType`/`compositeFields` (PostgreSQL). Do not invent others; the array form `['type' => …]` still works.
3. Validate setup:
   - `php artisan sp-laravel-api:validate`

#### Add a Table Function

Add to the table config `functions:`:

@verbatim
<code-snippet name="Table function example" lang="php">
'recalculate' => new \Sopheak\Core\Types\RecordFunctionType(
    class: \App\Services\InvoiceService::class,
    functionName: 'recalculate',
    httpMethod: [\Sopheak\Core\Enums\RecordFunctionMethodEnum::POST->value],
),
</code-snippet>
@endverbatim
