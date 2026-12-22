<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\CoreSpLaravelApiProvider;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\McpTenant;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolDefinition;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * A principal granted a set of tenants: `tenantId` picks one of them, and the
 * set, not the request, bounds what a call reaches.
 */
class McpGrantedTenantsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [CoreSpLaravelApiProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.mcp.read_plan', ['enabled' => true, 'allowlist' => ['list_gadgets']]);
        $app['config']->set('record.enable_tenant_id', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('gadgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamps();
        });
        DB::table('gadgets')->insert([
            ['name' => 'ACME', 'tenant_id' => 1],
            ['name' => 'GLOBEX', 'tenant_id' => 2],
            ['name' => 'INITECH', 'tenant_id' => 3],
        ]);

        Config::set('record.tables', ['gadgets' => new RecordTableType(
            table: 'gadgets',
            pmsName: 'gadget',
            hasTenantId: true,
            public: new RecordTablePublic(read: true, write: true),
            columns: [
                'id' => ['type' => 'integer', 'nullable' => false],
                'name' => ['type' => 'string', 'nullable' => false],
                'tenant_id' => ['type' => 'bigInteger', 'nullable' => true],
                'created_at' => ['type' => 'datetime', 'nullable' => true],
                'updated_at' => ['type' => 'datetime', 'nullable' => true],
            ],
        )]);
        SchemaRegistryUtils::refresh();
    }

    public function test_tenant_id_picks_a_granted_tenant_by_id_name_or_alias(): void
    {
        $this->grant($this->both());

        foreach ([2, '2', 'globex', 'GX'] as $claimed) {
            $this->assertSame(['GLOBEX'], $this->names(['tenantId' => $claimed]), (string) $claimed);
        }
    }

    public function test_the_set_wins_over_the_request_and_the_request_is_restored(): void
    {
        $this->grant($this->both());
        request()->headers->set('X-Tenant-ID', '3');

        $this->assertSame(['ACME'], $this->names(['tenantId' => '1']));
        $this->assertSame('3', (string) RecordUtils::resolveTenantIdFromRequest(request()));
    }

    public function test_a_write_lands_in_the_selected_tenant(): void
    {
        $this->grant($this->both());

        $result = (new ToolExecutor())->call('create_gadgets', ['tenantId' => 'Globex', 'payload' => ['name' => 'NEW']]);

        $this->assertFalse($result->isError, (string) $result->message);
        $this->assertSame(2, (int) DB::table('gadgets')->where('name', 'NEW')->value('tenant_id'));
    }

    public function test_a_tenant_outside_the_set_or_none_of_several_is_refused_with_the_choices(): void
    {
        $this->grant($this->both());
        request()->headers->set('X-Tenant-ID', '1');

        foreach ([['tenantId' => '3'], [], ['tenantId' => ['a' => 1]]] as $arguments) {
            try {
                (new ToolExecutor())->call('list_gadgets', $arguments);
                $this->fail('The call was not refused.');
            } catch (ToolError $toolError) {
                $this->assertSame(-32001, $toolError->getCode());
                if (!is_array($arguments['tenantId'] ?? null)) {
                    $this->assertStringContainsString('Acme Corp (id: 1, AC)', $toolError->getMessage());
                    $this->assertStringContainsString('Globex (id: 2, GX)', $toolError->getMessage());
                }
            }
        }
    }

    public function test_one_granted_tenant_needs_no_naming_and_an_empty_set_grants_none(): void
    {
        request()->headers->set('X-Tenant-ID', '1');

        $this->grant([new McpTenant('2', 'Globex')]);
        $this->assertSame(['GLOBEX'], $this->names([]));

        $this->grant([]);
        $this->assertRefused(fn (): mixed => (new ToolExecutor())->call('list_gadgets', []));
    }

    public function test_a_name_two_tenants_share_needs_the_id(): void
    {
        $this->grant([new McpTenant('1', 'Main'), new McpTenant('2', 'Main')]);

        $this->assertRefused(fn (): mixed => (new ToolExecutor())->call('list_gadgets', ['tenantId' => 'main']));
    }

    public function test_a_read_plan_runs_in_one_selected_tenant(): void
    {
        $this->grant($this->both());
        $plan = '{"version":1,"steps":[{"id":"a","tool":"list_gadgets"}],"output":{"step":"a","op":"project","fields":["name"]}';

        $result = (new ToolExecutor())->callReadPlan(json_decode($plan . ',"tenantId":"GX"}'));

        $this->assertFalse($result->isError, (string) $result->message);
        $this->assertSame([['name' => 'GLOBEX']], json_decode(json_encode($result->structuredContent['value']), true));
        $this->assertRefused(fn (): mixed => (new ToolExecutor())->callReadPlan(json_decode($plan . '}')));
    }

    public function test_the_granted_tenants_are_listed_and_described(): void
    {
        $this->grant($this->both());

        $result = (new ToolExecutor())->call('sp_api_list_granted_tenants', []);
        $this->assertSame([
            ['id' => '1', 'name' => 'Acme Corp', 'aliases' => ['AC']],
            ['id' => '2', 'name' => 'Globex', 'aliases' => ['GX']],
        ], $result->structuredContent['tenants']);

        $tools = [];
        foreach ((new ToolCatalog())->tools(false) as $tool) {
            $tools[$tool->name] = $tool;
        }

        $this->assertArrayHasKey('sp_api_list_granted_tenants', $tools);
        foreach (['list_gadgets', 'sp_api_run_plan'] as $name) {
            $this->assertStringContainsString('sp_api_list_granted_tenants', $this->tenantDescription($tools[$name]));
        }
    }

    public function test_without_a_set_nothing_changes(): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read']));
        request()->headers->set('X-Tenant-ID', '1');

        $this->assertSame(['ACME'], $this->names([]));
        $this->assertRefused(fn (): mixed => (new ToolExecutor())->call('list_gadgets', ['tenantId' => '2']));
        $this->assertNotContains('sp_api_list_granted_tenants', array_map(static fn (ToolDefinition $tool): string => $tool->name, (new ToolCatalog())->tools(false)));
        try {
            (new ToolExecutor())->call('sp_api_list_granted_tenants', []);
            $this->fail('The tool exists without a set.');
        } catch (ToolError $toolError) {
            $this->assertSame(-32601, $toolError->getCode());
        }
    }

    /** @return list<McpTenant> */
    private function both(): array
    {
        return [new McpTenant('1', 'Acme Corp', ['AC']), new McpTenant('2', 'Globex', ['GX'])];
    }

    /** @param list<McpTenant> $tenants */
    private function grant(array $tenants): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read', 'mcp:write'], tenants: $tenants));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<string>
     */
    private function names(array $arguments): array
    {
        $result = (new ToolExecutor())->call('list_gadgets', $arguments);
        $this->assertFalse($result->isError, (string) $result->message);
        $rows = json_decode(json_encode($result->structuredContent), true)['response']['data'];

        return array_column($rows, 'name');
    }

    private function tenantDescription(ToolDefinition $tool): string
    {
        return json_decode(json_encode($tool->inputSchema), true)['properties']['tenantId']['description'] ?? '';
    }

    private function assertRefused(Closure $call): void
    {
        try {
            $call();
            $this->fail('The call was not refused.');
        } catch (ToolError $toolError) {
            $this->assertSame(-32001, $toolError->getCode());
        }
    }
}
