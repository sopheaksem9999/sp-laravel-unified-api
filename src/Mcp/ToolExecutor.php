<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp;

use Throwable;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Sopheak\Core\Constants\RecordConstants;
use Sopheak\Core\Exceptions\NestedWriteRefusedException;
use Sopheak\Core\Mcp\Contracts\McpResource;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Types\RecordTableType;
use Sopheak\Core\Utilities\NestedWriteAuthorizer;
use Sopheak\Core\Utilities\PermissionUtils;
use Sopheak\Core\Utilities\QueryBuilderFiltersUtils;
use Sopheak\Core\Utilities\RecordUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;
use Sopheak\Core\Utilities\TenantScopedIncludes;

/**
 * Runs one MCP tool call, independent of any transport: tenant, then
 * authorization, then execution. The `legacy` JSON-RPC server and the
 * `laravel` driver both call it, so tenant isolation, permissions, viewOwn,
 * nested-write authorization and hidden-column stripping cannot differ between
 * them. Failures MCP reports as JSON-RPC errors are thrown as ToolError;
 * failures it reports as an `isError` tool result are returned.
 */
final readonly class ToolExecutor
{
    /**
     * @param bool $honourReadOnly Whether `record.mcp.read_only` removes the write tools. That is an
     *                             MCP transport setting; in-process callers (the AI SDK tools) pass
     *                             false because their developer picks the actions in code.
     */
    public function __construct(private bool $schemaOnly = false, private bool $honourReadOnly = true)
    {
    }

    /**
     * Run one tool call. With a context the call runs as that user and tenant
     * and the process is restored afterwards (a queued agent has no request);
     * without one it runs as the current request, as both MCP drivers do.
     *
     * @param array<string, mixed> $args
     * @throws ToolError
     */
    public function call(string $name, array $args, ?ToolContext $context = null): ToolResult
    {
        if (!$context instanceof ToolContext || $context->isEmpty()) {
            return $this->dispatch($name, $args);
        }

        return $context->run(fn (): ToolResult => $this->dispatch($name, $args));
    }

    /**
     * @param array<string, mixed> $args
     * @throws ToolError
     */
    private function dispatch(string $name, array $args): ToolResult
    {
        $this->requireAllowedTool($name);

        if (GrantedTenants::TOOL === $name) {
            return $this->listGrantedTenants();
        }

        // Schema discovery tools
        if (in_array($name, ['sp_api_list_endpoints', 'sp_api_get_endpoint', 'sp_api_list_permissions', 'sp_api_get_api_guidance'], true)) {
            $this->requireScope(write: false);

            // The schema tools describe tables to an agent, so they honour `mcp` / `mcpActions`;
            // an in-process caller (honourReadOnly = false) is not an MCP transport.
            $schemaTools = new SchemaTools(
                hideFromAgents: $this->honourReadOnly,
                onlyTables: $this->honourReadOnly ? McpPrincipal::current()?->allowedTables() : null,
            );

            try {
                $result = match ($name) {
                    'sp_api_list_endpoints' => $schemaTools->listEndpoints($args),
                    'sp_api_get_endpoint' => $schemaTools->getEndpoint($args),
                    'sp_api_list_permissions' => $schemaTools->listPermissions(),
                    'sp_api_get_api_guidance' => $schemaTools->apiGuidance(),
                };

                $structuredContent = match ($name) {
                    'sp_api_list_endpoints' => ['endpoints' => $result],
                    'sp_api_list_permissions' => ['permissions' => $result],
                    default => $result,
                };

                return ToolResult::ok($structuredContent, $result);
            } catch (Exception $exception) {
                return ToolResult::error($exception->getMessage());
            }
        }

        // Schema-only mode: reject any non-schema tool
        if ($this->schemaOnly) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }

        if (ReadPlan::TOOL === $name) {
            return $this->callReadPlan((object) $args);
        }

        $granted = $this->grantedTenants();
        if (null === $granted) {
            return $this->dispatchTool($name, $args);
        }

        $tenant = GrantedTenants::select($granted, $args['tenantId'] ?? null);
        unset($args['tenantId']);

        return (new ToolContext(tenantId: $tenant->id))->run(fn (): ToolResult => $this->dispatchTool($name, $args));
    }

    /**
     * A call that reads or writes data, with the request already on its tenant.
     *
     * @param array<string, mixed> $args
     * @throws ToolError
     */
    private function dispatchTool(string $name, array $args): ToolResult
    {
        // The app's own tools are an MCP surface: an in-process caller (the AI SDK record tools)
        // never names one, so a mistake in `record.mcp.tools` must not reach it.
        $custom = $this->honourReadOnly ? (McpExtensions::tools()[$name] ?? null) : null;
        if ($custom instanceof McpTool) {
            return $this->callCustomTool($custom, $args);
        }

        // Only a tool named rpc_* can be a function tool; no need to walk the registry for the rest.
        $function = str_starts_with($name, 'rpc_') ? (FunctionTools::entries($this->honourReadOnly)[$name] ?? null) : null;
        if (null !== $function) {
            return $this->callFunctionTool($function, $args);
        }

        return $this->dispatchRecord($name, $args);
    }

    public function callReadPlan(mixed $arguments): ToolResult
    {
        $settings = $this->schemaOnly || !$this->honourReadOnly ? null : ReadPlanSettings::load();
        $tools = $settings instanceof ReadPlanSettings ? (new ToolCatalog())->planTools($settings) : [];
        if (!$settings instanceof ReadPlanSettings || [] === $tools) {
            throw new ToolError('Tool not found: ' . ReadPlan::TOOL, -32601);
        }

        $this->requireAllowedTool(ReadPlan::TOOL);
        $this->requireScope(write: false);

        $run = fn (mixed $plan): ToolResult => (new ReadPlanExecution($settings))->run($plan, $tools, $this->dispatchRecord(...));

        $granted = $this->grantedTenants();
        if (null === $granted) {
            return $run($arguments);
        }

        // The whole plan runs in one tenant, named beside the steps.
        $tenant = GrantedTenants::select($granted, is_object($arguments) ? ($arguments->tenantId ?? null) : null);
        if (is_object($arguments)) {
            $arguments = clone $arguments;
            unset($arguments->tenantId);
        }

        return (new ToolContext(tenantId: $tenant->id))->run(fn (): ToolResult => $run($arguments));
    }

    /** @return null|list<McpTenant> the request principal's set, over MCP only */
    private function grantedTenants(): ?array
    {
        return $this->honourReadOnly ? McpPrincipal::current()?->tenants : null;
    }

    private function listGrantedTenants(): ToolResult
    {
        $granted = $this->grantedTenants();
        if ($this->schemaOnly || null === $granted) {
            throw new ToolError('Tool not found: ' . GrantedTenants::TOOL, -32601);
        }

        $this->requireScope(write: false);

        $result = ['tenants' => array_map(
            static fn (McpTenant $tenant): array => ['id' => $tenant->id, 'name' => $tenant->name, 'aliases' => $tenant->aliases],
            $granted,
        )];

        return ToolResult::ok($result, $result);
    }

    /**
     * @param array<string, mixed> $args
     * @param null|callable(array<string, mixed>): array<string, mixed> $guard
     */
    private function dispatchRecord(string $name, array $args, ?callable $guard = null): ToolResult
    {
        $parts = explode('_', $name, 2);
        if (count($parts) !== 2) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }

        $action = $parts[0];
        $table = $parts[1];

        $readOnly = config('record.mcp.read_only', true);
        if ($this->honourReadOnly && $readOnly && in_array($action, ['create', 'update', 'delete'], true)) {
            throw new ToolError('Tool not found or read-only mode is enabled: ' . $name, -32601);
        }

        $validActions = ['list', 'read', 'create', 'update', 'delete'];
        if (!in_array($action, $validActions, true)) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }

        // The table's can* flags switch its HTTP routes off (404); the same action over
        // MCP must be refused too. An unknown table falls through to authorizeAction().
        $tableConfig = SchemaRegistryUtils::getTable($table);
        if ($tableConfig instanceof RecordTableType && !match ($action) {
            'list', 'read' => $tableConfig->canRead,
            'create' => $tableConfig->canCreate,
            'update' => $tableConfig->canUpdate,
            'delete' => $tableConfig->canDelete,
        }) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }

        // `mcp` / `mcpActions` hide the table, or this action of it, from agents only.
        if ($this->honourReadOnly && $tableConfig instanceof RecordTableType && !McpExposure::allows($tableConfig, $action)) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }

        // The key's scopes (see McpPrincipal): data-changing actions need the write scope.
        $this->requireScope(write: in_array($action, ['create', 'update', 'delete'], true));

        $authAction = match ($action) {
            'list', 'read' => RecordConstants::READ,
            'create' => RecordConstants::ACTION_CREATE,
            'update' => RecordConstants::ACTION_UPDATE,
            'delete' => RecordConstants::ACTION_DELETE,
        };
        $this->authorizeAction($table, $authAction);

        $id = $args['id'] ?? null;
        $payload = $args['payload'] ?? [];
        $queryParams = $args['queryParams'] ?? [];
        if (is_string($queryParams)) {
            // Not parse_str(): it turns `pets.name` into `pets_name`.
            $queryParams = QueryBuilderFiltersUtils::parseQueryStringPreservingDots($queryParams);
        }

        $tenantId = $this->resolveToolTenantId($table, $args);
        $this->refuseTenantScopedIncludesWithoutATenant($table, $queryParams, $tenantId);

        try {
            $result = (bool) config('record.mcp.run_record_hooks', true)
                ? $this->throughRecordHooks($action, $table, $id, $payload, (array) $queryParams, $tenantId, $guard)
                : match ($action) {
                    'list' => RecordService::executeGetByFilter($table, $queryParams, $tenantId, true, 'id'),
                    'read' => RecordService::executeGetById($table, $id, $queryParams, $tenantId),
                    'create' => NestedWriteAuthorizer::enforce(fn (): array => DB::transaction(fn (): array => RecordService::executeCreate($table, $payload, $queryParams, $tenantId))),
                    'update' => NestedWriteAuthorizer::enforce(fn (): array => DB::transaction(fn (): array => RecordService::executeUpdate($table, $id, $payload, $queryParams, $tenantId))),
                    'delete' => RecordService::executeDelete($table, $id, $queryParams, $tenantId),
                };

            if (isset($result['data'])) {
                $tableSchema = SchemaRegistryUtils::getTable($table);
                $result['data'] = RecordService::stripHiddenColumns($result['data'], $tableSchema);
            }

            return $this->dataToolResult($result);
        } catch (NestedWriteRefusedException $refused) {
            // Same contract as a refused parent (authorizeAction()): a
            // JSON-RPC error, not an isError tool result.
            throw PermissionUtils::DECISION_UNAUTHENTICATED === $refused->decision
                ? new ToolError('Unauthenticated', -32001)
                : new ToolError('Forbidden', -32002);
        } catch (ReadPlanFailure $failure) {
            throw $failure;
        } catch (ToolError $toolError) {
            // Raised inside the hook pipeline (a beforeRead hook added a
            // tenant-scoped include): a JSON-RPC error, like the same refusal above.
            throw $toolError;
        } catch (RecordHookFailed $failed) {
            if (null !== $guard) {
                throw new ReadPlanFailure('read_failed', previous: $failed);
            }

            report($failed->getPrevious() ?? $failed);

            return ToolResult::error($failed->getMessage());
        } catch (ValidationException $invalid) {
            return ToolResult::error('Validation failed: ' . json_encode($invalid->errors(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (HttpResponseException $refused) {
            return ToolResult::error($this->refusalMessage($refused));
        } catch (Exception $exception) {
            if (null !== $guard) {
                throw new ReadPlanFailure('read_failed', previous: $exception);
            }

            return ToolResult::error($this->clientMessage($exception));
        }
    }

    /**
     * Run an RPC function that opted in as a tool. Same gates as a custom tool,
     * then the function's own authentication and permission, as over HTTP.
     *
     * @param array{name: string, table: ?string, function: string, method: string, config: array<string, mixed>} $entry
     * @param array<string, mixed> $args
     * @throws ToolError
     */
    private function callFunctionTool(array $entry, array $args): ToolResult
    {
        $changesData = ToolDefinition::changesData(FunctionTools::definition($entry));

        if ($this->honourReadOnly && $changesData && config('record.mcp.read_only', true)) {
            throw new ToolError('Tool not found or read-only mode is enabled: ' . $entry['name'], -32601);
        }

        $this->requireScope(write: $changesData);

        try {
            return FunctionTools::run($entry, $args);
        } catch (ToolError $toolError) {
            throw $toolError;
        } catch (ValidationException $invalid) {
            return ToolResult::error('Validation failed: ' . json_encode($invalid->errors(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (HttpResponseException $refused) {
            return ToolResult::error($this->refusalMessage($refused));
        } catch (Exception $exception) {
            return ToolResult::error($this->clientMessage($exception));
        }
    }

    /**
     * Run a tool the app registered. It is held to the same gates as a data
     * tool, in the same order: read-only mode, then the key's scopes, then the
     * user's permission; and its failures map the same way.
     *
     * @param array<string, mixed> $args
     * @throws ToolError
     */
    private function callCustomTool(McpTool $tool, array $args): ToolResult
    {
        if ($this->honourReadOnly && $tool->changesData() && config('record.mcp.read_only', true)) {
            throw new ToolError('Tool not found or read-only mode is enabled: ' . $tool->name(), -32601);
        }

        $this->requireScope(write: $tool->changesData());

        $permission = $tool->permission();
        if (null !== $permission) {
            $this->authorizeAction($permission['resource'], $permission['action']);
        }

        try {
            $result = $tool->handle($args);

            return ToolResult::ok($result, $result);
        } catch (ToolError $toolError) {
            throw $toolError;
        } catch (ValidationException $invalid) {
            return ToolResult::error('Validation failed: ' . json_encode($invalid->errors(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (HttpResponseException $refused) {
            return ToolResult::error($this->refusalMessage($refused));
        } catch (Exception $exception) {
            return ToolResult::error($this->clientMessage($exception));
        }
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param null|callable(array<string, mixed>): array<string, mixed> $guard
     * @return array<string, mixed>
     */
    private function throughRecordHooks(string $action, string $table, mixed $id, mixed $payload, array $queryParams, mixed $tenantId, ?callable $guard = null): array
    {
        $pipeline = new RecordHookPipeline(app(RecordService::class));

        return match ($action) {
            'list' => $pipeline->list($table, $queryParams, $tenantId, $guard),
            'read' => $pipeline->read($table, $id, $queryParams, $tenantId, $guard),
            'create' => $pipeline->create($table, (array) $payload, $queryParams, $tenantId),
            'update' => $pipeline->update($table, $id, (array) $payload, $queryParams, $tenantId),
            'delete' => $pipeline->delete($table, $id, $queryParams, $tenantId),
        };
    }

    /**
     * A hook or validator that answered with an HTTP response (an
     * HttpResponseException, or a JsonResponse a hook returned): its message, as
     * the HTTP client would read it. abort() throws an HttpException, which is
     * a hook failure (RecordHookFailed), not a refusal.
     */
    private function refusalMessage(HttpResponseException $refused): string
    {
        $response = $refused->getResponse();
        $body = json_decode((string) $response->getContent(), true);
        $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'The request was refused.';

        // A stale `expected_version` (409) carries the stored record, so the agent can merge without another call.
        $current = is_array($body) && is_array($body['errors']['current_record'] ?? null) ? $body['errors']['current_record'] : null;
        $suffix = null === $current ? '' : ' Current record: ' . json_encode($current, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return sprintf('%s (HTTP %d)%s', $message, $response->getStatusCode(), $suffix);
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     * @throws ToolError
     */
    /**
     * @param array<string, mixed> $params
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function readResource(string $uri): array
    {
        $custom = $this->schemaOnly ? null : (McpExtensions::resources()[$uri] ?? null);
        if ($custom instanceof McpResource) {
            $this->requireScope(write: false);

            return ['contents' => [['uri' => $uri, 'mimeType' => $custom->mimeType(), 'text' => $custom->read()]]];
        }

        if (!str_starts_with($uri, 'schema://')) {
            throw new ToolError('Invalid resource URI: ' . $uri);
        }

        $this->requireScope(write: false);

        $table = substr($uri, 9); // Remove 'schema://'
        $allowedTables = $this->honourReadOnly ? McpPrincipal::current()?->allowedTables() : null;
        if (null !== $allowedTables && !in_array($table, $allowedTables, true)) {
            throw new ToolError('Resource not found: ' . $uri);
        }

        SchemaRegistryUtils::refresh();
        $config = SchemaRegistryUtils::get()[$table] ?? null;

        if (!$config || !($config instanceof RecordTableType) || ($this->honourReadOnly && !McpExposure::visible($config))) {
            throw new ToolError('Resource not found: ' . $uri);
        }

        $schemaData = [
            'table' => $table,
            'primaryKey' => $config->primaryKey,
            'softDeletes' => $config->softDeletes,
            'hasTenantId' => $config->hasTenantId,
            'isAuthRead' => $config->isAuthRead,
            'isAuthWrite' => $config->isAuthWrite,
            'canRead' => $config->canRead,
            'canCreate' => $config->canCreate,
            'canUpdate' => $config->canUpdate,
            'canDelete' => $config->canDelete,
            'canUpsert' => $config->canUpsert,
        ];

        return [
            'contents' => [
                [
                    'uri' => $uri,
                    'mimeType' => 'application/json',
                    'text' => json_encode($schemaData, JSON_PRETTY_PRINT),
                ],
            ],
        ];
    }

    /**
     * Resolve the tenant this tool call is allowed to touch.
     *
     * The tenant is taken from the request — the same authority the HTTP
     * controllers use — and never from the tool arguments. A model can put any
     * value in `arguments`, so trusting `tenantId` there let one company's
     * client read and write another company's rows simply by naming their id,
     * and omitting it disabled scoping altogether.
     *
     * A `tenantId` argument is therefore only an assertion: it must agree with
     * the request, or the call is refused. When a tenant-scoped table resolves
     * no tenant at all, the call is refused rather than silently widened to
     * every tenant.
     *
     * The resolved tenant is returned even for a table that is not itself
     * tenant-scoped. Such a table is still a pivot into tenant-scoped children:
     * `RecordService::executeGetByFilter()` only stamps `resolved_tenant_id`
     * onto its synthetic Request when a tenant is passed, and without it
     * `resolveRelationshipTenantId()` falls through to `input('tenant_id')` —
     * which on that synthetic request is the model's own `queryParams`. Passing
     * the tenant through closes that path; it cannot affect the parent's own
     * query, which is gated on `shouldApplyTenantId()` separately.
     *
     * @param array<string, mixed> $args
     * @throws Exception
     */
    private function resolveToolTenantId(string $table, array $args): mixed
    {
        if (!RecordConfigService::enableTenantId()) {
            return null;
        }

        $tableSchema = SchemaRegistryUtils::getTable($table);
        if (!$tableSchema instanceof RecordTableType) {
            // "I cannot identify this table" is not the same as "this table has
            // no tenancy"; only the latter may proceed without a tenant.
            throw new ToolError('Unknown table: ' . $table, -32001);
        }

        $resolved = RecordUtils::resolveTenantIdFromRequest(request());

        if (array_key_exists('tenantId', $args) && !RecordUtils::isTenantIdMissing($args['tenantId'])) {
            $claimed = $args['tenantId'];

            if (!is_scalar($claimed)) {
                throw new ToolError('The tenantId argument must be a scalar value.', -32001);
            }

            // Loose comparison: a header is always a string, an argument may be
            // an int, and "1" and 1 name the same tenant.
            if (
                RecordUtils::isTenantIdMissing($resolved)
                || (string) RecordUtils::normalizeTenantId($claimed) !== (string) RecordUtils::normalizeTenantId($resolved)
            ) {
                throw new ToolError('The tenantId argument does not match the authenticated tenant context.', -32001);
            }
        }

        if (RecordUtils::isTenantIdMissing($resolved)) {
            if (RecordUtils::shouldApplyTenantId($tableSchema)) {
                throw new ToolError('Tenant context is required for ' . $table . ' but none was resolved from the request.', -32001);
            }

            return null;
        }

        return $resolved;
    }

    /**
     * What a client may read about a failure. A database error carries the SQL,
     * its bound values (a hidden or server-filled column among them) and the
     * schema; HTTP answers "An error occurred" for it, and so does this. The
     * original goes to the application's log.
     */
    private function clientMessage(Exception $exception): string
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException || $cause instanceof PDOException) {
                report($exception);

                return 'The database rejected the operation.';
            }
        }

        return $exception->getMessage();
    }

    /**
     * A table that is not tenant-scoped can still embed rows of one that is
     * (`owners` -> `pets`). When no tenant resolved, those rows would come back
     * for every tenant, and the relationship loader falls back to a `tenant_id`
     * found in the request input — which here is the model's own arguments.
     * Tool arguments never choose the tenant, so asking for such rows without
     * a resolved tenant is refused, like a tenant-scoped table itself.
     */
    private function refuseTenantScopedIncludesWithoutATenant(string $table, mixed $queryParams, mixed $tenantId): void
    {
        if (!RecordConfigService::enableTenantId() || !RecordUtils::isTenantIdMissing($tenantId) || !is_array($queryParams)) {
            return;
        }

        $used = TenantScopedIncludes::requested($table, $queryParams);
        if ([] !== $used) {
            throw new ToolError(sprintf('Tenant context is required to include %s, but none was resolved from the request.', implode(', ', $used)), -32001);
        }
    }

    /**
     * A tool outside the principal's allowlist does not exist for this caller.
     *
     * @throws ToolError
     */
    private function requireAllowedTool(string $name): void
    {
        if ($this->honourReadOnly && false === McpPrincipal::current()?->allowsTool($name)) {
            throw new ToolError('Tool not found: ' . $name, -32601);
        }
    }

    /**
     * Refuse the call when the request's principal lacks the scope. Only an MCP
     * transport has a principal; an in-process caller (the AI SDK tools) does not
     * go through it, and a request without a principal is not restricted.
     *
     * @throws ToolError
     */
    private function requireScope(bool $write): void
    {
        if (!$this->honourReadOnly) {
            return;
        }

        $principal = McpPrincipal::current();
        if (!$principal instanceof McpPrincipal) {
            return;
        }

        if ($write ? !$principal->canWrite() : !$principal->canRead()) {
            throw new ToolError('Forbidden', -32002);
        }
    }

    private function authorizeAction(string $table, string $action): void
    {
        // Same decision as HasControllerHelpers::authorizeAction(), mapped to
        // the MCP error codes.
        $decision = PermissionUtils::actionDecision(auth(RecordConfigService::authGuard())->user(), $table, $action);

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new ToolError('Unauthenticated', -32001);
        }

        if (PermissionUtils::DECISION_FORBIDDEN === $decision) {
            throw new ToolError('Forbidden', -32002);
        }
    }

    /**
     * RecordService returns the current Laravel request for internal processing.
     * It is not part of an API result and cannot be represented as MCP JSON.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function dataToolResult(array $result): ToolResult
    {
        unset($result['request']);

        return ToolResult::ok(['response' => $result], $result);
    }
}
