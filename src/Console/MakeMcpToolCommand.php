<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

class MakeMcpToolCommand extends MakeMcpClassCommand
{
    protected $signature = 'sp-laravel-api:make-mcp-tool
                            {name : Tool name (e.g. find_invoices); the class is FindInvoicesTool}
                            {--write : The tool changes data (needs the write scope, hidden in read-only mode)}
                            {--resource= : Permission resource the user needs (e.g. invoices); omit when the tool checks itself}
                            {--force : Overwrite the class if it exists}';

    protected $description = 'Create a custom MCP tool class under app/Mcp.';

    protected function suffix(): string
    {
        return 'Tool';
    }

    protected function configKey(): string
    {
        return 'tools';
    }

    protected function render(string $namespace, string $class, string $base): string
    {
        $writes = (bool) $this->option('write');
        $resource = trim((string) $this->option('resource'));
        $action = $writes ? 'update' : 'read';

        $permission = '' === $resource
            ? 'null'
            : sprintf("['resource' => '%s', 'action' => '%s']", addslashes($resource), $action);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Sopheak\\Core\\Mcp\\Contracts\\McpTool;
use Sopheak\\Core\\Utilities\\RecordUtils;

/**
 * Register in config/sp-record.php: 'mcp' => ['tools' => [\\{$namespace}\\{$class}::class]].
 */
class {$class} implements McpTool
{
    public function name(): string
    {
        return '{$base}';
    }

    public function description(): string
    {
        return 'TODO: say what this tool does and when an agent should call it.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
    }

    public function outputSchema(): ?array
    {
        return null;
    }

    public function changesData(): bool
    {
        return {$this->bool($writes)};
    }

    public function permission(): ?array
    {
        return {$permission};
    }

    public function handle(array \$arguments): array
    {
        // The tenant is the request's, never an argument: scope every query with it.
        \$tenantId = RecordUtils::resolveTenantIdFromRequest(request());

        return ['ok' => true, 'tenant_id' => \$tenantId];
    }
}

PHP;
    }

    private function bool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }
}
