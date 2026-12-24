<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Sopheak\Core\Mcp\Contracts\DestructiveMcpTool;
use Sopheak\Core\Mcp\RecordHookPipeline;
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

        (new RecordHookPipeline(app(RecordService::class)))->delete(AttachmentToolSupport::TABLE, $id, [], $tenantId);

        if (!(SchemaRegistryUtils::getTable(AttachmentToolSupport::TABLE)->softDeletes ?? false)) {
            $this->removeLinks($id, $tenantId);
        }

        return ['id' => $id, 'deleted' => true];
    }

    private function removeLinks(string $id, mixed $tenantId): void
    {
        $links = RecordService::executeGetByFilter(AttachmentToolSupport::LINK_TABLE, ['attachment_id' => 'eq.' . $id], $tenantId);
        foreach (AttachmentToolSupport::records($links) as $link) {
            RecordService::executeDelete(AttachmentToolSupport::LINK_TABLE, $link['id'], [], $tenantId);
        }
    }
}
