<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sopheak\Core\Interfaces\RecordFunctionInterface;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Types\RecordFunctionType;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * Table and global RPC functions that opted in with `mcp: true`, as MCP tools.
 *
 * A tool is named `rpc_{table}_{function}` (`rpc_global_{function}` for a
 * global one). Calling it runs the function through the same service call as
 * its HTTP route (RecordService::executeTableFunction / executeGlobalFunction),
 * after the tenant check the HTTP controller makes, so the function's own
 * authentication, `pmsName` permission and tenant rules decide, as over HTTP.
 * The route middleware map, a function's own `middleware` and the throttle are
 * HTTP-only and do not run; the MCP route's own middleware does.
 *
 * A path parameter (`details/{id}`) becomes a required string argument of the
 * tool (`rpc_{table}_details_id`); it is checked (not empty, not `.` or `..`,
 * no `/`, no control characters) and put into the function key before the call.
 *
 * Left out: functions that did not opt in, functions with an optional or
 * oddly named path parameter (only `{name}` made of word characters), names
 * longer than an MCP tool name allows, and,
 * for an MCP transport, functions of a table that `mcp` / `mcpActions` /
 * `record.mcp.mode` hide (a read function needs list or read, a function that
 * changes data needs create, update or delete).
 */
final class FunctionTools
{
    private const MAX_NAME_LENGTH = 64;

    /**
     * @param bool $honourExposure Apply `mcp` / `mcpActions` / `record.mcp.mode` of the function's table.
     *                             MCP transports do; in-process callers (the AI SDK) pick functions in code.
     * @return array<string, array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>, params: array<int, string>}> keyed by tool name
     * @throws InvalidArgumentException when two functions would get the same tool name
     */
    public static function entries(bool $honourExposure = true): array
    {
        $entries = [];

        foreach (SchemaRegistryUtils::get() as $table => $tableConfig) {
            if (!$tableConfig instanceof RecordTableType) {
                continue;
            }

            foreach ((array) ($tableConfig->functions ?? []) as $function => $config) {
                self::collect($entries, $tableConfig, (string) $table, (string) $function, $config, $honourExposure);
            }
        }

        foreach (RecordConfigService::globalFunctions() as $function => $config) {
            self::collect($entries, null, null, (string) $function, $config, $honourExposure);
        }

        return $entries;
    }

