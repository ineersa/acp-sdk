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
use Revolt\EventLoop;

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

    /**
     * The bytes read from the stderr of the process at a time.
     */
    private const int STDERR_CHUNK = 65536;

    /**
     * The longest beginning of a line of stderr kept before it is forwarded as it is: a line the process keeps writing
     * to without ending it would otherwise be kept whole.
     */
    private const int MAX_PENDING_LINE = 65536;

    /**
     * The most read from the stderr once the process has exited. What the process left in the pipe holds far less:
     * this only bounds what a process started by it keeps writing to it.
     */
    private const int EXIT_DRAIN = 1 << 20;

    private readonly StreamTransport $streams;

    /** @var Future<int> completes with the exit code of the process */
    private readonly Future $exited;

    /** @var DeferredFuture<null> completed by close(), which the watcher of the exit waits for to give the process its grace period */
    private readonly DeferredFuture $closing;

    private bool $closed = false;

    /** @var resource|null the stderr of the process, read through a watcher of its own */
    private $stderr;

    private ?string $stderrWatcher = null;

    /** @var string what was read from the stderr and not handed to the logger yet */
    private string $unread = '';

    /** @var Future<null>|null the handing of the stderr read to the logger, running while the logger has a line */
    private ?Future $forwarder = null;

    /** @var string the beginning of a line of stderr the process has not ended yet */
    private string $pendingLine = '';

    /**
     * Whether the last line of stderr ended with a carriage return: a newline that starts the next chunk ends no line.
     */
    private bool $afterCarriageReturn = false;

    /**
     * @param string|list<string>  $command     the command and its arguments; given as an array, each argument is escaped for the shell
     * @param array<string,string> $environment added to the environment the command inherits
     * @param LoggerInterface|null $logger      receives what the process writes to its stderr, line by line; the error
     *                                          log of PHP when there is none
     * @param float                $exitGrace   seconds a process gets to exit by itself once the transport is closed,
     *                                          before it is killed
     */
    public static function start(
        string|array $command,
        ?string $cwd = null,
        array $environment = [],
        ?LoggerInterface $logger = null,
        float $exitGrace = self::DEFAULT_EXIT_GRACE,
    ): self {
        if (!(0.0 <= $exitGrace)) {
            throw new \InvalidArgumentException('The exit grace period must be a number of seconds that is not negative.');
        }

        // A process given an environment gets only that environment, so the inherited one goes in as well.
        $process = Process::start($command, $cwd, [] === $environment ? [] : array_merge(getenv(), $environment));

        return new self($process, $logger, $exitGrace);
    }

    private function __construct(
        private readonly Process $process,
        private readonly ?LoggerInterface $logger,
        private readonly float $exitGrace,
    ) {
        $this->streams = new StreamTransport($process->getStdout(), $process->getStdin());
        $this->closing = new DeferredFuture();

        // The stderr is a pipe a process whose pipe is full stops writing to, and so stops: it is read as it comes.
        // It is read through a watcher of its own rather than through the stream of the process, so that what the
        // process leaves in it can be read once it has exited without waiting for the end of the pipe, which a
        // process started by it that inherited its stderr may keep from ever coming.
        $resource = $process->getStderr()->getResource();
        $transport = \WeakReference::create($this);

        if (\is_resource($resource)) {
            $this->stderr = $resource;
            // The watcher holds the transport weakly: one that is dropped is destroyed, and closes the process.
            $this->stderrWatcher = EventLoop::onReadable($resource, static function (string $callbackId) use ($transport): void {
                $transport->get()?->readStderr($callbackId);
            });
        }

        $closing = $this->closing;
        // Marked as handled: the exit code is asked for or not, an application that does not must not have its loop
        // fail on it; one that does still gets the failure.
        $this->exited = async(static function () use ($process, $exitGrace, $closing, $transport): int {
            return self::watch($process, $exitGrace, $closing, $transport);
        })->ignore();
    }

    /**
     * A copy would share the watcher of the original and cancel it once destroyed.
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
        if (null !== $this->stderrWatcher) {
            EventLoop::cancel($this->stderrWatcher);
            $this->stderrWatcher = null;
        }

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
     * Reads what the process wrote to its stderr since the loop last looked.
     */
    private function readStderr(string $callbackId): void
    {
        if (!\is_resource($this->stderr)) {
            // Closed from under the transport, which only happens once nothing reads it anymore.
            EventLoop::cancel($callbackId);
            $this->stderrWatcher = null;

            return;
        }

        $chunk = fread($this->stderr, self::STDERR_CHUNK);

        if (!\is_string($chunk) || '' === $chunk) {
            if (feof($this->stderr)) {
                // Readable with nothing left to read: no process holds the stderr open anymore.
                $this->stopReadingStderr();
            }

            return;
        }

        $this->unread .= $chunk;

        // Nothing more is read until this was handed to the logger: the lines keep their order though the logger
        // suspend, and the pipe is what buffers the stderr, not the memory.
        EventLoop::disable($callbackId);
        $this->startForwarding();
    }

    /**
     * Has what was read from the stderr handed to the logger, by one fiber at a time.
     */
    private function startForwarding(): void
    {
        if ('' !== $this->unread) {
            $this->forwarder ??= async($this->forwardUnread(...));
        }
    }

    /**
     * Hands what was read from the stderr to the logger, in the order it was read, then reads go on.
     */
    private function forwardUnread(): void
    {
        try {
            while ('' !== $this->unread) {
                $chunk = $this->unread;
                $this->unread = '';
                $this->forward($chunk);
            }
        } finally {
            $this->forwarder = null;

            if (null !== $this->stderrWatcher) {
                EventLoop::enable($this->stderrWatcher);
            }
        }
    }

    /**
     * Forwards a chunk of the stderr line by line, keeping the beginning of the line the process has not ended yet.
     * Only the chunk is split, never the line kept so far, and one the process does not end is forwarded in pieces of
     * MAX_PENDING_LINE bytes at most. A carriage return ends a line too, as progress is written that way, and the
     * newline that follows one ends no line of its own, whether it comes in this chunk or in the next.
     */
    private function forward(string $chunk): void
    {
        if ($this->afterCarriageReturn && str_starts_with($chunk, "\n")) {
            $chunk = substr($chunk, 1);
        }

        $this->afterCarriageReturn = str_ends_with($chunk, "\r");

        $pieces = preg_split('/\r\n|\r|\n/', $chunk);
        if (false === $pieces || [] === $pieces) {
            return;
        }

        $this->pendingLine .= $pieces[0];
        $last = \count($pieces) - 1;
        if ($last > 0) {
            // The line kept so far was ended, empty or not.
            $this->line();

            for ($i = 1; $i < $last; ++$i) {
                $this->pendingLine = $pieces[$i];
                $this->line();
            }

            $this->pendingLine = $pieces[$last];
        }

        // What is over the longest line kept whole is forwarded in pieces of that length, none larger.
        $length = \strlen($this->pendingLine);
        for ($offset = 0; self::MAX_PENDING_LINE <= $length - $offset; $offset += self::MAX_PENDING_LINE) {
            $this->write(substr($this->pendingLine, $offset, self::MAX_PENDING_LINE));
        }

        $this->pendingLine = substr($this->pendingLine, $offset);
    }

    /**
     * The process exited, by itself or killed: what it left in its output is handed over whole, then nothing waits
     * for it any longer.
     */
    private function finish(): void
    {
        // The pipes are not waited for, since a process started by the process may keep them open.
        $this->streams->endInput();
        $this->drainStderr();

        // What was read is handed to the logger before the exit code is given, however long the logger takes.
        $this->forwarder?->await();
        $this->flushStderr();
    }

    /**
     * Reads what the process left in its stderr once it has exited, at most EXIT_DRAIN bytes, and closes the pipe:
     * neither is the end of the pipe waited for, nor what a process started by the process keeps writing to it.
     */
    private function drainStderr(): void
    {
        if (null !== $this->stderrWatcher) {
            EventLoop::cancel($this->stderrWatcher);
            $this->stderrWatcher = null;

            $left = self::EXIT_DRAIN;
            while (\is_resource($this->stderr) && 0 < $left) {
                $chunk = fread($this->stderr, min(self::STDERR_CHUNK, $left));
                if (!\is_string($chunk) || '' === $chunk) {
                    break;
                }

                $this->unread .= $chunk;
                $left -= \strlen($chunk);
            }

            if (0 === $left && \is_resource($this->stderr) && '' !== fread($this->stderr, 1)) {
                $this->report('warning', 'The process {pid} left more than {bytes} bytes in its stderr once it exited: what came beyond is not forwarded.', ['pid' => $this->process->getPid(), 'bytes' => self::EXIT_DRAIN]);
            }
        }

        $this->startForwarding();
        $this->releaseStderr();
    }

    /**
     * Stops reading the stderr: no process holds it open anymore.
     */
    private function stopReadingStderr(): void
    {
        if (null !== $this->stderrWatcher) {
            EventLoop::cancel($this->stderrWatcher);
            $this->stderrWatcher = null;
        }

        $this->releaseStderr();
    }

    /**
     * Closes the stderr of the process, which is read no more: what a process started by it writes there from now on
     * fails, instead of piling up in a pipe nothing reads.
     */
    private function releaseStderr(): void
    {
        if (null !== $this->stderr) {
            $this->process->getStderr()->close();
            $this->stderr = null;
        }
    }

    /**
     * Forwards the line of stderr the process did not end, if any: it is the last one it wrote.
     */
    private function flushStderr(): void
    {
        if ('' !== $this->pendingLine) {
            $this->line();
        }
    }

    /**
     * Forwards the line of stderr written so far, and starts a new one.
     */
    private function line(): void
    {
        $line = $this->pendingLine;
        $this->pendingLine = '';

        $this->write($line);
    }

    /**
     * Hands one line of the stderr to the logger.
     */
    private function write(string $line): void
    {
        $this->report('info', 'The process {pid} wrote to its stderr: {line}', ['pid' => $this->process->getPid(), 'line' => $line]);
    }

    /**
     * Waits for the process to end, by itself or killed once the transport was closed and its grace period passed.
     * What the process left in its output is forwarded or delivered before the exit code is given, also when there
     * is none: then the process is no longer watched.
     *
     * The transport is held weakly: one that is dropped is destroyed, and closes the process, whether this watcher
     * still runs or not.
     *
     * @param DeferredFuture<null> $closing   completed by close(), which gives the process its grace period
     * @param \WeakReference<self> $transport the transport, which may be gone by the time the process exited
     */
    private static function watch(Process $process, float $exitGrace, DeferredFuture $closing, \WeakReference $transport): int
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
        }

        if (0 !== $code) {
            $transport->get()?->report('warning', 'The process {pid} ended with the exit code {code}.', ['pid' => $process->getPid(), 'code' => $code]);
        }

        return $code;
    }

    /**
     * Reports to the logger, or to the error log of PHP when there is none; a logger that fails must not keep the
     * stderr of the process from being read.
     *
     * @param array<string, string|int> $context
     */
    private function report(string $level, string $message, array $context): void
    {
        try {
            if (null === $this->logger) {
                // The error log of PHP has no place for a context, so the placeholders are filled in.
                error_log(strtr($message, array_combine(
                    array_map(static fn (int|string $name): string => '{'.$name.'}', array_keys($context)),
                    array_map(\strval(...), $context),
                )));
            } else {
                $this->logger->log($level, $message, $context);
            }
        } catch (\Throwable) {
            // There is nothing left to report a failing logger to.
        }
    }
}
