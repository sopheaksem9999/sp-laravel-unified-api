<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

class MakeMcpPromptCommand extends MakeMcpClassCommand
{
    protected $signature = 'sp-laravel-api:make-mcp-prompt
                            {name : Prompt name (e.g. summarize_invoice); the class is SummarizeInvoicePrompt}
                            {--force : Overwrite the class if it exists}';

    protected $description = 'Create a custom MCP prompt class under app/Mcp.';

    protected function suffix(): string
    {
        return 'Prompt';
    }

    protected function configKey(): string
    {
        return 'prompts';
    }

    protected function render(string $namespace, string $class, string $base): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Sopheak\\Core\\Mcp\\Contracts\\McpPrompt;

/**
 * Register in config/sp-record.php: 'mcp' => ['prompts' => [\\{$namespace}\\{$class}::class]].
 */
class {$class} implements McpPrompt
{
    public function name(): string
    {
        return '{$base}';
    }

    public function description(): string
    {
        return 'TODO: say what this prompt is for.';
    }

    public function arguments(): array
    {
        return [['name' => 'topic', 'description' => 'What the prompt is about.', 'required' => true]];
    }

    public function messages(array \$arguments): array
    {
        return [['role' => 'user', 'text' => 'TODO: write the instruction for ' . (\$arguments['topic'] ?? 'the topic') . '.']];
    }
}

PHP;
    }
}
