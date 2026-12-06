<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Agent;

use Amp\Cancellation;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalResponse;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\KillTerminalRequest;
use Ineersa\AcpSdk\Schema\KillTerminalResponse;
use Ineersa\AcpSdk\Schema\ListSessionsRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LogoutRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ReadTextFileRequest;
use Ineersa\AcpSdk\Schema\ReadTextFileResponse;
use Ineersa\AcpSdk\Schema\ReleaseTerminalRequest;
use Ineersa\AcpSdk\Schema\ReleaseTerminalResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionModeRequest;
use Ineersa\AcpSdk\Schema\TerminalOutputRequest;
use Ineersa\AcpSdk\Schema\TerminalOutputResponse;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitRequest;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitResponse;
use Ineersa\AcpSdk\Schema\WriteTextFileRequest;
use Ineersa\AcpSdk\Schema\WriteTextFileResponse;
use Ineersa\AcpSdk\Transport\Transport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * An agent bound to a connection: the requests and notifications of the client are answered with the agent's
 * methods, and the agent calls the client through the typed methods of this class.
 *
 * The parameters of a request that do not build its DTO are answered with an "invalid params" error carrying the
 * reason; whatever else goes wrong inside a method is logged and answered as by the connection.
 *
 * A future of a request fails with a JsonRpcException when the client answers with an error, with an
 * InvalidArgumentException when its result does not build the response, and with a CancelledException or a
 * ConnectionClosedException as every request of the connection. Once the connection is closed, calling a method
 * throws the ConnectionClosedException instead of returning a future.
 */
final class AgentConnection
{
    private readonly Connection $connection;

    private readonly Agent $agent;

    /**
     * @param callable(AgentConnection): Agent $agent  creates the agent; it receives this connection to call the client from, so it should only keep it
     * @param LoggerInterface                  $logger receives the exceptions thrown by the agent and the invalid incoming messages
     */
    public function __construct(callable $agent, Transport $transport, LoggerInterface $logger = new NullLogger())
    {
        $this->connection = new Connection($transport, $logger);
        $this->agent = $agent($this);

        $this->register();
    }

    /**
     * Reads the messages of the client until the stream ends or the connection is closed; see Connection::run().
     */
    public function run(): void
    {
        $this->connection->run();
    }

    /**
     * Closes the connection and cancels the running methods; see Connection::close().
     */
    public function close(): void
    {
        $this->connection->close();
    }

    /**
     * The connection underneath, to register the handlers of extension methods and to send raw requests.
     */
    public function connection(): Connection
    {
        return $this->connection;
    }

    /**
     * Reports the output of a prompt turn: message chunks, tool calls, plans and the other session updates.
     */
    public function sessionUpdate(SessionNotification $update): void
    {
        $this->notify(SessionNotification::METHOD, $update);
    }

    /**
     * Tells the client that a URL elicitation is complete.
     */
    public function completeElicitation(CompleteElicitationNotification $notification): void
    {
        $this->notify(CompleteElicitationNotification::METHOD, $notification);
    }

    /**
     * Asks the user to allow a tool call.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<RequestPermissionResponse>
     */
    public function requestPermission(RequestPermissionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(RequestPermissionRequest::METHOD, $request, RequestPermissionResponse::fromArray(...), $cancellation);
    }

    /**
     * Reads a text file from the file system of the client.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<ReadTextFileResponse>
     */
    public function readTextFile(ReadTextFileRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(ReadTextFileRequest::METHOD, $request, ReadTextFileResponse::fromArray(...), $cancellation);
    }

    /**
     * Writes a text file in the file system of the client.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<WriteTextFileResponse>
     */
    public function writeTextFile(WriteTextFileRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(WriteTextFileRequest::METHOD, $request, WriteTextFileResponse::fromArray(...), $cancellation);
    }

    /**
     * Starts a command in a terminal of the client.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<CreateTerminalResponse>
     */
    public function createTerminal(CreateTerminalRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(CreateTerminalRequest::METHOD, $request, CreateTerminalResponse::fromArray(...), $cancellation);
    }

    /**
     * Reads the output of a terminal.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<TerminalOutputResponse>
     */
    public function terminalOutput(TerminalOutputRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(TerminalOutputRequest::METHOD, $request, TerminalOutputResponse::fromArray(...), $cancellation);
    }

    /**
     * Waits for a terminal to exit.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<WaitForTerminalExitResponse>
     */
    public function waitForTerminalExit(WaitForTerminalExitRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(WaitForTerminalExitRequest::METHOD, $request, WaitForTerminalExitResponse::fromArray(...), $cancellation);
    }

    /**
     * Kills a terminal.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<KillTerminalResponse>
     */
    public function killTerminal(KillTerminalRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(KillTerminalRequest::METHOD, $request, KillTerminalResponse::fromArray(...), $cancellation);
    }

    /**
     * Releases a terminal whose output is no longer needed.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<ReleaseTerminalResponse>
     */
    public function releaseTerminal(ReleaseTerminalRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(ReleaseTerminalRequest::METHOD, $request, ReleaseTerminalResponse::fromArray(...), $cancellation);
    }

