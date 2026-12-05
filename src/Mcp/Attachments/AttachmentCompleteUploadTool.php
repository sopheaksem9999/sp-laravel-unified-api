<?php

declare(strict_types=1);

namespace Sopheak\Core\Mcp\Attachments;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Sopheak\Core\Mcp\Contracts\McpTool;
use Sopheak\Core\Mcp\ToolError;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Services\AttachmentStorageService;
use Sopheak\Core\Services\RecordService;
use Throwable;

/**
 * `attachment_complete_upload`: the second half of a direct upload.
 *
 * Counterpart of AttachmentUploadController::completeUpload(), stricter: the HTTP action trusts the object where
 * the client PUT it and reads its type from the storage metadata. Here the server first moves the object to a fresh
 * key the client has never seen (the client keeps a presigned URL to the old one and could rewrite the file after
 * the checks), sniffs the copy, deletes the original and only then stores the row. The token is the HTTP one: it
 * binds the key, the disk, the tenant, the caller and the expiry, and a key the tool did not issue has no token.
 * A token works once: an atomic marker in the cache (living as long as the token) refuses a second or parallel completion; it is released only when the upload is not there yet or could not be copied.
 */
final class AttachmentCompleteUploadTool implements McpTool
{
    public const string NOT_ALLOWED = 'File type not allowed for upload';

    public const string FAILED = 'Upload failed.';

    private const string BAD_TOKEN = 'Invalid or expired upload token';

    private const string NOT_FOUND = 'File not found';

    private const int SNIFF_BYTES = 524288;

    private const array ARGUMENTS = ['key', 'upload_token', 'expires_at', 'title', 'record_type', 'record_id', 'collection_name', 'folder_id'];

    public function name(): string
    {
        return 'attachment_complete_upload';
    }

    public function description(): string
    {
        return 'Finish a direct upload after the file was PUT to the URL from attachment_create_upload_url: send back the key, upload_token and expires_at. The server checks the file again (blocked types are refused and the stored type is detected from the content) and returns the attachment metadata, never a storage location. The token works once.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'key' => ['type' => 'string', 'description' => 'The key returned by attachment_create_upload_url.'],
                'upload_token' => ['type' => 'string', 'description' => 'The token returned by attachment_create_upload_url.'],
                'expires_at' => ['type' => 'integer', 'description' => 'The expires_at returned by attachment_create_upload_url.'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'record_type' => ['type' => 'string', 'description' => 'Table of the record to link the file to. Goes with record_id.'],
                'record_id' => ['type' => 'string', 'description' => 'Id of the record to link the file to. Goes with record_type.'],
                'collection_name' => ['type' => 'string', 'description' => 'Collection of the link (default "default").'],
                'folder_id' => ['type' => 'string', 'description' => 'Folder to store the attachment in.'],
            ],
            'required' => ['key', 'upload_token', 'expires_at'],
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
     * @throws ToolError
     */
    public function handle(array $arguments): array
    {
        AttachmentToolSupport::requireScope('write');
        AttachmentToolSupport::rejectUnknown($arguments, self::ARGUMENTS);

        if (!AttachmentToolSupport::directUploadEnabled()) {
            throw new RuntimeException(AttachmentCreateUploadUrlTool::DISABLED);
        }

        $key = $this->required($arguments['key'] ?? null, 'key');
        $token = $this->required($arguments['upload_token'] ?? null, 'upload_token');
        $expires = $arguments['expires_at'] ?? null;
        if (!is_int($expires)) {
            throw new ToolError('Argument "expires_at" must be an integer.', -32602);
        }

        $title = AttachmentToolSupport::optionalString($arguments, 'title', 255);
        $recordType = AttachmentToolSupport::optionalString($arguments, 'record_type', 255);
        $recordId = AttachmentToolSupport::optionalString($arguments, 'record_id', 255);
        $collection = AttachmentToolSupport::optionalString($arguments, 'collection_name', 255);
        $folderId = AttachmentToolSupport::optionalString($arguments, 'folder_id', 255);

        if (null !== $recordType && null === $recordId) {
            throw new ToolError('Argument "record_id" is required with "record_type".', -32602);
        }

        if (null === $recordType && null !== $recordId) {
            throw new ToolError('Argument "record_type" is required with "record_id".', -32602);
        }

        AttachmentToolSupport::authorize('create');
        $tenantId = AttachmentToolSupport::tenantId();

        $storage = app(AttachmentStorageService::class);
        if (!$storage->isValidStoragePath($key)) {
            throw new RuntimeException('Invalid upload key');
        }

        // The token before the database: a caller without one cannot probe folders or records.
        $visibility = $this->verifiedVisibility($key, $token, $expires, $tenantId);
        if (null === $visibility) {
            throw new RuntimeException(self::BAD_TOKEN);
        }

        AttachmentToolSupport::checkTargets($folderId, $recordType, $recordId, $tenantId);

        $diskName = $storage->resolveDiskFromVisibility($visibility);
        $disk = AttachmentToolSupport::disk($diskName);
        if (!$disk instanceof Filesystem) {
            throw new RuntimeException(self::FAILED);
        }

        $limit = max(1, (int) config('attachments.max_upload_size', 10240)) * 1024;
        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));

        // Single use: the presigned PUT stays valid until the expiry, so the token alone cannot tell a second
        // completion from the first. The marker lives no longer than the token.
        $marker = 'mcp-attachment-complete:' . hash('sha256', $token);
        if (!Cache::add($marker, true, max(1, $expires - Carbon::now()->getTimestamp()))) {
            throw new RuntimeException(self::NOT_FOUND);
        }

