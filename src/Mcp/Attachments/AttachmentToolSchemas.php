<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

/**
 * JSON Schema fragments the attachment tools share.
 */
final class AttachmentToolSchemas
{
    /**
     * The `AttachmentMeta` object.
     *
     * @return array<string, mixed>
     */
    public static function meta(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string'],
                'title' => ['type' => ['string', 'null']],
                'file_name' => ['type' => 'string'],
                'mime_type' => ['type' => 'string'],
                'size' => ['type' => 'integer'],
                'visibility' => ['type' => 'string'],
                'folder_id' => ['type' => ['string', 'null']],
                'collection_name' => ['type' => 'string'],
                'record_type' => ['type' => 'string'],
                'record_id' => ['type' => 'string'],
                'created_at' => ['type' => ['string', 'null']],
                'created_by' => [],
            ],
            'required' => ['id', 'file_name', 'mime_type', 'size', 'visibility', 'created_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function folder(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'parent_id' => ['type' => ['string', 'null']],
                'visibility' => ['type' => 'string'],
                'created_at' => ['type' => ['string', 'null']],
            ],
            'required' => ['id', 'name', 'parent_id'],
        ];
    }
}
