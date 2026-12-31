---
title: "Built-in Role/Permission"
description: "Built-in role/permission system overview: Spatie-compatible API, config, auto-registration from config/sp-record.php, architecture, auth flow, super-admin bypass, and tables."
keywords:
  - permission
  - role
  - authorization
  - assignRole
  - givePermissionTo
  - hasPermissionTo
  - PermissionRegistrar
  - auto-registration
  - access control
  - gate
  - super admin
---

# Built-in Role/Permission System

The package ships an **optional** built-in role/permission system at `Sopheak\Core\Authorization`. It is disabled by default — existing apps see zero change.

When enabled, it answers permissions through Laravel's Gate — so `$user->can()`, `@can`, `authorize()` and Telescope's Gate watcher all see the same decisions the API makes — and it auto-registers permissions from `config/sp-record.php`, caches resolved permissions per user via a version-based cache key, and provides a Spatie-compatible developer API. See [Laravel Gate, `@can` and Telescope](#laravel-gate-can-and-telescope).

Permission names are cached as arrays, including when Laravel's `cache.serializable_classes` is `false`. Changes made through the package invalidate the cache. Direct database changes can take up to `permissions.cache_ttl` (one hour by default) to apply.

```mermaid
flowchart TB
    subgraph Config["Configuration Layer"]
        RP["config/sp-permissions.php"]
        RR["config/sp-record.php<br/>(pmsName + can* flags)"]
    end

    subgraph Runtime["Runtime Layer"]
        PR["PermissionRegistrar<br/>Gate registration + cache + auto-register"]
        PS["PermissionService<br/>Business logic helpers"]
    end

    subgraph Models["Model Layer"]
        PM["Permission Model<br/>saved/deleted → invalidate cache"]
        RM["Role Model<br/>saved/deleted → invalidate cache<br/>deleting → block system roles"]
    end

    subgraph Trait["Trait Layer"]
        HR["HasRoles Trait<br/>assignRole / givePermissionTo<br/>hasPermissionTo / getAllPermissions<br/>tenant-scoped morphToMany"]
    end

    subgraph Integration["Integration Points"]
        HCH["HasControllerHelpers<br/>auth flow"]
        MSS["Mcp\\ToolExecutor<br/>auth flow (MCP + AI SDK)"]
    end

    subgraph Storage["Data Store"]
        SP["sp_permissions"]
        SR["sp_roles"]
        SRP["sp_role_permissions"]
        SMR["sp_model_has_roles"]
        SMP["sp_model_permissions"]
    end

    RP -->|"singleton"| PR
    RR -->|"autoRegisterFromConfig()"| PR
    PR -->|"before() hook"| Gate
    PR -->|"cache version key"| Cache
    PM -->|"saved/deleted"| PR
    RM -->|"saved/deleted"| PR
    RM -->|"deleting (is_system)"| X["RuntimeException"]
    HR -->|"morphToMany"| SMR
    HR -->|"morphToMany"| SMP
    HR -->|"forgetAllCachedPermissions()"| PR
    HR -->|"getAllPermissions()"| PR
    PR -->|"getPermissions()"| Cache
    PR -->|"query"| Storage
    HCH -->|"authorizeAction() → PermissionUtils::actionDecision()"| Gate
    MSS -->|"authorizeAction() → PermissionUtils::actionDecision()"| Gate
    Gate -->|"answerAbility() → hasPermissionTo()"| HR
```

## Configuration

### Enable

```bash
SP_PERMISSION_ENABLED=true
```

Or in `config/sp-permissions.php` (`config/permissions.php` on a project that
has not renamed its config files yet — both load under the `permissions` key):

```php
'enabled' => true,
```

### Full Config Reference

```php
// config/sp-permissions.php (published after php artisan vendor:publish --tag=sp-api-config)
return [
    'enabled'                 => env('SP_PERMISSION_ENABLED', false),
    'auto_register'           => env('SP_PERMISSION_AUTO_REGISTER', true),
    'auto_register_functions' => env('SP_PERMISSION_AUTO_REGISTER_FUNCTIONS', true),
    'cache_ttl'               => env('SP_PERMISSION_CACHE_TTL', 3600),
    'tenant_scoped'           => env('SP_PERMISSION_TENANT_SCOPED', false),
    'super_admin_callback'    => null, // fn ($user) => $user->tokenCan('super-admin') || $user->is_admin,
    'migrate_from_legacy'     => env('SP_PERMISSION_MIGRATE_FROM_LEGACY', false),
];
```

### Auto-Registration

When `auto_register = true`, the system scans **every table** in `config/sp-record.php` on boot and creates permissions based on `pmsName` + `can*` flags:

| Config Flag | Permission Created |
|-------------|-------------------|
| `pmsName: 'invoice'`, `canRead: true` | `view:<separator>invoice` |
| `pmsName: 'invoice'`, `canCreate: true` | `create:<separator>invoice` |
| `pmsName: 'invoice'`, `canUpdate: true` | `update:<separator>invoice` |
| `pmsName: 'invoice'`, `canDelete: true` | `delete:<separator>invoice` |

Custom `permissions` maps on `RecordTableType` are also registered — either via `new RecordTablePermissionType(read: 'view_invoice', ...)` or the array form `['read' => 'view_invoice']` (see [Per-Action Permission Map](/guide/api-type-reference-and-examples#per-action-permission-map)).

### Config Hash Boot Optimization

`PermissionRegistrar::autoRegisterFromConfig()` computes a hash of relevant table config fields (`pmsName`, `canRead`, `canCreate`, `canUpdate`, `canDelete`, `permissions`, function `pmsName` entries) and caches it. On subsequent boots, if the hash matches, the entire registration loop is skipped — avoiding N+1 `firstOrCreate` queries on every request when config is unchanged.

## Architecture

### Component Overview

| Component | Namespace | Responsibility |
|-----------|-----------|----------------|
| `PermissionRegistrar` | `Sopheak\Core\Authorization` | Gate registration, user-level permission cache, config-driven auto-registration, version-based cache invalidation |
| `PermissionService` | `Sopheak\Core\Authorization` | Business logic helpers for permission/role queries and management |
| `Permission` (Model) | `Sopheak\Core\Authorization\Models` | Permission entity with `roles()` BelongsToMany; fires `saved`/`deleted` → invalidate cache |
| `Role` (Model) | `Sopheak\Core\Authorization\Models` | Role entity with `permissions()` BelongsToMany; fires `saved`/`deleted` → invalidate cache; `deleting` → blocks system role deletion |
| `HasRoles` (Trait) | `Sopheak\Core\Authorization\Traits` | Spatie-compatible trait: 16 public methods for role/permission assignment and querying; tenant-scoped morphToMany |

### Auth Flow

```mermaid
sequenceDiagram
    participant C as Controller
    participant HCH as HasControllerHelpers
    participant PU as PermissionUtils
    participant Gate
    participant PR as PermissionRegistrar
    participant Cache
    participant DB

    C->>HCH: authorizeAction(table, action)
    HCH->>PU: actionDecision(user, table, action)
    PU->>PU: public table/action → allowed
    PU->>PU: no user → unauthenticated (401)
    PU->>PU: no pmsName → allowed
    PU->>PU: super_admin_callback(user) → allowed
    alt record.authorization set
        PU->>PU: handler(user, perm, table, action)
    else default
        PU->>Gate: forUser(user)->allows(perm)
        opt permissions.enabled = true
            Gate->>PR: before hook: answerAbility(user, perm)
            PR->>Cache: Read permission names by user and cache version
            alt cache miss
                PR->>DB: sp_model_has_roles + sp_role_permissions<br/>+ sp_model_permissions
            end
            PR-->>Gate: true, or null (app abilities/policies decide)
        end
        Gate-->>PU: bool
    end
    PU-->>HCH: allowed / unauthenticated / forbidden
    HCH-->>C: 401 / 403 or continue
```

### Cache Invalidation Flow

```mermaid
flowchart LR
    subgraph Triggers["Cache Invalidation Triggers"]
        A["HasRoles::assignRole()"]
        B["HasRoles::removeRole()"]
        C["HasRoles::syncRoles()"]
        D["HasRoles::givePermissionTo()"]
        E["HasRoles::revokePermissionTo()"]
        F["HasRoles::syncPermissions()"]
        G["Permission::saved event"]
        H["Permission::deleted event"]
        I["Role::saved event"]
        J["Role::deleted event"]
    end

    subgraph Action["Action"]
        K["PermissionRegistrar::forgetAllCachedPermissions()<br/>(increment version counter)"]
    end

    subgraph Effect["Effect"]
        L["Next getPermissions() call<br/>misses cache (version mismatch)"]
        M["Re-queries DB and caches<br/>under new version key"]
    end

    A --> K
    B --> K
    C --> K
    D --> K
    E --> K
    F --> K
    G --> K
    H --> K
    I --> K
    J --> K
    K --> L
    L --> M
```

## Super-Admin Bypass

Users who should have **unrestricted access** (e.g., root admins, Passport `super-admin` scope) can bypass the entire permission check without assigning every permission explicitly.

Configure a callback in `config/sp-permissions.php`:

```php
'super_admin_callback' => fn ($user) => $user->tokenCan('super-admin') || $user->is_admin,
```

The callback receives the authenticated user and **must return `bool`**. When `true`, `authorizeAction()` returns immediately — no DB queries for roles/permissions are executed. The same bypass applies to the MCP and AI SDK tools and to nested child writes, and a super admin is never restricted by `viewOwn:*`.

```php
// Default: null — all users must have explicit permissions
'super_admin_callback' => null,
```

The callback runs **after** authentication and permission name resolution but **before** the permission lookup loop. This means:
- Unauthenticated requests still get 401 (bypass only applies after `auth()->user()` resolves)
- Permission names are still resolved (for logging/debugging), but checking is skipped
- No Gate/DB queries are executed for bypassed users

### Example: Passport + Admin Flag

```php
'super_admin_callback' => function ($user) {
    // Passport token scope
    if ($user->tokenCan('super-admin')) {
        return true;
    }

    // Application-level admin flag
    if (!empty($user->is_admin)) {
        return true;
    }

    return false;
},
```

### Example: Check via Role Model

```php
use Sopheak\Core\Authorization\Models\Role;

'super_admin_callback' => function ($user) {
    return $user->hasRole('super-admin');
},
```

> **Note:** The role-based example above queries the DB every request — it partially defeats the purpose of the bypass. Prefer scope/attribute-based checks when possible.

`$user->can()` and `@can` honour the callback too, for the package's own permissions (names in `sp_permissions`) only. Your app's other abilities and policies are not bypassed — add your own `Gate::before` if you want that.

## Laravel Gate, `@can` and Telescope

With `permissions.enabled`, the package registers one `Gate::before` hook once the app has booted. It answers every check at the moment it runs:

- **true** when the user holds the permission — directly or through a role — or is a `super_admin_callback` super admin and the ability is a package permission.
- **null** otherwise, so your own `Gate::define()` abilities, policies and Gate callbacks decide. An ability nobody defines is denied.

The package's API, MCP, AI SDK and `viewOwn` checks go through the same Gate, so:

- Telescope's **Gate** tab records every API permission check (`view:invoice`, `viewOwn:invoice`, …) with its result.
- `$user->can('view:invoice')` and `@can('view:invoice')` always agree with the API, including for a permission created after boot — no restart of Octane, queue or Horizon workers needed.
- An ability your app defines under a package permission name is no longer overwritten at boot.

Your app's Gate callbacks apply to API decisions. A `Gate::before` registered in `AuthServiceProvider::boot()` runs ahead of the package's hook, so it can grant or deny a package permission (return `true` / `false`, or `null` to leave it to the package). A `Gate::after` sees the final result.

Package permissions are answered by the hook, not defined one by one, so `Gate::has('view:invoice')` is `false` for them. A custom `record.authorization` handler replaces Gate for API decisions entirely; those checks do not appear in Telescope's Gate tab.

## Tables

Five tables are created by the migration `2026_05_13_000000_create_sp_permissions_tables.php`:

| Table | Purpose |
|-------|---------|
| `sp_permissions` | Permission registry (id, name, group, guard_name, description) |
| `sp_roles` | Role definitions (id, name, key, guard_name, description, is_system, is_master, is_default, tenant_id*) |
| `sp_role_permissions` | Role ↔ Permission pivot (role_id, permission_id, tenant_id*) |
| `sp_model_has_roles` | Polymorphic model ↔ Role pivot (model_type, model_id, role_id, tenant_id) |
| `sp_model_permissions` | Polymorphic model ↔ Permission pivot (model_type, model_id, permission_id, tenant_id) |

`sp_permissions` and `sp_roles` are auto-exposed as CRUD endpoints via `RecordTableType`:
- `sp_permissions`: `canCreate: false` (auto-registered), `canUpdate: true`, `canDelete: false`
- `sp_roles`: `canCreate: true`, `canUpdate: true`, `canDelete: true`

*`tenant_id` is only added when `record.enable_tenant_id = true`.

## Validating Setup

```bash
php artisan sp-api:validate
```

The validation command checks for:
- `sp_*` permission tables exist
- Permission system enabled/disabled status
- Detection of legacy permission tables with migration hint

## Related Docs

- [Permission API Reference](/guide/feature-permission-api-reference) — PermissionRegistrar / PermissionService / HasRoles, cache, tenant scoping, legacy migration, usage
- [Own-Records Scoping (viewOwn)](/guide/feature-permission-own-records) — restrict every read and write to the user's own rows
- [PostgreSQL Row-Level Security](/guide/feature-permission-rls) — RLS defense-in-depth
- [Userstamps](/guide/feature-userstamps) — the `created_by_id`/`last_updated_by_id` audit columns own-records scoping reads
