<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpPrompt;
use Sopheak\Core\Mcp\Contracts\McpResource;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\Servers\DataServer;
use Sopheak\Core\Mcp\Servers\SchemaServer;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\Support\ArrayMcpTransport;
use Sopheak\Core\Tests\TestCase;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

class CustomEchoTool implements McpTool
{
    public function name(): string
    {
        return 'echo_back';
    }

    public function description(): string
    {
        return 'Echo the text back.';
    }

    /**
     * @return array<string, array<string, array<string, string>>|string[]|string>
     */
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']];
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
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        return ['echo' => $arguments['text'] ?? null];
    }
}

class CustomWriteTool extends CustomEchoTool
{
    public function name(): string
    {
        return 'archive_all';
    }

    public function changesData(): bool
    {
        return true;
    }
}

class CustomProtectedTool extends CustomEchoTool
{
    public function name(): string
    {
        return 'secret_report';
    }

    /**
     * @return array<string, string>
     */
    public function permission(): ?array
    {
        return ['resource' => 'secret_things', 'action' => 'read'];
    }
}

class CustomFailingTool extends CustomEchoTool
{
    public function name(): string
    {
        return 'fail_tool';
    }

    public function handle(array $arguments): array
    {
        throw match ($arguments['mode'] ?? '') {
            'validation' => ValidationException::withMessages(['text' => ['The text is bad.']]),
            'database' => new QueryException('sqlite', 'select secret from t', ['x'], new PDOException('SQLSTATE[HY000]: leaked detail')),
            default => new RuntimeException('plain failure'),
        };
    }
}

class CustomShadowTool extends CustomEchoTool
{
    public function name(): string
    {
        return 'list_secret_things';
    }
}

class CustomNotATool
{
}

class CustomHelloResource implements McpResource
{
    public function uri(): string
    {
        return 'app://hello';
    }

    public function name(): string
    {
        return 'Hello';
    }

    public function description(): string
    {
        return 'A greeting.';
    }

    public function mimeType(): string
    {
        return 'text/plain';
    }

    public function read(): string
    {
        return 'hello world';
    }
}

class CustomGreetingPrompt implements McpPrompt
{
    public function name(): string
    {
        return 'greet';
    }

    public function description(): string
    {
        return 'Greet someone.';
    }

