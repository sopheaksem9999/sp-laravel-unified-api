<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP endpoints as an OAuth 2.1 protected resource (RFC 9728 / RFC 6750)
 * for any authorization server: no Passport involved.
 */
class McpOAuthResourceTest extends TestCase
{
    private const string METADATA_URL = 'https://api.example.com/.well-known/oauth-protected-resource/api/v1/mcp';

    protected string $driver = 'legacy';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.driver', $this->driver);
        $app['config']->set('record.mcp.middleware', [McpOAuthResourceTestAuth::class]);
        $app['config']->set('record.mcp.oauth_resource', 'https://api.example.com/api/v1/mcp');
        $app['config']->set('record.mcp.oauth_authorization_servers', 'https://auth.example.com');
        $app['config']->set('record.mcp.oauth_scopes_supported', ['mcp:read', 'mcp:write']);
    }

    public function test_the_protected_resource_metadata_is_served_at_both_paths(): void
    {
        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api/v1/mcp'] as $uri) {
            $response = $this->getJson($uri)->assertOk();
            $this->assertSame([
                'resource' => 'https://api.example.com/api/v1/mcp',
                'authorization_servers' => ['https://auth.example.com'],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
                'bearer_methods_supported' => ['header'],
            ], $response->json());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_an_unauthenticated_call_is_challenged_with_the_metadata_url(): void
    {
        $this->postJson($this->endpoint(), $this->ping())
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="' . self::METADATA_URL . '", scope="mcp:read mcp:write"');
    }

    public function test_the_challenge_names_no_scope_when_none_is_configured(): void
    {
        config(['record.mcp.oauth_scopes_supported' => []]);

        $this->postJson($this->endpoint(), $this->ping())
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="' . self::METADATA_URL . '"');
    }

    public function test_a_key_without_the_read_scope_gets_an_insufficient_scope_challenge(): void
    {
        $this->postJson($this->endpoint(), $this->ping(), ['X-Test-Scopes' => 'other'])
            ->assertForbidden()
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="mcp:read", resource_metadata="' . self::METADATA_URL . '"')
            ->assertJsonPath('error.code', -32002);
    }

    public function test_a_scoped_key_is_served_without_a_challenge(): void
    {
        $response = $this->postJson($this->endpoint(), $this->ping(), ['X-Test-Scopes' => 'mcp:read', 'Accept' => 'application/json, text/event-stream'])
            ->assertOk();

        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    private function endpoint(): string
    {
        return '/' . trim((string) route('mcp.message', [], false), '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function ping(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
    }
}

/** `X-Test-Scopes: a,b` authenticates with those scopes; without it, 401. */
class McpOAuthResourceTestAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $scopes = $request->header('X-Test-Scopes');
        if (null === $scopes) {
            throw new AuthenticationException();
        }

        $request->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: explode(',', $scopes)));

        return $next($request);
    }
}
