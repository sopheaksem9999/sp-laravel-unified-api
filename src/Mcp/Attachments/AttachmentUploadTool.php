<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Sopheak\Core\Mcp\RecordHookPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentAccessService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\RecordService;
use Throwable;

/**
 * `attachment_upload`: a small file sent inline as base64.
 *
 * The rules are those of the HTTP upload: the block list and the content sniff
 * (the sniffed type is stored, never a declared one), a tenant-bound storage key
 * of the same layout, record link authorization, and the same audit and
 * after-create events. In addition the caller needs the create permission
 * (and delete for `replace_old`). The result is `AttachmentMeta`, never a
 * storage location, and every failure is fixed text.
 */
final class AttachmentUploadTool implements McpTool
{
    public const string FAILED = 'Upload failed.';

    public const string NOT_ALLOWED = 'File type not allowed for upload';

    private const array ARGUMENTS = ['file_name', 'content_base64', 'record_type', 'record_id', 'collection_name', 'folder_id', 'title', 'visibility', 'replace_old'];

    public function name(): string
    {
        return 'attachment_upload';
    }

    public function description(): string
    {
        return 'Upload a small file sent inline as base64 (up to the inline upload limit), optionally linking it to a record. Returns the attachment metadata, never a storage location. The file goes through the same checks as the HTTP upload: blocked types are refused and the stored type is detected from the content.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'file_name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The file name, with its extension. Any directory part is dropped.'],
                'content_base64' => ['type' => 'string', 'description' => 'The file content, base64 encoded. The decoded size is limited.'],
                'record_type' => ['type' => 'string', 'description' => 'Table of the record to link the file to. Goes with record_id.'],
                'record_id' => ['type' => 'string', 'description' => 'Id of the record to link the file to. Goes with record_type.'],
                'collection_name' => ['type' => 'string', 'description' => 'Collection of the link (default "default").'],
                'folder_id' => ['type' => 'string', 'description' => 'Folder to store the attachment in.'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'visibility' => ['type' => 'string', 'enum' => AttachmentToolSupport::VISIBILITIES, 'description' => 'Default private.'],
                'replace_old' => ['type' => 'boolean', 'description' => 'With record_type and record_id: replace what the record has in that collection. With only folder_id: delete the other files of that folder with the same file name. Needs the delete permission.'],
            ],
            'required' => ['file_name', 'content_base64'],
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return AttachmentToolSchemas::meta();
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
     * HTTP counterpart: AttachmentUploadController::upload(). It is bound to UploadedFile and Request, so this is
     * a separate pipeline (stricter: name sanitising, create permission, hooks). A fix to the file rules, storage
     * layout or link handling there must be applied here too, and the other way round.
     */
    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write');
        AttachmentToolSupport::rejectUnknown($arguments, self::ARGUMENTS);

        $fileName = AttachmentToolSupport::fileName($arguments['file_name'] ?? null);
        $encoded = $this->encoded($arguments['content_base64'] ?? null);
        $recordType = AttachmentToolSupport::optionalString($arguments, 'record_type', 255);
        $recordId = AttachmentToolSupport::optionalString($arguments, 'record_id', 255);
        $collection = AttachmentToolSupport::optionalString($arguments, 'collection_name', 255);
        $folderId = AttachmentToolSupport::optionalString($arguments, 'folder_id', 255);
        $title = AttachmentToolSupport::optionalString($arguments, 'title', 255);
        $visibility = AttachmentToolSupport::visibility($arguments);
        $replaceOld = $this->replaceOld($arguments);

        if (null !== $recordType && null === $recordId) {
            throw new ToolError('Argument "record_id" is required with "record_type".', -32602);
        }

        if (null === $recordType && null !== $recordId) {
            throw new ToolError('Argument "record_type" is required with "record_id".', -32602);
        }

        $linked = null !== $recordType;
        if ($replaceOld && !$linked && null === $folderId) {
            throw new ToolError('Argument "replace_old" needs "record_type" and "record_id", or "folder_id".', -32602);
        }

        AttachmentToolSupport::authorize('create');
        if ($replaceOld) {
            AttachmentToolSupport::authorize('delete');
        }

        $tenantId = AttachmentToolSupport::tenantId();

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $storage = app(AttachmentStorageService::class);
        if ($storage->isBlockedUpload($extension, '')) {
            throw new RuntimeException(self::NOT_ALLOWED);
        }

        AttachmentToolSupport::checkTargets($folderId, $recordType, $recordId, $tenantId);

        $bytes = $this->decode($encoded);
        $mime = AttachmentToolSupport::sniff($bytes);
        if ($storage->isBlockedUpload($extension, $mime)) {
            throw new RuntimeException(self::NOT_ALLOWED);
        }

        $diskName = $storage->resolveDiskFromVisibility($visibility);
        $path = $storage->generateStoragePath($visibility, 1 === preg_match('/^[A-Za-z0-9]{1,16}$/', $extension) ? $extension : null);

        $payload = [
            'folder_id' => $folderId,
            'title' => $title,
            'caption' => null,
            'disk' => $diskName,
            'path' => $path,
            'filename' => $fileName,
            'mime_type' => $mime,
            'size' => strlen($bytes),
            'visibility' => $visibility,
            'temp_timeout' => in_array($visibility, ['temp_private', 'temp_public'], true)
                ? Carbon::now()->addMinutes(max(1, (int) config('attachments.temp_lifetime', 1440)))->toDateTimeString()
                : null,
        ];

        // The tenant column is stamped by RecordService from $tenantId, as for every table write.

        // Listed before storing: a copy stored by a concurrent upload is never removed, so two uploads of one
        // name can leave a duplicate but never nothing.
        $copies = [];
        if ($replaceOld && !$linked) {
            // The replace deletes files, so the folder must exist whatever the validation setting says.
            if ([] === AttachmentToolSupport::findFolder((string) $folderId, $tenantId)) {
                throw new RuntimeException('Folder not found');
            }

            $copies = $this->folderCopies((string) $folderId, $fileName, $tenantId);
        }


        $this->put($diskName, $path, $bytes);

        $row = null;
        $replaced = [];
        try {
            $row = DB::transaction(function () use ($payload, $tenantId, $linked, $recordType, $recordId, $collection, $replaceOld, &$replaced): array {
                $result = RecordService::executeCreate(AttachmentToolSupport::TABLE, $payload, [], $tenantId);
                $created = AttachmentToolSupport::normalise($result['data'] ?? []);
                if ('' === (string) ($created['id'] ?? '')) {
                    throw new RuntimeException('No attachment row was created.');
                }

                if ($linked) {
                    $name = $collection ?? 'default';
                    if ($replaceOld) {
                        $replaced = app(AttachmentAccessService::class)->replaceOldLinks((string) $recordType, $recordId, $name, $tenantId);
                    }

                    $link = ['attachment_id' => (string) $created['id'], 'record_id' => $recordId, 'record_type' => $recordType, 'collection_name' => $name];
                    RecordService::executeCreate(AttachmentToolSupport::LINK_TABLE, $link, [], $tenantId);
                    $created += ['record_type' => $recordType, 'record_id' => $recordId, 'collection_name' => $name];
                }

                return $created;
            });
        } catch (Throwable $throwable) {
            // Class only: the message can hold SQL, a path or a disk name.
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);
        }

