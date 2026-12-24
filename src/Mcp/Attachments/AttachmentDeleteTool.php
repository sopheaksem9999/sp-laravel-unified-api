<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Sopheak\Core\Mcp\Contracts\DestructiveMcpTool;
use Sopheak\Core\Mcp\RecordHookPipeline;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentAccessService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Utilities\SchemaRegistryUtils;

/**
 * `attachment_delete`: the DELETE of one attachment. Where the table soft-deletes, the row is trashed and keeps
 * its file and links so it can be restored; otherwise the row, the file and the links are removed for good.
 */
final class AttachmentDeleteTool implements DestructiveMcpTool
{
    public function name(): string
    {
        return 'attachment_delete';
    }

    public function description(): string
    {
        return 'Delete an attachment. It goes to Trash when the application keeps deleted files; otherwise the delete is permanent.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The attachment id (UUID).'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, array<string, array<string, string>>|string[]|string>
     */
    public function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'string'], 'deleted' => ['type' => 'boolean']],
            'required' => ['id', 'deleted'],
        ];
    }

    public function changesData(): bool
    {
        return true;
    }

    public function permission(): ?array
    {
        return null;
    }

    /**
     * @return array<string, string|bool>
     */
    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write', true);
        AttachmentToolSupport::rejectUnknown($arguments, ['id']);
        $id = AttachmentToolSupport::requireUuid($arguments['id'] ?? null);

        AttachmentToolSupport::authorizeOn(AttachmentToolSupport::TABLE, 'delete');
        AttachmentToolSupport::findVisible($id);
        $tenantId = AttachmentToolSupport::tenantId();
        $this->authorizeUnlink($id, $tenantId);

        (new RecordHookPipeline(app(RecordService::class)))->delete(AttachmentToolSupport::TABLE, $id, [], $tenantId);

        if (!(SchemaRegistryUtils::getTable(AttachmentToolSupport::TABLE)->softDeletes ?? false)) {
            $this->removeLinks($id, $tenantId);
        }

        return ['id' => $id, 'deleted' => true];
    }

    /**
     * Deleting a file takes it from every record it is linked to, so the caller needs what unlinking each one
     * needs from the host's record authorizer.
     *
     * @throws ToolError
     */
    private function authorizeUnlink(string $id, mixed $tenantId): void
    {
        $access = app(AttachmentAccessService::class);
        foreach (AttachmentToolSupport::allRecords(AttachmentToolSupport::LINK_TABLE, ['attachment_id' => 'eq.' . $id], $tenantId) as $link) {
            if (!$access->targetRecordAuthorized(request(), 'unlink', $link['record_type'] ?? null, $link['record_id'] ?? null, $tenantId)) {
                throw new ToolError('Forbidden: no unlink access to a linked record', -32002);
            }
        }
    }

    private function removeLinks(string $id, mixed $tenantId): void
    {
        foreach (AttachmentToolSupport::allRecords(AttachmentToolSupport::LINK_TABLE, ['attachment_id' => 'eq.' . $id], $tenantId) as $link) {
            RecordService::executeDelete(AttachmentToolSupport::LINK_TABLE, $link['id'], [], $tenantId);
        }
    }
}
