<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Transport;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Process\Process;
use Psr\Log\LoggerInterface;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\awaitFirst;

/**
 * A command started as a subprocess and spoken to over its standard input and output: an agent run by its client.
 *
 * What the process writes to its stderr is never dropped: each line goes to the logger, or to the error log of PHP
 * when there is none, in the order it was written however long the logger takes, and exitCode() completes only once
 * all of it was forwarded. Once the process has exited, what it left in its output is still delivered, then the reads
 * end without waiting for the ends of the pipes, which a process started by it may keep open: what such a process
 * writes afterwards is neither forwarded nor read. Closing the transport ends the input of the process, which is how
 * an agent is asked to exit, and the process is killed when it is still running after a grace period. A transport
 * that is dropped is closed the same way.
 */
final class ProcessTransport implements Transport
{
    /**
     * The seconds a process gets to exit by itself once the transport is closed, before it is killed.
     */
    public const float DEFAULT_EXIT_GRACE = 5.0;

    private readonly StreamTransport $streams;

    /** @var Future<int> completes with the exit code of the process */
    private readonly Future $exited;

    /** @var DeferredFuture<null> completed by close(), which the watcher of the exit waits for to give the process its grace period */
    private readonly DeferredFuture $closing;

    private bool $closed = false;

    /**
     * What the process writes to its stderr. Apart from the transport, which it is dropped with: a logger that
     * suspends holds it through the line it is handed, and must not hold the transport, which ends the process once
     * dropped.
     */
    private readonly ProcessStderr $stderr;

    /**
     * @param string|list<string>  $command       the command and its arguments; given as an array, each argument is escaped for the shell
     * @param array<string,string> $environment   added to the environment the command inherits
     * @param LoggerInterface|null $logger        receives what the process writes to its stderr, line by line; the error
     *                                            log of PHP when there is none
     * @param float                $exitGrace     seconds a process gets to exit by itself once the transport is closed,
     *                                            before it is killed
     * @param int                  $maxLineLength the longest line read from the process; a longer one ends the reads
     *                                            with a StreamException
     */
    public static function start(
        string|array $command,
        ?string $cwd = null,
        array $environment = [],
        ?LoggerInterface $logger = null,
        float $exitGrace = self::DEFAULT_EXIT_GRACE,
        int $maxLineLength = StreamTransport::DEFAULT_MAX_LINE_LENGTH,
    ): self {
        if (!(0.0 <= $exitGrace)) {
            throw new \InvalidArgumentException('The exit grace period must be a number of seconds that is not negative.');
        }

        // Checked before the process is started, as the transport over its streams would only once it runs.
        if ($maxLineLength < 1) {
            throw new \InvalidArgumentException(\sprintf('The maximum line length must be a positive number of bytes, got %d.', $maxLineLength));
        }

        // A process given an environment gets only that environment, so the inherited one goes in as well.
        $process = Process::start($command, $cwd, [] === $environment ? [] : array_merge(getenv(), $environment));

        return new self($process, $logger, $exitGrace, $maxLineLength);
    }

    private function __construct(
        private readonly Process $process,
        ?LoggerInterface $logger,
        private readonly float $exitGrace,
        int $maxLineLength,
    ) {
        $this->streams = new StreamTransport($process->getStdout(), $process->getStdin(), $maxLineLength);
        $this->closing = new DeferredFuture();
        $this->stderr = new ProcessStderr($process, $logger);

        $closing = $this->closing;
        $stderr = $this->stderr;
        // The watcher of the exit holds the transport weakly: one that is dropped is destroyed, and closes the process.
        $transport = \WeakReference::create($this);

        // Marked as handled: the exit code is asked for or not, an application that does not must not have its loop
        // fail on it; one that does still gets the failure.
        $this->exited = async(static function () use ($process, $exitGrace, $closing, $stderr, $transport): int {
            return self::watch($process, $exitGrace, $closing, $stderr, $transport);
        })->ignore();
    }

    /**
     * A copy would share the forwarding of the stderr and the watching of the exit with the original.
     */
    private function __clone(): void
    {
    }

    /**
     * @throws \Amp\ByteStream\StreamException when a line is longer than the maximum line length; see StreamTransport
     */
    public function receive(): ?string
    {
        return $this->streams->receive();
    }

    /**
     * @throws \InvalidArgumentException       when the message contains a newline
     * @throws \Amp\ByteStream\ClosedException when the transport is closed or the process no longer reads its input
     */
    public function send(string $message): void
    {
        $this->streams->send($message);
    }

    /**
     * Ends the input of the process, so an agent exits by itself, and has it killed once the exit grace period has
     * passed. Closing twice changes nothing.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->streams->close();

        // The watcher of the exit gives the process its grace period, then kills it: it is not kept running by a timer.
        $this->closing->complete(null);
    }

    public function __destruct()
    {
        // Dropped while its process runs, the transport is closed as it goes: the process is not left running.
        $this->close();
    }

    /**
     * Completes with the exit code of the process, whether it ended by itself or because the transport was closed,
     * once what the process wrote to its stderr was forwarded and what it left in its standard output can be read.
     * The ends of the pipes are not waited for, since a process started by the process may keep them open: what
     * such a process writes afterwards is not forwarded, nor read.
     *
     * @return Future<int>
     */
    public function exitCode(): Future
    {
        return $this->exited;
    }

    /**
     * The process exited, by itself or killed: what it left in its output is handed over whole, then nothing waits
     * for it any longer.
     */
    private function finish(): void
    {
        // The pipes are not waited for, since a process started by the process may keep them open.
        $this->streams->endInput();
    }

    /**
     * Waits for the process to end, by itself or killed once the transport was closed and its grace period passed.
     * What the process left in its output is forwarded or delivered before the exit code is given, also when there
     * is none: then the process is no longer watched.
     *
     * The transport is held weakly: one that is dropped is destroyed, and closes the process, whether this watcher
     * still runs or not. The forwarding of the stderr is held strongly: what the process wrote to it is handed to
     * the logger whoever is left to ask for the exit code.
     *
     * @param DeferredFuture<null> $closing   completed by close(), which gives the process its grace period
     * @param \WeakReference<self> $transport the transport, which may be gone by the time the process exited
     */
    private static function watch(Process $process, float $exitGrace, DeferredFuture $closing, ProcessStderr $stderr, \WeakReference $transport): int
    {
        $exit = async($process->join(...));

        try {
            // The exit code once the process exited first, null once the transport was closed while it runs.
            if (null === awaitFirst([$exit, $closing->getFuture()])) {
                // It gets its grace period to exit by itself then, and is killed once that passed: null again.
                $grace = new DeferredCancellation();
                $outlived = null === awaitFirst([$exit, async(static fn () => delay($exitGrace, cancellation: $grace->getCancellation()))]);
                $grace->cancel();

                if ($outlived) {
                    $process->kill();
                }
            }

            $code = $exit->await();
        } finally {
            $transport->get()?->finish();
            $stderr->finish();
        }

        if (0 !== $code) {
            $stderr->report('warning', 'The process {pid} ended with the exit code {code}.', ['pid' => $process->getPid(), 'code' => $code]);
        }

        return $code;
    }
}
