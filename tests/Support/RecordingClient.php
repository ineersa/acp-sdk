<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\Cancellation;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalResponse;
use Ineersa\AcpSdk\Schema\KillTerminalRequest;
use Ineersa\AcpSdk\Schema\KillTerminalResponse;
use Ineersa\AcpSdk\Schema\ReadTextFileRequest;
use Ineersa\AcpSdk\Schema\ReadTextFileResponse;
use Ineersa\AcpSdk\Schema\ReleaseTerminalRequest;
use Ineersa\AcpSdk\Schema\ReleaseTerminalResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\TerminalOutputRequest;
use Ineersa\AcpSdk\Schema\TerminalOutputResponse;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitRequest;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitResponse;
use Ineersa\AcpSdk\Schema\WriteTextFileRequest;
use Ineersa\AcpSdk\Schema\WriteTextFileResponse;

/**
 * A client that implements every method: each one records the request it received and answers with what the test
 * registered for the method, or throws what the test registered instead.
 */
final class RecordingClient extends Client
{
    /** @var list<array{string, object, Cancellation|null}> the method, the request and its cancellation, in call order */
    public array $calls = [];

    /** @var array<string, object> what a method answers, by method name */
    private array $answers;

    /** @var array<string, \Throwable> what a method throws instead, by method name */
    private array $failures;

    /**
     * @param array<string, object>     $answers
     * @param array<string, \Throwable> $failures
     */
    public function __construct(
        public readonly ClientConnection $connection,
        array $answers = [],
        array $failures = [],
    ) {
        $this->answers = $answers;
        $this->failures = $failures;
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $this->received(SessionNotification::METHOD, $notification, null);
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        return $this->respond(RequestPermissionRequest::METHOD, $request, $cancellation, RequestPermissionResponse::class);
    }

    public function readTextFile(ReadTextFileRequest $request): ReadTextFileResponse
    {
        return $this->respond(ReadTextFileRequest::METHOD, $request, null, ReadTextFileResponse::class);
    }

    public function writeTextFile(WriteTextFileRequest $request): WriteTextFileResponse
    {
        return $this->respond(WriteTextFileRequest::METHOD, $request, null, WriteTextFileResponse::class);
    }

    public function createTerminal(CreateTerminalRequest $request): CreateTerminalResponse
    {
        return $this->respond(CreateTerminalRequest::METHOD, $request, null, CreateTerminalResponse::class);
    }

    public function terminalOutput(TerminalOutputRequest $request): TerminalOutputResponse
    {
        return $this->respond(TerminalOutputRequest::METHOD, $request, null, TerminalOutputResponse::class);
    }

    public function waitForTerminalExit(WaitForTerminalExitRequest $request, Cancellation $cancellation): WaitForTerminalExitResponse
    {
        return $this->respond(WaitForTerminalExitRequest::METHOD, $request, $cancellation, WaitForTerminalExitResponse::class);
    }

    public function killTerminal(KillTerminalRequest $request): KillTerminalResponse
    {
        return $this->respond(KillTerminalRequest::METHOD, $request, null, KillTerminalResponse::class);
    }

    public function releaseTerminal(ReleaseTerminalRequest $request): ReleaseTerminalResponse
    {
        return $this->respond(ReleaseTerminalRequest::METHOD, $request, null, ReleaseTerminalResponse::class);
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        return $this->respond(CreateElicitationRequest::METHOD, $request, $cancellation, CreateElicitationResponse::class);
    }

    public function completeElicitation(CompleteElicitationNotification $notification): void
    {
        $this->received(CompleteElicitationNotification::METHOD, $notification, null);
    }

    /**
     * Records the call and throws what the test registered for the method.
     */
    private function received(string $method, object $request, ?Cancellation $cancellation): void
    {
        $this->calls[] = [$method, $request, $cancellation];

        if (isset($this->failures[$method])) {
            throw $this->failures[$method];
        }
    }

    /**
     * @template TResponse of object
     *
     * @param class-string<TResponse> $response
     *
     * @return TResponse
     */
    private function respond(string $method, object $request, ?Cancellation $cancellation, string $response): object
    {
        $this->received($method, $request, $cancellation);

        $answer = $this->answers[$method] ?? throw new \LogicException("No answer is registered for {$method}.");
        if (!$answer instanceof $response) {
            throw new \LogicException("The answer registered for {$method} is not a {$response}.");
        }

        return $answer;
    }
}
