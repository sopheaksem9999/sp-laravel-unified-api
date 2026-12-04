<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use Illuminate\Http\Request;

/**
 * Who is calling the MCP endpoint, as far as the package needs to know: which
 * scopes the key carries and which counter its calls are rate limited on.
 *
 * Authentication stays the app's job (`record.mcp.middleware`). That
 * middleware attaches a principal once it has authenticated the key:
 *
 * ```php
 * $request->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(
 *     scopes: $key->scopes,        // e.g. ['mcp:read']
 *     rateLimitKey: (string) $key->id,
 * ));
 * ```
 *
 * With no principal nothing is restricted, so an app that does not use scopes
 * sees no change. A principal narrows what the tool list shows and what a call
 * may do:
 * - read tools and the schema tools need the read scope, or the write scope;
 * - tools that change data need the write scope.
 *
 * Scope names come from `record.mcp.scopes` (`mcp:read` and `mcp:write` by default).
 */
final readonly class McpPrincipal
{
    public const ATTRIBUTE = 'mcp.principal';

    /**
     * @param list<string> $scopes
     */
    public function __construct(public array $scopes = [], public ?string $rateLimitKey = null)
    {
    }

    /**
     * The principal of the current request, or null when the app attached none.
     */
    public static function current(): ?self
    {
        return self::fromRequest(request());
    }

    public static function fromRequest(Request $request): ?self
    {
        $principal = $request->attributes->get(self::ATTRIBUTE);

        return $principal instanceof self ? $principal : null;
    }

    public function canRead(): bool
    {
        if ($this->has(self::readScope())) {
            return true;
        }

        return $this->canWrite();
    }

    public function canWrite(): bool
    {
        return $this->has(self::writeScope());
    }

    public static function readScope(): string
    {
        return (string) config('record.mcp.scopes.read', 'mcp:read');
    }

    public static function writeScope(): string
    {
        return (string) config('record.mcp.scopes.write', 'mcp:write');
    }

    private function has(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
