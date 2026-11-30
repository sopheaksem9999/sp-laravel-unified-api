<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

class MakeMcpResourceCommand extends MakeMcpClassCommand
{
    protected $signature = 'sp-laravel-api:make-mcp-resource
                            {name : Resource name (e.g. workspace_guide); the class is WorkspaceGuideResource}
                            {--force : Overwrite the class if it exists}';

    protected $description = 'Create a custom MCP resource class under app/Mcp.';

    protected function suffix(): string
    {
        return 'Resource';
    }

    protected function configKey(): string
    {
        return 'resources';
    }

    protected function render(string $namespace, string $class, string $base): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Sopheak\\Core\\Mcp\\Contracts\\McpResource;

/**
 * Register in config/sp-record.php: 'mcp' => ['resources' => [\\{$namespace}\\{$class}::class]].
 */
class {$class} implements McpResource
{
    public function uri(): string
    {
        return 'app://{$base}';
    }

    public function name(): string
    {
        return '{$base}';
    }

    public function description(): string
    {
        return 'TODO: say what an agent finds here.';
    }

    public function mimeType(): string
    {
        return 'text/markdown';
    }

    public function read(): string
    {
        return '# {$base}';
    }
}

PHP;
    }
}
