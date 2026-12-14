<?php

declare(strict_types=1);

namespace Sopheak\Core\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Sopheak\Core\Mcp\McpPrincipal;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits MCP calls per key, not per user or IP: `record.mcp.rate_limit.per_minute`
 * requests a minute on the principal's `rateLimitKey`. It runs after the app's
 * own MCP middleware, which is what attaches the principal.
 *
 * Off by default, and a request without a principal (or without a
 * `rateLimitKey`) is never limited, so existing setups are unchanged.
 */
final readonly class ThrottleMcpPrincipal
{
    public const string CHARGED = self::class . '::charged';

    public function __construct(private RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $perMinute = (int) config('record.mcp.rate_limit.per_minute', 0);
        $key = McpPrincipal::fromRequest($request)?->rateLimitKey;

        if ($perMinute < 1 || null === $key || '' === $key) {
            return $next($request);
        }

        $bucket = 'sp-mcp:' . $key;

        if ($this->limiter->tooManyAttempts($bucket, $perMinute)) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32000, 'message' => 'Rate limit exceeded. Try again later.'],
            ], 429, [
                'Retry-After' => (string) $this->limiter->availableIn($bucket),
                'X-RateLimit-Limit' => (string) $perMinute,
            ]);
        }

        $this->limiter->hit($bucket, 60);
        $request->attributes->set(self::CHARGED, true);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(self::CHARGED);
        }
    }
}
