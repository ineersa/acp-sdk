<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Tests\Support\GatedLogger;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\ProcessTestCase;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * How the process of a transport ends: what is delivered before its exit code is given, and what a transport that is
 * closed or dropped does to a process still running.
 */
final class ProcessTransportExitTest extends ProcessTestCase
{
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

    public function testATransportDroppedWhileItsLoggerStillHoldsALineEndsItsProcessAndKeepsForwardingItsStderr(): void
    {
        [$destroyed, $exit, $forwarded] = Loop::run(static function (): array {
            $logger = new GatedLogger();
            $transport = ProcessTransport::start(self::fixture('greeting.php'), logger: $logger);
            $exit = $transport->exitCode();
            $kept = \WeakReference::create($transport);

            // The logger is handed the line and holds it: the handing of it is what keeps running.
            $logger->given(1)->await();
            unset($transport);
            $destroyed = null === $kept->get();
            $logger->open();

            return [$destroyed, $exit->await(), $logger->letThrough];
        });

        $this->assertTrue($destroyed, 'The transport is gone though its logger still holds a line: that line holds the handing of it, not the transport.');
        $this->assertSame(0, $exit, 'Dropped, the transport ended the input of its process, which exits by itself.');
        $this->assertSame(['started'], $forwarded, 'What the process wrote to its stderr is forwarded all the same, the transport being gone.');
    }

    public function testATransportDroppedBeforeItsProcessFailedReportsTheFailureAllTheSame(): void
    {
        [$exit, $records, $gone] = Loop::run(static function (): array {
            $logger = new RecordingLogger();
            $transport = ProcessTransport::start(self::fixture('failing.php'), logger: $logger);
            $exit = $transport->exitCode();
            $kept = \WeakReference::create($transport);
            // Dropped before the process failed: it fails once the transport ended its input as it went.
            unset($transport);
            $gone = null === $kept->get();

            return [$exit->await(), $logger->records, $gone];
        });

        $this->assertTrue($gone, 'The transport was gone before its process failed.');
        $this->assertSame(3, $exit, 'Dropped, the transport ended the input of its process, which failed by itself.');
        $this->assertIsArray($records);
        $this->assertSame(
            [['warning', 'The process {pid} ended with the exit code {code}.', 3]],
            array_map(static fn (array $record): array => [$record['level'], $record['message'], $record['context']['code'] ?? null], $records),
            'The failure of the process is reported all the same, the transport being gone, and nothing else is.',
        );
        $this->assertIsInt($records[0]['context']['pid'] ?? null, 'The report names the process that failed.');
    }

    public function testAConnectionDroppedWithoutBeingClosedTakesItsTransportWithIt(): void
    {
        [$gone, $exit] = Loop::run(static function (): array {
            $transport = ProcessTransport::start(self::fixture('greeting.php'), logger: new NullLogger());
            $connection = new Connection($transport);
            $exit = $transport->exitCode();
            $kept = \WeakReference::create($transport);
            // Dropped without close(): the process is not left running until the connection is collected.
            unset($connection, $transport);

            return [null === $kept->get(), $exit->await()];
        });

        $this->assertTrue($gone, 'Nothing holds a connection that was dropped: its transport went with it.');
        $this->assertSame(0, $exit, 'The transport being gone, the input of the process was ended, and the process with it.');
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
}
