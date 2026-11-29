---
title: "Apply Request Filters (Builder Macro)"
description: "Apply dynamic CRUD filters/pagination to any Query Builder via the applyRequestFilters macro."
keywords:
  - applyRequestFilters
  - builder macro
  - query filtering
  - custom endpoint filtering
  - eloqueent
---

# Apply Request Filters (Builder Macro)

The package extends Laravel's `Illuminate\Database\Query\Builder` with a macro `applyRequestFilters`. This is the same filtering/pagination mechanism used by the record CRUD endpoints when listing records.

```php
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Sopheak\Core\Services\RecordApiResponseService;

public function index(Request $request)
{
    // Start with any base query
    $query = DB::table('invoices')->where('active', true);

    // Apply filters from request (e.g. ?status=eq.paid&sortby=created_at)
    $result = $query->applyRequestFilters($request);

    // Same envelope as the CRUD endpoints: { success, error_code, data, meta }
    return RecordApiResponseService::success($result['data'], $result['meta']);
}
```

The `applyRequestFilters` method returns an array containing:

- `data`: The result set
- `meta`: Pagination metadata
- `headers`: Response headers
- `filters`: Applied filters
- `request`: The request object (a copy without the `ignore` keys when you pass any)
- `cursor_meta`: Cursor pagination metadata (if applicable)

**Builder macro signature:**

```php
public function applyRequestFilters(
    \Illuminate\Http\Request $request,
    bool $isArray = true,
    string $orderBy = 'id',
    mixed $tenantId = null,
    array $ignore = []
): array
```

`$tenantId` is the tenant value to scope by. When it is `null`, the value is resolved from the request the same way the CRUD endpoints do it.

Because the macro has named parameters, you can also call it using named arguments (PHP 8+):

```php
$result = DB::table('invoices')->applyRequestFilters(
    request: $request,
    isArray: true,
    orderBy: 'created_at',
    tenantId: $companyId,
);
```

## Ignoring request keys

Every request key that is not a pagination control is read as a column filter. Pass keys that are not filters, such as a routing value or a filter that belongs to another table, in `ignore` so they are never applied:

```php
// ?workspace_code=acme&status=eq.paid
$result = DB::table('invoices')->applyRequestFilters(
    $request,
    ignore: ['workspace_code'],
);
```

An ignored key is dropped from the query string, the form body and the JSON body of the copy the macro works on. Your original `$request` is not changed. If the key is also a real column, that column is not filtered either, because you asked to ignore it.

## Related Docs

- [Standard CRUD Operations](/guide/api-crud-operations) — the same filter/sort/pagination syntax
- [QueryHelpers Trait](/guide/api-queryhelpers-trait) — the Eloquent-only trait for custom ORM endpoints
- [Pagination Module](/guide/module-pagination)
