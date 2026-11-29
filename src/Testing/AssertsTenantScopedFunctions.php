<?php

declare(strict_types=1);

namespace Sopheak\Core\Testing;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Sopheak\Core\Mcp\SchemaTools;

/**
 * For a feature test in an app that uses sp-laravel-api: walks every registered
 * table and global RPC function and checks that a call carrying ANOTHER
 * tenant's ids is refused or answers nothing. It catches a function that forgot
 * its tenant filter.
 *
 * ```php
 * use AssertsTenantScopedFunctions;
 *
 * public function test_every_function_is_tenant_scoped(): void
 * {
 *     $this->actingAs($userOfTenantA);
 *
 *     $this->assertFunctionsAreTenantScoped(
 *         fn (array $endpoint): ?array => ['id' => $idOfARowOfTenantB],
 *         ['X-Tenant-ID' => $tenantA],
 *     );
 * }
 * ```
 *
 * @phpstan-require-extends TestCase
 */
trait AssertsTenantScopedFunctions
{
    /**
     * Every registered RPC function, as the schema tools list them.
     *
     * @return list<array{name: string, method: string, uri: string, table: string|null}>
     */
    protected function registeredFunctionEndpoints(): array
    {
        $endpoints = [];

        foreach ((new SchemaTools())->listEndpoints([]) as $endpoint) {
            if (['rpc'] !== ($endpoint['actions'] ?? null)) {
                continue;
            }

            $methods = (array) ($endpoint['method'] ?? ['POST']);

            $endpoints[] = [
                'name' => (string) $endpoint['name'],
                'method' => strtoupper((string) ($methods[0] ?? 'POST')),
                'uri' => (string) $endpoint['uri'],
                'table' => isset($endpoint['table']) ? (string) $endpoint['table'] : null,
            ];
        }

        return $endpoints;
    }

    /**
     * Call every function with a foreign tenant's ids and assert none answers with data.
     *
     * A call passes when it is refused (401, 403, 404, or a 2xx with `success: false`)
     * or answers with an empty `data`. Anything else, including 422 and 500, fails:
     * those prove nothing about scoping.
     *
     * @param callable(array{name: string, method: string, uri: string, table: string|null}): (array<string, mixed>|null) $payloadFor
     *        The body (or query, for GET) holding the other tenant's ids, or null to skip a function
     * @param array<string, string> $headers sent with every call, e.g. the X-Tenant-ID of the caller
     */
    protected function assertFunctionsAreTenantScoped(callable $payloadFor, array $headers = []): void
    {
        $exercised = 0;
        $failures = [];

        foreach ($this->registeredFunctionEndpoints() as $endpoint) {
            $payload = $payloadFor($endpoint);

            if (null === $payload) {
                continue;
            }

            ++$exercised;

            $uri = $this->resolveFunctionUri($endpoint, $payload);
            if (null === $uri) {
                $failures[] = sprintf('%s has a path parameter (%s) the payload does not fill. Add it to the payload, or return null to skip the function.', $endpoint['name'], $endpoint['uri']);

                continue;
            }

            $response = 'GET' === $endpoint['method']
                ? $this->getJson($uri . ([] === $payload ? '' : '?' . http_build_query($payload)), $headers)
                : $this->json($endpoint['method'], $uri, $payload, $headers);

            if (!$this->functionRefusedOrAnsweredNothing($response)) {
                $failures[] = sprintf(
                    '%s (%s %s) answered HTTP %d with data: %s',
                    $endpoint['name'],
                    $endpoint['method'],
                    $endpoint['uri'],
                    $response->getStatusCode(),
                    mb_substr((string) json_encode($response->json()), 0, 200),
                );
            }
        }

        Assert::assertGreaterThan(0, $exercised, 'The check passed vacuously: no function was exercised. Return a payload for at least one function.');
        Assert::assertSame([], $failures, "These functions answered another tenant's data:\n- " . implode("\n- ", $failures));
    }

    /**
     * The URI of a function with its `{param}` placeholders filled from the payload
     * (URL-encoded), or null when the payload has no value for one of them.
     *
     * @param array{name: string, method: string, uri: string, table: string|null} $endpoint
     * @param array<string, mixed> $payload
     */
    protected function resolveFunctionUri(array $endpoint, array $payload): ?string
    {
        $missing = false;

        $uri = (string) preg_replace_callback('/\{(\w+)\??\}/', static function (array $match) use ($payload, &$missing): string {
            if (!isset($payload[$match[1]]) || !is_scalar($payload[$match[1]])) {
                $missing = true;

                return $match[0];
            }

            return rawurlencode((string) $payload[$match[1]]);
        }, $endpoint['uri']);

        return $missing ? null : $uri;
    }

    private function functionRefusedOrAnsweredNothing(TestResponse $response): bool
    {
        $status = $response->getStatusCode();

        if (in_array($status, [401, 403, 404], true)) {
            return true;
        }

        if ($status < 200 || $status >= 300) {
            return false;
        }

        $body = $response->json();

        if (is_array($body) && false === ($body['success'] ?? null)) {
            return true;
        }

        $data = is_array($body) && array_key_exists('data', $body) ? $body['data'] : $body;

        return null === $data || [] === $data;
    }
}
