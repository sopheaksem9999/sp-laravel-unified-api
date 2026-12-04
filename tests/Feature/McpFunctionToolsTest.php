<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\Servers\DataServer;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Tests\Support\ArrayMcpTransport;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class RpcToolFunctions
{
    public function summary(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['status' => $request->query('status'), 'user' => $request->user()?->getAuthIdentifier()]);
    }

    public function sync(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['synced' => $request->input('source'), 'user' => $request->user()?->getAuthIdentifier()]);
    }

    public function internal(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['internal' => true]);
    }

    public function broken(Request $request): JsonResponse
    {
        return RecordApiResponseService::errorWrapped('That order cannot be synced.', 422);
    }

    public function ping(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['pong' => true]);
    }
}

/**
 * A table or global RPC function that opts in with `mcp: true` becomes an MCP
 * tool. It runs through the same service call as its HTTP route, so the
 * function's own authentication and `pmsName` permission decide, as over HTTP.
 */
class McpFunctionToolsTest extends TestCase
{
    /** @var array<int, string> */
    private array $granted = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.global_functions', [
            'ping' => new RecordFunctionType(httpMethod: 'GET', class: RpcToolFunctions::class, functionName: 'ping', isPublic: true, mcp: true),
        ]);
        $app['config']->set('record.tables', [
            'rpc_orders' => new RecordTableType(
                table: 'rpc_orders',
                pmsName: 'rpc_orders',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
                functions: [
                    'summary' => new RecordFunctionType(
                        httpMethod: 'GET',
                        class: RpcToolFunctions::class,
                        functionName: 'summary',
                        isPublic: true,
                        querySchema: ['type' => 'object', 'properties' => ['status' => ['type' => 'string']]],
                        mcp: true,
                        mcpDescription: 'Order totals by status.',
                    ),
                    'sync' => new RecordFunctionType(
                        httpMethod: 'POST',
                        class: RpcToolFunctions::class,
                        functionName: 'sync',
                        pmsName: 'sync_orders',
                        payloadSchema: ['type' => 'object', 'properties' => ['source' => ['type' => 'string']], 'required' => ['source']],
                        mcp: true,
                    ),
                    'broken' => new RecordFunctionType(httpMethod: 'POST', class: RpcToolFunctions::class, functionName: 'broken', isPublic: true, mcp: true),
                    'internal' => new RecordFunctionType(httpMethod: 'POST', class: RpcToolFunctions::class, functionName: 'internal', isPublic: true),
                ],
            ),
            'rpc_hidden' => new RecordTableType(
                table: 'rpc_hidden',
                pmsName: 'rpc_hidden',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
                functions: [
                    'secret' => new RecordFunctionType(httpMethod: 'GET', class: RpcToolFunctions::class, functionName: 'ping', isPublic: true, mcp: true),
                ],
                mcp: false,
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['rpc_orders', 'rpc_hidden'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
            });
        }

        SchemaRegistryUtils::refresh();
        Gate::before(fn ($user, string $ability): ?bool => in_array($ability, $this->granted, true) ? true : null);
    }

    public function test_opted_in_functions_are_tools_with_their_schema_and_description(): void
    {
        $names = array_column($this->rpcList(), 'name');

        $this->assertContains('rpc_rpc_orders_summary', $names);
        $this->assertContains('rpc_rpc_orders_sync', $names);
        $this->assertContains('rpc_global_ping', $names);
        $this->assertNotContains('rpc_rpc_orders_internal', $names, 'a function that did not opt in is not a tool');
        $this->assertNotContains('rpc_rpc_hidden_secret', $names, 'a table hidden with mcp: false hides its functions too');

        $summary = $this->rpcTool('rpc_rpc_orders_summary');
        $this->assertSame('Order totals by status.', $summary['description']);
        $this->assertSame(['status' => ['type' => 'string']], $summary['inputSchema']['properties']);
        $this->assertTrue($summary['annotations']['readOnlyHint']);

        $sync = $this->rpcTool('rpc_rpc_orders_sync');
        $this->assertSame(['source'], $sync['inputSchema']['required']);
        $this->assertFalse($sync['annotations']['readOnlyHint']);
    }

    public function test_a_function_tool_runs_the_function_with_the_callers_user(): void
    {
        $this->actingAs(new GenericUser(['id' => 7]), 'api');

        $result = $this->rpcCall('rpc_rpc_orders_summary', ['status' => 'open'])['result'];

        $this->assertSame('open', $result['structuredContent']['response']['data']['status']);
        $this->assertSame(7, $result['structuredContent']['response']['data']['user'], 'the function sees the signed-in user as it does over HTTP');
        $this->assertTrue($this->rpcCall('rpc_global_ping', [])['result']['structuredContent']['response']['data']['pong']);
    }

    public function test_the_functions_own_permission_decides_as_over_http(): void
    {
        $this->assertSame(-32001, $this->rpcCall('rpc_rpc_orders_sync', ['source' => 'x'])['error']['code'], 'nobody signed in');

        $this->actingAs(new GenericUser(['id' => 7]), 'api');
        $this->assertSame(-32002, $this->rpcCall('rpc_rpc_orders_sync', ['source' => 'x'])['error']['code'], 'signed in without sync_orders');

        $this->granted = ['sync_orders'];
        $result = $this->rpcCall('rpc_rpc_orders_sync', ['source' => 'crm'])['result'];
        $this->assertSame('crm', $result['structuredContent']['response']['data']['synced']);
    }

    public function test_a_failing_function_is_a_tool_error_with_its_message(): void
    {
        $result = $this->rpcCall('rpc_rpc_orders_broken', [])['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('That order cannot be synced.', $result['content'][0]['text']);
    }

    public function test_a_function_that_did_not_opt_in_cannot_be_called_by_name(): void
    {
        $this->assertSame(-32601, $this->rpcCall('rpc_rpc_orders_internal', [])['error']['code']);
    }

    public function test_read_only_mode_hides_and_refuses_a_function_that_changes_data(): void
    {
        config(['record.mcp.read_only' => true]);

        $names = array_column($this->rpcList(), 'name');
        $this->assertContains('rpc_rpc_orders_summary', $names);
        $this->assertNotContains('rpc_rpc_orders_sync', $names);
        $this->assertSame(-32601, $this->rpcCall('rpc_rpc_orders_sync', ['source' => 'x'])['error']['code']);
    }

    public function test_a_read_scoped_key_cannot_call_a_function_that_changes_data(): void
    {
        $this->granted = ['sync_orders'];
        $this->actingAs(new GenericUser(['id' => 7]), 'api');
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read']));

        $this->assertNotContains('rpc_rpc_orders_sync', array_column($this->rpcList(), 'name'));
        $this->assertSame(-32002, $this->rpcCall('rpc_rpc_orders_sync', ['source' => 'x'])['error']['code']);
        $this->assertArrayHasKey('result', $this->rpcCall('rpc_rpc_orders_summary', []));
    }

    public function test_the_laravel_server_publishes_and_runs_function_tools(): void
    {
        $transport = new ArrayMcpTransport();
        (new DataServer($transport))->start();

        $tools = $transport->feed(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->assertContains('rpc_global_ping', array_column($tools['result']['tools'], 'name'));

        $call = $transport->feed(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'rpc_global_ping', 'arguments' => []]]);
        $this->assertTrue($call['result']['structuredContent']['response']['data']['pong']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rpcList(): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
    }

    /**
     * @return array<string, mixed>
     */
    private function rpcTool(string $name): array
    {
        $found = array_values(array_filter($this->rpcList(), static fn (array $tool): bool => $name === $tool['name']));
        $this->assertNotSame([], $found, $name . ' is not listed');

        return $found[0];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function rpcCall(string $name, array $arguments): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
    }
}
