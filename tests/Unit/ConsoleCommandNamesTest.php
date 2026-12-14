<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use ReflectionClass;
use Sopheak\Core\Tests\TestCase;

/**
 * A command alias is declared with `$aliases`, never as `name|alias` in `$signature`.
 *
 * Symfony Console splits `name|alias` only when the name comes from `#[AsCommand]`. Laravel passes the name it
 * parses from `$signature` straight to the constructor, and releases up to at least Laravel 12.74 (Symfony Console
 * 7.2) then register the whole string as ONE command name: neither the name nor the alias exists.
 * Newer releases split it, so the bug only shows on the oldest supported versions.
 */
class ConsoleCommandNamesTest extends TestCase
{
    public function test_no_command_signature_declares_an_alias_with_a_pipe(): void
    {
        $offenders = [];

        foreach ($this->commandClasses() as $class) {
            $signature = (string) ((new ReflectionClass($class))->getDefaultProperties()['signature'] ?? '');
            $name = preg_split('/\s/', trim($signature), 2)[0];

            if (str_contains($name, '|')) {
                $offenders[] = $class . ' => ' . $name;
            }
        }

        $this->assertSame([], $offenders, 'Declare aliases with protected $aliases = [...], not name|alias in $signature.');
    }

    public function test_every_declared_alias_is_a_registered_command_name(): void
    {
        $registered = array_keys(Artisan::all());
        $missing = [];

        foreach ($this->commandClasses() as $class) {
            $defaults = (new ReflectionClass($class))->getDefaultProperties();
            $name = preg_split('/\s/', trim((string) ($defaults['signature'] ?? '')), 2)[0];

            // MigrateFromLegacyCommand is not registered by the provider (pre-existing); nothing to resolve.
            if (!in_array($name, $registered, true)) {
                continue;
            }

            $aliases = (array) ($defaults['aliases'] ?? []);

            foreach ($aliases as $alias) {
                if (!in_array($alias, $registered, true)) {
                    $missing[] = $class . ' => ' . $alias;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_the_record_commands_answer_to_both_of_their_names(): void
    {
        $registered = array_keys(Artisan::all());

        foreach ([
            'sp-laravel-api:record',
            'sp-laravel-api:make-record-table',
            'sp-laravel-api:generate-all-configs',
            'sp-laravel-api:generate-record-tables-from-db',
        ] as $name) {
            $this->assertContains($name, $registered);
        }
    }

    public function test_every_command_is_resolvable_under_both_prefixes_with_the_same_behaviour(): void
    {
        $names = [
            'setup', 'validate', 'list-tables', 'export-openapi', 'export-bruno', 'export-postman',
            'enable-pgsql-rls', 'cache:status', 'clean-audit-logs', 'clean-webhook-deliveries', 'clean-temp-attachments',
            'sync-record-columns', 'record', 'make-record-table',
            'generate-record-tables-from-db', 'generate-all-configs', 'make-mcp-tool',
            'make-mcp-resource', 'make-mcp-prompt', 'mcp', 'boost', 'agent', 'agent-init',
        ];
        $all = Artisan::all();

        foreach ($names as $name) {
            $this->assertArrayHasKey('sp-api:' . $name, $all, sprintf('sp-api:%s missing', $name));
            $this->assertArrayHasKey('sp-laravel-api:' . $name, $all, sprintf('sp-laravel-api:%s missing', $name));
            $this->assertSame($all['sp-api:' . $name]::class, $all['sp-laravel-api:' . $name]::class);
        }

        $this->assertArrayHasKey('sp-api:generate-tables', $all, 'Go-parity name');
        $this->assertSame(
            Artisan::call('sp-api:list-tables', ['--source' => 'bogus']),
            Artisan::call('sp-laravel-api:list-tables', ['--source' => 'bogus']),
        );
    }

    public function test_canonical_names_use_the_sp_api_prefix(): void
    {
        foreach ($this->commandClasses() as $class) {
            $signature = (string) ((new ReflectionClass($class))->getDefaultProperties()['signature'] ?? '');

            if (str_starts_with($signature, 'sp-')) {
                $this->assertStringStartsWith('sp-api:', $signature, $class);
            }
        }
    }

    public function test_generated_text_and_follow_up_hints_use_the_new_prefix(): void
    {
        $offenders = [];

        foreach (array_merge(glob(dirname(__DIR__, 2) . '/src/Console/*.php') ?: [], glob(dirname(__DIR__, 2) . '/resources/{boost,agent}/{guidelines,skills/*}/*', GLOB_BRACE) ?: []) as $file) {
            $body = (string) preg_replace('/^.*\$aliases.*$/m', '', (string) file_get_contents($file));

            if (preg_match("/sp-laravel-api:[a-z]/", $body)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * @return list<class-string<Command>>
     */
    private function commandClasses(): array
    {
        $classes = [];

        foreach (glob(dirname(__DIR__, 2) . '/src/Console/*.php') ?: [] as $file) {
            $class = 'Sopheak\\Core\\Console\\' . basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, Command::class) && !(new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
