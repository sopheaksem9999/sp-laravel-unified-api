<?php

declare(strict_types=1);

namespace Sopheak\Core\Support;

/**
 * The names the package used before SPAPI-147 renamed it to `sp-api`.
 *
 * This is the one place those names live, so the backward-compatibility
 * fallbacks are deliberate and greppable, and a test can assert nothing else
 * in src/, resources/, routes/ or config/ still uses them.
 */
class LegacyNames
{
    /** Config namespace (and config file stem) before the rename. */
    public const CONFIG_NAMESPACE = 'sp-laravel-api';

    /** Config file name a host may still have published. */
    public const CONFIG_FILE = 'sp-laravel-api.php';

    /** View namespace. */
    public const VIEW_NAMESPACE = 'sp-laravel-api';

    /** vendor:publish tags, keyed by the suffix shared with the sp-api-* tags. */
    public const PUBLISH_TAG_PREFIX = 'sp-laravel-api-';

    /** `.mcp.json` server key written by earlier versions. */
    public const MCP_SERVER_KEY = 'sp-laravel-api';

    /** laravel/mcp local server handles registered by earlier versions. */
    public const MCP_LOCAL_DATA_SERVER = 'sp-laravel-api';

    public const MCP_LOCAL_SCHEMA_SERVER = 'sp-laravel-api-schema';

    /** Agent skill directory and rules file installed by earlier versions. */
    public const SKILL_DIR = 'sp-laravel-api-development';

    public const RULES_FILE = 'sp-laravel-api.md';

    /**
     * serverInfo.name an MCP client sees on `initialize`. It is part of the wire
     * contract (clients and the shared Rust/JS fixtures may key on it), so it is
     * deliberately not renamed.
     */
    public const MCP_SERVER_INFO_NAME = 'sp-laravel-api-mcp';

    /**
     * The view to render for a package view that a host may have overridden.
     *
     * Laravel looks for an override only under the namespace a view is requested by
     * (`resources/views/vendor/{namespace}/`), so `sp-api::name` never sees an override a host
     * published before the SPAPI-147 rename, under `vendor/sp-laravel-api/`. An override under
     * the new name wins; else one under the old name is used; else the packaged view.
     */
    public static function view(string $name): string
    {
        $paths = (array) config('view.paths', []);
        $overridden = static function (string $namespace) use ($paths, $name): bool {
            foreach ($paths as $path) {
                foreach (['.blade.php', '.php'] as $extension) {
                    if (is_file(rtrim((string) $path, '/\\') . '/vendor/' . $namespace . '/' . str_replace('.', '/', $name) . $extension)) {
                        return true;
                    }
                }
            }

            return false;
        };

        if (!$overridden('sp-api') && $overridden(self::VIEW_NAMESPACE)) {
            return self::VIEW_NAMESPACE . '::' . $name;
        }

        return 'sp-api::' . $name;
    }
}
