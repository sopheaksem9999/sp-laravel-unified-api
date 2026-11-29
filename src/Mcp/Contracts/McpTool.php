<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Contracts;

/**
 * An MCP tool the app adds next to the generated CRUD tools. List the class in
 * `record.mcp.tools`; it is resolved through the container.
 *
 * It runs through the same gates as a data tool:
 * - `record.mcp.read_only` hides and refuses it when {@see self::changesData()};
 * - a key's scopes apply (data-changing tools need the write scope);
 * - {@see self::permission()} is checked for the signed-in user;
 * - a database error answers a generic message, and a validation error answers
 *   a tool error.
 *
 * The tenant is the request's, never an argument: resolve it with
 * `RecordUtils::resolveTenantIdFromRequest(request())` and scope your queries.
 */
interface McpTool
{
    /** Unique tool name. It must not collide with a built-in tool (`list_{table}`, `sp_api_*`, ...). */
    public function name(): string;

    public function description(): string;

    /**
     * JSON Schema for the arguments.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * JSON Schema for the structured result, or null for a plain object.
     *
     * @return array<string, mixed>|null
     */
    public function outputSchema(): ?array;

    /** True when a call writes data: it needs the write scope and is hidden in read-only mode. */
    public function changesData(): bool;

    /**
     * The permission the signed-in user needs, decided exactly like a table's,
     * or null when the tool does its own checking.
     *
     * @return array{resource: string, action: string}|null
     */
    public function permission(): ?array;

    /**
     * Run the tool. The return value is the structured result.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array;
}
