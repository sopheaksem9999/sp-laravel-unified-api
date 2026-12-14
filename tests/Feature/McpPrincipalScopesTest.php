<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Mcp\ToolResult;
use Sopheak\Core\Mcp\ToolDefinition;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Http\Middleware\ThrottleMcpPrincipal;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * A principal the app's middleware attaches to the request decides which MCP
 * tools a key sees and may call, and how often it may call them. With no
 * principal nothing is restricted.
 */
class McpPrincipalScopesTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'scope_items' => new RecordTableType(
                table: 'scope_items',
                pmsName: 'scope_items',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false], 'name' => ['type' => 'string', 'nullable' => true], 'created_at' => ['type' => 'datetime', 'nullable' => true], 'updated_at' => ['type' => 'datetime', 'nullable' => true]],
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('scope_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        SchemaRegistryUtils::refresh();
    }

    public function test_without_a_principal_nothing_is_restricted(): void
    {
        $names = $this->listedNames();

        $this->assertContains('create_scope_items', $names);
        $this->assertContains('list_scope_items', $names);
        $this->assertContains('sp_api_list_endpoints', $names);
        $result = (new ToolExecutor())->call('create_scope_items', ['payload' => ['name' => 'a']]);
        $this->assertFalse($result->isError, (string) $result->message);
    }

    public function test_a_read_scoped_key_sees_no_write_tools_and_cannot_call_one(): void
    {
        $this->actAs(new McpPrincipal(scopes: ['mcp:read']));

        $names = $this->listedNames();
        $this->assertContains('list_scope_items', $names);
        $this->assertContains('read_scope_items', $names);
        $this->assertContains('sp_api_list_endpoints', $names);
        $this->assertNotContains('create_scope_items', $names);
        $this->assertNotContains('update_scope_items', $names);
        $this->assertNotContains('delete_scope_items', $names);

        $this->assertForbidden(fn (): ToolResult => (new ToolExecutor())->call('create_scope_items', ['payload' => ['name' => 'a']]));
        $this->assertFalse((new ToolExecutor())->call('list_scope_items', [])->isError);
    }

    public function test_a_write_scoped_key_can_also_read(): void
    {
        $this->actAs(new McpPrincipal(scopes: ['mcp:write']));

        $names = $this->listedNames();
        $this->assertContains('create_scope_items', $names);
        $this->assertContains('list_scope_items', $names);
        $result = (new ToolExecutor())->call('create_scope_items', ['payload' => ['name' => 'a']]);
        $this->assertFalse($result->isError, (string) $result->message);
    }

    public function test_a_key_with_no_scope_sees_nothing_and_cannot_call_anything(): void
    {
        $this->actAs(new McpPrincipal(scopes: ['something:else']));

        $this->assertSame([], $this->listedNames());
        $this->assertForbidden(fn (): ToolResult => (new ToolExecutor())->call('list_scope_items', []));
        $this->assertForbidden(fn (): ToolResult => (new ToolExecutor())->call('sp_api_list_endpoints', []));
    }

    public function test_the_scope_names_are_configurable(): void
    {
        config(['record.mcp.scopes' => ['read' => 'crm:view', 'write' => 'crm:edit']]);
        $this->actAs(new McpPrincipal(scopes: ['crm:view']));

        $names = $this->listedNames();
        $this->assertContains('list_scope_items', $names);
        $this->assertNotContains('create_scope_items', $names);
    }

    public function test_the_schema_resources_follow_the_read_scope(): void
    {
        $this->actAs(new McpPrincipal(scopes: ['something:else']));

        $this->assertSame([], array_column((new ToolCatalog())->resources(), 'uri'), 'no scope, no resources');
        $this->assertForbidden(fn (): array => (new ToolExecutor())->readResource('schema://scope_items'));

        $this->actAs(new McpPrincipal(scopes: ['mcp:read']));

        $this->assertContains('schema://scope_items', array_column((new ToolCatalog())->resources(), 'uri'));
        $this->assertArrayHasKey('contents', (new ToolExecutor())->readResource('schema://scope_items'));
    }

    public function test_the_legacy_server_filters_tools_list_the_same_way(): void
    {
        $this->actAs(new McpPrincipal(scopes: ['mcp:read']));

        $listed = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $names = array_column($listed['result']['tools'], 'name');

        $this->assertNotContains('create_scope_items', $names);

        $called = (new McpServerService())->handleRequest([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'create_scope_items', 'arguments' => ['payload' => ['name' => 'a']]],
        ]);
        $this->assertSame(-32002, $called['error']['code']);
    }

    public function test_an_in_process_caller_is_not_restricted_by_a_principal(): void
    {
        $this->actAs(new McpPrincipal(scopes: []));

        $result = (new ToolExecutor(schemaOnly: false, honourReadOnly: false))->call('create_scope_items', ['payload' => ['name' => 'a']]);

        $this->assertFalse($result->isError);
    }

    public function test_the_limit_is_counted_per_key_and_answers_429(): void
    {
        config(['record.mcp.rate_limit.per_minute' => 2]);
        $middleware = app(ThrottleMcpPrincipal::class);

        $this->assertSame(200, $this->throughThrottle($middleware, 'key-a')->getStatusCode());
        $this->assertSame(200, $this->throughThrottle($middleware, 'key-a')->getStatusCode());

        $blocked = $this->throughThrottle($middleware, 'key-a');
        $this->assertSame(429, $blocked->getStatusCode());
        $this->assertNotNull($blocked->headers->get('Retry-After'));

        $this->assertSame(200, $this->throughThrottle($middleware, 'key-b')->getStatusCode(), 'another key is unaffected');
    }

    public function test_no_limit_without_config_or_without_a_principal(): void
    {
        $middleware = app(ThrottleMcpPrincipal::class);

        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(200, $this->throughThrottle($middleware, 'key-a')->getStatusCode(), 'rate limit is off by default');
        }

        config(['record.mcp.rate_limit.per_minute' => 1]);
        for ($i = 0; $i < 3; ++$i) {
            $this->assertSame(200, $this->throughThrottle($middleware, null)->getStatusCode(), 'no principal, no limit');
        }
    }

    public function test_the_mcp_routes_run_the_throttle_after_the_apps_middleware(): void
    {
        $route = Route::getRoutes()->getByName('mcp.message');
        $this->assertNotNull($route);

        $middleware = $route->gatherMiddleware();
        $throttle = array_search(ThrottleMcpPrincipal::class, $middleware, true);
        $this->assertNotFalse($throttle, 'the throttle is on the Data MCP route');
        $this->assertSame(array_key_last($middleware), $throttle, 'and runs last, after the app middleware that sets the principal');
    }

    /**
     * @return list<string>
     */
    private function listedNames(): array
    {
        return array_map(static fn (ToolDefinition $tool): string => $tool->name, (new ToolCatalog())->tools(false));
    }

    public function test_plan_reads_consume_the_same_budget_as_direct_mcp_calls(): void
    {
        config([
            'record.mcp.rate_limit.per_minute' => 2,
            'record.mcp.read_plan' => ['enabled' => true, 'allowlist' => ['list_scope_items']],
        ]);
        $this->actAs(new McpPrincipal(scopes: ['mcp:read'], rateLimitKey: 'plan-budget'));
        $arguments = json_decode('{"version":1,"steps":[{"id":"one","tool":"list_scope_items"},'
            . '{"id":"two","tool":"list_scope_items"},{"id":"three","tool":"list_scope_items"}],'
            . '"output":{"step":"three","op":"count"}}');
        $reply = app(ThrottleMcpPrincipal::class)->handle(request(), static fn (): Response => response()->json(
            (new ToolExecutor())->callReadPlan($arguments)->toWireArray()
        ));

        $this->assertSame(200, $reply->getStatusCode());
        $result = json_decode((string) $reply->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($result['isError']);
        $this->assertSame(
            '{"version":1,"error":{"code":"rate_limited","step":"three"}}',
            $result['content'][0]['text'],
        );
        $this->assertFalse(request()->attributes->has(ThrottleMcpPrincipal::CHARGED));
    }

    private function actAs(McpPrincipal $principal): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, $principal);
    }

    private function assertForbidden(Closure $call): void
    {
        try {
            $call();
            $this->fail('The call was not refused.');
        } catch (ToolError $toolError) {
            $this->assertSame(-32002, $toolError->getCode());
        }
    }

    private function throughThrottle(ThrottleMcpPrincipal $middleware, ?string $key): Response
    {
        $request = Request::create('/api/mcp/message', 'POST');

        if (null !== $key) {
            $request->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read'], rateLimitKey: $key));
        }

        return $middleware->handle($request, static fn (Request $r): Response => response()->json(['ok' => true]));
    }
}
