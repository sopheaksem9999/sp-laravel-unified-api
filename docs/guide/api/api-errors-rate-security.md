---
title: "Error Responses, Rate Limiting, and Security"
description: "Error response shapes, rate limiting configuration, authentication, authorization, and data protection best practices."
keywords:
  - error responses
  - rate limiting
  - authentication
  - authorization
  - security best practices
---

### Error Responses

#### Standard Success Format

```json
{
  "success": true,
  "error_code": 0,
  "data": {},
  "meta": {
    "request_id": "req_abc123def456"
  }
}
```

#### Standard Error Format

```json
{
  "success": false,
  "error_code": 1000,
  "message": "Validation failed",
  "errors": {
    "email": ["The email field is required."],
    "price": ["The price must be a number."]
  },
  "meta": {
    "request_id": "req_abc123def456"
  }
}
```

`errors` is always an object (`{}` when there are no field errors), and every API error uses this envelope — including an unknown `{table}` (`404`, `10009`) and a throttled request (`429`, with `Retry-After`).

Exceptions thrown inside a table or global function map to their own status: a failed `$request->validate()` / `ValidationException` is `422` with `errors`, `AuthenticationException` is `401`, `AuthorizationException` is `403`, an HTTP exception keeps its status, and an exception whose code is a `4xx` uses it. Anything else is `500`. A function that returns its own `response()->json(['message' => …], 4xx)` keeps `message` at the top level.

`error_code` is a stable, machine-friendly code that complements the HTTP status:

- On success responses it is always the success code.
- On error responses it is derived from the HTTP status (unauthorized, forbidden, not found, validation, server error, etc.), unless a downstream handler explicitly sets `error_code` in its JSON body, in which case that value is preserved.

#### Error Codes

The package uses a fixed set of numeric `error_code` values to make client-side handling and analytics easier. These codes are stable across versions and map to logical error categories:

- `0` – **SUCCESS**: Request completed successfully.
- `10000` – **GENERAL_ERROR**: Generic error when no more specific category applies.
- `10001` – **INVALID_TENANT_ID**: Reserved, not currently returned. A missing tenant header answers `422` with `10004`.
- `10002` – **INVALID_ACCESS**: Unauthorized access (typically HTTP 401) – missing or invalid authentication for the requested resource.
- `10003` – **INVALID_TOKEN**: Authentication token is invalid (bad signature, malformed, or otherwise unusable).
- `10004` – **INVALID_REQUEST**: Request payload or query parameters are invalid (commonly used for validation errors / HTTP 422).
- `10005` – **INVALID_RESOURCE**: Reference to an invalid resource (e.g. invalid foreign key or unsupported table/endpoint).
- `10006` – **INVALID_PERMISSION**: Permission configuration is invalid or inconsistent.
- `10007` – **INVALID_CREDENTIAL**: User credentials are incorrect (login/auth failures).
- `10008` – **PERMISSION_DENIED**: Authenticated user is forbidden from performing this action (typically HTTP 403).
- `10009` – **RESOURCE_NOT_FOUND**: Requested resource cannot be found (table, record, or function – typically HTTP 404).
- `10010` – **INTERNAL_SERVER_ERROR**: Unhandled server-side error (HTTP 500).
- `10011` – **UNKNOWN_ERROR**: Error that cannot be mapped to a known category.
- `10012` – **TENANT_NOT_FOUND**: Tenant does not exist or is not registered.
- `10013` – **TENANT_DISABLED**: Tenant exists but is disabled / suspended.
- `10014` – **NO_TENANT_PMS_ACCESS**: Current user/application has no PMS access for this tenant.
- `10015` – **TOKEN_EXPIRED**: Authentication token is valid but expired.

#### HTTP Status Codes

- `200` - Success
- `201` - Created
- `204` - Deleted (no content)
- `400` - Bad Request
- `401` - Unauthorized
- `403` - Forbidden
- `404` - Not Found
- `422` - Validation Error
- `429` - Rate Limited (throttle middleware)
- `500` - Server Error

#### MCP and AI SDK Tool Errors

The MCP data tools and the AI SDK record tools do not use the HTTP envelope. A refusal is a JSON-RPC error (the AI SDK tools hand the model `{"error": {"code": …, "message": …}}`):

- `-32001` – unauthenticated, unknown table, no tenant resolved, or a `tenantId` argument that does not match the resolved tenant
- `-32002` – forbidden (the same permission decision as the HTTP API)
- `-32601` – unknown tool, a write tool while `record.mcp.read_only` is on, or an action the table's `can*` flag disables

A failed record operation is a tool result with `isError: true` and the message. A database error is never passed through: the client gets `The database rejected the operation.` and the original exception goes to your exception handler (`report()`), so the SQL and its bound values stay in your log.

### Rate Limiting

Different endpoints have different rate limits:

- **API Reads** (`throttle:api-reads`) - GET operations
- **API Writes** (`throttle:api-writes`) - POST, PUT, PATCH, DELETE operations
- **API Functions** (`throttle:api-functions`) - Custom function calls

Rate limits are configurable in your Laravel application's rate limiting configuration.

The Data MCP routes are not in these groups; add a `throttle:` entry to `record.mcp.middleware` to limit them. The Schema MCP route uses `throttle:api-reads`.

#### Per-Table Rate Limits

`config/sp-record.php` accepts a `rate_limits` declaration per table:

```php
'rate_limits' => [
    'users' => [
        'create' => ['limit' => 50, 'decay_minutes' => 1],
        'update' => ['limit' => 100, 'decay_minutes' => 1],
    ],
    'invoices' => [
        'create' => ['limit' => 10, 'decay_minutes' => 1],
    ],
],
```

`record.rate_limits` is only read by `sp-laravel-api:validate`; the package does **not** enforce it. Set limits through the `api-reads`, `api-writes` and `api-functions` rate limiters in your application.

### Security Considerations

### Authentication

- All endpoints require valid JWT tokens unless configured as public
- Tokens should be included in the `Authorization: Bearer {token}` header

### Authorization

- Every non-public table action needs a permission — by default `{action}:{pmsName}` (`view:invoice`, `create:invoice`, …); a table without a `pmsName` needs only an authenticated user. A `permissions.super_admin_callback` super admin passes; otherwise a custom `record.authorization` handler decides when configured, else Laravel's Gate, which the [built-in permission module](/guide/feature-permission) answers when `permissions.enabled`. REST, MCP, the AI SDK tools and nested child writes share this decision.
- Tenant isolation on tables with `hasTenantId: true` when `record.enable_tenant_id` is on ([Record Tenancy](/guide/record-tenancy)).
- `viewOwn:{pmsName}` restricts a user to their own rows on every read and write ([Own-Records Scoping](/guide/feature-permission-own-records)).
- Nested child writes need the child table's own permission ([Nested Writes](/guide/api-nested-and-bulk-operations)).

### Data Protection

- Automatic SQL injection prevention
- Input validation and sanitization
- Audit trail for all operations
- Configurable field exclusion for sensitive data

### Best Practices

- Use HTTPS in production
- Implement proper CORS policies
- Monitor rate limits and adjust as needed
- Regularly review audit logs
- Keep JWT secrets secure and rotate them periodically

