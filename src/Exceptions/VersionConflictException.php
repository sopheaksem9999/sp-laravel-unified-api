<?php

declare(strict_types=1);

namespace Sopheak\Core\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * A stale `expected_version`: HTTP 409 carrying the stored row. The response it holds has the row as
 * stored; a caller that can read the record the way `GET /{table}/{id}` does (the single-record
 * update route) rebuilds the answer with that, so the row looks the same as a read.
 */
final class VersionConflictException extends HttpResponseException
{
    public function __construct(JsonResponse $response, public readonly string $conflictMessage)
    {
        parent::__construct($response);
    }
}
