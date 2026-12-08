<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Schema\AuthMethod;
use Ineersa\AcpSdk\Schema\AuthMethod\Agent;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Other as OtherElicitationMode;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\UnknownSessionUpdate;
use Ineersa\AcpSdk\Schema\StateUpdate;
use Ineersa\AcpSdk\Schema\StateUpdate\Other;
use Ineersa\AcpSdk\Schema\ToolCallContent\UnknownToolCallContent;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use PHPUnit\Framework\TestCase;

/**
 * Data from a newer peer that this SDK does not know must never break deserialization.
 */
final class UnknownDataTest extends TestCase
{
    public function testUnknownEnumValueIsKeptRaw(): void
    {
        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', 'kind' => 'brand_new_kind', 'status' => 'brand_new_status']);

        $this->assertSame('brand_new_kind', $update->kind);
        $this->assertSame('brand_new_status', $update->status);
        $this->assertSame(['toolCallId' => 'call_1', 'kind' => 'brand_new_kind', 'status' => 'brand_new_status'], $update->jsonSerialize());
    }

    public function testUnknownIntegerEnumValueIsKeptRaw(): void
    {
        $error = Error::fromArray(['code' => -12345, 'message' => 'boom']);

        $this->assertSame(-12345, $error->code);
        $this->assertSame(['code' => -12345, 'message' => 'boom'], $error->jsonSerialize());
    }

    public function testUnknownUnionVariantKeepsRawData(): void
    {
        $data = ['sessionUpdate' => 'brand_new_update', 'payload' => ['x' => 1]];

        $update = SessionUpdate::fromArray($data);

        $this->assertInstanceOf(UnknownSessionUpdate::class, $update);
        $this->assertSame($data, $update->jsonSerialize());
    }

    public function testNullDiscriminatorYieldsUnknownVariant(): void
    {
        $data = ['sessionUpdate' => null, 'x' => 1];

        $update = SessionUpdate::fromArray($data);

        $this->assertInstanceOf(UnknownSessionUpdate::class, $update);
        $this->assertSame($data, $update->jsonSerialize());
    }

    public function testWildcardVariantCarriesUnknownTag(): void
    {
        $update = StateUpdate::fromArray(['state' => 'brand_new_state']);

        $this->assertInstanceOf(Other::class, $update);
        $this->assertSame('brand_new_state', $update->state);
        $this->assertSame(['state' => 'brand_new_state'], $update->jsonSerialize());
    }

    public function testOpenVariantKeepsPropertiesOutsideTheSchema(): void
    {
        $data = ['state' => 'brand_new_state', 'futureField' => ['nested' => true]];

        $update = StateUpdate::fromArray($data);

        $this->assertInstanceOf(Other::class, $update);
        $this->assertSame(['futureField' => ['nested' => true]], $update->additional);
        $this->assertSame($data, $update->jsonSerialize());
    }

    public function testOpenElicitationModeKeepsPropertiesOutsideTheSchema(): void
    {
        $data = ['mode' => 'future_mode', 'message' => 'm', 'sessionId' => 's', 'futureOption' => ['nested' => true]];

        $request = CreateElicitationRequest::fromArray($data);

        $this->assertInstanceOf(OtherElicitationMode::class, $request);
        $this->assertSame(['futureOption' => ['nested' => true]], $request->additional);
        $this->assertSame(['message' => 'm', 'mode' => 'future_mode', 'sessionId' => 's', 'futureOption' => ['nested' => true]], $request->jsonSerialize());
    }

    public function testUntaggedVariantsAreMatchedByTheirShape(): void
    {
        $server = McpServer::fromArray(['name' => 'srv', 'command' => 'npx', 'args' => ['-y', 'srv']]);
        $this->assertInstanceOf(Stdio::class, $server);

        $method = AuthMethod::fromArray(['id' => 'agent_1', 'name' => 'Agent']);
        $this->assertInstanceOf(Agent::class, $method);
    }

    public function testUnknownEnumInsideAVariantSurvivesTheRoundTrip(): void
    {
        $update = SessionUpdate::fromArray(['sessionUpdate' => 'tool_call', 'toolCallId' => 'call_1', 'title' => 't', 'kind' => 'brand_new_kind']);

        $this->assertInstanceOf(ToolCall::class, $update);
        $this->assertSame('brand_new_kind', $update->kind);
        $this->assertSame('brand_new_kind', $update->jsonSerialize()['kind']);
    }

    public function testUnknownVariantInsideAnotherObjectSurvivesTheRoundTrip(): void
    {
        $data = ['sessionUpdate' => 'brand_new_update', 'x' => 1];

        $notification = SessionNotification::fromArray(['sessionId' => 's', 'update' => $data]);

        $this->assertSame($data, $notification->jsonSerialize()['update']);
    }

    public function testUnknownVariantInsideAListIsKept(): void
    {
        $data = ['type' => 'brand_new', 'x' => 1];

        $update = ToolCallUpdate::fromArray(['toolCallId' => 'call_1', 'content' => [$data]]);

        $this->assertIsList($update->content);
        $this->assertInstanceOf(UnknownToolCallContent::class, $update->content[0]);
        $this->assertSame($data, $update->jsonSerialize()['content'][0]);
    }
}
