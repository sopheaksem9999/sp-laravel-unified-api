<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

/**
 * The MCP endpoints as an OAuth 2.1 protected resource: what RFC 9728 metadata
 * says and what the RFC 6750 challenges carry. Off until one of
 * `record.mcp.oauth_resource`, `oauth_authorization_servers` or
 * `oauth_resource_metadata_url` is set. Independent of the authorization server
 * in use; `record.mcp.oauth` is the separate Passport path.
 */
final class McpResourceOAuth
{
    private const string WELL_KNOWN = '/.well-known/oauth-protected-resource';

    public static function enabled(): bool
    {
        if (null !== self::resource()) {
            return true;
        }

        if ([] !== self::authorizationServers()) {
            return true;
        }

        return null !== self::setting('oauth_resource_metadata_url');
    }

    public static function resource(): ?string
    {
        return self::setting('oauth_resource');
    }

    /** @return list<string> */
    public static function authorizationServers(): array
    {
        return self::items('oauth_authorization_servers');
    }

    /** @return list<string> */
    public static function scopes(): array
    {
        return self::items('oauth_scopes_supported');
    }

    /** The configured URL, else the well-known path on the resource's origin. */
    public static function metadataUrl(): ?string
    {
        $configured = self::setting('oauth_resource_metadata_url');
        if (null !== $configured) {
            return $configured;
        }

        $parts = parse_url((string) self::resource());
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port . self::WELL_KNOWN . rtrim($parts['path'] ?? '', '/');
    }

    /** @return array<string, mixed> */
    public static function metadata(): array
    {
        return array_filter([
            'resource' => self::resource(),
            'authorization_servers' => self::authorizationServers(),
            'scopes_supported' => self::scopes(),
            'bearer_methods_supported' => ['header'],
        ], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * The `WWW-Authenticate` value of a `401`. `scope` is left out when no scope
     * is configured, so the challenge agrees with `scopes_supported`.
     */
    public static function unauthenticatedChallenge(): string
    {
        $url = self::metadataUrl();
        if (null === $url) {
            return 'Bearer';
        }

        $scope = [] === self::scopes() ? '' : ', scope="' . self::quoted(implode(' ', self::scopes())) . '"';

        return 'Bearer resource_metadata="' . self::quoted($url) . '"' . $scope;
    }

    /** The `WWW-Authenticate` value of a `403` for a missing scope. */
    public static function insufficientScopeChallenge(string $scope): string
    {
        $url = self::metadataUrl();
        $metadata = null === $url ? '' : ', resource_metadata="' . self::quoted($url) . '"';

        return 'Bearer error="insufficient_scope", scope="' . self::quoted($scope) . '"' . $metadata;
    }

    private static function quoted(string $value): string
    {
        return str_replace(['"', "\r", "\n", '\\'], '', $value);
    }

    private static function setting(string $key): ?string
    {
        $value = trim((string) config('record.mcp.' . $key));

        return '' === $value ? null : $value;
    }

    /**
     * A list, or the comma separated string an env variable gives.
     *
     * @return list<string>
     */
    private static function items(string $key): array
    {
        $value = config('record.mcp.' . $key);
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn (mixed $item): string => trim((string) $item), $items), static fn (string $item): bool => '' !== $item));
    }
}