    /**
     * Run one function tool as the current request's user and tenant.
     *
     * @param array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>, params: array<int, string>} $entry
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    public static function run(array $entry, array $arguments): ToolResult
    {
        $current = request();
        $isRead = in_array($entry['method'], ['GET', 'HEAD'], true);
        ['function' => $functionKey, 'arguments' => $arguments] = self::fillPathParameters($entry, $arguments);
        $tableSchema = null === $entry['table'] ? null : SchemaRegistryUtils::getTable($entry['table']);

        $request = $isRead
            ? Request::create('/', $entry['method'], $arguments)
            : Request::create('/', $entry['method'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], (string) json_encode($arguments, JSON_UNESCAPED_SLASHES));

        // Forward what the function may read off the real request: the caller's
        // headers (auth, tenant), the signed-in user, the resolved tenant, the request id.
        $request->headers->add(Arr::except($current->headers->all(), ['content-type', 'content-length', 'accept']));
        $request->setUserResolver(static fn(): mixed => auth(RecordConfigService::authGuard())->user());
        $request->attributes->set('request_id', $current->attributes->get('request_id'));

        $tenantId = RecordUtils::resolveTenantIdFromRequest($current);
        if (!RecordUtils::isTenantIdMissing($tenantId)) {
            $request->attributes->set('resolved_tenant_id', $tenantId);
        }

        $service = app(RecordService::class);

        // What the HTTP controller does before it runs a table function: refuse a
        // tenant-scoped table without a tenant (a null tenant would read as "every
        // tenant" to a function that filters with `when($tenant)`), and attach the request context.
        if ($tableSchema instanceof RecordTableType) {
            $resolved = $service->resolveTenantFromRequest($request, $tableSchema);
            $service->attachRequestContext(request: $request, table: (string) $entry['table'], action: 'executeTableFunction', tableSchema: $tableSchema, tenantId: $resolved);

            if (RecordUtils::shouldApplyTenantId($tableSchema) && RecordUtils::isTenantIdMissing($resolved)) {
                throw new ToolError(sprintf('Tenant context is required for %s but none was resolved from the request.', $entry['table']), -32001);
            }
        }

        $response = null === $entry['table']
            ? $service->executeGlobalFunction($request, $functionKey)
            : $service->executeTableFunction($request, $entry['table'], $functionKey);

        if (!$response instanceof JsonResponse) {
            return ToolResult::error('The function did not answer with JSON, so it cannot be returned over MCP.');
        }

        $status = $response->getStatusCode();
        $body = $response->getData(true);

        // The same refusals the data tools raise as JSON-RPC errors.
        if (401 === $status) {
            throw new ToolError('Unauthenticated', -32001);
        }

        if (403 === $status) {
            throw new ToolError('Forbidden', -32002);
        }

        if ($status >= 400) {
            $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'The function answered HTTP ' . $status . '.';

            return ToolResult::error(sprintf('%s (HTTP %d)', $message, $status));
        }

        $result = ['response' => $body];

        return ToolResult::ok($result, $result);
    }

    /**
     * The definition an MCP client lists.
     *
     * @param array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>, params: array<int, string>} $entry
     */
    public static function definition(array $entry): ToolDefinition
    {
        $config = $entry['config'];
        $isRead = in_array($entry['method'], ['GET', 'HEAD'], true);
        $schema = $config[$isRead ? 'querySchema' : 'payloadSchema'] ?? null;

        $description = $config['mcpDescription'] ?? $config['description'] ?? null;
        if (!is_string($description) || '' === trim($description)) {
            $description = sprintf('Call the %s function%s.', $entry['function'], null === $entry['table'] ? '' : ' of ' . $entry['table']);
        }

        return new ToolDefinition(
            name: $entry['name'],
            description: $description,
            inputSchema: self::inputSchema(is_array($schema) ? $schema : [], $entry['params']),
            outputSchema: ['type' => 'object', 'properties' => ['response' => ['type' => 'object', 'additionalProperties' => true]], 'additionalProperties' => true],
            action: 'function',
            table: $entry['table'],
            title: Str::headline($entry['name']),
            annotations: $isRead
                ? ['readOnlyHint' => true, 'openWorldHint' => false]
                : ['readOnlyHint' => false, 'destructiveHint' => 'DELETE' === $entry['method'], 'idempotentHint' => in_array($entry['method'], ['PUT', 'DELETE'], true), 'openWorldHint' => false],
            function: $entry['function'],
        );
    }

    /**
     * @param array<string, array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>, params: array<int, string>}> $entries
     */
    private static function collect(array &$entries, ?RecordTableType $tableConfig, ?string $table, string $function, mixed $config, bool $honourExposure): void
    {
        $config = self::normalize($config);

        if (null === $config || true !== ($config['mcp'] ?? false)) {
            return;
        }

        // Path parameters: only plain `{name}` segments; anything else (`{id?}`, a stray brace) is not offered.
        $params = [];
        if (str_contains($function, '{') || str_contains($function, '}')) {
            if (1 !== preg_match('/^(?:[^{}]|\{\w+\})+$/', $function)) {
                return;
            }

            preg_match_all('/\{(\w+)\}/', $function, $found);
            $params = array_values(array_unique($found[1]));
        }

        $method = self::method($config);

        if ($honourExposure && $tableConfig instanceof RecordTableType && !self::exposed($tableConfig, $method)) {
            return;
        }

        $name = (string) preg_replace('/[^A-Za-z0-9_]/', '_', 'rpc_' . ($table ?? 'global') . '_' . (string) preg_replace('/\{(\w+)\}/', '$1', $function));

        if (strlen($name) > self::MAX_NAME_LENGTH) {
            return;
        }

        if (isset($entries[$name])) {
            throw new InvalidArgumentException(sprintf('Two functions get the MCP tool name "%s" (%s and %s). Rename one of them.', $name, $entries[$name]['table'] ?? 'global', $table ?? 'global'));
        }

        $entries[$name] = ['name' => $name, 'table' => $table, 'function' => $function, 'method' => $method, 'config' => $config, 'params' => $params];
    }

