<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * The MCP `list_{table}` tool pages with a cursor like the HTTP route: rows that share a
 * timestamp are each returned exactly once, and `meta.cursor` goes back in `queryParams.cursor`.
 */
class McpListCursorTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.tables', [
            'mc_events' => new RecordTableType(
                table: 'mc_events',
                pmsName: 'mc_events',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: [
                    'id' => ['type' => 'bigint', 'nullable' => false],
                    'label' => ['type' => 'string', 'nullable' => true],
                    'created_at' => ['type' => 'datetime', 'nullable' => true],
                ],
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('mc_events', function (Blueprint $table): void {
            $table->id();
            $table->string('label')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // 9 rows over 3 timestamps: every page boundary falls inside a run of equal timestamps.
        foreach (range(1, 9) as $n) {
            DB::table('mc_events')->insert(['id' => $n, 'label' => 'e' . $n, 'created_at' => '2026-11-30 10:00:0' . intdiv($n - 1, 3)]);
        }

        SchemaRegistryUtils::refresh();
    }

    public function test_the_list_tool_pages_through_rows_with_equal_timestamps_exactly_once(): void
    {
        $seen = [];
        $cursor = '';

        for ($page = 0; $page < 10; $page++) {
            $result = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => 'list_mc_events',
                'arguments' => ['queryParams' => ['per_page' => 2, 'sortby' => 'created_at', 'order' => 'asc', 'cursor' => $cursor]],
            ]])['result'];

            $this->assertArrayNotHasKey('isError', $result);
            $body = $result['structuredContent']['response'];
            $rows = $body['data'] ?? [];
            array_push($seen, ...array_column($rows, 'id'));

            $next = $body['meta']['next_cursor'] ?? null;
            if ($next === null || $rows === []) {
                break;
            }

            $cursor = $next;
        }

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $seen, 'every row once, none skipped or repeated');
    }

    public function test_walking_back_with_direction_prev_also_returns_every_row_once(): void
    {
        $call = static fn (array $query): array => (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'list_mc_events',
            'arguments' => ['queryParams' => $query + ['per_page' => 2, 'sortby' => 'created_at', 'order' => 'asc']],
        ]])['result']['structuredContent']['response'];

        $first = $call(['cursor' => '']);
        $last = $call(['cursor' => (string) $first['meta']['last_cursor']]);
        $seen = array_column($last['data'], 'id');
        $cursor = $last['meta']['prev_cursor'];

        for ($i = 0; $i < 10 && $cursor !== null; $i++) {
            $page = $call(['cursor' => (string) $cursor, 'direction' => 'prev']);
            if ($page['data'] === []) {
                break;
            }

            array_unshift($seen, ...array_column($page['data'], 'id'));
            $cursor = $page['meta']['prev_cursor'] ?? null;
        }

        $this->assertSame(array_values(array_unique($seen)), $seen, 'no row repeated going backwards');
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $seen, 'every row, in order, none skipped');
    }
}
