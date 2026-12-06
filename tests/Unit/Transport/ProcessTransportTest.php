<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\ByteStream\ClosedException;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Tests\Support\EndlessStream;
use Ineersa\AcpSdk\Tests\Support\GatedLogger;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MinimalClient;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\Future\awaitFirst;

/**
 * A command started as a process and talked to over its standard streams, as a client talks to the agent it runs.
 */
final class ProcessTransportTest extends TestCase
{
    /**
     * How the shell reports a process killed with SIGKILL: 128 + 9.
     */
    private const int KILLED = 137;

    protected function setUp(): void
    {
        // The processes are started, signalled and reported about the POSIX way.
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('The processes are run the POSIX way.');
        }
    }

    public function testAnAgentIsStartedAndTalkedToOverItsStandardStreams(): void
    {
        $transport = ProcessTransport::start(self::fixture('agent.php'), logger: new NullLogger());

        try {
            // The protocol version the agent negotiated down to, the session it created, how the turn ended, the
            // update the client received meanwhile, and how the agent exited once the client closed: by itself,
            // its grace period being none too short for that.
            $result = Loop::run(static fn (): array => self::talk($transport));
        } finally {
            $transport->close();
        }

        $this->assertSame([1, 'fixture', StopReason::EndTurn, 'Listing the files.', 0], $result);
    }

    public function testTheCommandMayBeGivenAsAString(): void
    {
        $transport = ProcessTransport::start(implode(' ', array_map('escapeshellarg', self::fixture('agent.php'))), logger: new NullLogger());

        try {
            $result = Loop::run(static fn (): array => self::talk($transport));
        } finally {
            $transport->close();
        }

        $this->assertSame([1, 'fixture', StopReason::EndTurn, 'Listing the files.', 0], $result);
    }

    public function testTheCommandRunsInTheDirectoryGivenWithTheEnvironmentAdded(): void
    {
        $directory = sys_get_temp_dir().'/acp-sdk-'.bin2hex(random_bytes(4));
        if (!mkdir($directory)) {
            throw new \RuntimeException('The directory for the process could not be created.');
        }
        $cwd = realpath($directory);
        // An argument a shell would make a meal of: given as an array, each argument is escaped.
        $argument = "an argument with 'quotes', \"double quotes\", \$dollar; and (parentheses)";
        $transport = ProcessTransport::start(self::fixture('agent.php', [$argument]), $directory, ['ACP_FIXTURE' => 'set'], new NullLogger());

        try {
            $info = self::ask($transport);
        } finally {
            $transport->close();
            rmdir($directory);
        }

        $this->assertSame(['cwd' => $cwd, 'environment' => 'set', 'path' => getenv('PATH') ?: null, 'argument' => $argument], $info);
    }

    public function testWithoutAnEnvironmentTheCommandInheritsTheOneOfThisProcess(): void
    {
        $transport = ProcessTransport::start(self::fixture('agent.php'), logger: new NullLogger());

        try {
            $info = self::ask($transport);
        } finally {
            $transport->close();
        }

        $this->assertSame(['cwd' => getcwd(), 'environment' => null, 'path' => getenv('PATH') ?: null, 'argument' => null], $info);
    }

    public function testWhatTheProcessWritesToItsStderrIsForwardedLineByLine(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('agent.php'), logger: $logger);

        try {
            // Read once talk() returned, which waited for the exit code: nothing is forwarded after it.
            $lines = Loop::run(static function () use ($transport, $logger): array {
                self::talk($transport, $logger);

                return self::linesOf($logger);
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(['The fixture agent is starting.', 'The fixture agent is listening.', 'The fixture agent is done.'], $lines);
        $this->assertSame(['info', 'info', 'info'], array_column($logger->records, 'level'));
        foreach ($logger->records as $record) {
            $this->assertSame('The process {pid} wrote to its stderr: {line}', $record['message']);
            $this->assertIsInt($record['context']['pid']);
        }
    }

    public function testWithoutALoggerTheStderrGoesToTheErrorLogOfPhp(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'acp-sdk-');
        if (false === $log) {
            throw new \RuntimeException('No file could be created for the error log of PHP.');
        }
        ini_set('error_log', $log);

        try {
            $transport = ProcessTransport::start(self::fixture('agent.php'));

            try {
                // exitCode() completes once the stderr of the process was forwarded whole, its last line, which
                // has no newline, included.
                Loop::run(static fn (): array => self::talk($transport));
            } finally {
                $transport->close();
            }

            $lines = file($log, \FILE_IGNORE_NEW_LINES);
        } finally {
            ini_restore('error_log');
            unlink($log);
        }

        if (false === $lines) {
            throw new \RuntimeException('The error log of PHP could not be read back.');
        }

        // The error log of PHP prefixes every line with the time at which it was written.
        $forwarded = array_map(static fn (string $line): string => (string) preg_replace('/^\[[^\]]+\] /', '', $line), $lines);
        $this->assertCount(3, $forwarded);
        preg_match('/^The process (\d+) wrote to its stderr: /', $forwarded[0], $match);
        $pid = $match[1] ?? null;
        $this->assertNotNull($pid, $forwarded[0]);
        $this->assertSame([
            'The process '.$pid.' wrote to its stderr: The fixture agent is starting.',
            'The process '.$pid.' wrote to its stderr: The fixture agent is listening.',
            'The process '.$pid.' wrote to its stderr: The fixture agent is done.',
        ], $forwarded);
    }

    public function testOnceTheProcessHasExitedItsOutputEndsThoughAProcessItStartedKeepsThePipesOpen(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('orphan.php'), logger: $logger);
        /** @var \ArrayObject<string, int> $holder */
        $holder = new \ArrayObject();

        try {
            [$lines, $exitCode, $records] = Loop::run(static function () use ($transport, $logger, $holder): array {
                // The process starts another one that inherits its pipes, and exits: the pid of that one is told first.
                $holder['pid'] = self::holderOf((string) $transport->receive());
                $exitCode = $transport->exitCode()->await();
                // Read right after the exit code, waiting for nothing: what the process left behind is complete then.
                $records = $logger->records;

                $lines = [];
                while (null !== ($line = $transport->receive())) {
                    $lines[] = $line;
                }

                return [$lines, $exitCode, $records];
            });
        } finally {
            $transport->close();
            self::end($holder['pid'] ?? null);
        }

        $this->assertSame(3, $exitCode);
        $this->assertSame(array_map(static fn (int $i): string => \sprintf('%02d %s', $i, str_repeat('x', 497)), range(0, 29)), $lines, 'What the process left in its stdout is delivered, then the reads end: the pipe is not waited for.');
        $this->assertSame(['info', 'info', 'info', 'warning'], array_column($records, 'level'), 'The stderr is forwarded whole before the exit code is reported, the end of its pipe not being waited for either.');
        $this->assertSame(['holder '.$holder['pid'], 'The exiting process is starting.', 'The exiting process is done.'], \array_slice(self::linesOf($logger), 0, 3), 'Including the last line, which the process did not end.');
    }

    public function testARequestPendingWhenTheProcessExitsFailsThoughAProcessItStartedKeepsItsOutputOpen(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('crashing.php'), logger: $logger);
        /** @var \ArrayObject<string, int> $holder */
        $holder = new \ArrayObject();

        try {
            [$failure, $exitCode, $ended] = Loop::run(static function () use ($transport, $logger, $holder): array {
                [$connection] = self::client($transport, $logger);
                $run = async($connection->run(...));
                $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

                try {
                    $connection->newSession(new NewSessionRequest('/tmp/project', []))->await();
                    $failure = null;
                } catch (\Throwable $exception) {
                    $failure = $exception;
                }

                $exitCode = $transport->exitCode()->await();
                $holder['pid'] = self::holderOf(self::linesOf($logger)[0] ?? '');

                return [$failure, $exitCode, $run->await()];
            });
        } finally {
            $transport->close();
            self::end($holder['pid'] ?? null);
        }

        $this->assertInstanceOf(ConnectionClosedException::class, $failure, 'The request fails instead of waiting for an answer the exited process will never give.');
        $this->assertSame(1, $exitCode);
        $this->assertNull($ended, 'The run of the connection ends.');
    }

    public function testALoggerThatFailsDoesNotKeepTheTransportFromWorking(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @param string              $level
             * @param array<string,mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('The log sink is down.');
            }
        };
        $transport = ProcessTransport::start(self::fixture('agent.php'), logger: $logger);

        try {
            $result = Loop::run(static fn (): array => self::talk($transport));
        } finally {
            $transport->close();
        }

        $this->assertSame([1, 'fixture', StopReason::EndTurn, 'Listing the files.', 0], $result);
    }

    public function testAProcessMayWriteMoreToItsStderrThanAPipeHoldsWhileItIsTalkedTo(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('noisy.php'), logger: $logger);

        try {
            [$ready, $answer, $exitCode, $lines] = Loop::run(static function () use ($transport, $logger): array {
                // The process announces itself only once it has written everything: a process whose stderr pipe
                // is full stops writing, and so never gets there.
                $ready = $transport->receive();
                $transport->send('ping');
                $answer = $transport->receive();
                $transport->close();

                // Read right after the exit code: every line is forwarded by then.
                return [$ready, $answer, $transport->exitCode()->await(), self::linesOf($logger)];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(['ready', 'ping', 0], [$ready, $answer, $exitCode]);
        $this->assertCount(5000, $lines);
        $this->assertSame([str_repeat('x', 100)], array_values(array_unique($lines)));
    }

    public function testAProcessThatOutlivesItsInputIsKilledOnceItsGracePeriodHasPassed(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('stubborn.php'), logger: $logger, exitGrace: 0.0);

        try {
            [$ready, $exitCode] = Loop::run(static function () use ($transport): array {
                $ready = $transport->receive();
                // Ends its input, which this process ignores: having no grace period, it is killed.
                $transport->close();

                // Read right after the exit code: the exit is reported by then.
                return [$ready, $transport->exitCode()->await()];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(['ready', self::KILLED], [$ready, $exitCode]);
        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'The process {pid} ended with the exit code {code}.',
                'context' => ['pid' => $logger->records[0]['context']['pid'], 'code' => self::KILLED],
            ],
        ], $logger->records);
    }

    public function testACommandThatCannotRunReportsItOnItsStderrAndEndsWithAFailure(): void
    {
        $command = 'acp-sdk-no-such-command-'.bin2hex(random_bytes(4));
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start([$command], logger: $logger);

        try {
            [$received, $exitCode] = Loop::run(static function () use ($transport): array {
                $received = $transport->receive();

                // Read right after the exit code: the stderr and the exit are reported by then.
                return [$received, $transport->exitCode()->await()];
            });
        } finally {
            $transport->close();
        }

        $this->assertNull($received, 'Nothing comes out of a command that does not run.');
        $this->assertSame(127, $exitCode);
        $reports = array_values(array_filter($logger->records, static fn (array $record): bool => 'info' === $record['level']));
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record['level']));
        $this->assertCount(1, $reports);
        $this->assertStringContainsString($command, (string) $reports[0]['context']['line']);
        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'The process {pid} ended with the exit code {code}.',
                'context' => ['pid' => $reports[0]['context']['pid'], 'code' => 127],
            ],
        ], $warnings);
    }

    public function testAClosedTransportReadsNothingMoreAndRefusesToWrite(): void
    {
        $transport = ProcessTransport::start(self::fixture('stubborn.php'), logger: new NullLogger(), exitGrace: 0.0);

        try {
            [$ready, $received, $failure, $exitCode] = Loop::run(static function () use ($transport): array {
                $ready = $transport->receive();
                $transport->close();
                $received = $transport->receive();

                try {
                    $transport->send('ping');
                    $failure = null;
                } catch (\Throwable $exception) {
                    $failure = $exception;
                }

                return [$ready, $received, $failure, $transport->exitCode()->await()];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame('ready', $ready);
        $this->assertNull($received);
        $this->assertInstanceOf(ClosedException::class, $failure);
        $this->assertSame(self::KILLED, $exitCode);
    }

    public function testACarriageReturnEndsALineOfStderrToo(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('progress.php'), logger: $logger);

        try {
            [$exitCode, $lines] = Loop::run(static function () use ($transport, $logger): array {
                // Written in one go, so it comes in one read: each state of the progress is a line of its own.
                $logger->recorded(6)->await();
                $transport->close();

                return [$transport->exitCode()->await(), self::linesOf($logger)];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame(['Downloading 10%', 'Downloading 50%', 'Downloading 100%', 'done', '', 'bye'], $lines);
    }

    public function testALineOfStderrEndedByACarriageReturnIsNotEndedAgainByANewlineReadLater(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('paused.php'), logger: $logger);

        try {
            [$done, $exitCode, $lines] = Loop::run(static function () use ($transport, $logger): array {
                // The process ends a line with a carriage return and waits: it is forwarded before the rest is written.
                $logger->recorded(1)->await();
                $transport->send('go');
                $done = $transport->receive();

                return [$done, $transport->exitCode()->await(), self::linesOf($logger)];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(['done', 0], [$done, $exitCode]);
        $this->assertSame(['first', 'second'], $lines, 'The "\r\n" split over two reads ends one line.');
    }

    public function testALineOfStderrTheProcessNeverEndsIsForwardedInPieces(): void
    {
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('rambling.php'), logger: $logger);

        try {
            [$ready, $exitCode, $lines] = Loop::run(static function () use ($transport, $logger): array {
                // The announcement comes once the long line was read: a process whose stderr pipe is full stops writing.
                $ready = $transport->receive();
                $transport->close();

                return [$ready, $transport->exitCode()->await(), self::linesOf($logger)];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(['ready', 0], [$ready, $exitCode]);
        $this->assertSame([], array_filter($lines, static fn (string $piece): bool => '' !== trim($piece, 'x')), 'Nothing but the long line is forwarded.');
        $this->assertSame([65536, 65536, 65536, 13392], array_map(\strlen(...), $lines), 'The long line is forwarded in pieces of the longest length kept whole, none of it dropped.');
    }

    public function testALoggerThatTakesItsTimeIsGivenTheLinesInOrderAndTheExitCodeWaitsForIt(): void
    {
        $logger = new GatedLogger();
        $transport = ProcessTransport::start(self::fixture('burst.php'), logger: $logger);

        try {
            [$exitCode, $letThrough, $first] = Loop::run(static function () use ($transport, $logger): array {
                // Three lines came at once while the process runs: the logger holds the first of them.
                $logger->given(1)->await();
                $transport->send('go');

                // The process exited and left its last line, which is when its output ends, so the exit code is about
                // to be given. It is raced against the next turn of the loop, which it loses: the logger holds a line.
                $ended = null === $transport->receive();
                $exit = $transport->exitCode()->map(static fn (): string => 'exit');
                $first = $ended ? awaitFirst([$exit, async(static fn (): string => 'loop')]) : 'the output did not end';

                $logger->open();

                return [$transport->exitCode()->await(), $logger->letThrough, $first];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame('loop', $first, 'The exit code is given once the logger has every line, not before.');
        $this->assertSame(0, $exitCode);
        $this->assertSame(['one', 'two', 'three', 'bye'], $letThrough, 'The lines reach the logger in the order they were written, the last one included.');
    }

    public function testOnceTheProcessHasExitedNoMoreThanABoundedAmountOfStderrIsReadThoughAProcessItStartedKeepsWritingToIt(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<int> the bytes of every line of stderr given, the other process writing nothing but zeros */
            public array $bytes = [];

            /**
             * @param string              $level
             * @param array<string,mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $line = $context['line'] ?? null;

                if ('info' === $level && \is_string($line)) {
                    $this->bytes[] = \strlen($line);
                }
            }
        };
        $pidFile = tempnam(sys_get_temp_dir(), 'acp-sdk-flooding-');
        $transport = ProcessTransport::start(self::fixture('flooding.php', [$pidFile]), logger: $logger);

        try {
            [$exitCode, $readPast] = Loop::run(static function () use ($transport, $logger): array {
                // The process is about to exit: what the logger is given from here on was read past that.
                $transport->receive();
                $before = array_sum($logger->bytes);

                return [$transport->exitCode()->await(), array_sum($logger->bytes) - $before];
            });
        } finally {
            $transport->close();
            self::end((int) file_get_contents($pidFile));
            unlink($pidFile);
        }

        $this->assertSame(3, $exitCode, 'The exit code is given though the other process writes on.');
        $this->assertLessThanOrEqual(1048576 + 3 * 65536, $readPast, 'Past the exit, at most what the process could leave in the pipe is read, and a chunk or two in flight: the other process is not waited for.');
    }

    public function testOnceTheProcessHasExitedTheStderrIsReadUpToABoundOnly(): void
    {
        // Whatever writes to the stderr past that, the exit code is given: the event loop is not kept reading for good.
        $this->assertTrue(stream_wrapper_register(EndlessStream::SCHEME, EndlessStream::class));
        $marker = tempnam(sys_get_temp_dir(), 'acp-sdk-marker-');
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start(self::fixture('eofmarker.php', [$marker]), logger: $logger);
        $stderr = new \ReflectionProperty($transport, 'stderr');
        $watcher = new \ReflectionProperty($transport, 'stderrWatcher');
        $endless = fopen(EndlessStream::SCHEME.'://stderr', 'r');

        if (false === $endless) {
            $this->fail('The endless stream could not be opened.');
        }

        try {
            $exitCode = Loop::run(static function () use ($transport, $stderr, $watcher, $endless): int {
                // The stderr of the transport becomes a stream that never runs empty, before the process exits.
                EventLoop::disable((string) $watcher->getValue($transport));
                $stderr->setValue($transport, $endless);
                $transport->close();

                return $transport->exitCode()->await();
            });

            // Told first, then what was read: the warning, then the pieces of the line no one ends.
            $pieces = array_map(static fn (array $record): string => (string) ($record['context']['line'] ?? ''), \array_slice($logger->records, 1));
            $this->assertSame(0, $exitCode, 'The exit code is given, the event loop not being kept reading for good.');
            $this->assertSame('warning', $logger->records[0]['level'], 'What came beyond the bound is reported as not forwarded.');
            $this->assertSame([65536], array_unique(array_map(\strlen(...), $pieces)), 'Up to a mebibyte is read, in pieces of the longest line kept whole.');
            $this->assertSame(1048576, array_sum(array_map(\strlen(...), $pieces)));
            $this->assertLessThanOrEqual(1048576 + 8192, EndlessStream::$read, 'One read more than the bound tells there was more: a stream wrapper reads that in one chunk.');
        } finally {
            $transport->close();
            fclose($endless);
            stream_wrapper_unregister(EndlessStream::SCHEME);
            unlink($marker);
        }
    }

    public function testATransportDroppedWhileItsProcessRunsEndsTheInputOfTheProcess(): void
    {
        $marker = tempnam(sys_get_temp_dir(), 'acp-sdk-marker-');
        /** @var \ArrayObject<string, ProcessTransport> $holder */
        $holder = new \ArrayObject();
        $holder['transport'] = ProcessTransport::start(self::fixture('eofmarker.php', [$marker]), logger: new NullLogger());

        try {
            // The exit code, once the loop has nothing left to watch: the transport was dropped without being closed.
            $exitCode = Loop::run(static function () use ($holder): int {
                $exit = $holder['transport']->exitCode();
                unset($holder['transport']);

                return $exit->await();
            });

            $this->assertSame(0, $exitCode, 'The process exited by itself once its input ended: a transport dropped is closed as it goes.');
            $this->assertStringEqualsFile($marker, 'ended');
        } finally {
            unlink($marker);
        }
    }

    public function testATransportDroppedWhileItsProcessIgnoresTheEndOfItsInputHasItKilledAfterTheGracePeriod(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'acp-sdk-pid-');
        /** @var \ArrayObject<string, ProcessTransport> $holder */
        $holder = new \ArrayObject();
        $holder['transport'] = ProcessTransport::start(self::fixture('pidfile.php', [$pidFile]), logger: new NullLogger(), exitGrace: 0.0);

        try {
            // The exit code, once the loop has nothing left to watch: no timer outlived the process.
            $exitCode = Loop::run(static function () use ($holder): int {
                // Told its pid first: the process is up.
                $holder['transport']->receive();
                $exit = $holder['transport']->exitCode();
                unset($holder['transport']);

                return $exit->await();
            });

            exec(\sprintf('kill -0 %d 2> /dev/null', (int) file_get_contents($pidFile)), $output, $status);
            $this->assertSame(self::KILLED, $exitCode, 'The process did not exit by itself: it was killed once its grace period passed.');
            $this->assertSame(1, $status, 'The process is gone.');
        } finally {
            self::end((int) file_get_contents($pidFile));
            unlink($pidFile);
        }
    }

    public function testTheTransportCannotBeCopied(): void
    {
        // A process that ends by itself: should the copy keep this method from its cleaning up, nothing is left running
        // to keep the event loop of a later test alive.
        $transport = ProcessTransport::start(self::fixture('ending.php'), logger: new NullLogger());

        try {
            $this->expectException(\Error::class);
            $this->expectExceptionMessage('__clone()');
            $copy = clone $transport;
            unset($copy);
        } finally {
            $transport->close();
        }
    }

    public function testANegativeGracePeriodIsRejectedBeforeAnythingIsStarted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The exit grace period must be a number of seconds that is not negative.');

        ProcessTransport::start(self::fixture('agent.php'), exitGrace: -0.5);
    }

    /**
     * A command running the fixture of the given name.
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private static function fixture(string $name, array $arguments = []): array
    {
        return [\PHP_BINARY, \dirname(__DIR__, 2).'/Fixtures/'.$name, ...$arguments];
    }

    /**
     * Talks to the agent fixture as a client does, from inside the event loop: initialize, a session, one prompt
     * turn, then close, and waits for the process to exit.
     *
     * @return array{int, string, StopReason|string|null, string|null, int} the protocol version, the session id, the stop reason, the text of the update the client received, the exit code
     */
    private static function talk(ProcessTransport $transport, ?LoggerInterface $logger = null): array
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
    private static function ask(ProcessTransport $transport): array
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
    private static function client(ProcessTransport $transport, ?LoggerInterface $logger = null): array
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
    private static function holderOf(string $line): int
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
    private static function end(?int $pid): void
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
    private static function linesOf(RecordingLogger $logger): array
    {
        return array_map(static fn (array $record): string => (string) ($record['context']['line'] ?? ''), $logger->records);
    }
}