    /**
     * @return array<int, array<string, string|bool>>
     */
    public function arguments(): array
    {
        return [['name' => 'who', 'description' => 'Who to greet', 'required' => true]];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function messages(array $arguments): array
    {
        return [
            ['role' => 'user', 'text' => 'Please greet ' . ($arguments['who'] ?? '')],
            ['role' => 'assistant', 'text' => 'Hello!'],
        ];
    }
}

class CustomBriefing
{
    public function __invoke(): string
    {
        return 'Use echo_back first.';
    }
}

/**
 * An app registers its own MCP tools, resources and prompts in config. They go
 * through the same read-only, scope, permission and error handling as built-in
 * tools, on both drivers.
 */
class McpCustomExtensionsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
        $app['config']->set('record.tables', [
            'secret_things' => new RecordTableType(table: 'secret_things', pmsName: 'secret_things', hasTenantId: false, columns: ['id' => ['type' => 'bigint', 'nullable' => false]]),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('secret_things', function (Blueprint $table): void {
            $table->id();
        });
        SchemaRegistryUtils::refresh();

        config([
            'record.mcp.tools' => [CustomEchoTool::class, CustomWriteTool::class, CustomProtectedTool::class, CustomFailingTool::class],
            'record.mcp.resources' => [CustomHelloResource::class],
            'record.mcp.prompts' => [CustomGreetingPrompt::class],
        ]);
    }

    public function test_a_custom_tool_is_listed_with_its_schema_and_annotations(): void
    {
        $tool = $this->legacyTool('echo_back');

        $this->assertSame('Echo the text back.', $tool['description']);
        $this->assertSame(['text'], $tool['inputSchema']['required']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($this->legacyTool('archive_all')['annotations']['readOnlyHint']);
    }

    public function test_a_custom_tool_runs_and_returns_structured_content(): void
    {
        $result = $this->legacyCall('echo_back', ['text' => 'hi'])['result'];

        $this->assertSame(['echo' => 'hi'], $result['structuredContent']);
        $this->assertSame('{"echo":"hi"}', $result['content'][0]['text']);
    }

    public function test_read_only_mode_hides_and_refuses_a_tool_that_changes_data(): void
    {
        config(['record.mcp.read_only' => true]);

        $names = array_column($this->legacyList()['result']['tools'], 'name');
        $this->assertContains('echo_back', $names);
        $this->assertNotContains('archive_all', $names);
        $this->assertSame(-32601, $this->legacyCall('archive_all', [])['error']['code']);
    }

    public function test_a_read_scoped_key_cannot_call_a_tool_that_changes_data(): void
    {
        request()->attributes->set(McpPrincipal::ATTRIBUTE, new McpPrincipal(scopes: ['mcp:read']));

        $names = array_column($this->legacyList()['result']['tools'], 'name');
        $this->assertContains('echo_back', $names);
        $this->assertNotContains('archive_all', $names);
        $this->assertSame(-32002, $this->legacyCall('archive_all', [])['error']['code']);
    }

    public function test_the_declared_permission_is_checked(): void
    {
        $this->assertSame(-32001, $this->legacyCall('secret_report', [])['error']['code'], 'no user, so unauthenticated');
    }

    public function test_failures_are_mapped_like_the_data_tools(): void
    {
        $validation = $this->legacyCall('fail_tool', ['mode' => 'validation'])['result'];
        $this->assertTrue($validation['isError']);
        $this->assertStringStartsWith('Validation failed:', $validation['content'][0]['text']);

        $database = $this->legacyCall('fail_tool', ['mode' => 'database'])['result'];
        $this->assertSame('The database rejected the operation.', $database['content'][0]['text']);

        $plain = $this->legacyCall('fail_tool', ['mode' => 'plain'])['result'];
        $this->assertSame('plain failure', $plain['content'][0]['text']);
    }

    public function test_a_class_that_is_not_a_tool_fails_loudly(): void
    {
        config(['record.mcp.tools' => [CustomNotATool::class]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(CustomNotATool::class);
        (new ToolCatalog())->tools(false);
    }

    public function test_a_name_that_collides_is_refused(): void
    {
        config(['record.mcp.tools' => [CustomEchoTool::class, CustomEchoTool::class]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('echo_back');
        (new ToolCatalog())->tools(false);
    }

    public function test_a_name_that_shadows_a_built_in_tool_is_refused(): void
    {
        config(['record.mcp.tools' => [CustomShadowTool::class]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('list_secret_things');
        (new ToolCatalog())->tools(false);
    }

    public function test_a_custom_resource_is_listed_and_read(): void
    {
        $server = new McpServerService();

        $listed = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list'])['result']['resources'];
        $hello = array_values(array_filter($listed, static fn (array $r): bool => 'app://hello' === $r['uri']))[0];
        $this->assertSame('text/plain', $hello['mimeType']);
        $this->assertContains('schema://secret_things', array_column($listed, 'uri'), 'built-in resources stay');

        $read = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'app://hello']]);
        $this->assertSame('hello world', $read['result']['contents'][0]['text']);
        $this->assertSame('text/plain', $read['result']['contents'][0]['mimeType']);
    }

    public function test_prompts_are_listed_and_rendered(): void
    {
        $server = new McpServerService();

        $listed = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list'])['result']['prompts'];
        $this->assertSame('greet', $listed[0]['name']);
        $this->assertSame([['name' => 'who', 'description' => 'Who to greet', 'required' => true]], $listed[0]['arguments']);

        $got = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/get', 'params' => ['name' => 'greet', 'arguments' => ['who' => 'Ada']]])['result'];
        $this->assertSame('user', $got['messages'][0]['role']);
        $this->assertSame('Please greet Ada', $got['messages'][0]['content']['text']);
        $this->assertSame('assistant', $got['messages'][1]['role']);
    }

    public function test_a_prompt_without_a_required_argument_is_an_invalid_params_error(): void
    {
        $response = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get', 'params' => ['name' => 'greet', 'arguments' => []]]);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('who', $response['error']['message']);
    }

    public function test_initialize_advertises_prompts_and_instructions_only_when_configured(): void
    {
        $plain = $this->initialize(withPrompts: false);
        $this->assertArrayNotHasKey('prompts', $plain['capabilities']);
        $this->assertArrayNotHasKey('instructions', $plain);

        config(['record.mcp.instructions' => CustomBriefing::class]);
        $configured = $this->initialize(withPrompts: true);
        $this->assertArrayHasKey('prompts', $configured['capabilities']);
        $this->assertSame('Use echo_back first.', $configured['instructions']);

        config(['record.mcp.instructions' => 'Plain text briefing.']);
        $this->assertSame('Plain text briefing.', $this->initialize(withPrompts: true)['instructions']);
    }

    public function test_the_schema_only_server_serves_no_custom_resources_prompts_or_instructions(): void
    {
        config(['record.mcp.instructions' => CustomBriefing::class]);
        $server = new McpServerService(true);

        $listed = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list'])['result']['resources'];
        $this->assertNotContains('app://hello', array_column($listed, 'uri'));
        $this->assertContains('schema://secret_things', array_column($listed, 'uri'), 'the schema resources stay');

        $read = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'app://hello']]);
        $this->assertArrayHasKey('error', $read);

        $this->assertSame([], $server->handleRequest(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/list'])['result']['prompts']);

        $init = $server->handleRequest(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'initialize'])['result'];
        $this->assertArrayNotHasKey('prompts', $init['capabilities']);
        $this->assertArrayNotHasKey('instructions', $init);
    }

    public function test_the_laravel_schema_server_serves_no_custom_resources(): void
    {
        $transport = new ArrayMcpTransport();
        (new SchemaServer($transport))->start();

        $resources = $transport->feed(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list']);

        $this->assertNotContains('app://hello', array_column($resources['result']['resources'], 'uri'));
    }

    public function test_the_laravel_server_publishes_the_same_tools_resources_prompts_and_instructions(): void
    {
        config(['record.mcp.instructions' => CustomBriefing::class]);

        $transport = new ArrayMcpTransport();
        (new DataServer($transport))->start();

        $init = $transport->feed(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        $this->assertSame('Use echo_back first.', $init['result']['instructions']);

        $tools = $transport->feed(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $this->assertContains('echo_back', array_column($tools['result']['tools'], 'name'));

        $call = $transport->feed(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'echo_back', 'arguments' => ['text' => 'hi']]]);
        $this->assertSame(['echo' => 'hi'], $call['result']['structuredContent']);

        $forbidden = $transport->feed(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'secret_report', 'arguments' => []]]);
        $this->assertSame(-32001, $forbidden['error']['code']);

        $resources = $transport->feed(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/list']);
        $this->assertContains('app://hello', array_column($resources['result']['resources'], 'uri'));

        $read = $transport->feed(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/read', 'params' => ['uri' => 'app://hello']]);
        $this->assertSame('hello world', $read['result']['contents'][0]['text']);

        $prompts = $transport->feed(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'prompts/list']);
        $this->assertSame('greet', $prompts['result']['prompts'][0]['name']);

        $prompt = $transport->feed(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'prompts/get', 'params' => ['name' => 'greet', 'arguments' => ['who' => 'Ada']]]);
        $this->assertSame('Please greet Ada', $prompt['result']['messages'][0]['content']['text']);
        $this->assertSame('assistant', $prompt['result']['messages'][1]['role']);
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyList(): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyTool(string $name): array
    {
        $found = array_values(array_filter($this->legacyList()['result']['tools'], static fn (array $tool): bool => $name === $tool['name']));
        $this->assertNotSame([], $found, $name . ' is not listed');

        return $found[0];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function legacyCall(string $name, array $arguments): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(bool $withPrompts): array
    {
        config(['record.mcp.prompts' => $withPrompts ? [CustomGreetingPrompt::class] : []]);

        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])['result'];
    }
}
