<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Sopheak\Core\Mcp\Contracts\McpPrompt;
use Sopheak\Core\Mcp\Contracts\McpResource;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;

/**
 * The generated classes have to work as they are: implement the contract, load,
 * be listed and answer, so a first tool is one command and one config line.
 */
class MakeMcpClassCommandsTest extends TestCase
{
    private const NS = 'App\\Mcp\\';

    /** @var array<int, string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('record.mcp.enabled', true);
        $app['config']->set('record.mcp.read_only', false);
    }

    public function test_a_generated_tool_works_unmodified(): void
    {
        $file = $this->generate('sp-laravel-api:make-mcp-tool', 'find_widgets', ['--resource' => 'widgets']);
        require_once $file;

        $tool = $this->generated('FindWidgetsTool');
        $this->assertInstanceOf(McpTool::class, $tool);
        $this->assertSame('find_widgets', $tool->name());
        $this->assertFalse($tool->changesData());
        $this->assertSame(['resource' => 'widgets', 'action' => 'read'], $tool->permission());

        config(['record.mcp.tools' => [self::NS . 'FindWidgetsTool']]);
        $this->assertContains('find_widgets', array_column($this->rpc('tools/list')['result']['tools'], 'name'));
    }

    public function test_the_write_option_makes_a_data_changing_tool(): void
    {
        $file = $this->generate('sp-laravel-api:make-mcp-tool', 'save_widget', ['--write' => true, '--resource' => 'widgets']);
        require_once $file;

        $tool = $this->generated('SaveWidgetTool');
        $this->assertTrue($tool->changesData());
        $this->assertSame(['resource' => 'widgets', 'action' => 'update'], $tool->permission());
    }

    public function test_a_tool_without_a_resource_checks_nothing_itself(): void
    {
        $file = $this->generate('sp-laravel-api:make-mcp-tool', 'ping_widgets');
        require_once $file;

        $this->assertNull(($this->generated('PingWidgetsTool'))->permission());
    }

    public function test_a_generated_resource_and_prompt_work_unmodified(): void
    {
        require_once $this->generate('sp-laravel-api:make-mcp-resource', 'widget_guide');
        require_once $this->generate('sp-laravel-api:make-mcp-prompt', 'review_widget');

        $this->assertInstanceOf(McpResource::class, $this->generated('WidgetGuideResource'));
        $this->assertInstanceOf(McpPrompt::class, $this->generated('ReviewWidgetPrompt'));

        config([
            'record.mcp.resources' => [self::NS . 'WidgetGuideResource'],
            'record.mcp.prompts' => [self::NS . 'ReviewWidgetPrompt'],
        ]);

        $this->assertContains('app://widget_guide', array_column($this->rpc('resources/list')['result']['resources'], 'uri'));
        $this->assertContains('review_widget', array_column($this->rpc('prompts/list')['result']['prompts'], 'name'));
    }

    public function test_it_refuses_to_overwrite_without_force(): void
    {
        $this->generate('sp-laravel-api:make-mcp-tool', 'dup_widget');

        $this->artisan('sp-laravel-api:make-mcp-tool', ['name' => 'dup_widget'])
            ->expectsOutputToContain('already exists')
            ->assertExitCode(1);

        $this->artisan('sp-laravel-api:make-mcp-tool', ['name' => 'dup_widget', '--force' => true])->assertExitCode(0);
    }

    public function test_an_unsafe_name_is_refused_and_nothing_is_written(): void
    {
        foreach (['../evil', 'a/b', '1abc', ''] as $name) {
            $this->artisan('sp-laravel-api:make-mcp-tool', ['name' => $name])->assertExitCode(1);
        }

        $this->assertFileDoesNotExist(app_path('Mcp/EvilTool.php'));
    }

    public function test_it_prints_the_config_line(): void
    {
        $this->artisan('sp-laravel-api:make-mcp-tool', ['name' => 'line_widget'])
            ->expectsOutputToContain("'tools' => [\\App\\Mcp\\LineWidgetTool::class]")
            ->assertExitCode(0);

        $this->created[] = app_path('Mcp/LineWidgetTool.php');
    }

    private function generated(string $class): object
    {
        $fqcn = self::NS . $class;

        return new $fqcn();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generate(string $command, string $name, array $options = []): string
    {
        $class = str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
        $suffix = ucfirst(substr($command, strlen('sp-laravel-api:make-mcp-')));
        $file = app_path('Mcp/' . $class . $suffix . '.php');

        if (is_file($file)) {
            unlink($file);
        }

        $this->artisan($command, ['name' => $name] + $options)->assertExitCode(0);
        $this->assertFileExists($file);
        $this->created[] = $file;

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private function rpc(string $method): array
    {
        return (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]);
    }
}
