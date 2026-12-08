<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\DeferredFuture;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a request is answered with for its id, and which response settles an outgoing request: sections 4 and 5 of
 * the JSON-RPC 2.0 specification, and where this connection is stricter than they are.
 *
 * The specification lets an id be a String, a Number or Null, and says only that a Number should not have a
 * fractional part. For a valid request this connection answers with the same id for a string, for null and for a
 * number that is a whole number within the range of an integer, whatever notation the number was written in, and
 * refuses the request otherwise. That refusal is stricter than the specification for a number with a fractional
 * part, and for a whole number beyond that range. For a request that is not valid it answers with the id only
 * when that is an integer or a string as decoded, so a whole number written with a fraction of zero is then
 * answered with null. All of it is pinned as it is. That range is the range of a 64-bit integer, which PHP is
 * taken to have here.
 */
final class RequestIdTest extends TestCase
{
    private const string METHOD_NOT_FOUND = '"error":{"code":-32601,"message":"Method not found"}';

    private const string INVALID_REQUEST = '"error":{"code":-32600,"message":"Invalid request"}';

    #[DataProvider('idsAsSent')]
    public function testARequestIsAnsweredWithItsIdAsTheConnectionReadsIt(string $id, string $answeredId, string $error): void
    {
        $answer = Loop::run(static function () use ($id): string {
            $peer = new Peer();
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":'.$id.',"method":"no/such/method"}');
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return $answer;
        });

        $this->assertSame('{"jsonrpc":"2.0","id":'.$answeredId.','.$error.'}', $answer);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function idsAsSent(): iterable
    {
        $refused = [self::INVALID_REQUEST];
        $unknown = [self::METHOD_NOT_FOUND];

        yield 'an integer, 1' => ['1', '1', ...$unknown];

        yield 'the string "1", which is another id' => ['"1"', '"1"', ...$unknown];

        yield 'the string "01"' => ['"01"', '"01"', ...$unknown];

        yield 'the string " 1", with a space' => ['" 1"', '" 1"', ...$unknown];

        yield 'the number 1.0, a whole number with a fraction of zero' => ['1.0', '1', ...$unknown];

        yield 'the number 1e3, a whole number in exponent notation: one thousand' => ['1e3', '1000', ...$unknown];

        yield 'the number 20.0' => ['20.0', '20', ...$unknown];

        yield 'the number 1e18, a whole number in exponent notation' => ['1e18', '1000000000000000000', ...$unknown];

        yield 'the number -0.0' => ['-0.0', '0', ...$unknown];

        yield 'the integer 9007199254740993, which a double does not hold exactly' => ['9007199254740993', '9007199254740993', ...$unknown];

        yield 'the number 1.5, with a fractional part: refused, which the specification does not ask for' => ['1.5', 'null', ...$refused];

        yield 'the number 1e-3, smaller than one' => ['1e-3', 'null', ...$refused];

        yield 'the number 1e100, a whole number beyond the range of an integer' => ['1e100', 'null', ...$refused];

        yield 'true, which is not a String, a Number or Null' => ['true', 'null', ...$refused];

        yield 'a list' => ['[1]', 'null', ...$refused];

        yield 'an object' => ['{}', 'null', ...$refused];

        yield 'null, which the specification discourages but allows: a request answered with a null id' => ['null', 'null', ...$unknown];
    }

    #[DataProvider('idsOfAnInvalidRequest')]
    public function testAnInvalidRequestIsAnsweredWithTheIdItCouldReadAndOtherwiseWithNull(string $id, string $answeredId): void
    {
        $answer = Loop::run(static function () use ($id): string {
            $peer = new Peer();
            $run = $peer->start();
            // Not a JSON-RPC 2.0 request, so invalid whatever the method; the id is read all the same.
            $peer->sendLine('{"jsonrpc":"1.0","id":'.$id.',"method":"m"}');
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return $answer;
        });

        $this->assertSame('{"jsonrpc":"2.0","id":'.$answeredId.','.self::INVALID_REQUEST.'}', $answer);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function idsOfAnInvalidRequest(): iterable
    {
        yield 'the integer 7 is answered with 7' => ['7', '7'];

        yield 'the string "7" is answered with "7"' => ['"7"', '"7"'];

        // Not read as an integer here, unlike the id of a valid request: an inconsistency of today, pinned as it is.
        yield 'the number 7.0 is answered with null, though a valid request would be answered with 7' => ['7.0', 'null'];

        yield 'the number 7.5 cannot be an id here: answered with null' => ['7.5', 'null'];

        yield 'a list cannot be an id: answered with null' => ['[7]', 'null'];

        yield 'null is answered with null' => ['null', 'null'];
    }

    public function testTheInteger1AndTheString1AreTwoRequestsAnsweredEachWithItsOwnId(): void
    {
        $answers = Loop::run(static function (): array {
            $peer = new Peer();
            /** @var DeferredFuture<null> $bothArrived */
            $bothArrived = new DeferredFuture();
            /** @var \ArrayObject<int, string> $served */
            $served = new \ArrayObject();
            // Each request waits for the other, so that both are under way together.
            $peer->connection->register('hold', static function (array $params) use ($bothArrived, $served): array {
                $served[] = $params['which'];
                if (2 === \count($served)) {
                    $bothArrived->complete(null);
                }
                $bothArrived->getFuture()->await();

                return ['served' => $params['which']];
            });
            $run = $peer->start();
            // The one with the string id first, so that its answer is written first: the order compared below is
            // not the order they come in.
            $peer->write(implode("\n", [
                '{"jsonrpc":"2.0","id":"1","method":"hold","params":{"which":"the string 1"}}',
                '{"jsonrpc":"2.0","id":1,"method":"hold","params":{"which":"the integer 1"}}',
            ])."\n");
            $answers = [$peer->nextLine(), $peer->nextLine()];
            $peer->connection->close();
            $run->await();

            return $answers;
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"result":{"served":"the integer 1"}}',
            '{"jsonrpc":"2.0","id":"1","result":{"served":"the string 1"}}',
        ], self::byIdType($answers));
    }

    public function testTheRequestsSentAreNumberedFromOne(): void
    {
        $lines = Loop::run(static function (): array {
            $peer = new Peer();
            $run = $peer->start();
            $first = $peer->connection->sendRequest('first/method', ['of' => 'the first']);
            $second = $peer->connection->sendRequest('second/method');
            $lines = [$peer->nextLine(), $peer->nextLine()];
            $peer->write(implode("\n", ['{"jsonrpc":"2.0","id":1,"result":{}}', '{"jsonrpc":"2.0","id":2,"result":{}}'])."\n");
            $first->await();
            $second->await();
            $peer->connection->close();
            $run->await();

            return $lines;
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"method":"first/method","params":{"of":"the first"}}',
            '{"jsonrpc":"2.0","id":2,"method":"second/method","params":{}}',
        ], $lines);
    }

