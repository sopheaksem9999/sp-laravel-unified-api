<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolDefinition;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Mcp\ToolResult;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `McpPrincipal::$allowedTools` narrows one caller to named tools, at discovery
 * and at execution. Null keeps everything the scopes allow.
 */
class McpPrincipalAllowedToolsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.read_plan', ['enabled' => true, 'allowlist' => ['list_allowed_items', 'list_other_items']]);
        $app['config']->set('record.tables', [
            'allowed_items' => $this->table('allowed_items'),
            'other_items' => $this->table('other_items'),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['allowed_items', 'other_items'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('name')->nullable();
                $table->timestamps();
            });
        }

        SchemaRegistryUtils::refresh();
    }

    public function test_without_an_allowlist_every_tool_stays(): void
    {
        $this->actAs(null);

        $this->assertContains('list_other_items', $this->listedNames());
        $this->assertFalse((new ToolExecutor())->call('list_other_items', [])->isError);
    }

    public function test_the_tool_list_names_only_allowed_tools(): void
    {
        $this->actAs(['list_allowed_items', 'sp_api_run_plan']);

        $this->assertEqualsCanonicalizing(['list_allowed_items', 'sp_api_run_plan'], $this->listedNames());
    }

    public function test_a_tool_outside_the_allowlist_is_not_found(): void
    {
        $this->actAs(['list_allowed_items']);

        $this->assertFalse((new ToolExecutor())->call('list_allowed_items', [])->isError);
        $this->assertNotFound(static fn (): ToolResult => (new ToolExecutor())->call('list_other_items', []));
        $this->assertNotFound(static fn (): ToolResult => (new ToolExecutor())->call('create_allowed_items', ['payload' => ['name' => 'a']]));
        $this->assertNotFound(static fn (): ToolResult => (new ToolExecutor())->call('sp_api_get_api_guidance', []));
        $this->assertNotFound(fn (): ToolResult => (new ToolExecutor())->callReadPlan($this->plan('list_allowed_items')));
    }

    public function test_an_empty_allowlist_allows_nothing(): void
    {
        $this->actAs([]);

        $this->assertSame([], $this->listedNames());
        $this->assertNotFound(static fn (): ToolResult => (new ToolExecutor())->call('list_allowed_items', []));
    }

    public function test_a_read_plan_cannot_reach_a_table_outside_the_allowlist(): void
    {
        $this->actAs(['list_allowed_items', 'sp_api_run_plan']);

        $this->assertFalse((new ToolExecutor())->callReadPlan($this->plan('list_allowed_items'))->isError);
        try {
            $result = (new ToolExecutor())->callReadPlan($this->plan('list_other_items'));
            $this->assertTrue($result->isError);
        } catch (ToolError $toolError) {
            $this->assertSame(-32602, $toolError->getCode());
        }
    }

    public function test_resources_and_endpoint_discovery_show_only_allowed_tables(): void
    {
        $this->actAs(['list_allowed_items', 'sp_api_list_endpoints', 'sp_api_get_endpoint']);

        $uris = array_column((new ToolCatalog())->resources(), 'uri');
        $this->assertSame(['schema://allowed_items'], $uris);

        $executor = new ToolExecutor();
        $endpoints = $executor->call('sp_api_list_endpoints', [])->structuredContent['endpoints'];
        $this->assertSame(['allowed_items'], array_values(array_unique(array_column($endpoints, 'table'))));
        $this->assertFalse($executor->call('sp_api_get_endpoint', ['endpoint' => 'allowed_items'])->isError);
        $this->assertTrue($executor->call('sp_api_get_endpoint', ['endpoint' => 'other_items'])->isError);

        $this->assertArrayHasKey('contents', $executor->readResource('schema://allowed_items'));
        try {
            $executor->readResource('schema://other_items');
            $this->fail('The resource was readable.');
        } catch (ToolError $toolError) {
            $this->assertStringContainsString('Resource not found', $toolError->getMessage());
        }
    }

    private function table(string $name): RecordTableType
    {
        return new RecordTableType(
            table: $name,
            pmsName: $name,
            hasTenantId: false,
            public: new RecordTablePublic(read: true, write: true),
            columns: ['id' => ['type' => 'bigint', 'nullable' => false], 'name' => ['type' => 'string', 'nullable' => true], 'created_at' => ['type' => 'datetime', 'nullable' => true], 'updated_at' => ['type' => 'datetime', 'nullable' => true]],
        );
    }

    private function plan(string $tool): object
    {
        return json_decode('{"version":1,"steps":[{"id":"one","tool":"' . $tool . '"}],"output":{"step":"one","op":"count"}}');
    }

    /**
     * @param null|list<string> $allowedTools
     */
    private function actAs(?array $allowedTools): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read', 'mcp:write'], allowedTools: $allowedTools));
    }

    /**
     * @return list<string>
     */
    private function listedNames(): array
    {
        return array_map(static fn (ToolDefinition $tool): string => $tool->name, (new ToolCatalog())->tools(false));
    }

    private function assertNotFound(Closure $call): void
    {
        try {
            $call();
            $this->fail('The call was not refused.');
        } catch (ToolError $toolError) {
            $this->assertSame(-32601, $toolError->getCode());
        }
    }
}
