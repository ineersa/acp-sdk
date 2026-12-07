<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Ineersa\AcpSdk\Tests\Support\EndlessStream;
use Ineersa\AcpSdk\Tests\Support\GatedLogger;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\ProcessTestCase;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessStderr;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\AbstractLogger;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\Future\awaitFirst;

/**
 * What a process writes to its stderr, forwarded to the logger of the transport that started it: every line, in order,
 * and no more than a bound once the process exited.
 */
final class ProcessTransportStderrTest extends ProcessTestCase
{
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
        // Resolved before anything is started: should one of them not exist, nothing is left running.
        $forwarding = new \ReflectionProperty(ProcessTransport::class, 'stderr');
        $stderr = new \ReflectionProperty(ProcessStderr::class, 'stderr');
        $watcher = new \ReflectionProperty(ProcessStderr::class, 'watcher');
        $transport = ProcessTransport::start(self::fixture('eofmarker.php', [$marker]), logger: $logger);
        $endless = fopen(EndlessStream::SCHEME.'://stderr', 'r');

        if (false === $endless) {
            $this->fail('The endless stream could not be opened.');
        }

        try {
            $exitCode = Loop::run(static function () use ($transport, $forwarding, $stderr, $watcher, $endless): int {
                $forwarding = $forwarding->getValue($transport);
                if (!$forwarding instanceof ProcessStderr) {
                    throw new \LogicException('The transport forwards the stderr through something else.');
                }

                // The stderr it reads becomes a stream that never runs empty, before the process exits.
                EventLoop::disable((string) $watcher->getValue($forwarding));
                $stderr->setValue($forwarding, $endless);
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
}