    public function testAResponseSettlesARequestOnlyWhenTheIdIsTheSameValueOfTheSameType(): void
    {
        [$first, $second] = Loop::run(static function (): array {
            $peer = new Peer();
            $run = $peer->start();
            $first = $peer->connection->sendRequest('a');
            $second = $peer->connection->sendRequest('b');
            $peer->nextLine();
            $peer->nextLine();
            // First the ids of another type, which settle nothing, success and error alike; then the right ones,
            // written as whole numbers in exponent notation and with a fraction of zero.
            $peer->write(implode("\n", [
                '{"jsonrpc":"2.0","id":"1","result":{"settled":"by the string 1"}}',
                '{"jsonrpc":"2.0","id":"2","error":{"code":-32000,"message":"Authentication required"}}',
                '{"jsonrpc":"2.0","id":2.0,"result":{"settled":"by 2.0"}}',
                '{"jsonrpc":"2.0","id":1e0,"result":{"settled":"by 1e0"}}',
            ])."\n");
            $settled = [$first->await(), $second->await()];
            $peer->connection->close();
            $run->await();

            return $settled;
        });

        $this->assertSame([['settled' => 'by 1e0'], ['settled' => 'by 2.0']], [$first, $second]);
    }

    /**
     * The answers with the integer id first and the string id second, whatever order they were written in.
     *
     * @param list<string> $answers
     *
     * @return list<string>
     */
    private static function byIdType(array $answers): array
    {
        $ordered = [];
        foreach ($answers as $answer) {
            $id = json_decode($answer, false, 512, \JSON_THROW_ON_ERROR)->id ?? null;
            $ordered[\is_int($id) ? 0 : 1] = $answer;
        }
        ksort($ordered);

        return array_values($ordered);
    }
}
