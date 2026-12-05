<?php

declare(strict_types=1);

namespace Sopheak\Core\Http\Controllers\Concerns;

use Illuminate\Http\Exceptions\HttpResponseException;
use Sopheak\Core\Enums\RecordApiJsonResponseEnum;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Utilities\PermissionUtils;

/**
 * The one permission gate for a table action (`view:attachment` for a `read` on sp_attachments, ...).
 * Shared by the generic record controller and the attachment controller so both refuse identically.
 */
trait AuthorizesTableAction
{
    /**
     * Authorize the action for the given table.
     */
    private function authorizeAction(string $table, string $action): void
    {
        $decision = PermissionUtils::actionDecision(auth(RecordConfigService::authGuard())->user(), $table, $action);

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new HttpResponseException(
                RecordApiResponseService::errorWrapped('Unauthenticated', RecordApiJsonResponseEnum::UNAUTHORIZED->value)
            );
        }

        if (PermissionUtils::DECISION_FORBIDDEN === $decision) {
            throw new HttpResponseException(
                RecordApiResponseService::errorWrapped('Forbidden', RecordApiJsonResponseEnum::FORBIDDEN->value)
            );
        }
    }
}
