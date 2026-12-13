<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\StreamException;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\ProcessTestCase;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

/**
 * A command started as a process and talked to over its standard streams, as a client talks to the agent it runs.
 */
final class ProcessTransportTest extends ProcessTestCase
{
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

    public function testALineLongerThanTheLimitGivenEndsTheReadsWithAStreamException(): void
    {
        // A line of 11 bytes and one of 12, with a limit of 11: the first is read, the second ends the reads.
        $transport = ProcessTransport::start([\PHP_BINARY, '-r', 'echo str_repeat("a", 11), "\n", str_repeat("b", 12), "\n";'], logger: new NullLogger(), maxLineLength: 11);

        try {
            [$first, $failure] = Loop::run(static function () use ($transport): array {
                $first = $transport->receive();
                try {
                    $transport->receive();
                } catch (StreamException $failure) {
                    return [$first, $failure->getMessage()];
                }

                return [$first, null];
            });
        } finally {
            $transport->close();
        }

        $this->assertSame(str_repeat('a', 11), $first);
        $this->assertSame('A line of 12 bytes exceeds the maximum line length of 11 bytes.', $failure);
    }

    public function testALimitThatIsNotPositiveIsRejectedBeforeAnythingIsStarted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum line length must be a positive number of bytes, got 0.');

        ProcessTransport::start(self::fixture('agent.php'), maxLineLength: 0);
    }
}
