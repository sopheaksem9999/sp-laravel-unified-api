<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

/**
 * Picking one of a principal's granted tenants. With a set, the set is the
 * boundary: the request's own tenant does not choose, and cannot widen it.
 */
final class GrantedTenants
{
    /** The read-only tool that returns the set. */
    public const string TOOL = 'sp_api_list_granted_tenants';

    /**
     * The granted tenant `$claimed` names: an exact id first, else a name or
     * alias (any case) that only one of them has. Nothing claimed picks the only
     * one.
     *
     * @param list<McpTenant> $granted
     * @throws ToolError
     */
    public static function select(array $granted, mixed $claimed): McpTenant
    {
        if (null !== $claimed && !is_scalar($claimed)) {
            throw new ToolError('The tenantId argument must be a scalar value.', -32001);
        }

        $claimed = trim((string) $claimed);
        if ('' === $claimed) {
            return 1 === count($granted) ? $granted[0] : throw self::refusal($granted, 'Several tenants are granted to this caller.');
        }

        foreach ($granted as $tenant) {
            if ($tenant->id === $claimed) {
                return $tenant;
            }
        }

        $wanted = mb_strtolower($claimed);
        $named = array_values(array_filter(
            $granted,
            static fn (McpTenant $tenant): bool => in_array($wanted, array_map(mb_strtolower(...), [$tenant->name, ...$tenant->aliases]), true),
        ));

        return 1 === count($named) ? $named[0] : throw self::refusal($granted, 'The tenantId argument does not pick one granted tenant.');
    }

    /** @param list<McpTenant> $granted */
    private static function refusal(array $granted, string $reason): ToolError
    {
        if ([] === $granted) {
            return new ToolError('No tenant is granted to this caller.', -32001);
        }

        $choices = array_map(
            static fn (McpTenant $tenant): string => $tenant->name . ' (id: ' . implode(', ', [$tenant->id, ...$tenant->aliases]) . ')',
            $granted,
        );

        return new ToolError($reason . ' Pass tenantId with one of: ' . implode('; ', $choices) . '.', -32001);
    }
}
