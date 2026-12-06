<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableBuffer;
use Amp\Future;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Ineersa\AcpSdk\Transport\Transport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * One connection together with the raw end of the pipe a test plays the peer on.
 *
 * Everything runs in the event loop: call these methods from a closure given to Loop::run().
 *
 * Built with a bind callable, the peer holds the AgentConnection or the ClientConnection it builds over the
 * transport instead, and `connection` is the connection underneath it.
 */
final class Peer
{
    private readonly Pipe $toConnection;

    private readonly StreamTransport $answers;

    /**
     * The connection under test, or the one underneath the AgentConnection under test.
     */
    public readonly Connection $connection;

    /**
     * The AgentConnection under test, when the peer was built around one.
     */
    public readonly ?AgentConnection $agent;

    /**
     * The ClientConnection under test, when the peer was built around one.
     */
    public readonly ?ClientConnection $client;

    /**
     * @param (callable(Transport): (AgentConnection|ClientConnection))|null $bind   builds the typed connection under test over the transport
     * @param LoggerInterface                                                $logger receives what the bare connection cannot answer
     */
    public function __construct(?callable $bind = null, LoggerInterface $logger = new NullLogger())
    {
        $this->toConnection = new Pipe(1 << 20);
        $fromConnection = new Pipe(1 << 20);
        $transport = new StreamTransport($this->toConnection->getSource(), $fromConnection->getSink());
        $bound = null === $bind ? null : $bind($transport);
        $this->agent = $bound instanceof AgentConnection ? $bound : null;
        $this->client = $bound instanceof ClientConnection ? $bound : null;
        $this->connection = $bound?->connection() ?? new Connection($transport, $logger);
        $this->answers = new StreamTransport($fromConnection->getSource(), new WritableBuffer());
    }

    /**
     * A peer around an AgentConnection bound to the agent the factory builds with it.
     *
     * @template TAgent of Agent
     *
     * @param callable(AgentConnection): TAgent $agent
     *
     * @return array{self, TAgent}
     */
    public static function forAgent(callable $agent, ?LoggerInterface $logger = null): array
    {
        /** @var \ArrayObject<string, TAgent> $created */
        $created = new \ArrayObject();
        $peer = new self(
            static fn (Transport $transport): AgentConnection => new AgentConnection(
                static function (AgentConnection $connection) use ($agent, $created): Agent {
                    return $created['agent'] = $agent($connection);
                },
                $transport,
                $logger ?? new NullLogger(),
            ),
        );
        /** @var TAgent|null $instance */
        $instance = $created['agent'] ?? null;

        if (!$instance instanceof Agent) {
            throw new \LogicException('The agent was not created.');
        }

        return [$peer, $instance];
    }

    /**
     * A peer around a ClientConnection bound to the client the factory builds with it.
     *
     * @template TClient of Client
     *
     * @param callable(ClientConnection): TClient $client
     *
     * @return array{self, TClient}
     */
    public static function forClient(callable $client, ?LoggerInterface $logger = null): array
    {
        /** @var \ArrayObject<string, TClient> $created */
        $created = new \ArrayObject();
        $peer = new self(
            static fn (Transport $transport): ClientConnection => new ClientConnection(
                static function (ClientConnection $connection) use ($client, $created): Client {
                    return $created['client'] = $client($connection);
                },
                $transport,
                $logger ?? new NullLogger(),
            ),
        );
        /** @var TClient|null $instance */
        $instance = $created['client'] ?? null;

        if (!$instance instanceof Client) {
            throw new \LogicException('The client was not created.');
        }

        return [$peer, $instance];
    }

    /**
     * Starts reading for the connection.
     *
     * @return Future<mixed> completes when the connection has closed
     */
    public function start(): Future
    {
        return async(($this->agent ?? $this->client ?? $this->connection)->run(...));
    }

    /**
     * Feeds raw text to the connection's input.
     */
    public function write(string $text): void
    {
        $this->toConnection->getSink()->write($text);
    }

    public function sendLine(string $line): void
    {
        $this->write($line."\n");
    }

    /**
     * Waits for the next line the connection writes and returns it without the newline.
     */
    public function receiveLine(): ?string
    {
        return $this->answers->receive();
    }

    /**
     * Waits for the next line the connection writes, failing when the connection ends before writing it.
     */
    public function nextLine(): string
    {
        return $this->receiveLine() ?? throw new \RuntimeException('The connection ended without writing the expected line.');
    }

    /**
     * Ends the connection's input, as a peer that closes its end does.
     */
    public function closeInput(): void
    {
        $this->toConnection->getSink()->end();
    }

    /**
     * Runs a connection with the given handlers over the input and returns exactly the lines it answers.
     *
     * @param \Closure(Connection): void $register registers the handlers
     * @param LoggerInterface            $logger   receives what the connection cannot answer in detail
     */
    public static function exchange(\Closure $register, string $input, int $expectedAnswers, LoggerInterface $logger = new NullLogger()): string
    {
        return Loop::run(static function () use ($register, $input, $expectedAnswers, $logger): string {
            $peer = new self(null, $logger);
            $register($peer->connection);
            $run = $peer->start();
            $peer->write($input);
            $answers = '';
            for ($i = 0; $i < $expectedAnswers; ++$i) {
                $answers .= ($peer->receiveLine() ?? '')."\n";
            }
            $peer->connection->close();
            $run->await();

            return $answers;
        });
    }
}
