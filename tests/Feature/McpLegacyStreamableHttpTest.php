<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Tests\TestCase;

/**
 * The legacy driver's Streamable HTTP surface, matching the `laravel` driver:
 * POST /api/mcp, version negotiation, 202 for notifications, 405 for GET.
 */
class McpLegacyStreamableHttpTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.driver', 'legacy');
        $app['config']->set('record.mcp.middleware', ['api']);
    }

    public function test_the_streamable_endpoint_takes_a_post(): void
    {
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()
            ->assertJsonStructure(['result' => ['tools']]);
    }

    public function test_a_get_is_not_allowed(): void
    {
        $this->get('/api/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_initialize_negotiates_the_protocol_version(): void
    {
        foreach (['2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25'] as $version) {
            $this->assertSame($version, $this->negotiated(['protocolVersion' => $version]));
        }

        $this->assertSame('2025-11-25', $this->negotiated(['protocolVersion' => '1999-01-01']));
        $this->assertSame('2024-11-05', $this->negotiated([]));
    }

    public function test_a_notification_is_accepted_with_no_body(): void
    {
        foreach (['/api/mcp', '/api/mcp/message'] as $uri) {
            $response = $this->postJson($uri, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
            $this->assertSame('', $response->getContent());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function negotiated(array $params): mixed
    {
        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $params])
            ->assertOk()
            ->json('result.protocolVersion');
    }
}
