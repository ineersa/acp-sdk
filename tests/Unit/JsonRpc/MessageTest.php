<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Ineersa\AcpSdk\JsonRpc\ErrorResponse;
use Ineersa\AcpSdk\JsonRpc\Message;
use Ineersa\AcpSdk\JsonRpc\Notification;
use Ineersa\AcpSdk\JsonRpc\Request;
use Ineersa\AcpSdk\JsonRpc\Response;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    public function testReadsARequest(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => 'a1', 'method' => 'session/prompt', 'params' => ['sessionId' => 's']]);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertSame('a1', $message->id);
        $this->assertSame('session/prompt', $message->method);
        $this->assertSame(['sessionId' => 's'], $message->params);
    }

    public function testReadsARequestWithoutParams(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'initialize']);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertSame(7, $message->id);
        $this->assertNull($message->params);
    }

    public function testReadsANotification(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'method' => 'session/update', 'params' => ['x' => 1]]);

        $this->assertInstanceOf(Notification::class, $message);
        $this->assertSame('session/update', $message->method);
        $this->assertSame(['x' => 1], $message->params);
    }

    public function testReadsARequestWithANullIdAsARequest(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => null, 'method' => 'session/update']);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertNull($message->id);
    }

    public function testReadsAnIntegralNumberAsAnIntegerId(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => 7.0, 'method' => 'initialize']);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertSame(7, $message->id);
    }

    public function testReadAResponse(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => 3, 'result' => ['ok' => true]]);

        $this->assertInstanceOf(Response::class, $message);
        $this->assertSame(3, $message->id);
        $this->assertSame(['ok' => true], $message->result);
    }

    public function testReadsAnErrorResponse(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => 3, 'error' => ['code' => -32002, 'message' => 'Session not found', 'data' => ['sessionId' => 's']]]);

        $this->assertInstanceOf(ErrorResponse::class, $message);
        $this->assertSame(3, $message->id);
        $this->assertSame(ErrorCode::ResourceNotFound, $message->error->code);
        $this->assertSame('Session not found', $message->error->message);
        $this->assertSame(['sessionId' => 's'], $message->error->data);
    }

    public function testReadsAnErrorResponseWithAnUnknownCode(): void
    {
        $message = Message::fromArray(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32099, 'message' => 'Something new']]);

        $this->assertInstanceOf(ErrorResponse::class, $message);
        $this->assertNull($message->id);
        $this->assertSame(-32099, $message->error->code);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidMessages')]
    public function testRejectsInvalidMessages(array $data): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Message::fromArray($data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidMessages(): iterable
    {
        yield 'empty object' => [[]];

        yield 'missing version' => [['id' => 1, 'method' => 'initialize']];

        yield 'other version' => [['jsonrpc' => '1.0', 'id' => 1, 'method' => 'initialize']];

        yield 'no method, result or error' => [['jsonrpc' => '2.0', 'id' => 1]];

        yield 'fractional id' => [['jsonrpc' => '2.0', 'id' => 1.5, 'method' => 'initialize']];

        yield 'array id' => [['jsonrpc' => '2.0', 'id' => [1], 'method' => 'initialize']];

        yield 'method is not a string' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 7]];

        yield 'params is not an object' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => 'no']];

        yield 'result and error' => [['jsonrpc' => '2.0', 'id' => 1, 'result' => 1, 'error' => ['code' => -32603, 'message' => 'Internal error']]];

        yield 'error is not an object' => [['jsonrpc' => '2.0', 'id' => 1, 'error' => 'no']];

        yield 'error without message' => [['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603]]];

        yield 'error with a non-integer code' => [['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => 'x', 'message' => 'Internal error']]];

        yield 'response without id' => [['jsonrpc' => '2.0', 'result' => 1]];
    }

    public function testEmptyParamsAndResultsAreEncodedAsObjects(): void
    {
        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}',
            self::encode(new Request(1, 'initialize')),
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}',
            self::encode(new Request(1, 'initialize', [])),
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"session/cancel","params":{}}',
            self::encode(new Notification('session/cancel')),
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            self::encode(new Response(1, [])),
        );
    }

    public function testOnlyTopLevelEmptyArraysBecomeObjects(): void
    {
        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"result":null}',
            self::encode(new Response(1, null)),
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"items":[]}}',
            self::encode(new Request(1, 'initialize', ['items' => []])),
        );
    }

    public function testEncodesAnErrorResponseWithTheSchemaError(): void
    {
        $this->assertSame(
            '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}',
            self::encode(new ErrorResponse(null, new Error(ErrorCode::ParseError, 'Parse error'))),
        );
    }

    /**
     * Encodes like the connection does.
     */
    private static function encode(\JsonSerializable $message): string
    {
        return json_encode($message, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }
}
