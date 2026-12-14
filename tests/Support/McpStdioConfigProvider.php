<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;

/**
 * Test-only. A bare Testbench CLI app has no published config/sp-record.php, so
 * `record.mcp.*` is empty. This provider (listed first in testbench.yaml so it
 * registers before the package) reads the SP_MCP_* environment into that
 * config, letting the stdio test choose a driver for its subprocess. PHPUnit
 * never loads testbench.yaml, so it has no effect on the test suite.
 */
final class McpStdioConfigProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'record.mcp.enabled' => filter_var(getenv('SP_MCP_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
            'record.mcp.read_only' => true,
            'record.mcp.driver' => getenv('SP_MCP_DRIVER') ?: 'legacy',
        ]);
    }

    public function boot(): void
    {
        if ('true' !== getenv('SP_TEST_MCP_READ_PLAN')) {
            return;
        }

        config([
            'sp-api.auth.guard' => 'web',
            'database.default' => 'stdio_mcp',
            'database.connections.stdio_mcp' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'record.mcp.read_plan' => ['enabled' => true, 'allowlist' => ['list_stdio_widgets', 'read_stdio_widgets']],
            'record.tables' => ['stdio_widgets' => new RecordTableType(
                table: 'stdio_widgets',
                hasTenantId: false,
                softDeletes: false,
                public: new RecordTablePublic(read: true),
                columns: [
                    'id' => ['type' => 'integer', 'nullable' => false],
                    'label' => ['type' => 'string', 'nullable' => false],
                ],
            )],
        ]);
        Schema::create('stdio_widgets', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
        });
        DB::table('stdio_widgets')->insert(['id' => 1, 'label' => 'sample']);
    }
}
