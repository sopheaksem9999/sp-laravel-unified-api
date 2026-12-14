<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

final readonly class ReadPlanSettings
{
    /** @param list<string> $tools */
    private function __construct(
        public array $tools,
        public int $maxPlanBytes,
        public int $maxDepth,
        public int $maxSteps,
        public int $maxCalls,
        public int $maxRows,
        public int $maxDurationMs,
        public int $maxIntermediateBytes,
        public int $maxResultBytes,
    ) {
    }

    public static function load(): ?self
    {
        $config = config('record.mcp.read_plan');
        if (true !== config('record.mcp.enabled') || !is_array($config) || true !== ($config['enabled'] ?? false)) {
            return null;
        }

        $tools = $config['allowlist'] ?? [];
        if (!is_array($tools) || !array_is_list($tools) || [] === $tools) {
            return null;
        }

        foreach ($tools as $tool) {
            if (!is_string($tool) || 1 !== preg_match('/^(list|read)_[A-Za-z0-9_]+$/D', $tool)) {
                return null;
            }
        }

        $ranges = [
            'max_plan_bytes' => [16384, 1024, 65536],
            'max_depth' => [24, 8, 64],
            'max_steps' => [8, 1, 32],
            'max_calls' => [8, 1, 32],
            'max_rows' => [100, 1, 1000],
            'max_duration_ms' => [2000, 1, 10000],
            'max_intermediate_bytes' => [131072, 1024, 1048576],
            'max_result_bytes' => [32768, 1024, 262144],
        ];
        $limits = [];
        foreach ($ranges as $key => [$default, $min, $max]) {
            $value = array_key_exists($key, $config) ? $config[$key] : $default;
            if (!is_int($value) || $value < $min || $value > $max) {
                return null;
            }

            $limits[] = $value;
        }

        return new self($tools, ...$limits);
    }
}
