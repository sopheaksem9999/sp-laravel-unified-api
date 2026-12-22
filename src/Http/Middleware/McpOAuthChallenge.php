<?php

declare(strict_types=1);

namespace Sopheak\Core\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Sopheak\Core\Mcp\McpPrincipal;
use Sopheak\Core\Mcp\McpResourceOAuth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the OAuth challenges to the Data MCP routes. Global, so it sees the final
 * response whatever route middleware (the app's auth, laravel/mcp's own header
 * middleware) produced it.
 */
final class McpOAuthChallenge
{
    private const array ROUTES = ['mcp.message', 'mcp.http', 'mcp.sse'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $route = $request->route();
        if (!$route instanceof Route || !in_array($route->getName(), self::ROUTES, true) || !McpResourceOAuth::enabled()) {
            return $response;
        }

        if (401 === $response->getStatusCode()) {
            $response->headers->set('WWW-Authenticate', McpResourceOAuth::unauthenticatedChallenge());

            return $response;
        }

        // The executor already refuses every call of a key without the read (or
        // write) scope; this tells an OAuth client which scope to ask for.
        $principal = McpPrincipal::fromRequest($request);
        if (null === McpResourceOAuth::metadataUrl() || !$principal instanceof McpPrincipal || $principal->canRead()) {
            return $response;
        }

        return new JsonResponse(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32002, 'message' => 'Forbidden']],
            403,
            ['WWW-Authenticate' => McpResourceOAuth::insufficientScopeChallenge(McpPrincipal::readScope()), 'Cache-Control' => 'no-store'],
        );
    }
}
