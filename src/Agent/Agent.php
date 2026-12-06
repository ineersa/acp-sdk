<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Agent;

use Amp\Cancellation;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\AuthenticateResponse;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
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
 * An agent: one typed method per method a client can call.
 *
 * Extend it and implement the four abstract methods. Every other method answers "method not found" (-32601) until
 * it is overridden, so an agent only writes what it supports. A method receives the request built from the params
 * and returns the response; to answer with an error, throw a JsonRpcException. Any other exception is answered as
 * an internal error and logged. The methods of a connection run concurrently, each in its own fiber.
 */
abstract class Agent
{
    /**
     * Negotiates the protocol version and exchanges capabilities; the first request of every connection.
     */
    abstract public function initialize(InitializeRequest $request): InitializeResponse;

    /**
     * Creates a session; answer with the `auth_required` error when the client has to authenticate first.
     */
    abstract public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse;

    /**
     * Runs a prompt turn: reports progress through AgentConnection::sessionUpdate() and returns once the turn ends.
     *
     * The cancellation is requested when the client cancels the request itself. The session/cancel notification
     * arrives through cancel(), after which the turn should end with StopReason::Cancelled.
     */
    abstract public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse;

    /**
     * Asks to end the running turn of a session; it is never answered.
     */
    abstract public function cancel(CancelNotification $notification): void;

    /**
     * Authenticates the client with a method advertised in the initialize response.
     */
    public function authenticate(AuthenticateRequest $request): AuthenticateResponse
    {
        throw self::unsupported();
    }

    /**
     * Ends the authenticated state of the connection.
     */
    public function logout(LogoutRequest $request): LogoutResponse
    {
        throw self::unsupported();
    }

    /**
     * Loads an existing session and replays its history through AgentConnection::sessionUpdate().
     */
    public function loadSession(LoadSessionRequest $request, Cancellation $cancellation): LoadSessionResponse
    {
        throw self::unsupported();
    }

    /**
     * Resumes an existing session without replaying its history.
     */
    public function resumeSession(ResumeSessionRequest $request, Cancellation $cancellation): ResumeSessionResponse
    {
        throw self::unsupported();
    }

    /**
     * Lists the sessions of the agent.
     */
    public function listSessions(ListSessionsRequest $request): ListSessionsResponse
    {
        throw self::unsupported();
    }

    /**
     * Ends a session and frees what it holds.
     */
    public function closeSession(CloseSessionRequest $request): CloseSessionResponse
    {
        throw self::unsupported();
    }

    /**
     * Deletes a session.
     */
    public function deleteSession(DeleteSessionRequest $request): DeleteSessionResponse
    {
        throw self::unsupported();
    }

    /**
     * Switches the mode of a session to one of its advertised modes.
     */
    public function setSessionMode(SetSessionModeRequest $request): SetSessionModeResponse
    {
        throw self::unsupported();
    }

    /**
     * Sets one configuration option of a session and returns every option with its current value.
     */
    public function setSessionConfigOption(SetSessionConfigOptionRequest $request): SetSessionConfigOptionResponse
    {
        throw self::unsupported();
    }

    /**
     * The error an optional method answers until it is overridden.
     */
    private static function unsupported(): JsonRpcException
    {
        return new JsonRpcException(new Error(ErrorCode::MethodNotFound, 'Method not found'));
    }
}
