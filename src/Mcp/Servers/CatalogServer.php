<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Servers;

use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Sopheak\Core\Mcp\Contracts\McpPrompt;
use Sopheak\Core\Mcp\McpExtensions;
use Sopheak\Core\Mcp\ReadPlan;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Mcp\ToolExecutor;
use Sopheak\Core\Support\LegacyNames;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\Prompts\CatalogPrompt;
use Sopheak\Core\Mcp\Resources\CatalogResource;
use Sopheak\Core\Mcp\ToolCatalog;
use Sopheak\Core\Mcp\ToolDefinition;
use Sopheak\Core\Mcp\Tools\CatalogCallTool;
use Sopheak\Core\Mcp\Tools\CatalogTool;
use Sopheak\Core\Mcp\Tools\SchemaCatalogCallTool;
use Sopheak\Core\Support\CacheRequestContext;

/**
 * Publishes the package's ToolCatalog through laravel/mcp.
 */
abstract class CatalogServer extends Server
{
    protected string $name = LegacyNames::MCP_SERVER_INFO_NAME;

    protected string $version = '1.0.0';

    protected string $instructions = 'Start with sp_api_get_api_guidance, then sp_api_list_endpoints and sp_api_get_endpoint before calling any endpoint. Never invent a request body.';

    protected bool $schemaOnly = false;

    private ?string $rawMessage = null;

    /**
     * The legacy driver returns the whole catalog in one response, and a client
     * that ignores `nextCursor` would silently miss tools if this stayed at
     * laravel/mcp's default of 15. Typical apps fit in one page; a larger
     * catalog pages, and compliant clients follow `nextCursor`.
     */
    public int $defaultPaginationLength = 500;

    public int $maxPaginationLength = 500;

    /**
     * A long-lived process (stdio, Octane) gets neither RouteMatched nor a queue
     * worker's forgetScopedInstances(), so without this the cache namespace memo
     * would live as long as the process and keep serving reads that another
     * process has already invalidated. The legacy stdio loop resets it for every
     * message; so does this server.
     */
    public function handle(string $rawMessage): void
    {
        app(CacheRequestContext::class)->reset();

        $previous = $this->rawMessage;
        $this->rawMessage = $rawMessage;

        try {
            parent::handle($rawMessage);
        } finally {
            $this->rawMessage = $previous;
        }
    }

    /** @return iterable<JsonRpcResponse>|JsonRpcResponse */
    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        if ('tools/call' !== $request->method || ReadPlan::TOOL !== $request->name() || null === $this->rawMessage) {
            return parent::runMethodHandle($request, $context);
        }

        app()->instance('mcp.request', $request->toRequest());
        try {
            $result = (new ToolExecutor($this->schemaOnly))
                ->callReadPlan(ReadPlan::argumentsFromMessage($this->rawMessage));
        } catch (ToolError $toolError) {
            throw new JsonRpcException($toolError->getMessage(), $toolError->getCode(), $request->id);
        } finally {
            app()->forgetInstance('mcp.request');
        }

        return JsonRpcResponse::result($request->id, $result->toWireArray());
    }

    protected function boot(): void
    {
        $this->addMethod('tools/call', $this->schemaOnly ? SchemaCatalogCallTool::class : CatalogCallTool::class);

        $catalog = new ToolCatalog();
        $this->tools = array_map(
            fn (ToolDefinition $definition): CatalogTool => new CatalogTool($definition, $this->schemaOnly),
            $catalog->tools($this->schemaOnly)
        );
        $this->resources = array_map(
            static fn (array $resource): CatalogResource => new CatalogResource($resource['uri'], $resource['name'], $resource['description'], $resource['mimeType'] ?? 'application/json'),
            $catalog->resources(schemaOnly: $this->schemaOnly)
        );

        if ($this->schemaOnly) {
            return;
        }

        // The app's own prompts and instructions. A key without the read scope sees no prompts.
        $principal = McpPrincipal::current();
        if (!$principal instanceof McpPrincipal || $principal->canRead()) {
            $this->prompts = array_values(array_map(
                static fn (McpPrompt $prompt): CatalogPrompt => new CatalogPrompt($prompt),
                McpExtensions::prompts()
            ));
        }

        $instructions = McpExtensions::instructions();
        if (null !== $instructions) {
            $this->instructions = $instructions;
        }
    }
}
