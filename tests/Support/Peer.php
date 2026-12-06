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
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;

use function Amp\async;

/**
 * One connection together with the raw end of the pipe a test plays the peer on.
 *
 * Everything runs in the event loop: call these methods from a closure given to Loop::run().
 */
final class Peer
{
    private readonly Pipe $toConnection;

    private readonly StreamTransport $answers;

    public readonly Connection $connection;

    public function __construct()
    {
        $this->toConnection = new Pipe(1 << 20);
        $fromConnection = new Pipe(1 << 20);
        $this->connection = new Connection(new StreamTransport($this->toConnection->getSource(), $fromConnection->getSink()));
        $this->answers = new StreamTransport($fromConnection->getSource(), new WritableBuffer());
    }

    /**
     * Starts reading for the connection.
     *
     * @return Future<mixed> completes when the connection has closed
     */
    public function start(): Future
    {
        return async($this->connection->run(...));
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
     */
    public static function exchange(\Closure $register, string $input, int $expectedAnswers): string
    {
        return Loop::run(static function () use ($register, $input, $expectedAnswers): string {
            $peer = new self();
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