    /**
     * The tool's input schema: the function's own schema plus one required string
     * argument per path parameter.
     *
     * @param array<string, mixed> $schema
     * @param array<int, string> $params
     * @return array<string, mixed>
     */
    private static function inputSchema(array $schema, array $params): array
    {
        if ([] === $schema) {
            $schema = ['type' => 'object', 'additionalProperties' => true];
        }

        if ([] === $params) {
            return $schema;
        }

        $schema['type'] = 'object';
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach ($params as $param) {
            $properties[$param] = ['type' => 'string', 'minLength' => 1, 'description' => 'Path parameter `' . $param . '` of the function route.'];
            $required[] = $param;
        }

        $schema['properties'] = $properties;
        $schema['required'] = array_values(array_unique($required));

        return $schema;
    }

    /**
     * Put the path-parameter arguments into the function key and take them out of
     * the arguments the function receives.
     *
     * @param array{function: string, params: array<int, string>} $entry
     * @param array<string, mixed> $arguments
     * @return array{function: string, arguments: array<string, mixed>}
     * @throws ToolError
     */
    private static function fillPathParameters(array $entry, array $arguments): array
    {
        $function = $entry['function'];

        foreach ($entry['params'] as $param) {
            $value = $arguments[$param] ?? null;

            if (is_int($value)) {
                $value = (string) $value;
            }

            if (!is_string($value) || '' === trim($value) || '.' === $value || '..' === $value || str_contains($value, '/') || str_contains($value, '\\') || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new ToolError(sprintf('Argument "%s" is required and must be a plain value (no slash, not "." or "..").', $param), -32602);
            }

            // The function key is matched against its pattern, so the value goes in as it is.
            $function = str_replace('{' . $param . '}', $value, $function);
            unset($arguments[$param]);
        }

        return ['function' => $function, 'arguments' => $arguments];
    }

    /**
     * Whether the table's MCP exposure lets agents call a function with this
     * HTTP method: a read function needs list or read, one that changes data
     * needs create, update or delete. `mcp: false` and `record.mcp.mode` apply as for tools.
     */
    private static function exposed(RecordTableType $table, string $method): bool
    {
        $actions = in_array($method, ['GET', 'HEAD'], true) ? ['list', 'read'] : ['create', 'update', 'delete'];

        foreach ($actions as $action) {
            if (McpExposure::allows($table, $action)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null the function's config in array form
     */
    private static function normalize(mixed $config): ?array
    {
        if (is_string($config) && class_exists($config)) {
            $instance = new $config();
            $config = $instance instanceof RecordFunctionInterface ? $instance->toFunctionType() : $instance;
        }

        if ($config instanceof RecordFunctionType) {
            return $config->toArray();
        }

        return is_array($config) ? $config : null;
    }

    /**
     * The HTTP method the tool calls with: the function's first allowed method.
     * A function without one is a GET, as the schema tools describe it.
     *
     * @param array<string, mixed> $config
     */
    private static function method(array $config): string
    {
        $methods = (array) ($config['httpMethod'] ?? 'GET');
        $first = $methods[0] ?? 'GET';

        if ($first instanceof BackedEnum) {
            $first = $first->value;
        }

        return strtoupper((string) $first);
    }
}
