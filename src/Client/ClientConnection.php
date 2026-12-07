<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Client;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\DtoBinding;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\AuthenticateResponse;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\KillTerminalRequest;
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
use Ineersa\AcpSdk\Schema\ReadTextFileRequest;
use Ineersa\AcpSdk\Schema\ReleaseTerminalRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse;
use Ineersa\AcpSdk\Schema\SetSessionModeRequest;
use Ineersa\AcpSdk\Schema\SetSessionModeResponse;
use Ineersa\AcpSdk\Schema\TerminalOutputRequest;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitRequest;
use Ineersa\AcpSdk\Schema\WriteTextFileRequest;
use Ineersa\AcpSdk\Transport\Transport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\Future\awaitFirst;

/**
 * A client bound to a connection: the requests and notifications of the agent are answered with the client's
 * methods, and the client calls the agent through the typed methods of this class.
 *
 * The parameters of a request that do not build its DTO are answered with an "invalid params" error carrying the
 * reason; whatever else goes wrong inside a method is logged and answered as by the connection.
 *
 * A future of a request fails with a JsonRpcException when the agent answers with an error, with an
 * InvalidArgumentException when its result does not build the response, and with a CancelledException or a
 * ConnectionClosedException as every request of the connection. Once the connection is closed, calling a method
 * throws the ConnectionClosedException instead of returning a future.
 */
final class ClientConnection
{
    private readonly Connection $connection;

    private readonly Client $client;

    /**
     * @var array<string, DeferredCancellation> the cancellations of the prompt turns, by session; see cancel()
     */
    private array $turns = [];

    /**
     * @param callable(ClientConnection): Client $client creates the client; it receives this connection to call the agent from, so it should only keep it
     * @param LoggerInterface                    $logger receives the exceptions thrown by the client and the invalid incoming messages
     */
    public function __construct(callable $client, Transport $transport, LoggerInterface $logger = new NullLogger())
    {
        $this->connection = new Connection($transport, $logger);
        $this->client = $client($this);

        $this->register();
    }

    /**
     * Reads the messages of the agent until the stream ends or the connection is closed; see Connection::run().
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
     * Negotiates the protocol version and exchanges capabilities; the first request of every connection.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<InitializeResponse>
     */
    public function initialize(InitializeRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(InitializeRequest::METHOD, $request, InitializeResponse::fromArray(...), $cancellation);
    }

    /**
     * Authenticates the client with a method the agent advertised in its initialize response.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<AuthenticateResponse>
     */
    public function authenticate(AuthenticateRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(AuthenticateRequest::METHOD, $request, AuthenticateResponse::fromArray(...), $cancellation);
    }

    /**
     * Ends the authenticated state of the connection.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<LogoutResponse>
     */
    public function logout(LogoutRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(LogoutRequest::METHOD, $request, LogoutResponse::fromArray(...), $cancellation);
    }

    /**
     * Creates a session; fails with the `auth_required` error when the agent wants the client to authenticate first.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<NewSessionResponse>
     */
    public function newSession(NewSessionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(NewSessionRequest::METHOD, $request, NewSessionResponse::fromArray(...), $cancellation);
    }

    /**
     * Loads an existing session, whose history the agent replays through Client::sessionUpdate().
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<LoadSessionResponse>
     */
    public function loadSession(LoadSessionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(LoadSessionRequest::METHOD, $request, LoadSessionResponse::fromArray(...), $cancellation);
    }

    /**
     * Resumes an existing session without replaying its history.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<ResumeSessionResponse>
     */
    public function resumeSession(ResumeSessionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(ResumeSessionRequest::METHOD, $request, ResumeSessionResponse::fromArray(...), $cancellation);
    }

    /**
     * Lists the sessions of the agent.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<ListSessionsResponse>
     */
    public function listSessions(ListSessionsRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(ListSessionsRequest::METHOD, $request, ListSessionsResponse::fromArray(...), $cancellation);
    }

    /**
     * Ends a session and lets the agent free what it holds.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<CloseSessionResponse>
     */
    public function closeSession(CloseSessionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(CloseSessionRequest::METHOD, $request, CloseSessionResponse::fromArray(...), $cancellation);
    }

    /**
     * Deletes a session.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<DeleteSessionResponse>
     */
    public function deleteSession(DeleteSessionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(DeleteSessionRequest::METHOD, $request, DeleteSessionResponse::fromArray(...), $cancellation);
    }

    /**
     * Runs a prompt turn, whose progress arrives through Client::sessionUpdate(); completes once the turn ends.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<PromptResponse>
     */
    public function prompt(PromptRequest $request, ?Cancellation $cancellation = null): Future
    {
        // A turn starts: should it be cancelled, the permission requests still pending in it are answered as cancelled.
        $this->turns[$request->sessionId] = new DeferredCancellation();

        return $this->request(PromptRequest::METHOD, $request, PromptResponse::fromArray(...), $cancellation);
    }

    /**
     * Switches the mode of a session to one of its advertised modes.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<SetSessionModeResponse>
     */
    public function setSessionMode(SetSessionModeRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(SetSessionModeRequest::METHOD, $request, SetSessionModeResponse::fromArray(...), $cancellation);
    }

