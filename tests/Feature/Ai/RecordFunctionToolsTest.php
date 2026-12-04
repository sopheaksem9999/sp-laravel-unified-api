<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\Request;
use Sopheak\Core\Ai\RecordTool;
use Sopheak\Core\Ai\RecordTools;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Tests\Concerns\UsesLaravelAi;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTablePublic;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class AiToolFunctions
{
    public function summary(HttpRequest $request): JsonResponse
    {
        return RecordApiResponseService::success(['status' => $request->query('status')]);
    }

    public function publish(HttpRequest $request): JsonResponse
    {
        return RecordApiResponseService::success(['published' => $request->input('id')]);
    }

    public function ping(HttpRequest $request): JsonResponse
    {
        return RecordApiResponseService::success(['pong' => true]);
    }
}

/**
 * `RecordTools::functions()` hands an agent the RPC functions that opted in
 * with `mcp: true`, through the same executor as MCP.
 *
 * @internal
 */
class RecordFunctionToolsTest extends TestCase
{
    use UsesLaravelAi;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.global_functions', [
            'ping' => new RecordFunctionType(httpMethod: 'GET', class: AiToolFunctions::class, functionName: 'ping', isPublic: true, mcp: true),
        ]);
        $app['config']->set('record.tables', [
            'ai_templates' => new RecordTableType(
                table: 'ai_templates',
                pmsName: 'ai_templates',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
                functions: [
                    'summary' => new RecordFunctionType(httpMethod: 'GET', class: AiToolFunctions::class, functionName: 'summary', isPublic: true, mcp: true),
                    'publish' => new RecordFunctionType(httpMethod: 'POST', class: AiToolFunctions::class, functionName: 'publish', isPublic: true, mcp: true),
                    'private' => new RecordFunctionType(httpMethod: 'GET', class: AiToolFunctions::class, functionName: 'ping', isPublic: true),
                ],
            ),
            'ai_plain' => new RecordTableType(
                table: 'ai_plain',
                pmsName: 'ai_plain',
                hasTenantId: false,
                public: new RecordTablePublic(read: true, write: true),
                columns: ['id' => ['type' => 'bigint', 'nullable' => false]],
            ),
        ]);
    }

    protected function setUp(): void
    {
        $this->requireLaravelAi();
        parent::setUp();

        foreach (['ai_templates', 'ai_plain'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
            });
        }

        SchemaRegistryUtils::refresh();
        Gate::before(static fn (): ?bool => null);
        $this->actingAs(new GenericUser(['id' => 5]), 'api');
    }

    public function test_functions_lists_only_the_opted_in_functions_of_the_table(): void
    {
        $this->assertSame(['rpc_ai_templates_summary', 'rpc_ai_templates_publish'], RecordTools::functions('ai_templates')->names());
    }

    public function test_only_and_except_take_function_names(): void
    {
        $this->assertSame(['rpc_ai_templates_summary'], RecordTools::functions('ai_templates')->only(['summary'])->names());
        $this->assertSame(['rpc_ai_templates_publish'], RecordTools::functions('ai_templates')->except(['summary'])->names());
    }

    public function test_a_function_name_the_set_does_not_have_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('private');
        RecordTools::functions('ai_templates')->only(['private']);
    }

    public function test_global_functions_have_their_own_set(): void
    {
        $this->assertSame(['rpc_global_ping'], RecordTools::globalFunctions()->names());
    }

    public function test_a_table_without_opted_in_functions_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ai_plain');
        RecordTools::functions('ai_plain');
    }

    public function test_an_unknown_table_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecordTools::functions('nope');
    }

    public function test_a_function_tool_runs_in_process(): void
    {
        $tool = RecordTools::functions('ai_templates')->only(['summary'])->toArray()[0];

        $out = json_decode($tool->handle(new Request(['status' => 'open'])), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('open', $out['response']['data']['status']);
    }

    public function test_a_function_that_changes_data_asks_for_approval_and_a_read_does_not(): void
    {
        [$summary, $publish] = RecordTools::functions('ai_templates')->toArray();

        $this->assertInstanceOf(RecordTool::class, $publish);
        $this->assertNull($summary->shouldRequestApproval(new Request([])));

        $approval = $publish->shouldRequestApproval(new Request([]));
        $this->assertInstanceOf(Approval::class, $approval);
        $this->assertSame('The publish function of ai_templates changes data', $approval->reason);
    }

    public function test_every_function_tool_has_a_schema_the_ai_sdk_can_read(): void
    {
        foreach (RecordTools::functions('ai_templates')->toArray() as $tool) {
            $properties = $tool->schema(new JsonSchemaTypeFactory());

            $this->assertIsArray($properties, $tool->name());
        }
    }

    public function test_without_approval_applies_to_function_tools_too(): void
    {
        [, $publish] = RecordTools::functions('ai_templates')->withoutApproval()->toArray();

        $this->assertNull($publish->shouldRequestApproval(new Request([])));
    }
}
