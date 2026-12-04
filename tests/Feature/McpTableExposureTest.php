<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Mcp\ToolDefinition;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Mcp\SchemaTools;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `mcp` and `mcpActions` on a table hide it, or some of its actions, from
 * agents. The HTTP routes of the same table are not touched.
 */
class McpTableExposureTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'expo_open' => $this->table('expo_open'),
            'expo_hidden' => $this->table('expo_hidden', mcp: false),
            'expo_optin' => $this->table('expo_optin', mcp: true),
            'expo_limited' => $this->table('expo_limited', mcpActions: ['list', 'read']),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['expo_open', 'expo_hidden', 'expo_optin', 'expo_limited'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('name')->nullable();
            });
        }

        SchemaRegistryUtils::refresh();
    }

    public function test_a_table_with_mcp_false_has_no_tools(): void
    {
        $names = $this->toolNames();

        $this->assertContains('list_expo_open', $names);
        $this->assertNotContains('list_expo_hidden', $names);
        $this->assertNotContains('create_expo_hidden', $names);
    }

    public function test_mcp_actions_narrow_a_visible_table(): void
    {
        $names = $this->toolNames();

        $this->assertContains('list_expo_limited', $names);
        $this->assertContains('read_expo_limited', $names);
        $this->assertNotContains('create_expo_limited', $names);
        $this->assertNotContains('update_expo_limited', $names);
        $this->assertNotContains('delete_expo_limited', $names);
    }

    public function test_calling_a_hidden_tool_is_not_found(): void
    {
        foreach (['list_expo_hidden', 'create_expo_limited'] as $name) {
            try {
                (new ToolExecutor())->call($name, ['payload' => ['name' => 'x']]);
                $this->fail($name . ' ran');
            } catch (ToolError $toolError) {
                $this->assertSame(-32601, $toolError->getCode(), $name);
            }
        }
    }

    public function test_a_visible_tool_still_runs(): void
    {
        $result = (new ToolExecutor())->call('list_expo_open', []);

        $this->assertFalse($result->isError);
    }

    public function test_the_http_routes_of_a_hidden_table_still_work(): void
    {
        $this->getJson('/api/expo_hidden')->assertOk();
    }

    public function test_the_schema_resource_of_a_hidden_table_is_gone(): void
    {
        $uris = array_column((new ToolCatalog())->resources(), 'uri');

        $this->assertContains('schema://expo_open', $uris);
        $this->assertNotContains('schema://expo_hidden', $uris);

        $this->expectException(ToolError::class);
        (new ToolExecutor())->readResource('schema://expo_hidden');
    }

    public function test_the_schema_tools_do_not_describe_a_hidden_table(): void
    {
        $executor = new ToolExecutor();

        $listed = $executor->call('sp_api_list_endpoints', [])->structuredContent['endpoints'];
        $tables = array_unique(array_filter(array_column($listed, 'table')));

        $this->assertContains('expo_open', $tables);
        $this->assertNotContains('expo_hidden', $tables);

        $this->assertTrue($executor->call('sp_api_get_endpoint', ['endpoint' => 'expo_hidden'])->isError);
        $this->assertFalse($executor->call('sp_api_get_endpoint', ['endpoint' => 'expo_open'])->isError);
    }

    public function test_the_unfiltered_schema_tools_still_list_every_table(): void
    {
        // The tenant-scope test trait walks these; hiding is an agent-facing filter only.
        $tables = array_column((new SchemaTools())->listEndpoints([]), 'table');

        $this->assertContains('expo_hidden', $tables);
    }

    public function test_allowlist_mode_hides_a_table_that_did_not_opt_in(): void
    {
        config(['record.mcp.mode' => 'allowlist']);

        $names = $this->toolNames();

        $this->assertContains('list_expo_optin', $names);
        $this->assertNotContains('list_expo_open', $names);
        $this->assertNotContains('list_expo_hidden', $names);
    }

    public function test_allowlist_mode_refuses_a_call_to_a_table_that_did_not_opt_in(): void
    {
        config(['record.mcp.mode' => 'allowlist']);

        $this->expectException(ToolError::class);
        (new ToolExecutor())->call('list_expo_open', []);
    }

    public function test_in_process_callers_are_not_filtered(): void
    {
        // The AI SDK record tools are picked by the developer in code; the MCP
        // switch must not remove them.
        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, (new ToolCatalog())->data(readOnly: false, honourMcpExposure: false));

        $this->assertContains('list_expo_hidden', $names);
    }

    public function test_the_legacy_server_lists_and_refuses_the_same_way(): void
    {
        $server = new McpServerService();

        $listed = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $names = array_column($listed['result']['tools'], 'name');
        $this->assertNotContains('list_expo_hidden', $names);

        $called = $server->handleRequest([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'list_expo_hidden', 'arguments' => []],
        ]);
        $this->assertSame(-32601, $called['error']['code']);
    }

    /**
     * @return list<string>
     */
    private function toolNames(): array
    {
        return array_map(static fn (ToolDefinition $tool): string => $tool->name, (new ToolCatalog())->data(readOnly: false));
    }

    /**
     * @param list<string>|null $mcpActions
     */
    private function table(string $name, ?bool $mcp = null, ?array $mcpActions = null): RecordTableType
    {
        return new RecordTableType(
            table: $name,
            pmsName: $name,
            hasTenantId: false,
            public: new RecordTablePublic(read: true, write: true),
            columns: ['id' => ['type' => 'bigint', 'nullable' => false], 'name' => ['type' => 'string', 'nullable' => true]],
            mcp: $mcp,
            mcpActions: $mcpActions,
        );
    }
}
