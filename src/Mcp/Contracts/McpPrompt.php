<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Contracts;

/**
 * An MCP prompt: a reusable instruction an agent can ask the server for. List
 * the class in `record.mcp.prompts`; it is resolved through the container.
 * Listing and rendering it needs the read scope, when the key has scopes at all.
 */
interface McpPrompt
{
    /** Unique prompt name. */
    public function name(): string;

    public function description(): string;

    /**
     * @return list<array{name: string, description: string, required?: bool}>
     */
    public function arguments(): array;

    /**
     * The messages for the given arguments. A missing required argument is
     * refused before this is called.
     *
     * @param array<string, string> $arguments
     * @return list<array{role: 'user'|'assistant', text: string}>
     */
    public function messages(array $arguments): array;
}
