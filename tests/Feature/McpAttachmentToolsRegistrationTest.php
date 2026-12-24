<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use InvalidArgumentException;
use Sopheak\Core\Mcp\Attachments\AttachmentMcpSettings;
use Sopheak\Core\Mcp\McpExtensions;
use Sopheak\Core\Services\McpServerService;
use Sopheak\Core\Tests\TestCase;

class McpAttachmentToolsRegistrationTest extends TestCase
{
    public function test_defaults(): void
    {
        $settings = AttachmentMcpSettings::fromConfig();

        $this->assertFalse($settings->enabled());
        $this->assertSame(262144, $settings->maxInlineReadBytes());
        $this->assertSame(1048576, $settings->maxInlineUploadBytes());
        $this->assertSame('attachment:read', $settings->readScope());
        $this->assertSame('attachment:write', $settings->writeScope());
    }

    public function test_tools_absent_when_flag_off(): void
    {
        config(['record.mcp.attachments.enabled' => false]);

        $this->assertSame([], AttachmentMcpSettings::registeredToolClasses());
        $this->assertSame([], McpExtensions::tools());
    }

    public function test_flag_off_validates_nothing(): void
    {
        config([
            'record.mcp.attachments.enabled' => false,
            'record.mcp.attachments.max_inline_read_bytes' => 1,
            'attachments.enabled' => false,
        ]);

        $this->assertFalse(AttachmentMcpSettings::fromConfig()->enabled());
        $this->assertSame([], McpExtensions::tools());
    }

    public function test_enabled_lists_registered_attachment_tools(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => true]);

        $registered = AttachmentMcpSettings::registeredToolClasses();
        $listed = array_map(static fn (object $tool): string => $tool::class, array_values(McpExtensions::tools()));

        $this->assertSame($registered, $listed);
    }

    /**
     * @return list<string>
     */
    private function listedNames(): array
    {
        $tools = (new McpServerService())->handleRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];

        return array_values(array_filter(array_column($tools, 'name'), static fn (string $name): bool => str_starts_with($name, 'attachment_')));
    }

    public function test_all_tools_listed_when_enabled(): void
    {
        config(['record.mcp.enabled' => true, 'record.mcp.read_only' => false, 'record.mcp.attachments.enabled' => true, 'attachments.enabled' => true]);

        $names = $this->listedNames();
        sort($names);

        $expected = ['attachment_list', 'attachment_get', 'attachment_read', 'attachment_upload', 'attachment_create_upload_url', 'attachment_complete_upload', 'attachment_folder_list', 'attachment_folder_create', 'attachment_move', 'attachment_delete'];
        sort($expected);
        $this->assertSame($expected, $names);
    }

    public function test_read_only_mode_hides_exactly_the_write_tools(): void
    {
        config(['record.mcp.enabled' => true, 'record.mcp.read_only' => true, 'record.mcp.attachments.enabled' => true, 'attachments.enabled' => true]);

        $names = $this->listedNames();
        sort($names);

        $this->assertSame(['attachment_folder_list', 'attachment_get', 'attachment_list', 'attachment_read'], $names);
    }

    public function test_first_call_fails_when_cap_below_1024(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => true, 'record.mcp.attachments.max_inline_read_bytes' => 1023]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_inline_read_bytes');
        McpExtensions::tools();
    }

    public function test_first_call_fails_when_upload_cap_below_1024(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => true, 'record.mcp.attachments.max_inline_upload_bytes' => 10]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_inline_upload_bytes');
        AttachmentMcpSettings::fromConfig();
    }

    public function test_first_call_fails_when_enabled_without_attachments_module(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => false]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('attachments module');
        McpExtensions::tools();
    }

    public function test_first_call_fails_when_cap_exceeds_max_upload(): void
    {
        config([
            'record.mcp.attachments.enabled' => true,
            'attachments.enabled' => true,
            'attachments.max_upload_size' => 2, // KB => 2048 bytes
            'record.mcp.attachments.max_inline_upload_bytes' => 4096,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_upload_size');
        McpExtensions::tools();
    }

    public function test_caps_equal_to_max_upload_are_accepted(): void
    {
        config([
            'record.mcp.attachments.enabled' => true,
            'attachments.enabled' => true,
            'attachments.max_upload_size' => 2,
            'record.mcp.attachments.max_inline_read_bytes' => 2048,
            'record.mcp.attachments.max_inline_upload_bytes' => 2048,
        ]);

        $this->assertSame(2048, AttachmentMcpSettings::fromConfig()->maxInlineUploadBytes());
    }

    public function test_cap_of_exactly_1024_is_accepted(): void
    {
        config([
            'record.mcp.attachments.enabled' => true,
            'attachments.enabled' => true,
            'record.mcp.attachments.max_inline_read_bytes' => 1024,
            'record.mcp.attachments.max_inline_upload_bytes' => 1024,
        ]);

        $settings = AttachmentMcpSettings::fromConfig();
        $this->assertSame(1024, $settings->maxInlineReadBytes());
        $this->assertSame(1024, $settings->maxInlineUploadBytes());
    }

    public function test_first_call_fails_when_read_cap_is_one_byte_over_max_upload(): void
    {
        config([
            'record.mcp.attachments.enabled' => true,
            'attachments.enabled' => true,
            'attachments.max_upload_size' => 2,
            'record.mcp.attachments.max_inline_read_bytes' => 2049,
            'record.mcp.attachments.max_inline_upload_bytes' => 2048,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_inline_read_bytes');
        AttachmentMcpSettings::fromConfig();
    }

    public function test_first_call_fails_when_upload_cap_is_one_byte_over_max_upload(): void
    {
        config([
            'record.mcp.attachments.enabled' => true,
            'attachments.enabled' => true,
            'attachments.max_upload_size' => 2,
            'record.mcp.attachments.max_inline_read_bytes' => 2048,
            'record.mcp.attachments.max_inline_upload_bytes' => 2049,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_inline_upload_bytes');
        AttachmentMcpSettings::fromConfig();
    }

    public function test_first_call_fails_when_read_scope_is_empty(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => true, 'record.mcp.attachments.scopes.read' => '']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('scopes');
        AttachmentMcpSettings::fromConfig();
    }

    public function test_first_call_fails_when_write_scope_is_empty(): void
    {
        config(['record.mcp.attachments.enabled' => true, 'attachments.enabled' => true, 'record.mcp.attachments.scopes.write' => '']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('scopes');
        AttachmentMcpSettings::fromConfig();
    }
}
