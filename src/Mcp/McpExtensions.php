<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use InvalidArgumentException;
use Sopheak\Core\Mcp\Attachments\AttachmentMcpSettings;
use Sopheak\Core\Mcp\Contracts\McpPrompt;
use Sopheak\Core\Mcp\Contracts\McpResource;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * The tools, resources and prompts an app adds in `record.mcp.tools`,
 * `record.mcp.resources` and `record.mcp.prompts`, plus `record.mcp.instructions`.
 *
 * Classes are resolved through the container on every call (nothing is
 * memoised: a long-lived worker would keep a stale instance, and tests change
 * the config). A mistake in the config fails loudly and names the class,
 * rather than dropping the entry: a tool silently missing from `tools/list`
 * is much harder to find.
 */
final class McpExtensions
{
    private const SCHEMA_TOOLS = ['sp_api_list_endpoints', 'sp_api_get_endpoint', 'sp_api_list_permissions', 'sp_api_get_api_guidance'];

    /**
     * @return array<string, McpTool> keyed by tool name
     */
    public static function tools(): array
    {
        $tools = [];

        $classes = array_merge((array) config('record.mcp.tools', []), AttachmentMcpSettings::registeredToolClasses());

        foreach ($classes as $class) {
            $tool = self::resolve($class, McpTool::class, 'record.mcp.tools');
            $name = $tool->name();

            if (isset($tools[$name])) {
                throw new InvalidArgumentException(sprintf('record.mcp.tools: two tools are named "%s" (%s and %s).', $name, $tools[$name]::class, $tool::class));
            }

            if (self::isBuiltIn($name)) {
                throw new InvalidArgumentException(sprintf('record.mcp.tools: %s is named "%s", which is a built-in tool. Pick another name.', $tool::class, $name));
            }

            $tools[$name] = $tool;
        }

        return $tools;
    }

    /**
     * @return array<string, McpResource> keyed by URI
     */
    public static function resources(): array
    {
        $resources = [];

        foreach ((array) config('record.mcp.resources', []) as $class) {
            $resource = self::resolve($class, McpResource::class, 'record.mcp.resources');
            $uri = $resource->uri();

            if (str_starts_with($uri, 'schema://')) {
                throw new InvalidArgumentException(sprintf('record.mcp.resources: %s uses "%s"; the schema:// scheme is reserved for the generated resources.', $resource::class, $uri));
            }

            if (isset($resources[$uri])) {
                throw new InvalidArgumentException(sprintf('record.mcp.resources: two resources use "%s" (%s and %s).', $uri, $resources[$uri]::class, $resource::class));
            }

            $resources[$uri] = $resource;
        }

        return $resources;
    }

    /**
     * @return array<string, McpPrompt> keyed by prompt name
     */
    public static function prompts(): array
    {
        $prompts = [];

        foreach ((array) config('record.mcp.prompts', []) as $class) {
            $prompt = self::resolve($class, McpPrompt::class, 'record.mcp.prompts');
            $name = $prompt->name();

            if (isset($prompts[$name])) {
                throw new InvalidArgumentException(sprintf('record.mcp.prompts: two prompts are named "%s" (%s and %s).', $name, $prompts[$name]::class, $prompt::class));
            }

            $prompts[$name] = $prompt;
        }

        return $prompts;
    }

    /**
     * The server instructions an app set, or null to keep the built-in text.
     * `record.mcp.instructions` is the text itself, or a class with `__invoke(): string`.
     */
    public static function instructions(): ?string
    {
        $configured = config('record.mcp.instructions');

        if (!is_string($configured) || '' === trim($configured)) {
            return null;
        }

        if (class_exists($configured)) {
            $instance = app($configured);

            if (!is_callable($instance)) {
                throw new InvalidArgumentException(sprintf('record.mcp.instructions: %s must have an __invoke(): string method.', $configured));
            }

            return (string) $instance();
        }

        return $configured;
    }

    /**
     * @template T of object
     * @param class-string<T> $contract
     * @return T
     */
    private static function resolve(mixed $class, string $contract, string $key): object
    {
        if (!is_string($class) || !class_exists($class)) {
            throw new InvalidArgumentException(sprintf('%s: "%s" is not a class. List class names, so the config can be cached.', $key, is_scalar($class) ? (string) $class : get_debug_type($class)));
        }

        $instance = app($class);

        if (!$instance instanceof $contract) {
            throw new InvalidArgumentException(sprintf('%s: %s must implement %s.', $key, $class, $contract));
        }

        return $instance;
    }

    /**
     * A custom tool may not take the name of a generated one: the executor
     * would have two answers for the same call.
     */
    private static function isBuiltIn(string $name): bool
    {
        if (ReadPlan::TOOL === $name || in_array($name, self::SCHEMA_TOOLS, true)) {
            return true;
        }

        if (str_starts_with($name, 'rpc_') && isset(FunctionTools::entries()[$name])) {
            return true;
        }

        if (1 !== preg_match('/^(list|read|create|update|delete)_(.+)$/', $name, $parts)) {
            return false;
        }

        return SchemaRegistryUtils::getTable($parts[2]) instanceof RecordTableType;
    }
}
