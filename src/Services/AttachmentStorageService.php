<?php

declare(strict_types=1);

namespace Sopheak\Core\Services;

use Illuminate\Support\Str;

class AttachmentStorageService
{
    public function resolveDiskFromVisibility(string $visibility): string
    {
        return in_array($visibility, ['public', 'temp_public'], true)
            ? (string) config('attachments.disk_public', 'public')
            : (string) config('attachments.disk_private', 'local');
    }

    public function storagePrefix(): string
    {
        $prefix = trim((string) config('attachments.direct_upload.storage_prefix', 'attachments'));

        return '' === $prefix ? 'attachments' : trim($prefix, '/');
    }

    public function generateStoragePath(string $visibility, ?string $extension = null): string
    {
        $filename = Str::uuid()->toString();
        if (is_string($extension) && '' !== trim($extension)) {
            $filename .= '.' . ltrim($extension, '.');
        }

        $baseDir = in_array($visibility, ['public', 'temp_public'], true)
            ? $this->storagePrefix() . '/public'
            : $this->storagePrefix() . '/private';

        return $baseDir . '/' . date('Y/m/d') . '/' . $filename;
    }

    /**
     * Whether a storage key follows the canonical attachment key layout:
     * {prefix}/{public|private}/YYYY/MM/DD/{uuid}.{ext}. Direct-upload
     * endpoints only accept keys in this shape.
     */
    public function isValidStoragePath(string $path): bool
    {
        $prefix = preg_quote($this->storagePrefix(), '#');

        return 1 === preg_match(
            '#^' . $prefix . '/(public|private)/\d{4}/\d{2}/\d{2}/[0-9a-f\-]{36}(\.[A-Za-z0-9]{1,16})?$#',
            $path
        );
    }

    /**
     * Whether an upload of this extension or sniffed type is refused: the
     * configured block list (and allow list), then the executable and script
     * types (the declared or sniffed type is compared without parameters,
     * trimmed and case-insensitively). The one rule the HTTP upload and the MCP upload both apply.
     */
    public function isBlockedUpload(string $extension, string $mimeType): bool
    {
        $defaultBlockedExtensions = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'sh', 'bash', 'exe',
            'bat', 'cmd', 'cgi', 'pl', 'py', 'jsp', 'asp', 'aspx', 'pht', 'phps',
        ];
        $blockedExtensions = (array) config('attachments.blocked_extensions', $defaultBlockedExtensions);
        $allowedExtensions = config('attachments.allowed_extensions');

        if (in_array($extension, $blockedExtensions, true)) {
            return true;
        }

        if (is_array($allowedExtensions) && !empty($allowedExtensions) && !in_array($extension, $allowedExtensions, true)) {
            return true;
        }

        $blockedMimes = [
            'application/x-php',
            'text/x-php',
            'application/x-httpd-php',
            'application/x-httpd-php-source',
            'application/x-sh',
            'text/x-shellscript',
            'application/x-executable',
            'application/x-msdownload',
            'application/x-bat',
            'application/x-csh',
        ];

        return in_array($this->normaliseContentType($mimeType), $blockedMimes, true);
    }

    /**
     * The media type alone: cut at the first `;` (parameters such as `; charset=utf-8` go), ASCII
     * whitespace trimmed, lowercased. The block list comparison stays exact on the result.
     */
    private function normaliseContentType(string $type): string
    {
        $semicolon = strpos($type, ';');
        if (false !== $semicolon) {
            $type = substr($type, 0, $semicolon);
        }

        return strtolower(trim($type, " \t\r\n"));
    }
}
