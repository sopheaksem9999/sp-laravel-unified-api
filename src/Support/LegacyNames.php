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
}
