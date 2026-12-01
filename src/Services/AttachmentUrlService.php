<?php

declare(strict_types=1);

namespace Sopheak\Core\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AttachmentUrlService
{
    /**
     * @param array<string, mixed> $attachment
     * @return array<string, mixed>
     */
    public function appendUrls(array $attachment): array
    {
        $baseApiUrl = $this->baseApiUrl((string) ($attachment['id'] ?? ''));

        $attachment['download_url'] = $baseApiUrl . '/download';
        $attachment['url'] = $this->resolveUrl($attachment, $baseApiUrl);

        if ((bool) config('attachments.preview_url_enabled', false)
            && 'public' !== (string) ($attachment['visibility'] ?? 'private')
            && ('temp_public' !== (string) ($attachment['visibility'] ?? 'private')
                || (bool) config('attachments.protect_temp_public_via_download', false))) {
            $attachment['preview_url'] = app(AttachmentPreviewUrlService::class)->signedUrl($attachment);
        }

        return $attachment;
    }

    /**
     * @param array<string, mixed> $attachment
     */
    private function resolveUrl(array $attachment, string $baseApiUrl): string
    {
        $visibility = (string) ($attachment['visibility'] ?? 'private');
        if (!$this->canUseDirectUrl($visibility)) {
            return $baseApiUrl . '/view';
        }

        $strategy = (string) config('attachments.url_strategy', 'auto');
        if ('api' === $strategy) {
            return $baseApiUrl . '/view';
        }

        // A client `select` can leave `path` and `disk` out of the row. Guessing them would build a made-up
        // storage URL (or throw for a disk that serves files through a route), so use the view URL, which
        // needs only the id.
        $diskName = (string) ($attachment['disk'] ?? '');
        $path = $this->normalizePath((string) ($attachment['path'] ?? ''));
        if ('' === $diskName || '' === $path) {
            return $baseApiUrl . '/view';
        }

        try {
            /** @var FilesystemAdapter $disk */
            $disk = Storage::disk($diskName);

            if ('temporary' === $strategy) {
                return $this->temporaryUrl($disk, $path) ?? $baseApiUrl . '/view';
            }

            if ('direct' === $strategy || 'auto' === $strategy) {
                return $this->directUrl($disk, $diskName, $path);
            }
        } catch (Throwable $throwable) {
            // One row whose disk cannot build a direct URL must not fail the whole read.
            Log::warning('Attachment direct URL failed; using the view URL.', [
                'attachment_id' => $attachment['id'] ?? null,
                'disk' => $diskName,
                'strategy' => $strategy,
                'error' => $throwable->getMessage(),
            ]);
        }

        return $baseApiUrl . '/view';
    }

    private function baseApiUrl(string $id): string
    {
        $attachmentPrefix = (string) config('attachments.route_prefix', 'attachments');

        $rpcPrefix = RecordConfigService::rpcPrefix();

        // '{id}' functions only route as '{table}/{rpc_prefix}/{id}/…'; the bare
        // '{table}/{id}/…' form resolves only when the rpc prefix is empty.
        return url(RecordConfigService::apiPrefix() . '/' . $attachmentPrefix
            . ('' === $rpcPrefix ? '' : '/' . $rpcPrefix) . '/' . $id);
    }

    private function canUseDirectUrl(string $visibility): bool
    {
        if ('public' === $visibility) {
            return true;
        }

        if ('temp_public' === $visibility) {
            return !(bool) config('attachments.protect_temp_public_via_download', false);
        }

        return false;
    }

    private function normalizePath(string $path): string
    {
        if (Str::startsWith($path, '/')) {
            return ltrim($path, '/');
        }

        return $path;
    }

    private function directUrl(FilesystemAdapter $disk, string $diskName, string $path): string
    {
        if (in_array($diskName, ['local', 'public'], true)) {
            return asset('storage/' . $path);
        }

        return $disk->url($path);
    }

    private function temporaryUrl(FilesystemAdapter $disk, string $path): ?string
    {
        if (!method_exists($disk, 'temporaryUrl')) {
            return null;
        }

        $minutes = max(1, (int) config('attachments.temporary_url_ttl_minutes', 5));

        return $disk->temporaryUrl($path, Carbon::now()->addMinutes($minutes));
    }
}
