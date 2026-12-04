<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\FunctionTools;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class HardeningFunctions
{
    public function whoseTenant(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['tenant' => RecordUtils::resolveTenantIdFromRequest($request)]);
    }

    public function noop(Request $request): JsonResponse
    {
        return RecordApiResponseService::success(['ok' => true]);
    }
}

/**
 * The review of the function tools: a tenant-scoped table's function must not
 * run without a tenant, allowlist mode and `mcpActions` apply to function
 * tools, and odd configs fail loudly instead of quietly dropping a tool.
 */
class McpFunctionToolsHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['record.mcp.enabled' => true, 'record.mcp.read_only' => false]);

        foreach (['fh_tenant', 'fh_plain', 'fh_optin', 'fh_ro', 'fh_hidden', 'a_b', 'a'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
            });
        }
    }

    public function test_a_tenant_scoped_table_function_is_refused_without_a_tenant(): void
    {
        config(['record.enable_tenant_id' => true]);
        $this->register(['fh_tenant' => $this->table('fh_tenant', hasTenantId: true, functions: ['whose' => $this->fn('whoseTenant', 'GET')])]);

        try {
            (new ToolExecutor())->call('rpc_fh_tenant_whose', []);
            $this->fail('The function ran without a tenant.');
        } catch (ToolError $toolError) {
            $this->assertSame(-32001, $toolError->getCode());
            $this->assertStringContainsString('fh_tenant', $toolError->getMessage());
        }
    }

    public function test_the_same_function_runs_as_the_requests_tenant(): void
    {
        config(['record.enable_tenant_id' => true]);
        $this->register(['fh_tenant' => $this->table('fh_tenant', hasTenantId: true, functions: ['whose' => $this->fn('whoseTenant', 'GET')])]);
        request()->headers->set('X-Tenant-ID', 'acme');

        $result = (new ToolExecutor())->call('rpc_fh_tenant_whose', []);

        $this->assertSame('acme', $result->structuredContent['response']['data']['tenant']);
    }

    public function test_a_table_that_is_not_tenant_scoped_needs_no_tenant(): void
    {
        config(['record.enable_tenant_id' => true]);
        $this->register(['fh_plain' => $this->table('fh_plain', functions: ['noop' => $this->fn('noop', 'GET')])]);

        $this->assertFalse((new ToolExecutor())->call('rpc_fh_plain_noop', [])->isError);
    }

    public function test_allowlist_mode_hides_the_functions_of_a_table_that_did_not_opt_in(): void
    {
        config(['record.mcp.mode' => 'allowlist']);
        $this->register([
            'fh_plain' => $this->table('fh_plain', functions: ['noop' => $this->fn('noop', 'GET')]),
            'fh_optin' => $this->table('fh_optin', mcp: true, functions: ['noop' => $this->fn('noop', 'GET')]),
        ]);

        $names = array_keys(FunctionTools::entries());

        $this->assertSame(['rpc_fh_optin_noop'], $names);
    }

    public function test_mcp_actions_decide_which_function_tools_a_table_offers(): void
    {
        $this->register(['fh_ro' => $this->table('fh_ro', mcpActions: ['list', 'read'], functions: [
            'look' => $this->fn('noop', 'GET'),
            'change' => $this->fn('noop', 'POST'),
        ])]);

        $names = array_keys(FunctionTools::entries());

        $this->assertContains('rpc_fh_ro_look', $names, 'a read function fits a read-only table');
        $this->assertNotContains('rpc_fh_ro_change', $names, 'a function that changes data does not');
    }

    public function test_a_hidden_table_hides_its_functions_from_mcp_but_not_from_in_process_callers(): void
    {
        $this->register(['fh_hidden' => $this->table('fh_hidden', mcp: false, functions: ['noop' => $this->fn('noop', 'GET')])]);

        $this->assertSame([], FunctionTools::entries());
        $this->assertSame(['rpc_fh_hidden_noop'], array_keys(FunctionTools::entries(honourExposure: false)));
    }

    public function test_two_functions_with_the_same_tool_name_fail_loudly(): void
    {
        $this->register([
            'a_b' => $this->table('a_b', functions: ['c' => $this->fn('noop', 'GET')]),
            'a' => $this->table('a', functions: ['b_c' => $this->fn('noop', 'GET')]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('rpc_a_b_c');
        FunctionTools::entries();
    }

    public function test_a_function_config_without_an_http_method_is_a_get_like_the_schema_tools_say(): void
    {
        config(['record.global_functions' => ['ping' => ['class' => HardeningFunctions::class, 'functionName' => 'noop', 'isPublic' => true, 'mcp' => true]]]);
        $this->register([]);

        $entry = FunctionTools::entries()['rpc_global_ping'];

        $this->assertSame('GET', $entry['method']);
    }

    public function test_a_custom_tool_cannot_take_a_function_tools_name(): void
    {
        $this->register(['fh_plain' => $this->table('fh_plain', functions: ['noop' => $this->fn('noop', 'GET')])]);
        config(['record.mcp.tools' => [HardeningShadowTool::class]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('rpc_fh_plain_noop');
        (new ToolCatalog())->tools(false);
    }

    public function test_a_data_tool_call_does_not_resolve_the_extensions_for_an_in_process_caller(): void
    {
        $this->register(['fh_plain' => $this->table('fh_plain', functions: [])]);
        config(['record.mcp.tools' => [HardeningNotATool::class]]);

        // The AI SDK record tools never name a custom tool; a bad MCP config must not break them.
        $result = (new ToolExecutor(schemaOnly: false, honourReadOnly: false))->call('list_fh_plain', []);

        $this->assertFalse($result->isError);
    }

    public function test_validate_warns_about_an_opted_in_function_that_declares_middleware(): void
    {
        $this->register(['fh_plain' => $this->table('fh_plain', functions: [
            'guarded' => new RecordFunctionType(httpMethod: 'GET', class: HardeningFunctions::class, functionName: 'noop', isPublic: true, middleware: ['can:see-secrets'], mcp: true),
        ])]);

        $this->artisan('sp-laravel-api:validate')
            ->expectsOutputToContain("rpc_fh_plain_guarded declares middleware (can:see-secrets)")
            ->run();

        $this->countOutputExpectations();
    }

    /**
     * @param array<string, RecordTableType> $tables
     */
    private function register(array $tables): void
    {
        config(['record.tables' => $tables]);
        SchemaRegistryUtils::refresh();
    }

    /**
     * @param array<string, RecordFunctionType> $functions
     */
    private function table(string $name, bool $hasTenantId = false, ?bool $mcp = null, ?array $mcpActions = null, array $functions = []): RecordTableType
    {
        return new RecordTableType(
            table: $name,
            pmsName: $name,
            hasTenantId: $hasTenantId,
            public: new RecordTablePublic(read: true, write: true),
            columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
            functions: $functions,
            mcp: $mcp,
            mcpActions: $mcpActions,
        );
    }

    private function fn(string $method, string $http): RecordFunctionType
    {
        return new RecordFunctionType(httpMethod: $http, class: HardeningFunctions::class, functionName: $method, isPublic: true, mcp: true);
    }
}

class HardeningNotATool
{
}

class HardeningShadowTool implements McpTool
{
    public function name(): string
    {
        return 'rpc_fh_plain_noop';
    }

    public function description(): string
    {
        return 'Shadows a function tool.';
    }

    /**
     * @return array<string, string>
     */
    public function inputSchema(): array
    {
        return ['type' => 'object'];
    }

    public function outputSchema(): ?array
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function permission(): ?array
    {
        return null;
    }

    /**
     * @return array{}
     */
    public function handle(array $arguments): array
    {
        return [];
    }
}
