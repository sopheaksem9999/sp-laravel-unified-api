---
title: "Custom Endpoints Without Eloquent Models"
description: "Build list and write endpoints on DB::table() with applyRequestFilters, the standard envelope, audit events and after-write hooks."
keywords:
  - query builder
  - DB::table
  - custom endpoint
  - applyRequestFilters
  - executeCreate
  - processAfterWriteHooks
  - no eloquent
---

# Custom Endpoints Without Eloquent Models

For apps that keep their data access in `DB::table()` calls (services, triggers, RPC functions) and have no Eloquent models. The [QueryHelpers trait](/guide/api-queryhelpers-trait) is Eloquent-only; everything below works on the Query Builder.

## 1. A list endpoint with the CRUD filter syntax

`applyRequestFilters` is a macro on the Query Builder. It reads `?status=eq.paid&sortby=created_at&limit=20` the same way the CRUD list route does, and returns the rows, the pagination `meta`, and the applied filters.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Sopheak\Core\Services\RecordApiResponseService;

public function invoices(Request $request)
{
    $result = DB::table('invoices')
        ->where('workspace_id', $request->header('X-Tenant-ID'))
        ->applyRequestFilters($request, ignore: ['workspace_code']);

    return RecordApiResponseService::success($result['data'], $result['meta']);
}
```

- The table must be registered (a `RecordTableType` config), because the filter code only accepts columns it knows. An unknown table is not filtered.
- Pass keys that are not columns in `ignore`, or they are read as filters. See [Apply Request Filters](/guide/api-apply-request-filters).
- Return `RecordApiResponseService::success()` / `errorWrapped()`, not `response()->json()`, so clients always get `{ success, error_code, data, meta }`.

## 2. Validate your own input

Table validators (`createValidator`, default validation) run only in the HTTP CRUD pipeline. In your own code, validate first with Laravel's validator:

```php
$data = $request->validate([
    'number' => ['required', 'string'],
    'total' => ['required', 'numeric'],
]);
```

## 3. Write with audit and events

Use `RecordService::executeCreate`, `executeUpdate` and `executeDelete` instead of raw `DB::table()->insert()`. They reject unknown payload fields, process nested relationships, clear the record caches and dispatch `RecordCreated` / `RecordUpdated` / `RecordDeleted`, which is what writes the audit row.

```php
use Sopheak\Core\Services\RecordService;

$created = RecordService::executeCreate('invoices', $data, tenantId: $tenantId);

return RecordApiResponseService::success($created['data'], $created['meta']);
```

A raw `DB::table()` write does none of that: no audit row, no cache clear, no event.

## 4. Hooks and realtime broadcast

The write methods skip `before*`/`after*` triggers, table and global triggers, and the `RecordMutated` realtime broadcast. If other users should see the change live, run the after-write steps yourself:

```php
$outcome = null;
$created = RecordService::executeCreate('invoices', $data, tenantId: $tenantId, outcome: $outcome);

app(RecordService::class)->processAfterWriteHooks($request, 'invoices', 'create', $outcome);
```

The same applies to a table RPC function that writes through `DB::table()`. Announce what you changed with `announce()`, or other connected clients never see it:

```php
DB::table('sprints')->where('id', $sprintId)->update(['status' => 'active']);

app(RecordService::class)->announce($request, 'sprints', 'update', ['id' => $sprintId, 'status' => 'active']);
```

`announce($request, $table, $operation, $row, $tenantId = null)`:

- `$operation` is `create`, `update`, `delete`, `restore` or `upsert`. An unknown table or operation throws.
- `$row` is what the broadcast carries: the primary key plus the changed columns. Hidden columns are stripped before it is sent.
- `$tenantId` defaults to the request's tenant.
- It runs the table's and the global `after*` hooks (and the webhooks delivered through them) and broadcasts `RecordMutated`, when `record.broadcast_events` is on and the table does not set `disableBroadcast`. It does **not** write an audit row; `executeCreate/Update/Delete` do that through their events.
- Announce once per change. A second call is a second broadcast.

## Related Docs

- [Internal methods](/guide/api-internal-methods-core): which write path runs which hooks
- [Apply Request Filters](/guide/api-apply-request-filters)
- [Standard CRUD Operations](/guide/api-crud-operations)
- [Record tenancy](/guide/record-tenancy)
