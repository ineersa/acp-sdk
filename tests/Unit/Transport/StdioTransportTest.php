<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\ProcessTestCase;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * StreamTransport::stdio() in a process of its own, where the standard streams are what they are.
 */
final class StdioTransportTest extends ProcessTestCase
{
    /**
     * A pipe, which is what the standard streams of a process started with pipes are: its type bits, in octal.
     */
    private const string PIPE = '10000';

    /**
     * An agent answering `initialize`, which exits once its input ends.
     */
    private const AGENT = <<<'PHP'
        require $argv[1];

        $connection = new \Ineersa\AcpSdk\JsonRpc\Connection(\Ineersa\AcpSdk\Transport\StreamTransport::stdio());
        $connection->register('initialize', static fn (): array => ['protocolVersion' => 1]);
        \Amp\async($connection->run(...));
        \Revolt\EventLoop::run();
        PHP;

    /**
     * An agent that closes its connection by itself, its input staying open.
     */
    private const CLOSING_AGENT = <<<'PHP'
        require $argv[1];

        $connection = new \Ineersa\AcpSdk\JsonRpc\Connection(\Ineersa\AcpSdk\Transport\StreamTransport::stdio());
        \Amp\async(function () use ($connection): void {
            \Amp\async($connection->run(...));
            // Queued after the reading, this runs once it began.
            \Revolt\EventLoop::defer($connection->close(...));
        });
        \Revolt\EventLoop::run();
        PHP;

    public function testStdioServesARequestPipedToTheProcess(): void
    {
        [$exit, $output, $errors] = Loop::run(static function (): array {
            $logger = new RecordingLogger();
            $transport = ProcessTransport::start(self::script(self::AGENT), logger: $logger);
            $transport->send('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
            $output = $transport->receive();
            // The input ends, as it does once a client is done with the agent, which exits then.
            $transport->close();
            $exit = $transport->exitCode()->await();

            return [$exit, $output, implode("\n", self::linesOf($logger))];
        });

        $this->assertSame(0, $exit, $errors);
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1}}', $output);
    }

    public function testStdioExitsWhenTheConnectionIsClosedWhileTheInputStaysOpen(): void
    {
        [$exit, $output, $errors] = Loop::run(static function (): array {
            $logger = new RecordingLogger();
            // Nothing is written to the agent, and its input is not ended: it closes its connection by itself.
            $transport = ProcessTransport::start(self::script(self::CLOSING_AGENT), logger: $logger);
            $output = $transport->receive();
            $exit = $transport->exitCode()->await();
            $transport->close();

            return [$exit, $output, implode("\n", self::linesOf($logger))];
        });

        $this->assertSame(0, $exit, $errors);
        $this->assertNull($output, 'The agent closed its connection before answering anything.');
    }

    public function testClosingTheTransportReleasesAWriteTheOutputDoesNotTakeAndLetsTheProcessEnd(): void
    {
        $exit = Loop::run(static function (): int {
            // The output of the agent is never read: its answer of a mebibyte does not fit what the pipe holds, and
            // the agent closes its connection while that answer waits for the output.
            $transport = ProcessTransport::start(self::fixture('wordy.php'), logger: new NullLogger(), exitGrace: 0.0);
            $transport->send('{"jsonrpc":"2.0","id":1,"method":"big"}');
            $exit = $transport->exitCode()->await();
            $transport->close();

            return $exit;
        });

        $this->assertSame(0, $exit, 'Told to stop while its big answer waited for the output, the agent released that write on closing and ended by itself.');
    }

    public function testAnAgentWhoseClientGoesAwayWhileAPromptRunsKeepsItsStandardDescriptorsAndEndsCleanly(): void
    {
        $marker = tempnam(sys_get_temp_dir(), 'acp-abandoned-');
        if (false === $marker) {
            $this->fail('No temporary file could be created for the agent to describe itself in.');
        }
        unlink($marker);

        try {
            [$exit, $records, $descriptors] = Loop::run(static function () use ($marker): array {
                $logger = new RecordingLogger();
                $transport = ProcessTransport::start(self::fixture('abandoned.php'), environment: ['ACP_MARKER' => $marker], logger: $logger, exitGrace: 1.0);
                $told = new DeferredFuture();
                $client = new ClientConnection(
                    static fn (ClientConnection $connection): Client => new class($told) extends Client {
                        /** @var DeferredFuture<null> */
                        private readonly DeferredFuture $told;

                        /** @param DeferredFuture<null> $told */
                        public function __construct(DeferredFuture $told)
                        {
                            $this->told = $told;
                        }

                        public function sessionUpdate(SessionNotification $notification): void
                        {
                            if (!$this->told->isComplete()) {
                                $this->told->complete(null);
                            }
                        }

                        public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
                        {
                            throw new \LogicException('The fixture agent asks for no permission.');
                        }
                    },
                    $transport,
                );
                $run = async($client->run(...));
                $client->initialize(new InitializeRequest(ProtocolVersion::LATEST, new ClientCapabilities()))->await();
                $client->newSession(new NewSessionRequest('/tmp/project', []))->await();
                $turn = $client->prompt(new PromptRequest('fixture', [new Text('work')]));
                // Nobody waits for the answer of a prompt whose client goes away.
                $turn->ignore();
                $told->getFuture()->await();

                // The client goes away while the turn runs: the ends of both of its pipes close, so the answer the
                // agent gives its cancelled prompt meets an output nobody reads anymore.
                $transport->close();
                $exit = $transport->exitCode()->await();
                $client->close();
                $run->await();
                $descriptors = is_file($marker) ? json_decode((string) file_get_contents($marker), true, flags: \JSON_THROW_ON_ERROR) : null;

                return [$exit, $logger->records, $descriptors];
            });
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
        }

        $this->assertSame(0, $exit, 'Its client gone while its turn ran, the agent ended by itself.');
        $this->assertSame([], $records, 'The agent wrote nothing to its stderr.');
        $this->assertSame(
            ['cancelled' => true, 'input' => self::PIPE, 'output' => self::PIPE],
            $descriptors,
            'The agent answered its cancelled prompt into an output nobody reads, and its standard descriptors are the pipes they were: the transport does not own them, so it closed neither on the failed write.',
        );
    }

    /**
     * A command running agent code, with the autoloader of this project.
     *
     * @return list<string>
     */
    private static function script(string $code): array
    {
        return [\PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 3).'/vendor/autoload.php'];
    }
}
