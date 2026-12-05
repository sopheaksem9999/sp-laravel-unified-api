<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Sopheak\Core\Http\Controllers\AttachmentUploadController;
use Sopheak\Core\Tests\TestCase;

class AttachmentUploadSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $attachments = require __DIR__ . '/../../config/sp-attachments.php';
        config(['attachments.tables' => $attachments['tables'], 'attachments.enabled' => true]);

        // The upload functions now need create:attachment (and delete:attachment for replace_old) themselves.
        config(['record.authorization' => fn (mixed $user, string $permission): bool => in_array($permission, ['create:attachment', 'delete:attachment'], true)]);
        auth('api')->setUser(new GenericUser(['id' => 7]));
    }

    /** @test */
    public function it_rejects_dangerous_file_extensions(): void
    {
        Storage::fake('local');
        $dangerousFile = UploadedFile::fake()->create('exploit.php', 10, 'application/x-php');

        $request = Request::create(
            uri: '/attachments/upload',
            method: 'POST',
            parameters: [
                'visibility' => 'private',
            ],
            files: [
                'file' => $dangerousFile,
            ]
        );

        $response = (new AttachmentUploadController())->upload($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('File type not allowed', (string) data_get($response->getData(true), 'message'));
    }

    /** @test */
    public function it_rejects_executable_shell_extensions(): void
    {
        Storage::fake('local');
        $shFile = UploadedFile::fake()->create('script.sh', 10, 'text/x-shellscript');

        $request = Request::create(
            uri: '/attachments/upload',
            method: 'POST',
            parameters: [
                'visibility' => 'private',
            ],
            files: [
                'file' => $shFile,
            ]
        );

        $response = (new AttachmentUploadController())->upload($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('File type not allowed', (string) data_get($response->getData(true), 'message'));
    }
}
