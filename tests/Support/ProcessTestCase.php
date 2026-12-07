<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * What the tests of a process transport share: the fixtures they start, and talking to the agent fixture as a client does.
 */
abstract class ProcessTestCase extends TestCase
{
    /**
     * How the shell reports a process killed with SIGKILL: 128 + 9.
     */
    public const int KILLED = 137;

    protected function setUp(): void
    {
        // The processes are started, signalled and reported about the POSIX way.
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('The processes are run the POSIX way.');
        }
    }

    /**
     * A command running the fixture of the given name.
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    protected static function fixture(string $name, array $arguments = []): array
    {
        return [\PHP_BINARY, \dirname(__DIR__).'/Fixtures/'.$name, ...$arguments];
    }

    /**
     * Talks to the agent fixture as a client does, from inside the event loop: initialize, a session, one prompt
     * turn, then close, and waits for the process to exit.
     *
     * @return array{int, string, StopReason|string|null, string|null, int} the protocol version, the session id, the stop reason, the text of the update the client received, the exit code
     */
    protected static function talk(ProcessTransport $transport, ?LoggerInterface $logger = null): array
    {
        [$connection, $client] = self::client($transport, $logger);
        $run = async($connection->run(...));
        $initialized = $connection->initialize(new InitializeRequest(7, new ClientCapabilities()))->await();
        $session = $connection->newSession(new NewSessionRequest('/tmp/project', []))->await();
        $response = $connection->prompt(new PromptRequest($session->sessionId, [new Text('list the files')]))->await();
        $connection->close();
        $run->await();

        $update = ($client->updates[0] ?? null)?->update;

        return [
            $initialized->protocolVersion,
            $session->sessionId,
            $response->stopReason,
            $update instanceof AgentMessageChunk && $update->content instanceof Text ? $update->content->text : null,
            $transport->exitCode()->await(),
        ];
    }

    /**
     * Asks the agent fixture where and how it runs, and waits for it to exit.
     *
     * @return array<string, mixed>
     */
    protected static function ask(ProcessTransport $transport): array
    {
        $info = Loop::run(static function () use ($transport): mixed {
            [$connection] = self::client($transport);
            $run = async($connection->run(...));
            $info = $connection->connection()->sendRequest('fixture/info', [])->await();
            $connection->close();
            $run->await();
            $transport->exitCode()->await();

            return $info;
        });
        if (!\is_array($info)) {
            throw new \LogicException('The fixture described itself with something else than an object.');
        }

        return $info;
    }

    /**
     * @return array{ClientConnection, MinimalClient}
     */
    protected static function client(ProcessTransport $transport, ?LoggerInterface $logger = null): array
    {
        /** @var \ArrayObject<string, MinimalClient> $created */
        $created = new \ArrayObject();
        $connection = new ClientConnection(
            static function (ClientConnection $connection) use ($created): Client {
                return $created['client'] = new MinimalClient($connection);
            },
            $transport,
            $logger ?? new NullLogger(),
        );

        return [$connection, $created['client'] ?? throw new \LogicException('The client was not created.')];
    }

    /**
     * The pid a fixture told on its first line, of the process it started to keep its pipes open.
     */
    protected static function holderOf(string $line): int
    {
        preg_match('/^holder (\d+)$/', $line, $match);
        $pid = isset($match[1]) ? (int) $match[1] : null;
        if (null === $pid) {
            throw new \LogicException('The fixture told no pid: '.$line);
        }

        return $pid;
    }

    /**
     * Ends the process a fixture started to keep its pipes open, so that the test leaves nothing behind.
     */
    protected static function end(?int $pid): void
    {
        // No pid was told: then there is nothing to end. The pid 0 would mean every process of the group of this one.
        if (null !== $pid && 0 < $pid) {
            exec(\sprintf('kill -9 %d 2> /dev/null', $pid));
        }
    }

    /**
     * The lines the stderr of the process was forwarded as.
     *
     * @return list<string>
     */
    protected static function linesOf(RecordingLogger $logger): array
    {
        return array_map(static fn (array $record): string => (string) ($record['context']['line'] ?? ''), $logger->records);
    }
}
