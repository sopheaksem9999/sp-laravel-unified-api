<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Services\AttachmentStorageService;
use Throwable;

/**
 * `attachment_create_upload_url`: the first half of a direct upload. The file is PUT by the client straight to
 * storage; `attachment_complete_upload` then turns it into an attachment.
 *
 * Counterpart of AttachmentUploadController::createUploadUrl() with the checks the MCP upload also applies:
 * the create permission, the block list (on the name and the declared type), the module size limit and the record
 * link authorization. The token is the HTTP one (AttachmentPresignService::issueUploadToken) with the caller and
 * the visibility in its `context` slot, so only this caller can complete it. The answer is the documented fields
 * only: no disk, and no complete endpoint (a local disk cannot presign and is refused).
 */
final class AttachmentCreateUploadUrlTool implements McpTool
{
    public const string DISABLED = 'Direct upload is disabled.';

    public const string UNAVAILABLE = 'Direct upload is not available for this storage.';

    public const string FAILED = 'Upload URL could not be created.';

    private const array ARGUMENTS = ['file_name', 'content_type', 'size', 'record_type', 'record_id', 'collection_name', 'folder_id', 'visibility'];

    public function name(): string
    {
        return 'attachment_create_upload_url';
    }

    public function description(): string
    {
        return 'Start a direct upload of a larger file: returns a presigned URL to PUT the file to (with the headers to send), the key and an upload token. Then call attachment_complete_upload with the key, the token and expires_at. Needs direct upload enabled on the server. Blocked file types and files over the size limit are refused.';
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
                'content_type' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The content type the file will be PUT with.'],
                'size' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The file size in bytes. At most the attachments module limit.'],
                'record_type' => ['type' => 'string', 'description' => 'Table of the record the file will be linked to. Goes with record_id.'],
                'record_id' => ['type' => 'string', 'description' => 'Id of the record the file will be linked to. Goes with record_type.'],
                'collection_name' => ['type' => 'string', 'description' => 'Collection of the link (default "default").'],
                'folder_id' => ['type' => 'string', 'description' => 'Folder to store the attachment in.'],
                'visibility' => ['type' => 'string', 'enum' => AttachmentToolSupport::VISIBILITIES, 'description' => 'Default private. Complete the upload with the same token: it carries this choice.'],
            ],
            'required' => ['file_name', 'content_type', 'size'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'upload_url' => ['type' => 'string'],
                'method' => ['type' => 'string'],
                'headers' => ['type' => 'object', 'additionalProperties' => true],
                'key' => ['type' => 'string'],
                'upload_token' => ['type' => 'string'],
                'expires_at' => ['type' => 'integer', 'description' => 'Unix time. Send it back to attachment_complete_upload.'],
            ],
            'required' => ['upload_url', 'method', 'headers', 'key', 'upload_token', 'expires_at'],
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
     * @throws ToolError
     */
    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write');
        AttachmentToolSupport::rejectUnknown($arguments, self::ARGUMENTS);

        if (!AttachmentToolSupport::directUploadEnabled()) {
            throw new RuntimeException(self::DISABLED);
        }

        $fileName = AttachmentToolSupport::fileName($arguments['file_name'] ?? null);
        $contentType = $this->contentType($arguments['content_type'] ?? null);
        $size = $this->size($arguments['size'] ?? null);
        $recordType = AttachmentToolSupport::optionalString($arguments, 'record_type', 255);
        $recordId = AttachmentToolSupport::optionalString($arguments, 'record_id', 255);
        AttachmentToolSupport::optionalString($arguments, 'collection_name', 255);
        $folderId = AttachmentToolSupport::optionalString($arguments, 'folder_id', 255);
        $visibility = AttachmentToolSupport::visibility($arguments);

        if (null !== $recordType && null === $recordId) {
            throw new ToolError('Argument "record_id" is required with "record_type".', -32602);
        }

        if (null === $recordType && null !== $recordId) {
            throw new ToolError('Argument "record_type" is required with "record_id".', -32602);
        }

        AttachmentToolSupport::authorize('create');
        $tenantId = AttachmentToolSupport::tenantId();

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $storage = app(AttachmentStorageService::class);
        if ($storage->isBlockedUpload($extension, strtolower($contentType))) {
            throw new RuntimeException(AttachmentCompleteUploadTool::NOT_ALLOWED);
        }

        if ($size > $this->limit()) {
            throw new ToolError(sprintf('Argument "size" is larger than the limit of %d bytes.', $this->limit()), -32602);
        }

        AttachmentToolSupport::checkTargets($folderId, $recordType, $recordId, $tenantId);

        $diskName = $storage->resolveDiskFromVisibility($visibility);
        $path = $storage->generateStoragePath($visibility, 1 === preg_match('/^[A-Za-z0-9]{1,16}$/', $extension) ? $extension : null);
        $expiresAt = Carbon::now()->addSeconds(max(1, (int) config('attachments.direct_upload.presign_ttl_seconds', 1800)));
        $expires = $expiresAt->getTimestamp();
        $presign = app(AttachmentPresignService::class);

        $presigned = null;
        $supported = false;
        try {
            // A disk that cannot be resolved throws a message that names it: check through the guard first.
            if (AttachmentToolSupport::disk($diskName) instanceof Filesystem) {
                $supported = $presign->supportsPresignedUploads($diskName);
                $presigned = $supported ? $presign->presignedUploadUrl($diskName, $path, $contentType, $expiresAt) : null;
            }
        } catch (Throwable $throwable) {
            // Class only: the message can hold a bucket, a path or a signed URL.
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);
        }

        // Thrown outside the catch and not chained to it.
        if ($supported && !is_array($presigned)) {
            throw new RuntimeException(self::FAILED);
        }

        if (!$supported) {
            throw new RuntimeException(self::UNAVAILABLE);
        }

        $token = $presign->issueUploadToken($path, $diskName, (string) $tenantId, AttachmentToolSupport::uploadContext($visibility), $expires);

        return [
            'upload_url' => (string) $presigned['url'],
            'method' => 'PUT',
            'headers' => (object) ($presigned['headers'] ?? []),
            'key' => $path,
            'upload_token' => $token,
            'expires_at' => $expires,
        ];
    }

    /**
     * @throws ToolError
     */
    private function contentType(mixed $value): string
    {
        if (!is_string($value) || '' === trim($value) || mb_strlen($value) > 255) {
            throw new ToolError('Argument "content_type" must be a string of 1 to 255 characters.', -32602);
        }

        return $value;
    }

    /**
     * @throws ToolError
     */
    private function size(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new ToolError('Argument "size" must be an integer of at least 1.', -32602);
        }

        return $value;
    }

    private function limit(): int
    {
        // attachments.max_upload_size is in kilobytes, as the HTTP completion enforces it.
        return max(1, (int) config('attachments.max_upload_size', 10240)) * 1024;
    }
}
