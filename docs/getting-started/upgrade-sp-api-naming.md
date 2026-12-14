---
title: "Upgrade: the sp-api name (SPAPI-147)"
description: "How to move a host app from the sp-laravel-api config key, config file, MCP server key and agent files to sp-api. Nothing breaks if you do nothing."
keywords:
  - upgrade
  - configuration
  - sp-api
  - mcp
  - agent skill
  - vendor:publish
---

# Upgrade: the `sp-api` name

The package now names itself `sp-api` everywhere it used `sp-laravel-api`: the config
namespace and file, the `vendor:publish` tags, the `.mcp.json` server key, the agent skill
and rules files, and log prefixes. **Nothing breaks if you do nothing**: every old name keeps
working as a fallback. Migrate when convenient.

## Config

| Before | After |
|---|---|
| `config('sp-laravel-api.auth.guard')` | `config('sp-api.auth.guard')` |
| `config/sp-laravel-api.php` | `config/sp-api.php` |
| `php artisan vendor:publish --tag=sp-laravel-api-config` | `--tag=sp-api-config` |
| `--tag=sp-laravel-api-migrations`, `--tag=sp-laravel-api-agent` | `--tag=sp-api-migrations`, `--tag=sp-api-agent` |

Precedence, key by key: **packaged defaults < legacy `sp-laravel-api` values < `sp-api` values**.
If your app still has `config/sp-laravel-api.php` (or sets `sp-laravel-api.*` before the
package's provider registers), those values are honoured and the new key wins when both set
the same key. After boot the resolved values are mirrored back onto `sp-laravel-api`, so code
that reads the old key sees the same result as the new one.

Notes:

- A legacy value set at runtime **after** the providers have registered (for example
  `config(['sp-laravel-api.x' => 1])` inside a test) is not folded into `sp-api`; set `sp-api.x`.
- The legacy tags still publish the same files, so existing scripts keep working. Publishing
  writes `config/sp-api.php` with the packaged defaults, which then wins over a customised
  `config/sp-laravel-api.php`; `sp-api:setup` refuses to do this unless you pass `--force`, and
  so does a direct `php artisan vendor:publish --tag=sp-api-config` (or `--tag=sp-laravel-api-config`):
  while an old-named config (`config/sp-laravel-api.php`, `config/record.php`, ...) is present, the
  sp-* file that would shadow it is skipped with a warning, the other files are published, and
  `--force` publishes everything. Only `--tag` and `--provider` runs of `vendor:publish` from the command
  line are guarded; copying the file by hand is not.
- `sp-api:validate` warns when `config/sp-laravel-api.php` and `config/sp-api.php` both exist,
  because the latter wins every key both set.
- With `php artisan config:cache` the merged result is what is cached: the packaged defaults are not
  merged again at runtime, so run `config:cache` again after upgrading the package or changing either file.
- `sp-api:validate` reports `Deprecated config filename: config/sp-laravel-api.php` once per run.
  Nothing is logged on requests.
- Environment variables are unchanged (`SP_LARAVEL_API_AUTH_GUARD`, `SP_SUPPRESS_CONFIG_RENAME_NOTICE`, ...).

To migrate:

```bash
git mv config/sp-laravel-api.php config/sp-api.php
# then replace config('sp-laravel-api.…') in your code with config('sp-api.…')
php artisan sp-api:validate
```

## MCP server key and agent files

`php artisan sp-api:agent` and `sp-api:boost` write the `.mcp.json` entry under `sp-api`. An
existing `sp-laravel-api` entry is migrated to `sp-api` in place (other servers and ordering are
kept; the file never holds both).

`sp-api:agent` installs `.agents/skills/sp-api-development/SKILL.md` and
`.agents/rules/sp-api.md`. Files from the old names are moved to the new names with your edits
kept. With `--force` the packaged files replace them and the old ones are removed. If both
old and new already exist and you do not pass `--force`, the new files win and a warning tells you
the old ones are still there.

The stdio server handles (`php artisan mcp:inspector sp-api` and `sp-api-schema`) are registered
under the old names too, and the `/api-docs` view is also available under the `sp-laravel-api::` view
namespace. A host override of that page at `resources/views/vendor/sp-laravel-api/scalar.blade.php` is
still used by `/api-docs`; an override at `resources/views/vendor/sp-api/scalar.blade.php` wins when both exist.

## What did not change

The composer package (`sopheak/sp-laravel-api`), repository and docs-site URLs, the PHP namespace
and provider class names, the `sp-laravel-api:*` command aliases (SPAPI-145), and the MCP
`initialize` `serverInfo.name` (`sp-laravel-api-mcp`, part of the wire contract).
