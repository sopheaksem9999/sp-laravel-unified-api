<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class ReadPlan
{
    public const string TOOL = 'sp_api_run_plan';

    public static function argumentsFromMessage(string $message): mixed
    {
        $request = json_decode($message);

        return $request->params->arguments ?? null;
    }

    /** @param list<stdClass> $steps */
    private function __construct(private array $steps, private stdClass $output)
    {
    }

    /**
     * @param list<string> $eligibleTools Generated read tools already gated by the host.
     * @param null|callable(string, stdClass, list<list<string>>): void $preflight
     */
    public static function parse(
        string $json,
        array $eligibleTools,
        int $maxBytes = 16384,
        int $maxDepth = 24,
        int $maxSteps = 8,
        ?callable $preflight = null,
    ): self {
        self::require(strlen($json) <= $maxBytes);
        try {
            $plan = json_decode($json, false, $maxDepth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid read plan');
        }

        self::shape($plan, ['version', 'steps', 'output']);
        self::require(1 === $plan->version && is_array($plan->steps)
            && [] !== $plan->steps && count($plan->steps) <= $maxSteps);

        $seen = [];
        foreach ($plan->steps as $step) {
            self::shape($step, ['id', 'tool'], ['arguments', 'bindings']);
            self::require(is_string($step->id) && 1 === preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $step->id)
                && !isset($seen[$step->id]));
            $tool = $step->tool;
            self::require(is_string($tool) && self::isReadTool($tool) && in_array($tool, $eligibleTools, true));

            $args = array_key_exists('arguments', get_object_vars($step)) ? $step->arguments : new stdClass();
            self::require($args instanceof stdClass && self::validArguments($tool, $args, false));
            $bindings = array_key_exists('bindings', get_object_vars($step)) ? $step->bindings : [];
            self::require(is_array($bindings));
            $targets = [];
            foreach ($bindings as $binding) {
                self::shape($binding, ['target', 'step', 'path']);
                self::require(is_string($binding->step) && isset($seen[$binding->step]));
                self::validatePath($binding->path);

                $target = $binding->target;
                self::require(is_array($target) && array_is_list($target)
                    && (['id'] === $target || ['queryParams'] === $target
                        || (2 === count($target) && 'queryParams' === $target[0] && self::validQueryKey($target[1]))));
                self::require('id' !== $target[0] || str_starts_with($tool, 'read_'));
                self::validateTarget($target, $args, $targets);
                $targets[] = $target;
            }

            self::require(!str_starts_with($tool, 'read_') || property_exists($args, 'id')
                || in_array(['id'], $targets, true));
            if (null !== $preflight) {
                $preflight($tool, $args, $targets);
            }

            $seen[$step->id] = true;
        }

        self::validateOutput($plan->output, $seen);

        return new self($plan->steps, $plan->output);
    }

    /**
     * Pure execution against a record adapter. The adapter owns authorization, query
     * validation, call accounting, and query cancellation.
     *
     * @param callable(string, array<string, mixed>): array{data: mixed, complete: bool} $read
     * @return array<string, mixed>
     */
    public function run(callable $read): array
    {
        $results = [];
        $incomplete = [];
        foreach ($this->steps as $step) {
            $args = isset($step->arguments) ? clone $step->arguments : new stdClass();
            if (isset($args->queryParams)) {
                $args->queryParams = clone $args->queryParams;
            }

            foreach ($step->bindings ?? [] as $binding) {
                [$found, $value] = $this->lookup($results[$binding->step], $binding->path);
                if (!$found) {
                    return $this->failure('missing_reference', $step->id);
                }

                if (1 === count($binding->target)) {
                    $args->{$binding->target[0]} = $value;
                } else {
                    $args->queryParams ??= new stdClass();
                    $args->queryParams->{$binding->target[1]} = $value;
                }
            }

            if (!self::validArguments($step->tool, $args, true)) {
                return $this->failure('invalid_arguments', $step->id);
            }

            $arguments = get_object_vars($args);
            if (isset($arguments['queryParams'])) {
                $arguments['queryParams'] = get_object_vars($arguments['queryParams']);
            }

            try {
                $reply = $read($step->tool, $arguments);
            } catch (ReadPlanFailure $failure) {
                return $this->failure($failure->getMessage(), $step->id);
            }

            $results[$step->id] = $reply['data'];
            if (!$reply['complete']) {
                $incomplete[] = $step->id;
            }
        }

        try {
            $value = $this->select($results[$this->output->step]);
        } catch (InvalidArgumentException) {
            return $this->failure('invalid_output', null);
        }

        return ['version' => 1, 'value' => $value, 'complete' => [] === $incomplete, 'incompleteSteps' => $incomplete];
    }

    private function select(mixed $data): mixed
    {
        if ('value' === $this->output->op) {
            [$found, $value] = $this->lookup($data, $this->output->path ?? []);
            self::require($found);

            return $value;
        }

        self::require(is_array($data) && array_is_list($data));
        if ('count' === $this->output->op) {
            return count($data);
        }

        $selected = [];
        foreach ($data as $row) {
            self::require($row instanceof stdClass);
            if ('project' === $this->output->op) {
                $selected[] = (object) array_intersect_key(
                    get_object_vars($row),
                    array_fill_keys($this->output->fields, true),
                );

                continue;
            }

            $field = $this->output->field;
            self::require(property_exists($row, $field) && (is_string($row->{$field}) || null === $row->{$field}));
            $key = null === $row->{$field} ? 'null' : 'string:' . $row->{$field};
            $selected[$key] ??= ['key' => $row->{$field}, 'count' => 0];
            ++$selected[$key]['count'];
        }

        return array_values($selected);
    }

    /** @param array<string, true> $seen */
    private static function validateOutput(mixed $output, array $seen): void
    {
        self::shape($output, ['step', 'op'], ['path', 'fields', 'field']);
        self::require(is_string($output->step) && isset($seen[$output->step]) && is_string($output->op));
        switch ($output->op) {
            case 'value':
                self::shape($output, ['step', 'op'], ['path']);
                self::validatePath(property_exists($output, 'path') ? $output->path : []);

                return;
            case 'count':
                self::shape($output, ['step', 'op']);

                return;
            case 'project':
                self::shape($output, ['step', 'op', 'fields']);
                self::require(is_array($output->fields) && [] !== $output->fields);
                $fields = [];
                foreach ($output->fields as $field) {
                    self::require(is_string($field) && !isset($fields[$field]));
                    $fields[$field] = true;
                }

                return;
            case 'group_count':
                self::shape($output, ['step', 'op', 'field']);
                self::require(is_string($output->field));

                return;
            default:
                throw new InvalidArgumentException('Invalid read plan');
        }
    }

    /**
     * @param list<string> $target
     * @param list<list<string>> $previous
     */
    private static function validateTarget(array $target, stdClass $args, array $previous): void
    {
        if (1 === count($target)) {
            self::require(!property_exists($args, $target[0]));
        } elseif (isset($args->queryParams)) {
            self::require(!property_exists($args->queryParams, $target[1]));
        }

        foreach ($previous as $other) {
            self::require($other[0] !== $target[0]
                || (isset($other[1], $target[1]) && $other[1] !== $target[1]));
        }
    }

    private static function isReadTool(string $tool): bool
    {
        return 1 === preg_match('/^(list|read)_[A-Za-z0-9_]+$/D', $tool);
    }

    private static function validArguments(string $tool, stdClass $args, bool $requireId): bool
    {
        $read = str_starts_with($tool, 'read_');
        foreach (get_object_vars($args) as $key => $value) {
            if ('id' === $key && $read && ((is_string($value) && '' !== $value)
                || (is_int($value) && abs($value) <= 9007199254740991))) {
                continue;
            }

            if ('queryParams' !== $key || !$value instanceof stdClass) {
                return false;
            }

            foreach (get_object_vars($value) as $name => $parameter) {
                if (!self::validQueryKey($name) || !is_scalar($parameter)
                    || (is_int($parameter) && abs($parameter) > 9007199254740991)
                    || (is_float($parameter) && (!is_finite($parameter)
                        || (floor($parameter) === $parameter && abs($parameter) > 9007199254740991)))) {
                    return false;
                }
            }
        }

        return !$requireId || !$read || property_exists($args, 'id');
    }

    private static function validQueryKey(mixed $name): bool
    {
        return is_string($name) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name);
    }

    private static function validatePath(mixed $path): void
    {
        self::require(is_array($path));
        foreach ($path as $segment) {
            self::require(is_string($segment) || (is_int($segment) && $segment >= 0 && $segment <= 9007199254740991));
        }
    }

    /**
     * @param list<int|string> $path
     * @return array{bool, mixed}
     */
    private function lookup(mixed $data, array $path): array
    {
        foreach ($path as $segment) {
            if (is_string($segment) && $data instanceof stdClass && property_exists($data, $segment)) {
                $data = $data->{$segment};
            } elseif (is_int($segment) && is_array($data) && array_key_exists($segment, $data)) {
                $data = $data[$segment];
            } else {
                return [false, null];
            }
        }

        return [true, $data];
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function shape(mixed $object, array $required, array $optional = []): void
    {
        self::require($object instanceof stdClass);
        $keys = array_keys(get_object_vars($object));
        self::require([] === array_diff($required, $keys) && [] === array_diff($keys, [...$required, ...$optional]));
    }

    /** @phpstan-assert true $valid */
    private static function require(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException('Invalid read plan');
        }
    }

    /** @return array{version: int, error: array{code: string, step: ?string}} */
    private function failure(string $code, ?string $step): array
    {
        return ['version' => 1, 'error' => ['code' => $code, 'step' => $step]];
    }
}
