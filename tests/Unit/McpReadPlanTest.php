<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sopheak\Core\Mcp\ReadPlan;
use Sopheak\Core\Mcp\ReadPlanFailure;
use stdClass;

final class McpReadPlanTest extends TestCase
{
    /** @return iterable<string, array{stdClass, list<string>}> */
    public static function vectors(): iterable
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/mcp-read-plan-v1-vectors.json'),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($fixture->vectors as $vector) {
            yield $vector->name => [$vector, $fixture->allowlist];
        }
    }

    /** @param list<string> $allowlist */
    #[DataProvider('vectors')]
    public function testReadPlanVector(stdClass $vector, array $allowlist): void
    {
        if (isset($vector->rpcError)) {
            $this->expectException(InvalidArgumentException::class);
        }

        $plan = ReadPlan::parse(json_encode($vector->plan, JSON_THROW_ON_ERROR), $allowlist);
        $calls = $vector->calls;
        $result = $plan->run(static function (string $tool, array $args) use (&$calls): array {
            $call = array_shift($calls);
            self::assertInstanceOf(stdClass::class, $call);
            self::assertSame($call->tool, $tool);
            self::assertJsonStringEqualsJsonString(
                json_encode($call->arguments, JSON_THROW_ON_ERROR),
                json_encode((object) $args, JSON_THROW_ON_ERROR),
            );

            if (isset($call->failure)) {
                throw new ReadPlanFailure($call->failure);
            }

            return ['data' => $call->data, 'complete' => $call->complete];
        });

        self::assertSame([], $calls);
        self::assertJsonStringEqualsJsonString(
            json_encode($vector->result ?? ['version' => 1, 'error' => $vector->error], JSON_THROW_ON_ERROR),
            json_encode($result, JSON_THROW_ON_ERROR),
        );
    }
}
