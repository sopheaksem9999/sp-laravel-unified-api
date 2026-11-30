<?php

declare(strict_types=1);

namespace Sopheak\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Shared work of the `sp-laravel-api:make-mcp-*` commands: turn a name into a
 * class under `app/Mcp`, refuse to overwrite one, and print the config line that
 * registers it.
 */
abstract class MakeMcpClassCommand extends Command
{
    /** Class name suffix: Tool, Resource or Prompt. */
    abstract protected function suffix(): string;

    /** The `record.mcp.*` key the class is listed under. */
    abstract protected function configKey(): string;

    /**
     * @param string $namespace e.g. App\Mcp
     * @param string $class e.g. FindInvoicesTool
     * @param string $base the name without suffix, in snake case (find_invoices)
     */
    abstract protected function render(string $namespace, string $class, string $base): string;

    public function handle(): int
    {
        $given = trim((string) $this->argument('name'));

        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_ -]*$/', $given)) {
            $this->error('The name must start with a letter and contain only letters, digits, spaces, "-" or "_".');

            return self::FAILURE;
        }

        $studly = Str::studly($given);
        $class = str_ends_with($studly, $this->suffix()) ? $studly : $studly . $this->suffix();
        $base = Str::snake(substr($class, 0, -strlen($this->suffix())) ?: $class);

        $directory = app_path('Mcp');
        $path = $directory . DIRECTORY_SEPARATOR . $class . '.php';

        if (is_file($path) && !$this->option('force')) {
            $this->error(sprintf('%s already exists (use --force to overwrite).', $this->relative($path)));

            return self::FAILURE;
        }

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, $this->render('App\\Mcp', $class, $base));

        $this->info(sprintf('Created %s', $this->relative($path)));
        $this->line(sprintf("Register it in config/sp-record.php: 'mcp' => ['%s' => [\\App\\Mcp\\%s::class]]", $this->configKey(), $class));

        return self::SUCCESS;
    }

    private function relative(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR);
    }
}
