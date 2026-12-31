---
title: "Versions"
description: "Release history and version information for the sp-laravel-api package."
keywords:
  - versions
  - release history
  - changelog
  - semver
---

# Versions

The package follows [Semantic Versioning](https://semver.org) (MAJOR.MINOR.PATCH).

- **Current version:** `2.6.1` (2026-12-31)
- **Installation:** `composer require sopheak/sp-laravel-api`
- **Full details:** see the [Changelog](/changelog)

## Release History

| Version | Date | Highlights |
|---------|------|------------|
| [2.6.1](/changelog#261---2026-12-31) | 2026-12-31 | Permission caching and empty JSON objects in cached record responses with PHP object deserialization disabled |
| [2.6.0](/changelog#260---2026-12-24) | 2026-12-24 | MCP attachment folder, move and delete tools, and `replace_old` for folder uploads |
| [2.1.0](/changelog#210---2026-12-05) | 2026-12-05 | Opt-in MCP attachment tools; security: every attachment HTTP function now requires the matching `attachment` permission, and HTTP direct upload blocks dangerous types |
| [2.0.0](/changelog#200---2026-12-04) | 2026-12-04 | Requires PHP 8.3 or later, adds Pun format and lint checks, and keeps the deprecated `legacy` MCP driver as the default |
| [1.2.6](/changelog#126---2026-12-04) | 2026-12-04 | The package can be installed on PHP 8.2 again: `intervention/image` is allowed as `^3.0\|^4.0` (4.x needs PHP 8.3), and the attachment image code works with both |
| [1.2.5](/changelog#125---2026-12-04) | 2026-12-04 | `sp-laravel-api:make-record-table` and `sp-laravel-api:generate-record-tables-from-db` (and `record`, `generate-all-configs`) can be run on the oldest supported Laravel (12.x up to at least 12.74): aliases are declared with `$aliases` |
| [1.2.4](/changelog#124---2026-12-04) | 2026-12-04 | The `pgsql.tenant` middleware no longer fails on PostgreSQL (all modes use `set_config`), and the `tenant_isolation` policy tolerates an empty `app.tenant_id` (`NULLIF`): re-run `sp-laravel-api:enable-pgsql-rls` to replace an existing policy |
| [1.2.3](/changelog#123---2026-12-01) | 2026-12-01 | An attachment list no longer fails with a 500 when the `select` leaves out `path` or `disk`: the row gets the API `/view` URL, and a disk that cannot build a direct URL falls back to it |
| [1.2.2](/changelog#122---2026-11-30) | 2026-11-30 | A JSON or JSONB column takes its document as an array or a JSON-encoded string (arrays no longer fail the insert), `record.json_columns.accept_strings`, and an empty JSON object is read back as `{}` instead of `[]` |
| [1.2.1](/changelog#121---2026-11-30) | 2026-11-30 | A version conflict on a single update shows `current_record` the way `GET` does, an unusable `If-Match` now refuses the update (`412`) instead of being ignored, the MCP list tool describes cursor paging, docs for turning an `sp-jwt-auth` API key into an `McpPrincipal` |
| [1.2.0](/changelog#120---2026-11-30) | 2026-11-30 | `ETag` / `If-Match` for `versionColumn` tables, RPC functions with path parameters as MCP and AI SDK tools, `make-mcp-tool` / `make-mcp-resource` / `make-mcp-prompt` commands, OpenAPI 409, bundled agent guidance for 1.1.0 and 1.2.0, re-runnable `enable-pgsql-rls` |
| [1.1.0](/changelog#110---2026-11-29) | 2026-11-29 | MCP controls (per-table `mcp` / `mcpActions` / `record.mcp.mode`, `McpPrincipal` key scopes and a per-key rate limit, custom tools, resources and prompts, RPC functions as MCP and AI SDK tools), optimistic concurrency (`versionColumn` / `expected_version`, 409), JSON Merge Patch writes (`writeMode: 'merge'`), `RecordService::announce()`, `applyRequestFilters(ignore:)`, the tenant-scope test trait `AssertsTenantScopedFunctions`, RLS coverage check in `validate`, legacy MCP driver removal moved to 2.0.0. Behavior change: `unauthorized()`, `forbidden()` and `notFound()` now return the standard envelope |
| [1.0.0](/changelog#100---2026-11-09) | 2026-11-09 | Typed config definitions (`RecordColumnType`, `RecordSchemaType`, `RecordTablePermissionType`, `RecordComputedAttributeType`, `RecordCastType`, `RecordCastEnum`, `RecordTriggerHookEnum`, `RecordValidatorHookEnum`), `sync-record-columns` enum generation & constructor argument order preservation, restored Laravel Boost auto-discovery |
| [0.5.10](/changelog#0510---2026-11-08) | 2026-11-08 | Pinned Semgrep container image (`semgrep/semgrep:1.184.0`), pinned Gitleaks Action commit SHA, static checkout branch targets in release automation |
| [0.5.09](/changelog#0509---2026-11-07) | 2026-11-07 | SSRF HTTP redirect hardening, MIT License adoption & LICENSE file, containerized Semgrep SAST runner, workflow_run fork security hardening, beta release throttling, CODEOWNERS governance, Symfony upstream CVE patches |
| [0.5.08](/changelog#0508---2026-10-28) | 2026-10-28 | Automated CHANGELOG notes extraction in GitHub Release workflow (`--notes-file` + `--generate-notes`), compact Client SDK table in README |
| [0.5.07](/changelog#0507---2026-10-28) | 2026-10-28 | Security hardening (SSRF guard on webhooks and scalar login, tenant upsert scoping, hidden column filter isolation, PDO pivot bindings, attachment upload allowlist, RPC fail-closed auth, symfony/yaml CVE fix), official client SDKs (Flutter pub.dev & TypeScript npm), Trail code graph & Clef auto-triage |
| [0.5.06](/changelog#0506---2026-10-26) | 2026-10-26 | Audit stats/timeline pinned to the request tenant, webhook secret write-only, function errors keep their status (422/403/404), attachment URLs carry `rpc`, `attachment_ids[]` linking, exact `eq` with commas and quoted list items, `not.` on contains/starts_with/ends_with/date_*, default page size 25, error envelope for unknown table and 429 |
| [0.5.05](/changelog#0505---2026-10-24) | 2026-10-24 | Cursor pagination: `select=` without the paging column, `direction=prev`, and `last_cursor` fixed; new `meta.prev_cursor` / `meta.next_cursor` |
| [0.5.04](/changelog#0504---2026-10-03) | 2026-10-03 | AI SDK record tools, opt-in `laravel/mcp` driver, MCP/AI tools run record hooks and validators; security: nested child writes need the child permission, tenant-bound relationship filters, includes and cache, viewOwn in queued bulk jobs, permission checks through Laravel Gate |
| [0.5.03](/changelog#0503---2026-09-30) | 2026-09-30 | SQL injection via X-Tenant-ID in relationship includes, viewOwn enforced on by-id reads/writes/relationships/cache, nested writes scoped by child tenant and owner, audit rows keep actor/IP/agent (queued and service-level CRUD) |
| [0.5.02](/changelog#0502---2026-09-27) | 2026-09-27 | MCP tenant isolation (cross-tenant read/write leak), integer tenant IDs in audit logging, userstamps honour the configured auth guard, bulk paths in OpenAPI |
| [0.5.01](/changelog#0501---2026-09-19) | 2026-09-19 | Bulk endpoints accept their documented `{"data": [...]}` / `{"ids": [...]}` request bodies |
| [0.4.99](/changelog#0499---2026-09-17) | 2026-09-17 | Extract enum values in `SyncRecordColumnsCommand`, sanitize `columnHiddens` in single-record reads and relational subqueries |
| [0.4.98](/changelog#0498---2026-09-07) | 2026-09-07 | Opt-in OpenAPI realtime metadata, application OpenAPI contributions, agentic MCP structured output |
| [0.4.97](/changelog#0497---2026-09-06) | 2026-09-06 | Optional `audit.filter` mutation policy, `AuditLogService::insertAuditLogWithContext()` |
| [0.4.96](/changelog#0496---2026-08-21) | 2026-08-21 | `viewOwn` owner-column resolution (`ownerColumn` + `own_records_owner_columns`), `created_by_id` no longer rewritten on update |
| [0.4.95](/changelog#0495---2026-08-18) | 2026-08-18 | Disabled auto-creation of agent assets in Boost, introduced `sp-laravel-api:agent` on-demand command |
| [0.4.94](/changelog#0494---2026-08-18) | 2026-08-18 | Caching opt-in per table/function (`disableCache` defaults `true`), `httpMethod` enum validation, `public` deprecated |
| [0.4.93](/changelog#0493---2026-08-17) | 2026-08-17 | Direct upload, S3/R2 multipart upload, signed private preview URLs |
| [0.4.92](/changelog#0492---2026-08-16) | 2026-08-16 | Cursor pagination fixes (sort/cursor alignment, composite cursor token) |
| [0.4.91](/changelog#0491---2026-08-16) | 2026-08-16 | — |
| [0.4.90](/changelog#0490---2026-08-15) | 2026-08-15 | — |
| [0.4.89](/changelog#0489---2026-08-14) | 2026-08-14 | — |
| [0.4.88](/changelog#0488---2026-08-13) | 2026-08-13 | — |
| [0.4.87](/changelog#0487---2026-08-12) | 2026-08-12 | — |
| [0.4.86](/changelog#0486---2026-08-12) | 2026-08-12 | — |

## Upgrade Path

Upgrades within the same major version (0.4.x) are backward compatible. For
breaking changes and migration steps, see:

- [Upgrade 0.4.80 → 0.4.82](/getting-started/upgrade-0.4.80-to-0.4.82)
- [Changelog](/changelog) — all changes since 0.4.86
