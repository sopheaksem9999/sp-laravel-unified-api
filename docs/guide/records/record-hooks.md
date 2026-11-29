---
title: "Record Hooks (Lifecycle Trigger Guide)"
description: "Focused guide for RecordTableType lifecycle hooks including supported events, signatures, return behavior, registration patterns, execution order, and context usage."
keywords:
  - record hooks
  - lifecycle hooks
  - record trigger functions
  - RecordTableTriggerType
  - RecordTrigger attribute
  - beforeCreate
  - afterUpdate
  - global_triggers
---

# Record Hooks

This is the canonical guide for `RecordTableType` lifecycle hooks.

## Supported Hooks

- `beforeRead`
- `afterRead`
- `beforeCreate`
- `afterCreate`
- `beforeUpdate`
- `afterUpdate`
- `beforeDelete`
- `afterDelete`
- `beforeRestore`
- `afterRestore`

## Where Hooks Run

Hooks run for requests to the HTTP API and for the MCP data tools and the AI SDK record tools (unless `record.mcp.run_record_hooks` is `false`). They do not run for your own `RecordService::execute*` calls — hook code calling those methods would otherwise re-enter itself. Those calls still dispatch `RecordCreated` / `RecordUpdated` / `RecordDeleted` (audit rows, cache invalidation) — listen to those events for logic that must also run for them.

## Hook Signature

Use static methods with `Request`, `table`, and `context`:

```php
public static function beforeCreate(
    \Illuminate\Http\Request $request,
    string $table,
    array $context
): \Illuminate\Http\Request|array|void
```

## Return Behavior

- Return `Request`: replaces request for downstream flow.
- Return `array`: merged into request payload.
- Return `null`/`void`: no payload change.
- Throw exception: request aborts and returns API error response.

## Registration Pattern A: Direct Hook Mapping

```php
use Illuminate\Http\Request;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Types\RecordTableTriggerType;

new RecordTableType(
    table: 'users',
    beforeRead: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'beforeRead',
    ),
    afterRead: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'afterRead',
    ),
    beforeCreate: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'beforeCreate',
    ),
    afterCreate: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'afterCreate',
    ),
    beforeUpdate: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'beforeUpdate',
    ),
    afterUpdate: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'afterUpdate',
    ),
    beforeDelete: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'beforeDelete',
    ),
    afterDelete: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'afterDelete',
    ),
    beforeRestore: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'beforeRestore',
    ),
    afterRestore: new RecordTableTriggerType(
        class: \App\Record\Triggers\UserHooks::class,
        functionName: 'afterRestore',
    ),
)
```

All methods receive the same first parameters:

- `Request $request`
- `string $table`
- `array $context`

Recommended return style:

- `before*` hooks: `Request|array|void`
- `after*` hooks: `void`

Per-hook quick return matrix:

| Hook | Typical Return |
|------|----------------|
| `beforeRead` | `Request|void` |
| `afterRead` | `void` |
| `beforeCreate` | `Request|array|void` |
| `afterCreate` | `void` |
| `beforeUpdate` | `Request|array|void` |
| `afterUpdate` | `void` |
| `beforeDelete` | `Request|array|void` |
| `afterDelete` | `void` |
| `beforeRestore` | `Request|array|void` |
| `afterRestore` | `void` |

Full hook class example:

```php
namespace App\Record\Triggers;

use Illuminate\Http\Request;

final class UserHooks
{
    public static function beforeRead(Request $request, string $table, array $context): Request
    {
        // Return Request when you want to modify query params.
        return $request;
    }

    public static function afterRead(Request $request, string $table, array $context): void
    {
        // No return needed.
    }

    public static function beforeCreate(Request $request, string $table, array $context): array
    {
        // Return array to merge into payload.
        return ['created_by_id' => auth()->id()];
    }

    public static function afterCreate(Request $request, string $table, array $context): void
    {
        // No return needed.
    }

    public static function beforeUpdate(Request $request, string $table, array $context): array
    {
        // Return array to sanitize payload.
        $payload = $request->all();
        unset($payload['is_system']);
        return $payload;
    }

    public static function afterUpdate(Request $request, string $table, array $context): void
    {
        // No return needed.
    }

    public static function beforeDelete(Request $request, string $table, array $context): void
    {
        // Throw/abort to block deletion.
    }

    public static function afterDelete(Request $request, string $table, array $context): void
    {
        // No return needed.
    }

    public static function beforeRestore(Request $request, string $table, array $context): void
    {
        // No return needed (or return Request/array if required).
    }

    public static function afterRestore(Request $request, string $table, array $context): void
    {
        // No return needed.
    }
}
```

