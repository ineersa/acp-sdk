<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\AuthenticateResponse;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\ListSessionsRequest;
use Ineersa\AcpSdk\Schema\ListSessionsResponse;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\LogoutRequest;
use Ineersa\AcpSdk\Schema\LogoutResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionResponse;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse;
use Ineersa\AcpSdk\Schema\SetSessionModeRequest;
use Ineersa\AcpSdk\Schema\SetSessionModeResponse;

/**
 * An agent that implements every method: each one records the request it received and answers with what the test
 * registered for the method, or throws what the test registered instead.
 */
final class RecordingAgent extends Agent
{
    /** @var list<array{string, object, Cancellation|null}> the method, the request and its cancellation, in call order */
    /** @var list<array{string, object, Cancellation|null}> */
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
        public readonly AgentConnection $connection,
        array $answers = [],
        array $failures = [],
    ) {
        $this->answers = $answers;
        $this->failures = $failures;
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        return $this->respond(InitializeRequest::METHOD, $request, null, InitializeResponse::class);
    }

    public function authenticate(AuthenticateRequest $request): AuthenticateResponse
    {
        return $this->respond(AuthenticateRequest::METHOD, $request, null, AuthenticateResponse::class);
    }

    public function logout(LogoutRequest $request): LogoutResponse
    {
        return $this->respond(LogoutRequest::METHOD, $request, null, LogoutResponse::class);
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return $this->respond(NewSessionRequest::METHOD, $request, $cancellation, NewSessionResponse::class);
    }

    public function loadSession(LoadSessionRequest $request, Cancellation $cancellation): LoadSessionResponse
    {
        return $this->respond(LoadSessionRequest::METHOD, $request, $cancellation, LoadSessionResponse::class);
    }

    public function resumeSession(ResumeSessionRequest $request, Cancellation $cancellation): ResumeSessionResponse
    {
        return $this->respond(ResumeSessionRequest::METHOD, $request, $cancellation, ResumeSessionResponse::class);
    }

    public function listSessions(ListSessionsRequest $request): ListSessionsResponse
    {
        return $this->respond(ListSessionsRequest::METHOD, $request, null, ListSessionsResponse::class);
    }

    public function closeSession(CloseSessionRequest $request): CloseSessionResponse
    {
        return $this->respond(CloseSessionRequest::METHOD, $request, null, CloseSessionResponse::class);
    }

    public function deleteSession(DeleteSessionRequest $request): DeleteSessionResponse
    {
        return $this->respond(DeleteSessionRequest::METHOD, $request, null, DeleteSessionResponse::class);
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        return $this->respond(PromptRequest::METHOD, $request, $cancellation, PromptResponse::class);
    }

    public function cancel(CancelNotification $notification): void
    {
        $this->received(CancelNotification::METHOD, $notification, null);
    }

    public function setSessionMode(SetSessionModeRequest $request): SetSessionModeResponse
    {
        return $this->respond(SetSessionModeRequest::METHOD, $request, null, SetSessionModeResponse::class);
    }

    public function setSessionConfigOption(SetSessionConfigOptionRequest $request): SetSessionConfigOptionResponse
    {
        return $this->respond(SetSessionConfigOptionRequest::METHOD, $request, null, SetSessionConfigOptionResponse::class);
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
