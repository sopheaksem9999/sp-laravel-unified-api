<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use Illuminate\Support\Facades\Storage;
use Sopheak\Core\Services\AttachmentPresignService;
use Sopheak\Core\Tests\TestCase;

class AttachmentPresignServiceTest extends TestCase
{
    /**
     * A local disk never presigns uploads, whatever the framework reports for it. Laravel registers temporary
     * upload URLs for a local disk with `serve` on, and Orchestra Testbench 10 turns `serve` on while Testbench 11
     * does not, so comparing with the disk's own flag only held on some versions.
     */
    public function test_a_local_disk_never_supports_presigned_uploads(): void
    {
        foreach ([true, false] as $serve) {
            config(['filesystems.disks.local.serve' => $serve]);
            Storage::forgetDisk('local');

            $this->assertFalse(app(AttachmentPresignService::class)->supportsPresignedUploads('local'), 'serve=' . var_export($serve, true));
        }
    }
}
