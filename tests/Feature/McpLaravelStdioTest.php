<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The stdio command owns STDIN and STDOUT, so it is tested as a real
 * subprocess through the Testbench CLI (see testbench.yaml).
 *
 * @internal
 */
class McpLaravelStdioTest extends TestCase
{
    /**
     * @param array<string, bool|string> $env
     * @return array<int, array<string, mixed>>
     */
    private function runCommand(array $env): array
    {
        // stdout is the protocol, so PHP diagnostics go to stderr. A vendor package that is deprecated on this PHP
        // (old symfony/translation on PHP 8.4 prints a notice at boot) would otherwise add a line to the frames.
        $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', 'vendor/bin/testbench', 'sp-laravel-api:mcp'], dirname(__DIR__, 2), $env + ['SP_MCP_ENABLED' => 'true'], null, 90);
        $process->setInput(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]) . "\n"
            . json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'sp_api_list_permissions', 'arguments' => (object) []]]) . "\n"
            . json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'frobnicate_things', 'arguments' => (object) []]]) . "\n"
        );
        $process->run();

        return array_map(
            static fn (string $line): array => (array) json_decode($line, true),
            array_values(array_filter(explode("\n", $process->getOutput())))
        );
    }

    /** @test */
    public function the_stdio_command_serves_the_laravel_driver(): void
    {
        $lines = $this->runCommand(['SP_MCP_DRIVER' => 'laravel']);

        $this->assertCount(3, $lines);
        $this->assertSame('2025-06-18', $lines[0]['result']['protocolVersion']);
        $this->assertArrayHasKey('permissions', $lines[1]['result']['structuredContent']);
        $this->assertSame(-32601, $lines[2]['error']['code']);
        $this->assertSame('Tool not found: frobnicate_things', $lines[2]['error']['message']);
    }

    /** @test */
    public function the_stdio_command_still_serves_the_legacy_driver_by_default(): void
    {
        // `false` removes the variable from the subprocess, even under the driver matrix.
        $lines = $this->runCommand(['SP_MCP_DRIVER' => false]);

        $this->assertCount(3, $lines);
        $this->assertSame('2025-06-18', $lines[0]['result']['protocolVersion']);
        // The version no longer tells the drivers apart. The laravel driver always declares `prompts`.
        $this->assertArrayNotHasKey('prompts', $lines[0]['result']['capabilities']);
        $this->assertArrayHasKey('permissions', $lines[1]['result']['structuredContent']);
        $this->assertSame(-32601, $lines[2]['error']['code']);
    }

    /** @test */
    public function enabled_plans_preserve_object_arguments_through_both_stdio_drivers(): void
    {
        $message = [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'sp_api_run_plan', 'arguments' => [
                'version' => 1,
                'steps' => [[
                    'id' => 'list', 'tool' => 'list_stdio_widgets',
                    'arguments' => ['queryParams' => (object) []],
                ]],
                'output' => ['step' => 'list', 'op' => 'count'],
            ]],
        ];
        foreach (['legacy', 'laravel'] as $driver) {
            $process = new Process(
                [PHP_BINARY, '-d', 'display_errors=stderr', 'vendor/bin/testbench', 'sp-api:mcp'],
                dirname(__DIR__, 2),
                ['SP_MCP_ENABLED' => 'true', 'SP_TEST_MCP_READ_PLAN' => 'true', 'SP_MCP_DRIVER' => $driver],
                null,
                90,
            );
            $process->setInput(json_encode($message, JSON_THROW_ON_ERROR) . "\n");
            $process->mustRun();

            $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(
                ['version' => 1, 'value' => 1, 'complete' => true, 'incompleteSteps' => []],
                $result['result']['structuredContent'] ?? $result,
            );
        }
    }
}