        if (!$this->attempt(static fn (): bool => $disk->exists($key))) {
            // Not uploaded yet: the client can PUT and retry with the same token.
            Cache::forget($marker);

            throw new RuntimeException(self::NOT_FOUND);
        }

        // From here on the client's original is spent, whatever the outcome.
        $size = $this->attempt(static fn (): int => (int) $disk->size($key));
        if (!is_int($size) || $size < 1) {
            AttachmentToolSupport::discard($diskName, $key);

            throw new RuntimeException(self::NOT_FOUND);
        }

        if ($size > $limit) {
            AttachmentToolSupport::discard($diskName, $key);

            throw new RuntimeException('File exceeds the maximum allowed size');
        }

        if ($storage->isBlockedUpload($extension, '')) {
            AttachmentToolSupport::discard($diskName, $key);

            throw new RuntimeException(self::NOT_ALLOWED);
        }

        $path = $storage->generateStoragePath($visibility, 1 === preg_match('/^[A-Za-z0-9]{1,16}$/', $extension) ? $extension : null);
        if (true !== $this->attempt(static fn (): bool => $disk->copy($key, $path))) {
            // The original is still there: the retry is safe.
            Cache::forget($marker);
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }

        // The client can no longer change what is checked below: it holds no URL to the copy.
        AttachmentToolSupport::discard($diskName, $key);

        $copied = $this->attempt(static fn (): int => (int) $disk->size($path));
        $head = $this->head($disk, $path);
        if (!is_int($copied) || $copied < 1 || !is_string($head)) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }

        if ($copied > $limit) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException('File exceeds the maximum allowed size');
        }

        $mime = AttachmentToolSupport::sniff($head);
        if ($storage->isBlockedUpload($extension, $mime)) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::NOT_ALLOWED);
        }

        $payload = [
            'folder_id' => $folderId,
            'title' => $title,
            'caption' => null,
            'disk' => $diskName,
            'path' => $path,
            'filename' => basename($path),
            'mime_type' => $mime,
            'size' => $copied,
            'visibility' => $visibility,
            'temp_timeout' => in_array($visibility, ['temp_private', 'temp_public'], true)
                ? Carbon::now()->addMinutes(max(1, (int) config('attachments.temp_lifetime', 1440)))->toDateTimeString()
                : null,
        ];

        $linked = null !== $recordType;
        $row = null;
        try {
            $row = DB::transaction(function () use ($payload, $tenantId, $linked, $recordType, $recordId, $collection): array {
                $result = RecordService::executeCreate(AttachmentToolSupport::TABLE, $payload, [], $tenantId);
                $created = AttachmentToolSupport::normalise($result['data'] ?? []);
                if ('' === (string) ($created['id'] ?? '')) {
                    throw new RuntimeException('No attachment row was created.');
                }

                if ($linked) {
                    $name = $collection ?? 'default';
                    $link = ['attachment_id' => (string) $created['id'], 'record_id' => $recordId, 'record_type' => $recordType, 'collection_name' => $name];
                    RecordService::executeCreate(AttachmentToolSupport::LINK_TABLE, $link, [], $tenantId);
                    $created += ['record_type' => $recordType, 'record_id' => $recordId, 'collection_name' => $name];
                }

                return $created;
            });
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);
        }

        // Thrown outside the catch and not chained to it.
        if (!is_array($row)) {
            AttachmentToolSupport::discard($diskName, $path);

            throw new RuntimeException(self::FAILED);
        }

        AttachmentToolSupport::afterCreate($row, $tenantId);

        return AttachmentToolSupport::meta($row, true);
    }

    /**
     * The visibility the token was issued for, or null. The caller and the visibility are in the token's context,
     * so each visibility is tried; the disk, the tenant, the key and the expiry are checked by the HTTP rule.
     */
    private function verifiedVisibility(string $key, string $token, int $expires, mixed $tenantId): ?string
    {
        $presign = app(AttachmentPresignService::class);
        $storage = app(AttachmentStorageService::class);

        foreach (AttachmentToolSupport::VISIBILITIES as $visibility) {
            if ($presign->verifyUploadToken($key, $storage->resolveDiskFromVisibility($visibility), (string) $tenantId, AttachmentToolSupport::uploadContext($visibility), $expires, $token)) {
                return $visibility;
            }
        }

        return null;
    }

    /**
     * The first bytes of the stored copy; the stream is always closed.
     */
    private function head(Filesystem $disk, string $path): ?string
    {
        $stream = null;
        try {
            $stream = $disk->readStream($path);
            if (!is_resource($stream)) {
                return null;
            }

            $bytes = fread($stream, self::SNIFF_BYTES);

            return is_string($bytes) ? $bytes : null;
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);

            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * A storage call whose failure is logged by class and answered as null: its message can name a path.
     *
     * @template T
     * @param callable(): T $call
     * @return T|null
     */
    private function attempt(callable $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $throwable) {
            Log::warning('MCP attachment upload failed.', ['exception' => $throwable::class]);

            return null;
        }
    }

    /**
     * @throws ToolError
     */
    private function required(mixed $value, string $name): string
    {
        if (!is_string($value) || '' === $value || mb_strlen($value) > 1024) {
            throw new ToolError(sprintf('Argument "%s" must be a non-empty string.', $name), -32602);
        }

        return $value;
    }
}