## Registration Pattern B: Trigger Class Auto-discovery

`#[RecordTrigger]` accepts either `RecordTriggerHookEnum` cases (recommended for IDE autocomplete) or hook name strings:

```php
use Illuminate\Http\Request;
use Sopheak\Core\Attributes\RecordTrigger;
use Sopheak\Core\Enums\RecordTriggerHookEnum;
use Sopheak\Core\Types\RecordTableType;

final class UserTriggers
{
    #[RecordTrigger(RecordTriggerHookEnum::BEFORE_CREATE, description: 'Normalize payload')]
    public static function normalize(Request $request, string $table, array $context): array
    {
        return ['name' => trim((string) $request->input('name'))];
    }

    #[RecordTrigger(RecordTriggerHookEnum::AFTER_CREATE, description: 'Dispatch welcome event')]
    public static function afterCreate(Request $request, string $table, array $context): void
    {
        // dispatch event / job
    }
}

new RecordTableType(
    table: 'users',
    triggers: [
        UserTriggers::class,
    ],
)
```

## Registration Pattern C: Global Hooks

```php
// config/sp-record.php
'global_triggers' => [
    'beforeCreate' => new RecordTableTriggerType(
        class: \App\Record\Triggers\GlobalTriggers::class,
        functionName: 'beforeCreate',
    ),
    'afterUpdate' => new RecordTableTriggerType(
        class: \App\Record\Triggers\GlobalTriggers::class,
        functionName: 'afterUpdate',
    ),
],
```

## Execution Order

- `before*`: global hook runs before table hook.
- `after*`: table hook runs before global hook.

## Search OR Migration Example (`beforeRead`)

