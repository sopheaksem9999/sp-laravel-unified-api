<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use Sopheak\Core\Types\RecordTableType;

/**
 * Which tables, and which actions of them, MCP agents may see and call.
 *
 * It is a switch for the MCP transports only: a hidden table keeps its HTTP
 * routes, and in-process callers (the AI SDK record tools, whose developer
 * picks the actions in code) do not consult it.
 *
 * `record.mcp.mode`:
 * - `all` (default): every table is exposed unless it sets `mcp: false`.
 * - `allowlist`: only tables that set `mcp: true` are exposed.
 */
final class McpExposure
{
    public const MODE_ALL = 'all';

    public const MODE_ALLOWLIST = 'allowlist';

    /** @var list<string> */
    public const ACTIONS = ['list', 'read', 'create', 'update', 'delete'];

    public static function mode(): string
    {
        return self::MODE_ALLOWLIST === config('record.mcp.mode', self::MODE_ALL) ? self::MODE_ALLOWLIST : self::MODE_ALL;
    }

    /**
     * @param string $action list, read, create, update or delete
     */
    public static function allows(RecordTableType $config, string $action): bool
    {
        if (false === $config->mcp) {
            return false;
        }

        if (null === $config->mcp && self::MODE_ALLOWLIST === self::mode()) {
            return false;
        }

        return null === $config->mcpActions || in_array($action, $config->mcpActions, true);
    }

    /** Whether any action of the table is exposed. */
    public static function visible(RecordTableType $config): bool
    {
        foreach (self::ACTIONS as $action) {
            if (self::allows($config, $action)) {
                return true;
            }
        }

        return false;
    }
}
