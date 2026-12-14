<?php

declare(strict_types=1);

namespace Sopheak\Core\Support;

/**
 * Writes the package's `.mcp.json` server entry under the `sp-api` key and
 * migrates an entry an earlier version wrote under the old key, so the file
 * never ends up holding both.
 */
final class McpJsonMigrator
{
    /**
     * @param array<string, mixed> $servers the `mcpServers` map
     * @param array<string, mixed> $entry   the entry to store under `sp-api`
     *
     * @return array<string, mixed>
     */
    public static function upsert(array $servers, array $entry): array
    {
        $result = [];
        $placed = false;

        foreach ($servers as $key => $value) {
            if ($key === 'sp-api' || $key === LegacyNames::MCP_SERVER_KEY) {
                // Keep the position of whichever came first.
                if (!$placed) {
                    $result['sp-api'] = $entry;
                    $placed = true;
                }

                continue;
            }

            $result[$key] = $value;
        }

        if (!$placed) {
            $result['sp-api'] = $entry;
        }

        return $result;
    }
}