> **Tip: Prefer `searchable` for 1-level relationship search.** If you only need `?search=keyword` across root columns and direct relationships (e.g. `searchable: ['ref_number', 'vendor.display_name', 'items.name', 'items.description']`), configure [`searchable` on `RecordTableType`](/guide/api-filter-operators#config-driven-search) directly — no `beforeRead` hook or custom RPC is needed. Use `beforeRead` below when you need dynamic/conditional search fields or custom query logic.

Use this pattern when migrating old controller search logic like:

- `ref_number like %keyword%`
- `orWhereHas(customer.display_name like %keyword%)`
- `orWhereHas(items.name like %keyword%)`
- `orWhereHas(items.description like %keyword%)`

```php
namespace App\Record\Triggers;

use Illuminate\Http\Request;

final class InvoiceHooks
{
    public static function beforeRead(Request $request, string $table, array $context): Request
    {
        $search = trim((string) $request->query('search', ''));
        if ($search === '') {
            return $request;
        }

        // Prevent default keyword search from running at the same time.
        $request->query->remove('search');

        // The grouped-filter parser splits on commas and has no escape: drop them.
        $needle = str_replace(',', ' ', $search);

        // (ref_number LIKE) OR (customer.display_name LIKE) OR (items.name LIKE) OR (items.description LIKE)
        $request->query->set(
            'or',
            sprintf(
                '(ref_number.ilike.*%1$s*,customer.display_name.ilike.*%1$s*,items.name.ilike.*%1$s*,items.description.ilike.*%1$s*)',
                $needle
            )
        );

        return $request;
    }
}
```

Change filters with `$request->query->set()` / `remove()` as above (or `merge()` on a plain `GET`): the package carries the hook's changes into the filters it applies, keeping dotted relationship keys. A `select` merged into a JSON request body is ignored; set it with `$request->query->set('select', …)`. Grouped conditions accept one-level relationship columns (`customer.display_name.ilike.*x*`), bound to the request's tenant.

Client request (hook transforms `search` into grouped `or`):

```http
GET /api/v2/invoices?select=*,items(*),customer(*),relationship(*)&search=INV-001&sortby=id&order=desc&page=1&per_page=20
```

Equivalent explicit query (without hook):

```http
GET /api/v2/invoices?select=*,items(*),customer(*),relationship(*)&or=(ref_number.ilike.*INV-001*,customer.display_name.ilike.*INV-001*,items.name.ilike.*INV-001*,items.description.ilike.*INV-001*)&sortby=id&order=desc&page=1&per_page=20
```

## Advanced `beforeRead` Example (Role + Search + Mode)

Use this template when your old controller contains:

- Role-based visibility (`admin`, `only mine`, `my team`)
- OR search across root + related tables
- Mode-based filters (`aging`, `unpaid`, `open`)
- Safe defaults for `select`, sort, pagination

```php
namespace App\Record\Triggers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class InvoiceHooks
{
    public static function beforeRead(Request $request, string $table, array $context): Request
    {
        self::applyRoleVisibility($request);
        self::applySearchOrFilter($request);
        self::applyModeFilters($request);
        self::applySafeDefaults($request);

        return $request;
    }

    private static function applyRoleVisibility(Request $request): void
    {
        $user = Auth::user();
        if (!$user) {
            return;
        }

        if (Gate::allows('admin_invoice')) {
            return;
        }

        if (Gate::allows('viewTeam_invoice')) {
            $teamUserIds = self::resolveTeamUserIds((int) $user->id);
            $request->query->set('created_by_id', 'in.(' . implode(',', $teamUserIds) . ')');
            return;
        }

        if (Gate::allows('viewOnlyCreateBy_invoice')) {
            $request->query->set('created_by_id', 'eq.' . (int) $user->id);
        }
    }

    private static function applySearchOrFilter(Request $request): void
    {
        $search = trim((string) $request->query('search', ''));
        if ($search === '') {
            return;
        }

        $request->query->remove('search');
        $needle = str_replace(',', ' ', $search); // no comma escape in grouped filters

        $request->query->set(
            'or',
            sprintf(
                '(ref_number.ilike.*%1$s*,customer.display_name.ilike.*%1$s*,items.name.ilike.*%1$s*,items.description.ilike.*%1$s*)',
                $needle
            )
        );
    }

    private static function applyModeFilters(Request $request): void
    {
        $mode = strtolower(trim((string) $request->query('mode', '')));
        if ($mode === '') {
            return;
        }

        $request->query->remove('mode');

        if ($mode === 'aging') {
            $request->query->set('due_date', 'lt.' . now()->toDateString());
            $request->query->set('balance_due', 'gt.0');
            return;
        }

        if ($mode === 'unpaid') {
            $request->query->set('balance_due', 'gt.0');
            return;
        }

        if ($mode === 'open') {
            $request->query->set('status', 'eq.open');
        }
    }

    private static function applySafeDefaults(Request $request): void
    {
        if (!$request->query->has('select')) {
            $request->query->set('select', '*,items(*),customer(*),relationship(*)');
        }

        if (!$request->query->has('sortby')) {
            $request->query->set('sortby', 'id');
        }

        if (!$request->query->has('order')) {
            $request->query->set('order', 'desc');
        }

        if (!$request->query->has('per_page') && !$request->query->has('limit')) {
            $request->query->set('per_page', '20');
        }
    }

    private static function resolveTeamUserIds(int $userId): array
    {
        $memberIds = DB::table('user_team_members')
            ->where('manager_id', $userId)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $memberIds[] = $userId;

        return array_values(array_unique($memberIds));
    }
}
```

Sample URLs:

```http
GET /api/v2/invoices?search=INV-001
GET /api/v2/invoices?mode=aging
GET /api/v2/invoices?mode=unpaid&search=acme
GET /api/v2/invoices?per_page=50&sortby=invoice_date&order=asc
```

> **List reads only.** Filters a `beforeRead` hook adds to the query apply to `GET /{table}` only. `GET /{table}/{id}`, update, delete, restore and force-delete do not read query filters, so a user hidden from a row in the list can still reach it by id. For "only mine", use [`viewOwn`](/guide/feature-permission-own-records), which scopes every operation; for team visibility, also check ownership in `beforeUpdate` / `beforeDelete`, and in `beforeRead` when `$context['type'] === 'show'`.

## Complex Multi-Table Join and Scenario Filtering (`beforeRead`)

When migrating custom RPC list endpoints that require **multi-level joins** (for example `purchase_orders -> purchase_order_items -> products.sku`) or **complex workflow subqueries** (such as multi-step approval scenarios), resolve the matching primary keys in `beforeRead` and inject them via `$request->query->set('id', 'in.(...)')`.

### Why `beforeRead` Instead of a Query-Builder Hook?

In `RecordService::listRecords()`, `beforeRead` executes **before** tenant include verification and **before** the query cache key is computed:

1. `beforeRead` mutates `$request->query`
2. Tenant-scoped include guard checks `$request`
3. Query cache key is generated from `$request` filters
4. `QueryBuilderFiltersUtils::apply()` builds SQL, paginates, and eager-loads `select` relations

Because `beforeRead` rewrites `$request->query` before step 3, any custom search or scenario filter is **automatically part of the query cache key** and works identically across HTTP endpoints, MCP tools, and AI SDK tools.

```php
namespace App\Record\PurchaseOrder;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Sopheak\Core\Attributes\RecordTrigger;

final class PurchaseOrderTriggers
{
    #[RecordTrigger('beforeRead', description: 'Deep item/product SKU search and approval scenario filter')]
    public static function beforeRead(Request $request, string $table, array $context): Request
    {
        if (($context['type'] ?? null) !== 'index') {
            return $request;
        }

        $deepSearch = trim((string) $request->query('deep_search', ''));
        $scenario = trim((string) $request->query('scenario', ''));

        if ($deepSearch === '' && $scenario === '') {
            return $request;
        }

        $request->query->remove('deep_search');
        $request->query->remove('scenario');

        $tenantId = $context['company_id'] ?? $context['tenant_id'] ?? null;

        $query = DB::table('purchase_orders')
            ->where('company_id', $tenantId)
            ->whereNull('deleted_at');

        // Example 1: 2-level relationship join (purchase_order_items -> products.sku)
        if ($deepSearch !== '') {
            $term = '%' . strtolower($deepSearch) . '%';
            $query->where(static function (Builder $q) use ($term, $tenantId): void {
                $q->whereRaw('LOWER(purchase_orders.ref_number) LIKE ?', [$term])
                    ->orWhereExists(static function (Builder $sub) use ($term, $tenantId): void {
                        $sub->select(DB::raw(1))
                            ->from('purchase_order_items as poi')
                            ->join('products as p', 'p.id', '=', 'poi.product_id')
                            ->whereColumn('poi.purchase_order_id', 'purchase_orders.id')
                            ->where('poi.company_id', $tenantId)
                            ->where(static function (Builder $pq) use ($term): void {
                                $pq->whereRaw('LOWER(poi.name) LIKE ?', [$term])
                                    ->orWhereRaw('LOWER(p.sku) LIKE ?', [$term]);
                            });
                    });
            });
        }

        // Example 2: Custom workflow / approval scenario subquery
        if ($scenario === 'action_required') {
            $query->where('is_proceed_scenario', true)
                ->where('is_approved', false);
        }

        $matchingIds = $query->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        // Inject into standard filter pipeline (empty match -> id=in.(0))
        $request->query->set(
            'id',
            'in.(' . ($matchingIds !== [] ? implode(',', $matchingIds) : '0') . ')'
        );

        return $request;
    }
}
```

### Choosing the Right Search Approach

| Use Case | Recommended Solution | Custom Code Needed |
| --- | --- | --- |
| Root columns + 1-level relations (`vendor.display_name`, `items.name`) | `searchable: ['ref_number', 'vendor.display_name', 'items.name']` | None (config only) |
| Dynamic/conditional OR search across 1-level relations | `beforeRead` rewriting `?search=` to `$request->query->set('or', '(...)')` | Small `beforeRead` hook |
| 2+ level deep joins (`items -> product -> sku`) or workflow subqueries | `beforeRead` resolving IDs into `$request->query->set('id', 'in.(...)')` | `beforeRead` hook (reuses standard CRUD pagination, `select`, and cache) |

## Context Quick Map

- `beforeRead` list: context includes `type=index`, `tenant_id`.
- `beforeCreate`: context includes `tenant_id`.
- `beforeUpdate`: context includes `id`, `tenant_id`.
- `beforeDelete`: context includes `id`, `tenant_id`, `record`.
- `afterDelete`: adds `soft_deleted` and `response`.
- `beforeRestore`/`afterRestore`: includes `id`, `tenant_id`, `record`, restore metadata.

## Hooks and Nested Writes

Hook code — table and global triggers (`before*` and `after*`), `customAuditLog`, webhooks, and listeners of `RecordCreated` / `RecordUpdated` / `RecordDeleted` — is trusted app code: nested child writes it makes itself (for example `RecordService::executeCreate('invoices', [..., 'items' => [...]])`) are not checked against the requesting user's child-table permissions. Data a `before*` hook merges into the payload is still checked, because the request's own write runs after the hook returns. `viewOwn` scoping still applies to hook code that reads or writes through `RecordService`, because it follows the authenticated user. See [Nested Writes](/guide/api-nested-and-bulk-operations).

## Best Practices

1. Keep `before*` hooks deterministic and side-effect light.
2. Put external side effects (notifications/webhooks) in `after*` hooks.
3. Prefer validators for user-facing `422` rule errors.
4. Use `request_context` for middleware-derived data (tenant, user, request_id).
5. Keep hook classes domain-scoped (`App\Record\{Domain}\*`) for maintainability.

## Related Docs

- [Configuration and Middleware](/guide/api-config-and-middleware)
- [Validation](/guide/api-validation)
- [Record Type Reference](/guide/api-type-reference-and-examples)
