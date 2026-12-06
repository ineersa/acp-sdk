<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Client;

use Amp\Cancellation;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalResponse;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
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
 * A client: one typed method per method an agent can call.
 *
 * Extend it and implement the two abstract methods. Every other method answers "method not found" (-32601) until it
 * is overridden, so a client only writes what it supports; completeElicitation() is never answered and is simply
 * ignored instead. A method receives the request built from the params and returns the response; to answer with an
 * error, throw a JsonRpcException. Any other exception is answered as an internal error and logged. The methods of
 * a connection run concurrently, each in its own fiber.
 */
abstract class Client
{
    /**
     * Reports the progress of a prompt turn: message chunks, tool calls, plans and the other session updates; it is
     * never answered.
     */
    abstract public function sessionUpdate(SessionNotification $notification): void;

    /**
     * Asks the user to allow a tool call: return the response carrying the option the user chose.
     *
     * The cancellation is requested when the agent cancels the request itself.
     */
    abstract public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse;

    /**
     * Reads a text file from the file system of the client; answer with the `resource_not_found` error when the path
     * is outside what the client is willing to serve.
     */
    public function readTextFile(ReadTextFileRequest $request): ReadTextFileResponse
    {
        throw self::unsupported();
    }

    /**
     * Writes a text file in the file system of the client; answer with the `resource_not_found` error when the path
     * is outside what the client is willing to serve.
     */
    public function writeTextFile(WriteTextFileRequest $request): WriteTextFileResponse
    {
        throw self::unsupported();
    }

    /**
     * Starts a command in a terminal of the client and returns its identifier.
     */
    public function createTerminal(CreateTerminalRequest $request): CreateTerminalResponse
    {
        throw self::unsupported();
    }

    /**
     * Returns the output a terminal has produced so far, possibly truncated.
     */
    public function terminalOutput(TerminalOutputRequest $request): TerminalOutputResponse
    {
        throw self::unsupported();
    }

    /**
     * Waits for a terminal to exit and returns its exit code.
     *
     * The cancellation is requested when the agent cancels the wait itself.
     */
    public function waitForTerminalExit(WaitForTerminalExitRequest $request, Cancellation $cancellation): WaitForTerminalExitResponse
    {
        throw self::unsupported();
    }

    /**
     * Stops a terminal.
     */
    public function killTerminal(KillTerminalRequest $request): KillTerminalResponse
    {
        throw self::unsupported();
    }

    /**
     * Tells that the agent no longer needs a terminal, so the client may free what it holds.
     */
    public function releaseTerminal(ReleaseTerminalRequest $request): ReleaseTerminalResponse
    {
        throw self::unsupported();
    }

    /**
     * Asks the user for input, in a form or at a URL: return Accept, Cancel or Decline.
     *
     * The cancellation is requested when the agent cancels the request itself.
     */
    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        throw self::unsupported();
    }

    /**
     * Tells that an elicitation at a URL is complete; it is never answered, so an unimplemented one is ignored.
     */
    public function completeElicitation(CompleteElicitationNotification $notification): void
    {
    }

    /**
     * The error an optional method answers until it is overridden.
     */
    private static function unsupported(): JsonRpcException
    {
        return new JsonRpcException(new Error(ErrorCode::MethodNotFound, 'Method not found'));
    }
}
