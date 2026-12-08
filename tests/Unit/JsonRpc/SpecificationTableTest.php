<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The examples of section 7 of the JSON-RPC 2.0 specification (https://www.jsonrpc.org/specification), each with what
 * the connection answers today.
 *
 * The lines sent are the specification's examples. Several are printed across more than one line; here each is on
 * one line, since a message here must not contain a line feed, losing only line feeds and indentation, which
 * changes no value. The server is this test's own: a handler of the connection returns an object, so where the specification's server
 * answers a bare value, this one answers it as `{"value": ...}`. An id of `"1"` is a string and one of `1` an
 * integer, in what is sent and in what is answered.
 *
 * Every row says whether the answers are as the specification shows them, member order aside, or a deviation, and a
 * deviation says whether it is deliberate or open. The last assertions keep both true.
 */
final class SpecificationTableTest extends TestCase
{
    private const string AS_THE_SPECIFICATION_SAYS = 'as the specification says';

    private const string DEVIATION = 'deviation';

    /**
     * A request of this test's own, sent after the example. Answers are written in order, so its answer comes once
     * everything the example had to say was written: a row that expects nothing cannot pass by closing early.
     */
    private const string PROBE = '{"jsonrpc":"2.0","id":9999,"method":"probe"}';

    private const string PROBE_ANSWER = '{"jsonrpc":"2.0","id":9999,"result":{}}';

    /**
     * @param list<array<string, mixed>>        $today         what is answered today, each line decoded
     * @param list<mixed>                       $specification what the specification shows, each printed answer decoded
     * @param list<array{string, array<mixed>}> $calls         what the handlers are given, the method and the params
     */
    #[DataProvider('examples')]
    public function testAnExampleOfTheSpecification(string $line, array $today, array $specification, string $verdict, string $note, array $calls): void
    {
        [$answers, $invoked] = self::play($line);

        $this->assertSame(self::canonical($today), self::canonical($answers), 'what is answered today');
        $this->assertSame(self::canonical($calls), self::canonical($invoked), 'what the handlers are given');
        if (self::DEVIATION === $verdict) {
            $this->assertMatchesRegularExpression('/^(Deliberate|Open): /', $note, 'a deviation says whether it is deliberate or open');
        }
        $this->assertSame($verdict, self::agrees($answers, $specification) ? self::AS_THE_SPECIFICATION_SAYS : self::DEVIATION, $note);
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>, list<mixed>, string, string, list<array{string, array<mixed>}>}>
     */
    public static function examples(): iterable
    {
        $parseError = '{"jsonrpc": "2.0", "error": {"code": -32700, "message": "Parse error"}, "id": null}';
        $invalidRequest = '{"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null}';
        $methodNotFound = '{"jsonrpc": "2.0", "error": {"code": -32601, "message": "Method not found"}, "id": "1"}';
        $answered = '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid request"}}';

        yield 'positional parameters, 42 and 23' => [
            '{"jsonrpc": "2.0", "method": "subtract", "params": [42, 23], "id": 1}',
            self::answers('{"jsonrpc":"2.0","id":1,"result":{"value":19}}'),
            self::answers('{"jsonrpc": "2.0", "result": 19, "id": 1}'),
            self::AS_THE_SPECIFICATION_SAYS,
            'The parameters reach the handler as the list [42, 23], and the id comes back as the integer 1.',
            [['subtract', [42, 23]]],
        ];

        yield 'positional parameters, 23 and 42' => [
            '{"jsonrpc": "2.0", "method": "subtract", "params": [23, 42], "id": 2}',
            self::answers('{"jsonrpc":"2.0","id":2,"result":{"value":-19}}'),
            self::answers('{"jsonrpc": "2.0", "result": -19, "id": 2}'),
            self::AS_THE_SPECIFICATION_SAYS,
            '',
            [['subtract', [23, 42]]],
        ];

        yield 'named parameters, subtrahend 23 and minuend 42' => [
            '{"jsonrpc": "2.0", "method": "subtract", "params": {"subtrahend": 23, "minuend": 42}, "id": 3}',
            self::answers('{"jsonrpc":"2.0","id":3,"result":{"value":19}}'),
            self::answers('{"jsonrpc": "2.0", "result": 19, "id": 3}'),
            self::AS_THE_SPECIFICATION_SAYS,
            'The parameters reach the handler as an array keyed by name.',
            [['subtract', ['subtrahend' => 23, 'minuend' => 42]]],
        ];

        yield 'named parameters, minuend 42 and subtrahend 23' => [
            '{"jsonrpc": "2.0", "method": "subtract", "params": {"minuend": 42, "subtrahend": 23}, "id": 4}',
            self::answers('{"jsonrpc":"2.0","id":4,"result":{"value":19}}'),
            self::answers('{"jsonrpc": "2.0", "result": 19, "id": 4}'),
            self::AS_THE_SPECIFICATION_SAYS,
            '',
            [['subtract', ['minuend' => 42, 'subtrahend' => 23]]],
        ];

        yield 'a notification with positional parameters' => [
            '{"jsonrpc": "2.0", "method": "update", "params": [1,2,3,4,5]}',
            [],
            [],
            self::AS_THE_SPECIFICATION_SAYS,
            'The handler runs and nothing is answered.',
            [['update', [1, 2, 3, 4, 5]]],
        ];

        yield 'a notification of a method that does not exist' => [
            '{"jsonrpc": "2.0", "method": "foobar"}',
            [],
            [],
            self::AS_THE_SPECIFICATION_SAYS,
            'Nothing is answered, not even that the method is unknown.',
            [],
        ];

        yield 'a method that does not exist' => [
            '{"jsonrpc": "2.0", "method": "foobar", "id": "1"}',
            self::answers($methodNotFound),
            self::answers($methodNotFound),
            self::AS_THE_SPECIFICATION_SAYS,
            'The id comes back as the string "1".',
            [],
        ];

        yield 'JSON that is not valid' => [
            '{"jsonrpc": "2.0", "method": "foobar, "params": "bar", "baz]',
            self::answers($parseError),
            self::answers($parseError),
            self::AS_THE_SPECIFICATION_SAYS,
            '',
            [],
        ];

        yield 'a Request object that is not valid' => [
            '{"jsonrpc": "2.0", "method": 1, "params": "bar"}',
            self::answers($answered),
            self::answers($invalidRequest),
            self::DEVIATION,
            'Open: the code and the null id are as the specification says; only the message differs, "Invalid request" against "Invalid Request".',
            [],
        ];

        yield 'a batch whose JSON is not valid' => [
            '[{"jsonrpc": "2.0", "method": "sum", "params": [1,2,4], "id": "1"}, {"jsonrpc": "2.0", "method" ]',
            self::answers($parseError),
            self::answers($parseError),
            self::AS_THE_SPECIFICATION_SAYS,
            '',
            [],
        ];

        yield 'an empty array' => [
            '[]',
            self::answers($answered),
            self::answers($invalidRequest),
            self::DEVIATION,
            'Open: the code and the null id are as the specification says; only the message differs, "Invalid request" against "Invalid Request".',
            [],
        ];

        yield 'a batch that is not valid, of one' => [
            '[1]',
            self::answers($answered),
            [self::decodedBatch('[{"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null}]')],
            self::DEVIATION,
            'Deliberate: batches are not built here. The ACP documentation for v1 calls a message an individual request, notification or response and says nothing of batches, so an array is not opened: one invalid request is answered, not an array of answers.',
            [],
        ];

        yield 'a batch that is not valid, of three' => [
            '[1,2,3]',
            self::answers($answered),
            [self::decodedBatch('[
                {"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null},
                {"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null},
                {"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null}
            ]')],
            self::DEVIATION,
            'Deliberate: batches are not built here. The ACP documentation for v1 calls a message an individual request, notification or response and says nothing of batches, so an array is not opened: one invalid request is answered, not an array of answers.',
            [],
        ];

        yield 'a batch of requests and a notification' => [
            '[{"jsonrpc": "2.0", "method": "sum", "params": [1,2,4], "id": "1"}, {"jsonrpc": "2.0", "method": "notify_hello", "params": [7]}, {"jsonrpc": "2.0", "method": "subtract", "params": [42,23], "id": "2"}, {"foo": "boo"}, {"jsonrpc": "2.0", "method": "foo.get", "params": {"name": "myself"}, "id": "5"}, {"jsonrpc": "2.0", "method": "get_data", "id": "9"}]',
            self::answers($answered),
            [self::decodedBatch('[
                {"jsonrpc": "2.0", "result": 7, "id": "1"},
                {"jsonrpc": "2.0", "result": 19, "id": "2"},
                {"jsonrpc": "2.0", "error": {"code": -32600, "message": "Invalid Request"}, "id": null},
                {"jsonrpc": "2.0", "error": {"code": -32601, "message": "Method not found"}, "id": "5"},
                {"jsonrpc": "2.0", "result": ["hello", 5], "id": "9"}
            ]')],
            self::DEVIATION,
            'Deliberate: batches are not built here, so no request of it is run and one invalid request is answered.',
            [],
        ];

        yield 'a batch of notifications' => [
            '[{"jsonrpc": "2.0", "method": "notify_sum", "params": [1,2,4]}, {"jsonrpc": "2.0", "method": "notify_hello", "params": [7]}]',
            self::answers($answered),
            [],
            self::DEVIATION,
            'Deliberate: batches are not built here, so one invalid request is answered where the specification answers nothing.',
            [],
        ];
    }

    /**
     * Sends an example and the probe after it, and returns what was answered before the probe's answer and what the
     * handlers were given.
     *
     * @return array{list<array<string, mixed>>, list<array{string, array<mixed>}>}
     */
    private static function play(string $line): array
    {
        return Loop::run(static function () use ($line): array {
            $peer = new Peer();
            /** @var \ArrayObject<int, array{string, array<mixed>}> $invoked */
            $invoked = new \ArrayObject();
            $record = static function (string $method, callable $handler) use ($invoked): callable {
                return static function (array $params) use ($method, $handler, $invoked): array {
                    $invoked[] = [$method, $params];

                    return $handler($params);
                };
            };
            $subtract = static function (array $params): array {
                return ['value' => array_is_list($params) ? $params[0] - $params[1] : $params['minuend'] - $params['subtrahend']];
            };
            $peer->connection->register('subtract', $record('subtract', $subtract));
            $peer->connection->register('sum', $record('sum', static fn (array $params): array => ['value' => array_sum($params)]));
            $peer->connection->register('get_data', $record('get_data', static fn (): array => ['value' => ['hello', 5]]));
            $peer->connection->register('update', $record('update', static fn (): array => []));
            $peer->connection->register('notify_hello', $record('notify_hello', static fn (): array => []));
            $peer->connection->register('notify_sum', $record('notify_sum', static fn (): array => []));
            $peer->connection->register('probe', static fn (): array => []);

            $run = $peer->start();
            $peer->write($line."\n".self::PROBE."\n");
            $answers = [];
            while (self::PROBE_ANSWER !== $answer = $peer->nextLine()) {
                $answers[] = self::decoded($answer);
            }
            $peer->connection->close();
            $run->await();

            return [$answers, array_values($invoked->getArrayCopy())];
        });
    }

    /**
     * Whether the answers are what the specification shows: as many answers, each with the same version and id, an
     * error with the same code and message, or a result that is the specification's under "value".
     *
     * @param list<array<string, mixed>> $today
     * @param list<mixed>                $specification
     */
    private static function agrees(array $today, array $specification): bool
    {
        if (\count($today) !== \count($specification)) {
            return false;
        }

        foreach ($today as $index => $answer) {
            $expected = $specification[$index];
            if (!\is_array($expected) || ($expected['jsonrpc'] ?? null) !== ($answer['jsonrpc'] ?? null) || ($expected['id'] ?? null) !== ($answer['id'] ?? null)) {
                return false;
            }

            $error = $answer['error'] ?? null;
            if (\array_key_exists('error', $expected)) {
                $expectedError = $expected['error'];
                if (!\is_array($expectedError) || !\is_array($error) || ($expectedError['code'] ?? null) !== ($error['code'] ?? null) || ($expectedError['message'] ?? null) !== ($error['message'] ?? null) || \array_key_exists('result', $answer)) {
                    return false;
                }

                continue;
            }

            $result = $answer['result'] ?? null;
            if (null !== $error || !\is_array($result) || ($result['value'] ?? null) !== ($expected['result'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same array with the keys of every array in it sorted, so that the order of members does not matter.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function canonical(array $value): array
    {
        ksort($value);

        return array_map(static fn (mixed $item): mixed => \is_array($item) ? self::canonical($item) : $item, $value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function answers(string ...$lines): array
    {
        return array_values(array_map(self::decoded(...), $lines));
    }

    /**
     * A printed answer that is one object, decoded.
     *
     * @return array<string, mixed>
     */
    private static function decoded(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded)) {
            throw new \LogicException('The JSON of an example does not decode to an object.');
        }

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * A printed answer that is an array of answers, as a batch's is, decoded.
     *
     * @return list<mixed>
     */
    private static function decodedBatch(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw new \LogicException('The JSON of a batch answer does not decode to a list.');
        }

        return $decoded;
    }
}
