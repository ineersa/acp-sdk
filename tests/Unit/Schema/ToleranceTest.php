<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\JsonNull;
use Ineersa\AcpSdk\Schema\AuthMethod;
use Ineersa\AcpSdk\Schema\CompactionCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\McpServer\Http;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallLocation;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Deserialization follows the x-deserialize-* annotations of the schema and is strict otherwise.
 */
final class ToleranceTest extends TestCase
{
    public function testInvalidOptionalValueBecomesNull(): void
    {
        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', 'kind' => 42, 'title' => ['not', 'a', 'string'], '_meta' => 'nope']);

        $this->assertNull($update->kind);
        $this->assertNull($update->title);
        $this->assertNull($update->meta);
    }

    public function testInvalidListItemsAreSkipped(): void
    {
        // a non-object and a known variant that fails its own validation
        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', 'content' => [['type' => 'content', 'content' => ['type' => 'text', 'text' => 'kept']], 'junk', ['type' => 'content']]]);

        // not `null !== $update->content`: a null the peer wrote is kept as a marker, which is not null either
        $this->assertIsList($update->content);
        $this->assertCount(1, $update->content);
        $this->assertInstanceOf(Content::class, $update->content[0]);
        $this->assertInstanceOf(Text::class, $update->content[0]->content);
        $this->assertSame('kept', $update->content[0]->content->text);
    }

    public function testRequiredListDefaultedOnNullBecomesEmpty(): void
    {
        $request = NewSessionRequest::fromArray(['cwd' => '/tmp', 'mcpServers' => null]);

        $this->assertSame([], $request->mcpServers);
        $this->assertSame(['cwd' => '/tmp', 'mcpServers' => []], $request->jsonSerialize());
    }

    /**
     * Every optional property the schema marks as defaulting on null, as `x-deserialize-default-on-null`.
     *
     * @return iterable<string, array{class-string, string, string, array<string, mixed>}>
     */
    public static function optionalPropertiesDefaultedOnNull(): iterable
    {
        yield 'CreateTerminalRequest::$args' => [CreateTerminalRequest::class, 'args', 'args', ['sessionId' => 'sess_1', 'command' => 'make']];
        yield 'CreateTerminalRequest::$env' => [CreateTerminalRequest::class, 'env', 'env', ['sessionId' => 'sess_1', 'command' => 'make']];
        yield 'AuthMethod\Terminal::$args' => [AuthMethod::class, 'args', 'args', ['type' => 'terminal', 'id' => 'auth_1', 'name' => 'Login']];
        yield 'AuthMethod\Terminal::$env' => [AuthMethod::class, 'env', 'env', ['type' => 'terminal', 'id' => 'auth_1', 'name' => 'Login']];
        yield 'NewSessionRequest::$additionalDirectories' => [NewSessionRequest::class, 'additionalDirectories', 'additionalDirectories', ['cwd' => '/tmp']];
        yield 'LoadSessionRequest::$additionalDirectories' => [LoadSessionRequest::class, 'additionalDirectories', 'additionalDirectories', ['sessionId' => 'sess_1', 'cwd' => '/tmp', 'mcpServers' => []]];
        yield 'ResumeSessionRequest::$additionalDirectories' => [ResumeSessionRequest::class, 'additionalDirectories', 'additionalDirectories', ['sessionId' => 'sess_1', 'cwd' => '/tmp']];
        yield 'ResumeSessionRequest::$mcpServers' => [ResumeSessionRequest::class, 'mcpServers', 'mcpServers', ['sessionId' => 'sess_1', 'cwd' => '/tmp']];
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $base  a valid value, without the property
     */
    #[DataProvider('optionalPropertiesDefaultedOnNull')]
    public function testOptionalPropertyDefaultedOnNullReadsAWrittenNullAsEmptyAndAMissingOneAsAbsent(string $class, string $property, string $json, array $base): void
    {
        $written = $class::fromArray($base + [$json => null]);
        $this->assertInstanceOf(\JsonSerializable::class, $written);
        $this->assertSame([], (new \ReflectionProperty($written, $property))->getValue($written), "a null the peer wrote on {$class}::\${$property} is the empty list or map");
        $this->assertArrayHasKey($json, $written->jsonSerialize());

        $missing = $class::fromArray($base);
        $this->assertInstanceOf(\JsonSerializable::class, $missing);
        $this->assertNull((new \ReflectionProperty($missing, $property))->getValue($missing), "a missing {$class}::\${$property} stays absent");
        $this->assertArrayNotHasKey($json, $missing->jsonSerialize());
    }

    public function testRequiredMapDefaultedOnNullBecomesEmpty(): void
    {
        $server = McpServer::fromArray(['name' => 'srv', 'type' => 'http', 'url' => 'https://example.test/', 'headers' => null]);

        $this->assertInstanceOf(Http::class, $server);
        $this->assertSame([], $server->headers);
        $this->assertSame(['type' => 'http', 'name' => 'srv', 'url' => 'https://example.test/', 'headers' => []], $server->jsonSerialize());
    }

    public function testRequiredListOfWrongTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Http.headers must be an array.');

        McpServer::fromArray(['name' => 'srv', 'type' => 'http', 'url' => 'https://example.test/', 'headers' => 'nope']);
    }

    public function testMissingRequiredPropertyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ToolCallUpdate.toolCallId is required.');

        ToolCallUpdate::fromArray([]);
    }

    public function testRequiredPropertyOfWrongTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ToolCallUpdate.toolCallId must be a string.');

        ToolCallUpdate::fromArray(['toolCallId' => 5]);
    }

    public function testRequiredListRejectsAMap(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PromptRequest.prompt must be an array.');

        PromptRequest::fromArray(['sessionId' => 's', 'prompt' => ['first' => ['type' => 'text', 'text' => 'hi']]]);
    }

    public function testIntegralFloatIsAcceptedForAnInteger(): void
    {
        $this->assertSame(3, ToolCallLocation::fromArray(['path' => '/a', 'line' => 3.0])->line);
        $this->assertNull(ToolCallLocation::fromArray(['path' => '/a', 'line' => 3.5])->line);
    }

    public function testUnknownPropertiesAreDropped(): void
    {
        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', 'future' => 'x']);

        $this->assertSame(['toolCallId' => 'call_1'], $update->jsonSerialize());
    }

    public function testANullIsKeptWhereTheSchemaAllowsItAndReadAsOmittedWhereItDoesNot(): void
    {
        // clientCapabilities may not be null, clientInfo may: a null the peer wrote is an omitted member on the one,
        // and is kept as the marker on the other, to be written as null again
        $request = InitializeRequest::fromArray(['protocolVersion' => 1, 'clientCapabilities' => null, 'clientInfo' => null]);

        $this->assertNull($request->clientCapabilities);
        $this->assertSame(JsonNull::VALUE, $request->clientInfo);
        $this->assertSame(['protocolVersion' => 1, 'clientInfo' => null], $request->jsonSerialize());
    }

    public function testEmptyMetaSerializesAsEmptyObject(): void
    {
        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', '_meta' => []]);

        $this->assertInstanceOf(\stdClass::class, $update->jsonSerialize()['_meta']);
        $this->assertStringContainsString('"_meta":{}', (string) json_encode($update));
    }

    public function testPropertylessObjectSerializesAsEmptyObject(): void
    {
        $capabilities = CompactionCapabilities::fromArray(['anything' => 1]);

        $this->assertEquals(new \stdClass(), $capabilities->jsonSerialize());
        $this->assertSame('{}', (string) json_encode($capabilities));
    }
}
