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
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableBuffer;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Amp\async;

/**
 * Where the reads end makes no difference to the lines: the bytes of a line may come in one read or in any number of them.
 */
final class StreamTransportFramingTest extends TestCase
{
    /**
     * Four lines with what can sit between their bytes: a line feed, a carriage return before one, an empty line,
     * characters of two, three and four bytes, and a last line that no line feed ends.
     */
    private const string INPUT = "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"m\"}\n"
        ."{\"id\":2,\"method\":\"é→😀\"}\r\n"
        ."\r\n"
        ."{\"id\":3}\n"
        .'{"id":4}';

    private const array LINES = [
        '{"jsonrpc":"2.0","id":1,"method":"m"}',
        '{"id":2,"method":"é→😀"}',
        '{"id":3}',
        '{"id":4}',
    ];

    /**
     * Once per read, the most a chunk holds in the tests of the default limit.
     */
    private const int MEBIBYTE = 1 << 20;

    #[DataProvider('offsets')]
    public function testAReadEndingAnywhereSplitsTheLinesTheSame(int $offset): void
    {
        $this->assertSame(self::LINES, self::lines([substr(self::INPUT, 0, $offset), substr(self::INPUT, $offset)]));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function offsets(): iterable
    {
        $length = \strlen(self::INPUT);
        for ($offset = 0; $offset <= $length; ++$offset) {
            yield "a read ending after byte {$offset} of {$length}" => [$offset];
        }
    }

    public function testOneBytePerReadGivesTheLines(): void
    {
        // The characters of two, three and four bytes of the second line arrive one byte at a time.
        $this->assertSame(self::LINES, self::lines(str_split(self::INPUT)));
    }

    #[DataProvider('seeds')]
    public function testReadsOfASeededLengthGiveTheLines(int $seed): void
    {
        $chunks = [];
        mt_srand($seed);
        for ($left = self::INPUT; '' !== $left; $left = substr($left, \strlen($chunk))) {
            $chunks[] = $chunk = substr($left, 0, mt_rand(1, 9));
        }

        $this->assertSame(self::LINES, self::lines($chunks));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        foreach ([7, 42, 2024, 20261207] as $seed) {
            yield "reads of a seeded length, seed {$seed}" => [$seed];
        }
    }

    public function testACarriageReturnBeforeTheLineFeedIsNotPartOfTheLine(): void
    {
        $this->assertSame(['{}', '{}', '{}'], self::lines(str_split("{}\r\n{}\r\r\n{}\n")));
    }

    public function testACarriageReturnInsideALineStaysInItAndOneAloneIsAnEmptyLine(): void
    {
        // A line feed ends a line, never a carriage return: "a\rb" is one line, "\r" alone is empty and skipped,
        // and a last line no line feed ends loses a trailing carriage return like the others.
        $this->assertSame(["a\rb", 'a'], self::lines(["a\rb\n", "\r\n", "a\r"]));
    }

    public function testEmptyLinesAreSkipped(): void
    {
        $this->assertSame(['{}', '{}'], self::lines(str_split("\n\n{}\n\r\n\n{}\n\n")));
    }

    public function testALineOfSixteenMebibytesIsReadWholeThoughItsLineFeedComesLater(): void
    {
        $line = str_repeat('a', StreamTransport::DEFAULT_MAX_LINE_LENGTH);
        $chunks = [...str_split($line, self::MEBIBYTE), "\n"];

        $lines = self::lines($chunks);

        $this->assertSame([$line], $lines);
        $this->assertSame(StreamTransport::DEFAULT_MAX_LINE_LENGTH, \strlen($lines[0]));
    }

    public function testOneByteMoreThanSixteenMebibytesEndsTheReadsWithAStreamException(): void
    {
        $chunks = [...str_split(str_repeat('a', StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1), self::MEBIBYTE), "\n"];

        $this->expectException(StreamException::class);
        $this->expectExceptionMessage('A line of 16777217 bytes exceeds the maximum line length of 16777216 bytes.');

        self::lines($chunks);
    }

    public function testOneByteMoreThanSixteenMebibytesIsTooLongWithNoLineFeedAtAll(): void
    {
        $chunks = str_split(str_repeat('a', StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1), self::MEBIBYTE);

        $this->expectException(StreamException::class);
        $this->expectExceptionMessage('A line of 16777217 bytes exceeds the maximum line length of 16777216 bytes.');

        self::lines($chunks);
    }

    public function testTheLimitCountsBytesNotCharacters(): void
    {
        // A character of four bytes is a line of four bytes, and two of two bytes are four as well: with a limit
        // of four both are read whole, though neither is four characters.
        $this->assertSame(['😀'], self::lines(['😀', "\n"], 4));
        $this->assertSame(['éé'], self::lines(['é', 'é', "\n"], 4));

        // Three characters of two bytes are six bytes.
        $this->expectException(StreamException::class);
        $this->expectExceptionMessage('A line of 6 bytes exceeds the maximum line length of 4 bytes.');

        self::lines(['é', 'é', 'é', "\n"], 4);
    }

    /**
     * Reads the chunks through a transport the way a stream over a resource brings them: one chunk per read, each
     * waited for, since the writer gives the next one only on the next turn of the event loop.
     *
     * @param list<string> $chunks
     *
     * @return list<string>
     */
    private static function lines(array $chunks, int $maxLineLength = StreamTransport::DEFAULT_MAX_LINE_LENGTH): array
    {
        return Loop::run(static function () use ($chunks, $maxLineLength): array {
            $pipe = new Pipe(1 << 20);
            $writer = async(static function () use ($pipe, $chunks): void {
                $sink = $pipe->getSink();
                try {
                    foreach ($chunks as $chunk) {
                        $sink->write($chunk);
                        // The next chunk is written only once the loop has polled the streams: one chunk per read.
                        Loop::turn();
                    }
                    $sink->end();
                } catch (ClosedException) {
                    // The reader stopped early, on a line too long: nothing more is written.
                }
            });

            $transport = new StreamTransport($pipe->getSource(), new WritableBuffer(), $maxLineLength);
            $lines = [];
            try {
                while (null !== $line = $transport->receive()) {
                    $lines[] = $line;
                }
            } finally {
                // The writer waits for a turn of the loop. The closed transport fails its next write, and the turn
                // lets it get there: nothing of it is left to run in the loop of the next test.
                $transport->close();
                Loop::turn();
                $writer->await();
            }

            return $lines;
        });
    }
}
