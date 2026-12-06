<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\Pipe;
use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableBuffer;
use Ineersa\AcpSdk\Tests\Support\HeldStream;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Amp\async;

final class StreamTransportTest extends TestCase
{
    public function testReadsMessagesSplitAcrossChunksAndSeveralPerChunk(): void
    {
        $lines = Loop::run(static function (): array {
            $pipe = new Pipe(1 << 20);
            async(static function () use ($pipe): void {
                $sink = $pipe->getSink();
                $sink->write('{"id":1}'."\n".'{"id":');
                $sink->write("2}\r\n\r\n");
                $sink->write('{"id":3}');
                $sink->end();
            });

            $transport = new StreamTransport($pipe->getSource(), new WritableBuffer());
            $lines = [];
            while (null !== $line = $transport->receive()) {
                $lines[] = $line;
            }
            $lines[] = $transport->receive();

            return $lines;
        });

        $this->assertSame(['{"id":1}', '{"id":2}', '{"id":3}', null], $lines);
    }

    public function testOnceTheInputEndedAMebibyteOfWhatTheStreamHoldsIsReadAtMost(): void
    {
        // Two mebibytes in lines of 64 KiB, as the output of a process that exited may hold, and more keeps coming.
        $held = fopen('php://temp', 'r+');
        if (false === $held) {
            $this->fail('The temporary stream could not be opened.');
        }
        fwrite($held, str_repeat(str_repeat('x', 65535)."\n", 32));
        rewind($held);

        $transport = new StreamTransport(new HeldStream($held), new WritableBuffer());
        $lines = Loop::run(static function () use ($transport): int {
            // Ends the input while the transport waits in its read, as the exit of the process feeding it does.
            async($transport->endInput(...));

            $lines = 0;
            while (null !== $transport->receive()) {
                ++$lines;
            }

            return $lines;
        });
        fclose($held);

        $this->assertSame(16, $lines, 'Past the end of the input, a mebibyte is read at most: what a process started by the one that exited keeps writing is not waited for.');
    }

    public function testSendWritesOneLinePerMessage(): void
    {
        $written = Loop::run(static function (): string {
            $writable = new WritableBuffer();
            $transport = new StreamTransport(new ReadableBuffer(), $writable);
            $transport->send('one');
            $transport->send('two');
            $transport->close();

            return $writable->buffer();
        });

        $this->assertSame("one\ntwo\n", $written);
    }

    #[DataProvider('messagesWithNewlines')]
    public function testSendRejectsAMessageWithNewlines(string $message): void
    {
        $transport = new StreamTransport(new ReadableBuffer(), new WritableBuffer());

        $this->expectException(\InvalidArgumentException::class);

        $transport->send($message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function messagesWithNewlines(): iterable
    {
        yield 'line feed' => ["one\ntwo"];

        yield 'trailing line feed' => ["one\n"];
    }

    public function testCloseEndsTheStreamForTheReader(): void
    {
        $lines = Loop::run(static function (): array {
            $pipe = new Pipe(1 << 20);
            $writer = new StreamTransport(new ReadableBuffer(), $pipe->getSink());
            $reader = new StreamTransport($pipe->getSource(), new WritableBuffer());
            $writer->send('before');
            $writer->close();

            $lines = [];
            while (null !== $line = $reader->receive()) {
                $lines[] = $line;
            }

            return $lines;
        });

        $this->assertSame(['before'], $lines);
    }

    public function testALineLongerThanTheLimitEndsTheReadsWithAStreamException(): void
    {
        $exception = Loop::run(static function (): ?\Throwable {
            $transport = new StreamTransport(new ReadableBuffer(str_repeat('a', 10).'x'), new WritableBuffer(), 10);
            try {
                $transport->receive();

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            }
        });

        $this->assertInstanceOf(StreamException::class, $exception);
        $this->assertSame('A line of 11 bytes exceeds the maximum line length of 10 bytes.', $exception->getMessage());
    }

    public function testALineWithinTheLimitIsReadWhenTheStreamEnds(): void
    {
        $this->assertSame('{"id":1}', (new StreamTransport(new ReadableBuffer('{"id":1}'), new WritableBuffer(), 8))->receive());
    }

    public function testTheLimitMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new StreamTransport(new ReadableBuffer(), new WritableBuffer(), 0);
    }

    public function testTheLimitAppliesToEachLineNotToTheBuffer(): void
    {
        $lines = Loop::run(static function (): array {
            $transport = new StreamTransport(new ReadableBuffer("12345\n67890\n12345\n"), new WritableBuffer(), 5);
            $lines = [];
            while (null !== $line = $transport->receive()) {
                $lines[] = $line;
            }

            return $lines;
        });

        $this->assertSame(['12345', '67890', '12345'], $lines);
    }

    public function testAClosedTransportReadsNothingMoreAndRefusesToWrite(): void
    {
        [$line, $exception] = Loop::run(static function (): array {
            $pipe = new Pipe(1 << 20);
            $transport = new StreamTransport($pipe->getSource(), new WritableBuffer());
            $pipe->getSink()->write("first\nsecond\n");
            $transport->receive();
            $transport->close();
            $exception = null;
            try {
                $transport->send('third');
            } catch (\Throwable $exception) {
                // Kept in $exception.
            }

            return [$transport->receive(), $exception];
        });

        $this->assertNull($line);
        $this->assertInstanceOf(ClosedException::class, $exception);
    }

    public function testStdioServesARequestPipedToTheProcess(): void
    {
        [$exit, $output, $errors] = self::runAgent(self::AGENT, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'."\n", true);

        $this->assertSame(0, $exit, $errors);
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1}}'."\n", $output);
    }

    public function testStdioExitsWhenTheConnectionIsClosedWhileTheInputStaysOpen(): void
    {
        [$exit, $output, $errors] = self::runAgent(self::CLOSING_AGENT, '', false);

        $this->assertSame(0, $exit, $errors);
        $this->assertSame('', $output);
    }

    private const AGENT = <<<'PHP'
        require $argv[1];

        $connection = new \Ineersa\AcpSdk\JsonRpc\Connection(\Ineersa\AcpSdk\Transport\StreamTransport::stdio());
        $connection->register('initialize', static fn (): array => ['protocolVersion' => 1]);
        \Amp\async($connection->run(...));
        \Revolt\EventLoop::run();
        PHP;

    private const CLOSING_AGENT = <<<'PHP'
        require $argv[1];

        $connection = new \Ineersa\AcpSdk\JsonRpc\Connection(\Ineersa\AcpSdk\Transport\StreamTransport::stdio());
        \Amp\async(function () use ($connection): void {
            \Amp\async($connection->run(...));
            \Amp\delay(0.05);
            $connection->close();
        });
        \Revolt\EventLoop::run();
        PHP;

    /**
     * Runs an agent script on the standard streams of its own process.
     *
     * @param string $input    written to its standard input
     * @param bool   $endInput whether the standard input is closed after that
     *
     * @return array{int, string, string} the exit code, the standard output and the standard error
     */
    private static function runAgent(string $code, string $input, bool $endInput): array
    {
        $process = proc_open([\PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 3).'/vendor/autoload.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        fwrite($pipes[0], $input);
        if ($endInput) {
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $errors = '';
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            $errors .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            usleep(1000);
        }

        $output .= (string) stream_get_contents($pipes[1]);
        $errors .= (string) stream_get_contents($pipes[2]);
        if (!$endInput) {
            fclose($pipes[0]);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$status['exitcode'], $output, $errors];
    }
}