    /**
     * Asks the user for input: a form or a URL.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the client and fails the future
     *                                    with a CancelledException
     *
     * @return Future<CreateElicitationResponse>
     */
    public function createElicitation(CreateElicitationRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(CreateElicitationRequest::METHOD, $request, CreateElicitationResponse::fromArray(...), $cancellation);
    }

    /**
     * Registers every method of the agent.
     */
    private function register(): void
    {
        $agent = $this->agent;

        $this->connection->register(InitializeRequest::METHOD, self::answer(InitializeRequest::fromArray(...), $agent->initialize(...)));
        $this->connection->register(AuthenticateRequest::METHOD, self::answer(AuthenticateRequest::fromArray(...), $agent->authenticate(...)));
        $this->connection->register(LogoutRequest::METHOD, self::answer(LogoutRequest::fromArray(...), $agent->logout(...)));
        $this->connection->register(NewSessionRequest::METHOD, self::answerCancellable(NewSessionRequest::fromArray(...), $agent->newSession(...)));
        $this->connection->register(LoadSessionRequest::METHOD, self::answerCancellable(LoadSessionRequest::fromArray(...), $agent->loadSession(...)));
        $this->connection->register(ResumeSessionRequest::METHOD, self::answerCancellable(ResumeSessionRequest::fromArray(...), $agent->resumeSession(...)));
        $this->connection->register(ListSessionsRequest::METHOD, self::answer(ListSessionsRequest::fromArray(...), $agent->listSessions(...)));
        $this->connection->register(CloseSessionRequest::METHOD, self::answer(CloseSessionRequest::fromArray(...), $agent->closeSession(...)));
        $this->connection->register(DeleteSessionRequest::METHOD, self::answer(DeleteSessionRequest::fromArray(...), $agent->deleteSession(...)));
        $this->connection->register(PromptRequest::METHOD, self::answerCancellable(PromptRequest::fromArray(...), $agent->prompt(...)));
        $this->connection->register(SetSessionModeRequest::METHOD, self::answer(SetSessionModeRequest::fromArray(...), $agent->setSessionMode(...)));
        $this->connection->register(SetSessionConfigOptionRequest::METHOD, self::answer(SetSessionConfigOptionRequest::fromArray(...), $agent->setSessionConfigOption(...)));
        $this->connection->register(CancelNotification::METHOD, self::answerNotification(CancelNotification::fromArray(...), $agent->cancel(...)));
    }

    /**
     * Answers a request with what the handler returns for the request the params build.
     *
     * @template TRequest of object
     *
     * @param callable(array<string, mixed>): TRequest $build
     * @param callable(TRequest): \JsonSerializable    $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    private static function answer(callable $build, callable $handler): callable
    {
        return static function (array $params) use ($build, $handler): array {
            return self::payload($handler(self::build($build, $params)));
        };
    }

    /**
     * Answers a request with what the handler returns for the request the params build, handing it the cancellation too.
     *
     * @template TRequest of object
     *
     * @param callable(array<string, mixed>): TRequest            $build
     * @param callable(TRequest, Cancellation): \JsonSerializable $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    private static function answerCancellable(callable $build, callable $handler): callable
    {
        return static function (array $params, Cancellation $cancellation) use ($build, $handler): array {
            return self::payload($handler(self::build($build, $params), $cancellation));
        };
    }

    /**
     * Hands a notification to the handler; a notification is never answered.
     *
     * @template TNotification of object
     *
     * @param callable(array<string, mixed>): TNotification $build
     * @param callable(TNotification): void                 $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    private static function answerNotification(callable $build, callable $handler): callable
    {
        return static function (array $params) use ($build, $handler): array {
            $handler(self::build($build, $params));

            return [];
        };
    }

    /**
     * Builds a DTO from the params of a message, or throws the error to answer with.
     *
     * @template T of object
     *
     * @param callable(array<string, mixed>): T $build
     * @param array<string, mixed>              $data
     *
     * @return T
     */
    private static function build(callable $build, array $data): object
    {
        try {
            return $build($data);
        } catch (\InvalidArgumentException $exception) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'Invalid params', $exception->getMessage()));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(\JsonSerializable $message): array
    {
        /** @var array<string, mixed>|\stdClass $data */
        $data = $message->jsonSerialize();

        return (array) $data;
    }

    /**
     * Sends a notification built from a DTO.
     */
    private function notify(string $method, \JsonSerializable $notification): void
    {
        $this->connection->sendNotification($method, self::payload($notification));
    }

    /**
     * Sends a request built from a DTO and builds the typed response from the result.
     *
     * @template TResponse of object
     *
     * @param callable(array<string, mixed>): TResponse $build
     * @param ?Cancellation                             $cancellation cancelling it sends $/cancel_request to the client and fails the future
     *
     * @return Future<TResponse>
     */
    private function request(string $method, \JsonSerializable $request, callable $build, ?Cancellation $cancellation = null): Future
    {
        return $this->connection
            ->sendRequest($method, self::payload($request), $cancellation)
            ->map(static function (mixed $result) use ($method, $build): object {
                // An empty result is read as an empty object: on the wire, {} and [] cannot be told apart there.
                if (!\is_array($result) || ([] !== $result && array_is_list($result))) {
                    throw new \InvalidArgumentException("The result of {$method} must be an object.");
                }

                return $build($result);
            });
    }
}
