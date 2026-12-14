<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use Illuminate\Cache\RateLimiter;
use InvalidArgumentException;
use JsonException;
use Sopheak\Core\Http\Middleware\ThrottleMcpPrincipal;
use Sopheak\Core\Services\RecordConfigService;
use stdClass;
use Throwable;

final readonly class ReadPlanExecution
{
    public function __construct(private ReadPlanSettings $settings)
    {
    }

    /**
     * @param list<string> $tools
     * @param callable(string, array<string, mixed>, callable(array<string, mixed>): array<string, mixed>): ToolResult $read
     */
    public function run(mixed $arguments, array $tools, callable $read): ToolResult
    {
        $started = hrtime(true);
        try {
            if (!$arguments instanceof stdClass) {
                throw new InvalidArgumentException('Invalid read plan');
            }

            $plan = ReadPlan::parse(
                $this->encode($arguments),
                $tools,
                $this->settings->maxPlanBytes,
                $this->settings->maxDepth,
                min($this->settings->maxSteps, $this->settings->maxCalls),
                function (string $tool, stdClass $args, array $targets): void {
                    $isList = str_starts_with($tool, 'list_');
                    $cap = $this->settings->maxRows;
                    $this->boundQuery((array) ($args->queryParams ?? []), $isList, $cap);
                    foreach ($targets as $target) {
                        if ('queryParams' === $target[0] && isset($target[1])) {
                            $this->validateQueryKey($target[1]);
                        }
                    }
                },
            );
        } catch (InvalidArgumentException | JsonException | ReadPlanFailure) {
            throw new ToolError('Invalid read plan', -32602);
        }

        $remainingRows = $this->settings->maxRows;
        $intermediateBytes = 0;
        $first = true;
        $result = $plan->run(function (string $tool, array $args) use (
            $read,
            $started,
            &$remainingRows,
            &$intermediateBytes,
            &$first,
        ): array {
            $this->checkTime($started);
            if ($remainingRows < 1) {
                throw new ReadPlanFailure('budget_exceeded');
            }

            $isList = str_starts_with($tool, 'list_');
            $cap = min($remainingRows, RecordConfigService::limitMax());
            $guard = function (array $query) use ($isList, $started, &$cap): array {
                $this->checkTime($started);

                return $this->boundQuery($query, $isList, $cap);
            };
            $args['queryParams'] = $guard($args['queryParams'] ?? []);
            $this->charge($first);
            $first = false;

            try {
                $reply = $read($tool, $args, $guard);
                $this->checkTime($started);
                $record = $reply->structuredContent['response'] ?? null;
                if ($reply->isError || !is_array($record) || !array_key_exists('data', $record)) {
                    throw new ReadPlanFailure('read_failed');
                }

                $data = $record['data'];
                if (!$isList && null === $data) {
                    throw new ReadPlanFailure('read_failed');
                }

                if ($isList && is_array($data)) {
                    $data = array_map(static fn (mixed $row): mixed => is_array($row) ? (object) $row : $row, $data);
                } elseif (!$isList && is_array($data)) {
                    $data = (object) $data;
                }

                $rows = $isList ? (is_array($data) ? count($data) : $cap + 1) : 1;
                if ($rows > $cap) {
                    throw new ReadPlanFailure('budget_exceeded');
                }

                $encoded = $this->encode($data);
                $intermediateBytes += strlen($encoded);
                if ($intermediateBytes > $this->settings->maxIntermediateBytes) {
                    throw new ReadPlanFailure('budget_exceeded');
                }

                $remainingRows -= $rows;
                $this->checkTime($started);

                return [
                    'data' => json_decode($encoded, false, 512, JSON_THROW_ON_ERROR),
                    'complete' => !$isList || $rows < $cap,
                ];
            } catch (ReadPlanFailure $failure) {
                throw $failure;
            } catch (Throwable) {
                $this->checkTime($started);
                throw new ReadPlanFailure('read_failed');
            }
        });

        if (isset($result['error'])) {
            return ToolResult::error($this->encode($result));
        }

        try {
            $this->checkTime($started);
            $wire = ToolResult::ok($result, $result);
            if (strlen($this->encode($wire->toWireArray())) > $this->settings->maxResultBytes) {
                throw new ReadPlanFailure('budget_exceeded');
            }

            $this->checkTime($started);

            return $wire;
        } catch (ReadPlanFailure $readPlanFailure) {
            return ToolResult::error($this->encode([
                'version' => 1,
                'error' => ['code' => $readPlanFailure->getMessage(), 'step' => null],
            ]));
        }
    }

    /**
     * Plans use bounded top-level reads. Reject query modes that change the SQL
     * work or can populate an unbounded number of related records.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function boundQuery(array $query, bool $isList, int &$cap): array
    {
        foreach ($query as $key => $value) {
            $this->validateQueryKey($key);
            if (!is_scalar($value)) {
                throw new ReadPlanFailure('invalid_arguments');
            }
        }

        if (isset($query['select']) && (!is_string($query['select'])
            || 1 !== preg_match('/^(?:\*|[A-Za-z_][A-Za-z0-9_]*)(?:,\s*[A-Za-z_][A-Za-z0-9_]*)*$/D', $query['select']))) {
            throw new ReadPlanFailure('invalid_arguments');
        }

        if (isset($query['limit'])) {
            $value = $query['limit'];
            if (!$isList || !is_int($value) && (!is_string($value) || !ctype_digit($value)) || (int) $value < 1) {
                throw new ReadPlanFailure('invalid_arguments');
            }

            $cap = min($cap, (int) $value);
        }

        if ($isList) {
            $query['limit'] = $cap;
        }

        return $query;
    }

    private function validateQueryKey(mixed $key): void
    {
        $unsupported = ['tenantid', 'tenant_id', strtolower(RecordConfigService::tenantColumn()),
            'with', 'page', 'per_page', 'cursor', 'cursor_column', 'direction', 'aggregate', 'group_by',
            'explain', 'total', 'add_total', 'skip_total', 'lazy'];
        if (!is_string($key) || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)
            || in_array(strtolower($key), $unsupported, true)) {
            throw new ReadPlanFailure('invalid_arguments');
        }
    }

    private function charge(bool $first): void
    {
        if ($first && true === request()->attributes->get(ThrottleMcpPrincipal::CHARGED)) {
            return;
        }

        $limit = (int) config('record.mcp.rate_limit.per_minute', 0);
        $key = McpPrincipal::current()?->rateLimitKey;
        if ($limit < 1 || null === $key || '' === $key) {
            return;
        }

        try {
            $accepted = app(RateLimiter::class)->attempt('sp-mcp:' . $key, $limit, static fn (): bool => true, 60);
        } catch (Throwable) {
            throw new ReadPlanFailure('rate_limited');
        }

        if (false === $accepted) {
            throw new ReadPlanFailure('rate_limited');
        }
    }

    private function checkTime(int|float $started): void
    {
        if (hrtime(true) - $started >= $this->settings->maxDurationMs * 1000000) {
            throw new ReadPlanFailure('deadline_exceeded');
        }
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