    /**
     * Sets one configuration option of a session and returns every option with its current value.
     *
     * @param ?Cancellation $cancellation requested, it sends $/cancel_request to the agent and fails the future
     *                                    with a CancelledException
     *
     * @return Future<SetSessionConfigOptionResponse>
     */
    public function setSessionConfigOption(SetSessionConfigOptionRequest $request, ?Cancellation $cancellation = null): Future
    {
        return $this->request(SetSessionConfigOptionRequest::METHOD, $request, SetSessionConfigOptionResponse::fromArray(...), $cancellation);
    }

    /**
     * Asks the agent to end the running turn of a session; it is never answered. Every permission request still pending
     * in the turn is answered with the `cancelled` outcome, as the protocol requires, and the cancellation given to
     * Client::requestPermission() is requested, so a client waiting for the user stops waiting.
     */
    public function cancel(CancelNotification $notification): void
    {
        // The turn is cancelled before the notification is written, since that write waits for the agent to read:
        // from now on a permission still pending is answered as cancelled, whatever the client answers meanwhile.
        $this->turn($notification->sessionId)->cancel();
        DtoBinding::notify($this->connection, CancelNotification::METHOD, $notification);
    }

    /**
     * Registers every method of the client.
     */
    private function register(): void
    {
        $client = $this->client;

        $this->connection->register(SessionNotification::METHOD, DtoBinding::answerNotification(SessionNotification::fromArray(...), $client->sessionUpdate(...)));
        $this->connection->register(RequestPermissionRequest::METHOD, $this->answerPermission());
        $this->connection->register(ReadTextFileRequest::METHOD, DtoBinding::answer(ReadTextFileRequest::fromArray(...), $client->readTextFile(...)));
        $this->connection->register(WriteTextFileRequest::METHOD, DtoBinding::answer(WriteTextFileRequest::fromArray(...), $client->writeTextFile(...)));
        $this->connection->register(CreateTerminalRequest::METHOD, DtoBinding::answer(CreateTerminalRequest::fromArray(...), $client->createTerminal(...)));
        $this->connection->register(TerminalOutputRequest::METHOD, DtoBinding::answer(TerminalOutputRequest::fromArray(...), $client->terminalOutput(...)));
        $this->connection->register(WaitForTerminalExitRequest::METHOD, DtoBinding::answerCancellable(WaitForTerminalExitRequest::fromArray(...), $client->waitForTerminalExit(...)));
        $this->connection->register(KillTerminalRequest::METHOD, DtoBinding::answer(KillTerminalRequest::fromArray(...), $client->killTerminal(...)));
        $this->connection->register(ReleaseTerminalRequest::METHOD, DtoBinding::answer(ReleaseTerminalRequest::fromArray(...), $client->releaseTerminal(...)));
        $this->connection->register(CreateElicitationRequest::METHOD, DtoBinding::answerCancellable(CreateElicitationRequest::fromArray(...), $client->createElicitation(...)));
        $this->connection->register(CompleteElicitationNotification::METHOD, DtoBinding::answerNotification(CompleteElicitationNotification::fromArray(...), $client->completeElicitation(...)));
    }

    /**
     * Answers a permission request with what the client returns for it, unless the turn of the request is cancelled
     * first: the protocol requires the `cancelled` outcome for a permission request still pending then, whatever the
     * client would answer. The client gets the cancellations of both the request and the turn, so it stops waiting.
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    private function answerPermission(): callable
    {
        return function (array $params, Cancellation $cancellation): array {
            $request = DtoBinding::build(RequestPermissionRequest::fromArray(...), $params);
            $turn = $this->turn($request->sessionId)->getCancellation();

            if ($turn->isRequested()) {
                // The turn was cancelled before the request arrived: the user is not asked.
                return DtoBinding::payload(new RequestPermissionResponse(new Cancelled()));
            }

            /** @var DeferredFuture<RequestPermissionResponse> $required */
            $required = new DeferredFuture();
            // Let go once the request is answered: a turn may hold many requests, each with its own.
            $subscription = $turn->subscribe(static function () use ($required): void {
                $required->complete(new RequestPermissionResponse(new Cancelled()));
            });

            try {
                $answer = async(fn (): RequestPermissionResponse => $this->client->requestPermission($request, new CompositeCancellation($cancellation, $turn)));

                return DtoBinding::payload(awaitFirst([$answer, $required->getFuture()]));
            } finally {
                $turn->unsubscribe($subscription);
            }
        };
    }

    /**
     * The cancellation of the prompt turn of a session: requested by cancel(), it reaches the permission requests of
     * the turn. A session never prompted through this connection gets a turn of its own, which is not cancelled.
     */
    private function turn(string $sessionId): DeferredCancellation
    {
        return $this->turns[$sessionId] ??= new DeferredCancellation();
    }

    /**
     * Sends a request built from a DTO and builds the typed response from the result.
     *
     * @template TResponse of object
     *
     * @param callable(array<string, mixed>): TResponse $build
     * @param ?Cancellation                             $cancellation requested, it sends $/cancel_request to the agent
     *                                                                and fails the future with a CancelledException
     *
     * @return Future<TResponse>
     */
    private function request(string $method, \JsonSerializable $request, callable $build, ?Cancellation $cancellation): Future
    {
        return DtoBinding::request($this->connection, $method, $request, $build, $cancellation);
    }
}
