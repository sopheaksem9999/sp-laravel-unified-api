<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class PathParamFunctions
{
    public function details(Request $request, string $id): JsonResponse
    {
        return RecordApiResponseService::success(['id' => $id, 'verbose' => $request->query('verbose')]);
    }

    public function pair(Request $request, string $first, string $second): JsonResponse
    {
        return RecordApiResponseService::success(['first' => $first, 'second' => $second]);
    }
}

/**
 * An RPC function whose route has path parameters (`details/{id}`) is a tool
 * with one required argument per parameter, checked before it goes into the route.
 */
class McpFunctionPathParametersTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'pp_orders' => new RecordTableType(
                table: 'pp_orders',
                pmsName: 'pp_orders',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
                functions: [
                    'details/{id}' => new RecordFunctionType(
                        httpMethod: 'GET',
                        class: PathParamFunctions::class,
                        functionName: 'details',
                        isPublic: true,
                        querySchema: ['type' => 'object', 'properties' => ['verbose' => ['type' => 'string']]],
                        mcp: true,
                    ),
                    'pair/{first}/{second}' => new RecordFunctionType(httpMethod: 'GET', class: PathParamFunctions::class, functionName: 'pair', isPublic: true, mcp: true),
                    'optional/{id?}' => new RecordFunctionType(httpMethod: 'GET', class: PathParamFunctions::class, functionName: 'details', isPublic: true, mcp: true),
                    'hidden/{id}' => new RecordFunctionType(httpMethod: 'GET', class: PathParamFunctions::class, functionName: 'details', isPublic: true),
                ],
            ),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('pp_orders', function (Blueprint $table): void {
            $table->id();
        });

        SchemaRegistryUtils::refresh();
    }

    public function test_a_path_parameter_function_is_listed_with_a_required_argument(): void
    {
        $tool = $this->rpcTool('rpc_pp_orders_details_id');

        $this->assertSame(['id'], $tool['inputSchema']['required']);
        $this->assertSame('string', $tool['inputSchema']['properties']['id']['type']);
        $this->assertArrayHasKey('verbose', $tool['inputSchema']['properties'], 'the function keeps its own schema');

        $pair = $this->rpcTool('rpc_pp_orders_pair_first_second');
        $this->assertSame(['first', 'second'], $pair['inputSchema']['required']);
    }

    public function test_an_optional_or_unopted_path_function_is_not_a_tool(): void
    {
        $names = array_column($this->rpcList(), 'name');

        $this->assertNotContains('rpc_pp_orders_optional__id__', $names);
        $this->assertNotContains('rpc_pp_orders_hidden_id', $names);
        $this->assertCount(2, array_filter($names, static fn (string $name): bool => str_starts_with($name, 'rpc_pp_orders_')));
    }

    public function test_the_argument_reaches_the_function_as_its_route_parameter(): void
    {
        $result = $this->rpcCall('rpc_pp_orders_details_id', ['id' => '42', 'verbose' => 'yes'])['result'];

        $this->assertSame('42', $result['structuredContent']['response']['data']['id']);
        $this->assertSame('yes', $result['structuredContent']['response']['data']['verbose']);

        $pair = $this->rpcCall('rpc_pp_orders_pair_first_second', ['first' => 'a', 'second' => 'b'])['result'];
        $this->assertSame(['first' => 'a', 'second' => 'b'], $pair['structuredContent']['response']['data']);
    }

    public function test_an_integer_argument_is_accepted(): void
    {
        $result = $this->rpcCall('rpc_pp_orders_details_id', ['id' => 7])['result'];

        $this->assertSame('7', $result['structuredContent']['response']['data']['id']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unsafeValues(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'blank' => ['  '],
            'dot' => ['.'],
            'dot dot' => ['..'],
            'slash' => ['1/2'],
            'backslash' => ['1\\2'],
            'control character' => ["1\n2"],
            'array' => [['1']],
        ];
    }

    #[DataProvider('unsafeValues')]
    public function test_a_missing_or_unsafe_argument_is_refused_before_the_function_runs(mixed $value): void
    {
        $arguments = null === $value ? [] : ['id' => $value];

        $response = $this->rpcCall('rpc_pp_orders_details_id', $arguments);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertArrayNotHasKey('result', $response);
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
