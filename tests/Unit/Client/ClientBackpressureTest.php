<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Client;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableBuffer;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\ObservedStream;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\delay;

/**
 * What the client does while the agent reads none of what it writes: session/cancel waits, and nothing may wait with it.
 */
final class ClientBackpressureTest extends TestCase
{
    /**
     * A permission request the agent sends for the session s1, which the client has to answer.
     */
    private const string PERMISSION = '{"jsonrpc":"2.0","id":3,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"}]}}';

    public function testAClientWaitingForTheUserIsToldTheTurnIsCancelledWhileSessionCancelStillWaitsToBeWritten(): void
    {
        [$written, $lines] = Loop::run(static function (): array {
            $toClient = new Pipe(1 << 20);
            $fromClient = new Pipe(1 << 20);
            $output = new ObservedStream($fromClient->getSink());
            $asked = new DeferredFuture();
            $told = new DeferredFuture();
            $connection = new ClientConnection(
                static fn (ClientConnection $connection): Client => new class($connection, $asked, $told) extends Client {
                    /** @var DeferredFuture<null> */
                    private readonly DeferredFuture $asked;

                    /** @var DeferredFuture<null> */
                    private readonly DeferredFuture $told;

                    /**
                     * @param DeferredFuture<null> $asked
                     * @param DeferredFuture<null> $told
                     */
                    public function __construct(public readonly ClientConnection $connection, DeferredFuture $asked, DeferredFuture $told)
                    {
                        $this->asked = $asked;
                        $this->told = $told;
                    }

                    public function sessionUpdate(SessionNotification $notification): void
                    {
                    }

                    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
                    {
                        // A client waiting for the user, which would allow were the user ever asked to conclude.
                        $this->asked->complete(null);

                        try {
                            delay(60, cancellation: $cancellation);
                        } catch (CancelledException) {
                            $this->told->complete(null);
                        }

                        return new RequestPermissionResponse(new Selected('allow'));
                    }
                },
                new StreamTransport($toClient->getSource(), $output),
            );
            $run = async($connection->run(...));
            $answers = new StreamTransport($fromClient->getSource(), new WritableBuffer());

            // The agent reads nothing, and its pipe is full: session/cancel waits until it reads.
            async($connection->connection()->sendNotification(...), 'padding', ['x' => str_repeat('x', 2 << 20)])->ignore();
            $output->written(1)->await();
            $toClient->getSink()->write(self::PERMISSION."\n");
            $asked->getFuture()->await();
            async($connection->cancel(...), new CancelNotification('s1'))->ignore();
            // Started before this tick, cancel() has begun, and it waits for the write of session/cancel.
            Loop::tick();
            // The client waiting for the user is told without the agent reading anything.
            $told->getFuture()->await();
            $written = \count($output->writes);
            $answers->receive();
            $lines = [$answers->receive(), $answers->receive()];
            $connection->close();
            $run->await();

            return [$written, $lines];
        });

        $this->assertSame(1, $written, 'The client is told while session/cancel has not even been asked for.');
        $this->assertSame([
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":3,"result":{"outcome":{"outcome":"cancelled"}}}',
        ], $lines, 'The turn is cancelled before session/cancel is written, so the permission request still pending in it is answered as the protocol requires.');
    }
}
