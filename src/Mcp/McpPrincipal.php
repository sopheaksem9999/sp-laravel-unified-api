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
 * `allowedTools` narrows one caller further, to named tools: anything else is
 * left out of discovery and answers "Tool not found". Null means no such
 * restriction; an empty list allows nothing.
 *
 * `tenants` grants several tenants at once: `tenantId` picks one per call (see
 * GrantedTenants) and the request's tenant is not consulted. Null leaves the
 * request's tenant in charge; an empty list grants none.
 *
 * Scope names come from `record.mcp.scopes` (`mcp:read` and `mcp:write` by default).
 */
final readonly class McpPrincipal
{
    public const ATTRIBUTE = 'mcp.principal';

    /**
     * @param list<string> $scopes
     * @param null|list<string> $allowedTools
     * @param null|list<McpTenant> $tenants
     */
    public function __construct(public array $scopes = [], public ?string $rateLimitKey = null, public ?array $allowedTools = null, public ?array $tenants = null)
    {
    }

    public function allowsTool(string $name): bool
    {
        return null === $this->allowedTools || in_array($name, $this->allowedTools, true);
    }

    /**
     * The tables named by the allowed data tools (`list_<table>` and so on), or
     * null when there is no allowlist.
     *
     * @return null|list<string>
     */
    public function allowedTables(): ?array
    {
        if (null === $this->allowedTools) {
            return null;
        }

        $tables = [];
        foreach ($this->allowedTools as $tool) {
            if (1 === preg_match('/^(?:list|read|create|update|delete)_(.+)$/', $tool, $match)) {
                $tables[$match[1]] = $match[1];
            }
        }

        return array_values($tables);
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
