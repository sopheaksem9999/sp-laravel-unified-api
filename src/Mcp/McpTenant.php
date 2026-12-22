<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

/**
 * One tenant a principal is granted. `id` is what records are scoped by; `name`
 * and `aliases` (a code, a slug) are what a caller may also select it by.
 */
final readonly class McpTenant
{
    /** @param list<string> $aliases */
    public function __construct(public string $id, public string $name, public array $aliases = [])
    {
    }
}
