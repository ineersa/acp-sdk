<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\ByteStream\StreamException;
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
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * An agent on stdio() with the limit its second argument gives, answering `initialize` with what display_errors
     * is once stdio() was called, after a warning raised then. Why its connection ended, when it failed, it writes to
     * its stderr, and it exits with 1.
     */
    private const REPORTING_AGENT = <<<'PHP'
        require $argv[1];

        $connection = new \Ineersa\AcpSdk\JsonRpc\Connection(\Ineersa\AcpSdk\Transport\StreamTransport::stdio((int) $argv[2]));
        $connection->register('initialize', static function (): array {
            trigger_error('A warning raised after stdio().', \E_USER_WARNING);

            return ['protocolVersion' => 1, 'displayErrors' => ini_get('display_errors')];
        });
        try {
            $connection->run();
        } catch (\Throwable $e) {
            fwrite(\STDERR, 'The connection ended: '.$e->getMessage().\PHP_EOL);
            exit(1);
        }
        PHP;

    /**
     * @return iterable<string, array{string, string, bool}> display_errors as the process starts, as it is once
     *                                                       stdio() was called, and whether a warning reaches the stderr
     */
    public static function displayErrors(): iterable
    {
        yield 'on, the default of the command line' => ['1', 'stderr', true];
        yield 'stdout' => ['stdout', 'stderr', true];
        yield 'On' => ['On', 'stderr', true];
        yield 'stderr' => ['stderr', 'stderr', true];
        yield 'off' => ['0', '0', false];
    }

    #[DataProvider('displayErrors')]
    public function testAfterStdioPhpReportsNothingToTheStandardOutput(string $given, string $after, bool $onStderr): void
    {
        [$exit, $output, $errors] = Loop::run(static function () use ($given): array {
            $logger = new RecordingLogger();
            // Errors are not logged, so that what PHP reports reaches the stderr only by being displayed there.
            $transport = ProcessTransport::start(self::script(self::REPORTING_AGENT, ['-d', 'display_errors='.$given, '-d', 'log_errors=0'], [(string) StreamTransport::DEFAULT_MAX_LINE_LENGTH]), logger: $logger);
            $transport->send('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
            // The warning is raised before the answer is written: displayed on the output, it would come first.
            $output = $transport->receive();
            // The input ends, as it does once a client is done with the agent, which exits then.
            $transport->close();
            $exit = $transport->exitCode()->await();

            return [$exit, $output, implode("\n", self::linesOf($logger))];
        });

        $this->assertSame(0, $exit, $errors);
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"displayErrors":"'.$after.'"}}', $output, 'The output carries the answer alone.');
        if ($onStderr) {
            $this->assertStringContainsString('A warning raised after stdio().', $errors);
        } else {
            $this->assertStringNotContainsString('A warning raised after stdio().', $errors);
        }
    }

    public function testStdioReadsALineUpToTheLimitItIsGivenAndEndsOnALongerOne(): void
    {
        $limit = StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1024;
        // A request one byte longer than the default limit, and a line one byte longer than the limit given.
        $request = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"padding":"';
        $request .= str_repeat('a', StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1 - \strlen($request) - 3).'"}}';
        $tooLong = str_repeat('b', $limit + 1);

        [$exit, $output, $errors] = Loop::run(static function () use ($limit, $request, $tooLong): array {
            $logger = new RecordingLogger();
            // The default memory_limit of PHP, which a line of the default limit fits once buffered and decoded.
            $transport = ProcessTransport::start(self::script(self::REPORTING_AGENT, ['-d', 'memory_limit=128M', '-d', 'display_errors=0', '-d', 'log_errors=0'], [(string) $limit]), logger: $logger);
            $transport->send($request);
            $output = [$transport->receive()];
            try {
                $transport->send($tooLong);
            } catch (StreamException) {
                // The agent may stop reading, and exit, before the whole line was written to it: that is the case.
            }
            // What the agent wrote to its output before it exited is read to its end.
            while (null !== ($line = $transport->receive())) {
                $output[] = $line;
            }
            $exit = $transport->exitCode()->await();
            $transport->close();

            return [$exit, $output, self::linesOf($logger)];
        });

        $this->assertSame(\strlen($request), StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1);
        $this->assertSame(['{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"displayErrors":"0"}}'], $output, 'The longer request was answered, and nothing else reached the output.');
        $this->assertSame(1, $exit);
        // What the agent wrote to its stderr, then the report of its exit code, which has no line of its own.
        $this->assertSame([\sprintf('The connection ended: A line of %d bytes exceeds the maximum line length of %d bytes.', $limit + 1, $limit), ''], $errors);
    }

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
     * @param list<string> $options   for PHP
     * @param list<string> $arguments for the code, after the autoloader
     *
     * @return list<string>
     */
    private static function script(string $code, array $options = [], array $arguments = []): array
    {
        return [\PHP_BINARY, ...$options, '-r', $code, '--', \dirname(__DIR__, 3).'/vendor/autoload.php', ...$arguments];
    }
}
