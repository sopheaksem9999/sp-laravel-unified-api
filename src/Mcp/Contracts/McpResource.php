<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Contracts;

/**
 * An MCP resource the app adds next to the generated `schema://{table}` ones.
 * List the class in `record.mcp.resources`; it is resolved through the container.
 * Reading it needs the read scope, when the key has scopes at all.
 */
interface McpResource
{
    /** Unique URI. `schema://` is reserved for the generated resources. */
    public function uri(): string;

    public function name(): string;

    public function description(): string;

    public function mimeType(): string;

    /** The content, as text. */
    public function read(): string;
}
