<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sopheak\Core\Utilities\JsonColumnPayload;
use stdClass;

class JsonColumnPayloadDecodeTest extends TestCase
{
    public function test_an_empty_object_stays_an_object_and_an_empty_list_stays_a_list(): void
    {
        $decoded = JsonColumnPayload::decodeKeepingEmptyObjects('{"settings":{},"tags":[]}');

        $this->assertInstanceOf(stdClass::class, $decoded['settings']);
        $this->assertSame([], $decoded['tags']);
        $this->assertSame('{"settings":{},"tags":[]}', json_encode($decoded));
    }

    public function test_everything_else_is_plain_arrays_like_an_assoc_decode(): void
    {
        $json = '{"a":1,"b":{"c":[1,2,{"d":null}],"e":{"f":true}},"7":"seven"}';

        $this->assertSame(json_decode($json, true), JsonColumnPayload::decodeKeepingEmptyObjects($json));
    }

    public function test_an_empty_object_deep_inside_is_kept(): void
    {
        $decoded = JsonColumnPayload::decodeKeepingEmptyObjects('{"a":[{"b":{}}]}');

        $this->assertInstanceOf(stdClass::class, $decoded['a'][0]['b']);
        $this->assertSame('{"a":[{"b":{}}]}', json_encode($decoded));
    }

    public function test_scalars_and_null_decode_as_themselves(): void
    {
        $this->assertSame(5, JsonColumnPayload::decodeKeepingEmptyObjects('5'));
        $this->assertSame('x', JsonColumnPayload::decodeKeepingEmptyObjects('"x"'));
        $this->assertTrue(JsonColumnPayload::decodeKeepingEmptyObjects('true'));
        $this->assertNull(JsonColumnPayload::decodeKeepingEmptyObjects('null'));
    }

    public function test_invalid_json_is_null_like_json_decode(): void
    {
        $this->assertNull(JsonColumnPayload::decodeKeepingEmptyObjects('{"a":'));
        $this->assertNull(JsonColumnPayload::decodeKeepingEmptyObjects(''));
    }
}
