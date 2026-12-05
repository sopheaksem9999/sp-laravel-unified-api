<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentAccessService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Utilities\PermissionUtils;
use Sopheak\Core\Utilities\SchemaRegistryUtils;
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

    private const array VISIBILITIES = ['private', 'public', 'temp_private', 'temp_public'];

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
                'visibility' => ['type' => 'string', 'enum' => self::VISIBILITIES, 'description' => 'Default private.'],
                'replace_old' => ['type' => 'boolean', 'description' => 'Replace what the record already has in that collection. Needs record_type and record_id, and the delete permission.'],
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

    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write');
        AttachmentToolSupport::rejectUnknown($arguments, self::ARGUMENTS);

        $fileName = $this->fileName($arguments['file_name'] ?? null);
        $encoded = $this->encoded($arguments['content_base64'] ?? null);
        $recordType = $this->optionalString($arguments, 'record_type', 255);
        $recordId = $this->optionalString($arguments, 'record_id', 255);
        $collection = $this->optionalString($arguments, 'collection_name', 255);
        $folderId = $this->optionalString($arguments, 'folder_id', 255);
        $title = $this->optionalString($arguments, 'title', 255);
        $visibility = $this->visibility($arguments);
        $replaceOld = $this->replaceOld($arguments);

        if (null !== $recordType && null === $recordId) {
            throw new ToolError('Argument "record_id" is required with "record_type".', -32602);
        }

        if (null === $recordType && null !== $recordId) {
            throw new ToolError('Argument "record_type" is required with "record_id".', -32602);
        }

        $linked = null !== $recordType;
        if ($replaceOld && !$linked) {
            throw new ToolError('Argument "replace_old" needs "record_type" and "record_id".', -32602);
        }

        $this->authorize('create');
        if ($replaceOld) {
            $this->authorize('delete');
        }

        $tenantId = AttachmentToolSupport::tenantId();

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $storage = app(AttachmentStorageService::class);
        if ($storage->isBlockedUpload($extension, '')) {
            throw new RuntimeException(self::NOT_ALLOWED);
        }

        $bytes = $this->decode($encoded);
        $mime = $this->sniff($bytes);
        if ($storage->isBlockedUpload($extension, $mime)) {
            throw new RuntimeException(self::NOT_ALLOWED);
        }

        $access = app(AttachmentAccessService::class);
        if (!$access->folderExists($folderId, $tenantId)) {
            throw new RuntimeException('Folder not found');
        }

        if ($linked) {
            if (!$access->targetRecordAuthorized(request(), 'link', $recordType, $recordId, $tenantId)) {
                throw new ToolError('Forbidden', -32002);
            }

            if (!$access->targetRecordExists($recordType, $recordId, $tenantId)) {
                throw new RuntimeException('Target record not found');
            }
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

        $this->put($diskName, $path, $bytes);

        $row = null;
        $replaced = [];
        try {
            $row = DB::transaction(function () use ($payload, $tenantId, $linked, $recordType, $recordId, $collection, $replaceOld, &$replaced): array {
                $result = RecordService::executeCreate(AttachmentToolSupport::TABLE, $payload, [], $tenantId);
                $created = $this->normalise($result['data'] ?? []);
                if ('' === (string) ($created['id'] ?? '')) {
                    throw new RuntimeException('No attachment row was created.');
                }

                if ($linked) {
                    $name = $collection ?? 'default';
                    if ($replaceOld) {
                        $replaced = $this->removeOldLinks((string) $recordType, (string) $recordId, $name, $tenantId);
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
            $this->discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }

        foreach ($replaced as $old) {
            $this->discard($old['disk'], $old['path']);
        }

        $this->afterCreate($row, $tenantId);

        return AttachmentToolSupport::meta($row, true);
    }

    /**
     * @throws ToolError
     */
    private function authorize(string $action): void
    {
        $decision = PermissionUtils::actionDecision(AttachmentToolSupport::user(), AttachmentToolSupport::TABLE, $action);

        if (PermissionUtils::DECISION_UNAUTHENTICATED === $decision) {
            throw new ToolError('Unauthenticated', -32001);
        }

        if (PermissionUtils::DECISION_ALLOWED !== $decision) {
            throw new ToolError('Forbidden', -32002);
        }
    }

    /**
     * The name as stored: no directory part, no control characters, no trailing dots or spaces.
     *
     * @throws ToolError
     */
    private function fileName(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new ToolError('Argument "file_name" must be a string.', -32602);
        }

        $name = basename(str_replace('\\', '/', $value));
        $name = rtrim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $name), '. ');
        $name = trim($name);

        if ('' === $name || mb_strlen($name) > 255) {
            throw new ToolError('Argument "file_name" must be a file name of 1 to 255 characters.', -32602);
        }

        return $name;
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

    private function sniff(string $bytes): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return is_string($mime) && '' !== $mime ? strtolower($mime) : 'application/octet-stream';
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    private function optionalString(array $arguments, string $name, int $max): ?string
    {
        if (!array_key_exists($name, $arguments) || null === $arguments[$name]) {
            return null;
        }

        $value = $arguments[$name];
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new ToolError(sprintf('Argument "%s" must be a string of at most %d characters.', $name, $max), -32602);
        }

        return '' === trim($value) ? null : $value;
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolError
     */
    private function visibility(array $arguments): string
    {
        $value = $arguments['visibility'] ?? 'private';
        if (!is_string($value) || !in_array($value, self::VISIBILITIES, true)) {
            throw new ToolError('Argument "visibility" must be one of: ' . implode(', ', self::VISIBILITIES) . '.', -32602);
        }

        return $value;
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
            $written = true === $this->disk($diskName)?->put($path, $bytes);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);
        }

        if (!$written) {
            $this->discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }
    }

    /**
     * The disk, or null when it cannot be resolved: an unconfigured disk throws a message that names it.
     */
    private function disk(string $name): ?Filesystem
    {
        try {
            $disk = Storage::disk($name);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);

            return null;
        }

        return $disk instanceof Filesystem ? $disk : null;
    }

    /**
     * Best effort: a file that cannot be removed is logged by class and never reaches the client.
     */
    private function discard(string $diskName, string $path): void
    {
        try {
            $this->disk($diskName)?->delete($path);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment cleanup failed.', ['exception' => $throwable::class]);
        }
    }

    /**
     * Drop the links the record has in the collection, and the attachments only those links used.
     * The files are removed after the commit.
     *
     * @return list<array{disk: string, path: string}>
     */
    private function removeOldLinks(string $recordType, string $recordId, string $collection, mixed $tenantId): array
    {
        $access = app(AttachmentAccessService::class);
        $links = RecordService::executeGetByFilter(AttachmentToolSupport::LINK_TABLE, [
            'record_id' => 'eq.' . $recordId,
            'record_type' => 'eq.' . $recordType,
            'collection_name' => 'eq.' . $collection,
        ], $tenantId);

        $files = [];
        foreach (AttachmentToolSupport::records($links) as $link) {
            RecordService::executeDelete(AttachmentToolSupport::LINK_TABLE, $link['id'], [], $tenantId);

            $attachmentId = (string) ($link['attachment_id'] ?? '');
            if ('' === $attachmentId) {
                continue;
            }

            if ($access->attachmentHasOtherLinks($attachmentId, $link['id'] ?? null, $tenantId)) {
                continue;
            }

            $found = AttachmentToolSupport::records(RecordService::executeGetByFilter(AttachmentToolSupport::TABLE, ['id' => 'eq.' . $attachmentId], $tenantId));
            if ([] === $found) {
                continue;
            }

            $files[] = ['disk' => (string) ($found[0]['disk'] ?? ''), 'path' => (string) ($found[0]['path'] ?? '')];
            RecordService::executeDelete(AttachmentToolSupport::TABLE, $attachmentId, [], $tenantId);
        }

        return $files;
    }

    /**
     * The after-create hooks of the table and the global ones (webhooks go through them), as the MCP data
     * tools run them. The upload is committed by now: a hook that fails is logged by class and does not undo it.
     *
     * @param array<string, mixed> $row
     */
    private function afterCreate(array $row, mixed $tenantId): void
    {
        try {
            $schema = SchemaRegistryUtils::getTable(AttachmentToolSupport::TABLE);
            $data = RecordService::stripHiddenColumns($row, $schema);

            app(RecordService::class)->processAfterWriteHooks(request(), AttachmentToolSupport::TABLE, 'create', [
                'id' => $row['id'] ?? null,
                'payload' => $data,
                RecordConfigService::tenantColumn() => $tenantId,
                'response' => RecordApiResponseService::successWrapped($data),
            ]);
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment after-create hook failed.', ['exception' => $throwable::class]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalise(mixed $data): array
    {
        if (is_object($data)) {
            $data = (array) $data;
        }

        if (is_array($data) && array_is_list($data) && [] !== $data) {
            $data = is_object($data[0]) ? (array) $data[0] : $data[0];
        }

        return is_array($data) ? $data : [];
    }
}
