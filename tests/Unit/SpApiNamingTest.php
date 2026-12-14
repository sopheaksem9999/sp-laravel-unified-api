<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * SPAPI-147: the package names itself `sp-api`. What is left of `sp-laravel-api`
 * in shipped code is a closed list: the SPAPI-145 command aliases, the composer
 * package / docs-site names, and Sopheak\Core\Support\LegacyNames (the single home
 * of the deliberate backward-compat fallbacks).
 */
class SpApiNamingTest extends TestCase
{
    public function test_remaining_sp_laravel_api_mentions_are_only_the_kept_list(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];

        foreach (['src', 'resources', 'routes', 'config'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($it as $file) {
                $path = $file->getPathname();
                $relative = substr((string) $path, strlen($root) + 1);

                if ($relative === 'src/Support/LegacyNames.php') {
                    continue;
                }

                if (str_contains($relative, 'sp-laravel-api')) {
                    $offenders[] = $relative . ' (path)';
                }

                if (!$file->isFile()) {
                    continue;
                }

                foreach (file($path) as $i => $line) {
                    $stripped = preg_replace(
                        ['/sp-laravel-api:[a-z]/', '/sopheak\/sp-laravel-api/', '/sp-laravel-api-docs/'],
                        '',
                        $line
                    );

                    if (str_contains((string) $stripped, 'sp-laravel-api')) {
                        $offenders[] = $relative . ':' . ($i + 1) . ': ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "Unexpected sp-laravel-api mentions:\n" . implode("\n", $offenders));
    }
}
