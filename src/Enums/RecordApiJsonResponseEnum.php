<?php

declare(strict_types=1);

namespace Sopheak\Core\Enums;

enum RecordApiJsonResponseEnum: string
{
    case SUCCESS = '200';     // Successfully retrieved or updated resource
    case CREATED = '201';     // Successfully created resource
    case DELETED = '204';     // Successfully deleted resource (no content returned)
    case ERROR = '400';       // Bad request or invalid input
    case UNAUTHORIZED = '401'; // Unauthorized access
    case FORBIDDEN = '403';    // Forbidden access
    case NOT_FOUND = '404';    // Resource not found
    case METHOD_NOT_ALLOWED = '405'; // Method not allowed
    case CONFLICT = '409';    // The record changed since the client read it (optimistic concurrency)
    case PRECONDITION_FAILED = '412'; // A precondition header (If-Match) the server cannot use or that no longer holds
    case VALIDATION_ERROR = '422'; // Validation error
    case SERVER_ERROR = '500'; // Internal server error
}
