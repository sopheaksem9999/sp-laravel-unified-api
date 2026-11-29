<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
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
 * so the function's own authentication, `pmsName` permission and tenant rules
 * decide, exactly as over HTTP. The route middleware map and the throttle are
 * HTTP-only and do not run; the MCP route's own middleware does.
 *
 * Left out: functions that did not opt in, functions whose route has path
 * parameters (`details/{id}`), functions of a table hidden with `mcp: false`,
 * and names that do not fit an MCP tool name.
 */
final class FunctionTools
{
    private const MAX_NAME_LENGTH = 64;

    /**
     * @return array<string, array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>}> keyed by tool name
     */
    public static function entries(): array
    {
        $entries = [];

        SchemaRegistryUtils::refresh();
        foreach (SchemaRegistryUtils::get() as $table => $tableConfig) {
            if (!$tableConfig instanceof RecordTableType) {
                continue;
            }

            if (false === $tableConfig->mcp) {
                continue;
            }

            foreach ((array) ($tableConfig->functions ?? []) as $function => $config) {
                self::collect($entries, (string) $table, (string) $function, $config);
            }
        }

        foreach (RecordConfigService::globalFunctions() as $function => $config) {
            self::collect($entries, null, (string) $function, $config);
        }

        return $entries;
    }

    /**
     * Run one function tool as the current request's user and tenant.
     *
     * @param array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>} $entry
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    public static function run(array $entry, array $arguments): ToolResult
    {
        $current = request();
        $isRead = in_array($entry['method'], ['GET', 'HEAD'], true);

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
        $response = null === $entry['table']
            ? $service->executeGlobalFunction($request, $entry['function'])
            : $service->executeTableFunction($request, $entry['table'], $entry['function']);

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
     * @param array<string, array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>}> $entries
     */
    private static function collect(array &$entries, ?string $table, string $function, mixed $config): void
    {
        $config = self::normalize($config);

        // Opt-in only, and only a route without path parameters.
        if (null === $config || true !== ($config['mcp'] ?? false) || str_contains($function, '{')) {
            return;
        }

        $name = 'rpc_' . ($table ?? 'global') . '_' . $function;
        $name = (string) preg_replace('/[^A-Za-z0-9_]/', '_', $name);

        if (strlen($name) > self::MAX_NAME_LENGTH || isset($entries[$name])) {
            return;
        }

        $entries[$name] = ['name' => $name, 'table' => $table, 'function' => $function, 'method' => self::method($config), 'config' => $config];
    }

    /**
     * The definition an MCP client lists.
     *
     * @param array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>} $entry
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
            inputSchema: is_array($schema) && [] !== $schema ? $schema : ['type' => 'object', 'additionalProperties' => true],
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
     *
     * @param array<string, mixed> $config
     */
    private static function method(array $config): string
    {
        $methods = (array) ($config['httpMethod'] ?? 'POST');
        $first = $methods[0] ?? 'POST';

        if ($first instanceof BackedEnum) {
            $first = $first->value;
        }

        return strtoupper((string) $first);
    }
}
