<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Sopheak\Core\Console\MigrateFromLegacyCommand;
use Illuminate\Support\Facades\Artisan;
use ReflectionClass;
use Sopheak\Core\Tests\TestCase;

/**
 * A command class under src/Console that the provider does not register is dead code that docs and tests can
 * still point at (SPAPI-151). Every concrete command is registered, or listed here with the reason.
 */
class EveryCommandRegisteredTest extends TestCase
{
    /** @var array<class-string, string> */
    private const array EXCLUDED = [
        MigrateFromLegacyCommand::class => 'never registered by the provider (SPAPI-151 decides its fate)',
    ];

    public function test_every_console_command_class_is_registered_or_explicitly_excluded(): void
    {
        $registered = array_map(static fn (object $command): string => $command::class, Artisan::all());
        $missing = [];

        foreach (glob(dirname(__DIR__, 2) . '/src/Console/*Command.php') ?: [] as $file) {
            $class = 'Sopheak\\Core\\Console\\' . basename($file, '.php');
            $skipped = (new ReflectionClass($class))->isAbstract() || array_key_exists($class, self::EXCLUDED);

            if (!$skipped && !in_array($class, $registered, true)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'Register these in CoreSpLaravelApiProvider or list them in EXCLUDED with a reason.');
    }
}
