<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Feature;

use Illuminate\Http\JsonResponse;
use Sopheak\Core\Constants\HttpErrorCodeConstant;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Tests\TestCase;

class ResponseEnvelopeHelpersTest extends TestCase
{
    public function test_unauthorized_forbidden_not_found_return_the_envelope(): void
    {
        $cases = [
            [RecordApiResponseService::unauthorized('no access'), 401, HttpErrorCodeConstant::INVALID_ACCESS, 'no access'],
            [RecordApiResponseService::forbidden('not yours'), 403, HttpErrorCodeConstant::PERMISSION_DENIED, 'not yours'],
            [RecordApiResponseService::notFound('gone'), 404, HttpErrorCodeConstant::RESOURCE_NOT_FOUND, 'gone'],
        ];

        foreach ($cases as [$response, $status, $errorCode, $message]) {
            $body = $this->body($response);

            $this->assertSame($status, $response->getStatusCode());
            $this->assertFalse($body['success']);
            $this->assertSame($errorCode, $body['error_code']);
            $this->assertSame($message, $body['message']);
            $this->assertArrayHasKey('request_id', $body['meta']);
        }
    }

    public function test_helpers_work_without_a_request_id(): void
    {
        $body = $this->body(RecordApiResponseService::notFound());

        $this->assertNull($body['meta']['request_id']);
        $this->assertSame('Resource not found', $body['message']);
    }

    public function test_success_message_is_returned_when_given(): void
    {
        $body = $this->body(RecordApiResponseService::success(['a' => 1], message: 'Saved'));

        $this->assertTrue($body['success']);
        $this->assertSame('Saved', $body['message']);
        $this->assertSame(['a' => 1], $body['data']);
    }

    public function test_success_without_message_has_no_message_key(): void
    {
        $body = $this->body(RecordApiResponseService::success(['a' => 1]));

        $this->assertArrayNotHasKey('message', $body);
    }

    public function test_empty_string_message_is_kept(): void
    {
        $body = $this->body(RecordApiResponseService::success(['a' => 1], message: ''));

        $this->assertArrayHasKey('message', $body);
        $this->assertSame('', $body['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(JsonResponse $response): array
    {
        return $response->getData(true);
    }
}