        // Thrown outside the catch and not chained to it.
        if (!is_array($row)) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }

        foreach ($replaced as $old) {
            AttachmentToolSupport::discard($old['disk'], $old['path']);
        }

        AttachmentToolSupport::afterCreate($row, $tenantId);

        $this->removeFolderCopies($copies, $tenantId);

        return AttachmentToolSupport::meta($row, true);
    }



    /**
     * The base64 string, checked for length before anything decodes it.
     *
     * @throws ToolError
     */
    private function encoded(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ToolError('Argument "content_base64" must be a base64 string.', -32602);
        }

        $limit = (int) ceil($this->limit() * 4 / 3) + 4;
        if (strlen($value) > $limit) {
            throw new ToolError(sprintf('content_base64 is too large (at most %d characters).', $limit), -32602);
        }

        if ('' === trim($value)) {
            throw new ToolError('content_base64 must not be empty.', -32602);
        }

        return $value;
    }

    /**
     * Strict decode: characters outside the alphabet fail, whitespace and missing padding are tolerated.
     *
     * @throws ToolError
     */
    private function decode(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        if (!is_string($bytes)) {
            throw new ToolError('Argument "content_base64" is not valid base64.', -32602);
        }

        if ('' === $bytes) {
            throw new ToolError('content_base64 must not be empty.', -32602);
        }

        if (strlen($bytes) > $this->limit()) {
            throw new ToolError(sprintf('Argument "content_base64": the decoded content is larger than %d bytes.', $this->limit()), -32602);
        }

        return $bytes;
    }

    private function limit(): int
    {
        // Boot validation keeps this cap at or below the module's own max_upload_size.
        return AttachmentMcpSettings::fromConfig()->maxInlineUploadBytes();
    }




    /**
     * The attachments `replace_old` replaces in a folder: those with exactly this file name. A file linked to a
     * record belongs to that record and stays.
     *
     * @return list<string>
     */
    private function folderCopies(string $folderId, string $fileName, mixed $tenantId): array
    {
        $ids = [];
        // The name is compared here: the filter language cannot express every name, and a case-insensitive
        // collation matches more than the exact one.
        foreach (AttachmentToolSupport::allRecords(AttachmentToolSupport::TABLE, ['folder_id' => 'eq.' . $folderId], $tenantId) as $row) {
            if (($row['filename'] ?? null) === $fileName) {
                $ids[] = (string) $row['id'];
            }
        }

        $linked = AttachmentToolSupport::linksFor($ids, $tenantId);

        return array_values(array_filter($ids, fn (string $id): bool => !isset($linked[$id])));
    }

    /**
     * The new file is stored by now, so a copy that cannot be removed is logged and left.
     *
     * @param list<string> $ids
     */
    private function removeFolderCopies(array $ids, mixed $tenantId): void
    {
        try {
            $pipeline = new RecordHookPipeline(app(RecordService::class));
            foreach ($ids as $id) {
                $pipeline->delete(AttachmentToolSupport::TABLE, $id, [], $tenantId);
            }
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment replace failed.', ['exception' => $throwable::class]);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    private function replaceOld(array $arguments): bool
    {
        $value = $arguments['replace_old'] ?? false;
        if (!is_bool($value)) {
            throw new ToolError('Argument "replace_old" must be a boolean.', -32602);
        }

        return $value;
    }

    /**
     * @throws RuntimeException
     */
    private function put(string $diskName, string $path, string $bytes): void
    {
        $written = false;
        try {
            $written = true === AttachmentToolSupport::disk($diskName)?->put($path, $bytes);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);
        }

        if (!$written) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }
    }
}
