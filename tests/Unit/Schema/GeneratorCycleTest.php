<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A definition whose type is defined through itself has no PHP type: the generator refuses it, naming the cycle, rather
 * than resolving until the memory is gone.
 *
 * Each document is generated in a child process under a memory limit: should the refusal go, the child dies there in a
 * fraction of a second and this test fails, instead of the test process losing its memory. The bound in time is the
 * watchdog of Loop, which fails the test after ten seconds; the transport is then closed, which kills the child.
 */
final class GeneratorCycleTest extends TestCase
{
    /**
     * The memory the child may use: many times what generating a small document needs, a fraction of what the test
     * process holds, and reached by an unresolved cycle in well under a second.
     */
    private const string MEMORY = '64M';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/acp-sdk-cycle-'.getmypid();
        $this->assertTrue(is_dir($this->dir) || mkdir($this->dir));
    }

    protected function tearDown(): void
    {
        foreach (['schema.json', 'source.json'] as $file) {
            if (is_file($this->dir.'/'.$file)) {
                unlink($this->dir.'/'.$file);
            }
        }

        rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $document the content of schema.json
     */
    #[DataProvider('cycles')]
    public function testADefinitionWhoseTypeIsDefinedThroughItselfIsRefusedNamingTheCycle(array $document, string $message): void
    {
        $this->assertSame(['refused: '.$message], $this->generate($document));
    }

    /**
     * A definition that lists itself is not a cycle: an object is a type by its name alone, so the generated class
     * names itself in the type of its list, in what reads an item and in what writes one.
     */
    public function testADefinitionThatListsItselfIsGenerated(): void
    {
        $lines = $this->generate(self::document([
            'Node' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string'], 'children' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Node']]],
                'required' => ['name', 'children'],
            ],
        ]));

        $this->assertSame('generated: src/Schema/Node.php', $lines[0] ?? null);
        $class = implode("\n", \array_slice($lines, 1));
        $this->assertStringContainsString('@param list<Node> $children', $class);
        $this->assertStringContainsString('Node::fromArray($item)', $class);
        $this->assertStringContainsString('fn (Node $item): array => $item->jsonSerialize()', $class);
    }

    /**
     * A definition named by two properties is no cycle: its type is resolved once per property, and the first time is
     * over when the second begins. Only a definition something refers to gets a class, so the root names the object.
     */
    public function testADefinitionNamedByTwoPropertiesIsNoCycle(): void
    {
        $lines = $this->generate([
            '$defs' => [
                'Root' => ['type' => 'object', 'properties' => ['left' => ['$ref' => '#/$defs/A'], 'right' => ['$ref' => '#/$defs/A']]],
                'A' => ['oneOf' => [['allOf' => [['$ref' => '#/$defs/B']]]]],
                'B' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            ],
            'properties' => ['r' => ['$ref' => '#/$defs/Root']],
        ]);
        $generated = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'generated: ')));

        $this->assertSame(['generated: src/Schema/B.php', 'generated: src/Schema/Root.php'], $generated);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function cycles(): iterable
    {
        // the form the vendored schema gives an alias of one payload, e.g. AvailableCommandInput
        $aliasOf = static fn (string $target): array => ['oneOf' => [['allOf' => [['$ref' => '#/$defs/'.$target]]]]];

        yield 'a definition that names itself' => [
            self::document(['D0' => $aliasOf('D0')]),
            'def D0: a reference cycle is not supported (D0 -> D0)',
        ];
        yield 'two definitions naming each other' => [
            self::document(['First' => $aliasOf('Second'), 'Second' => $aliasOf('First')]),
            'def First: a reference cycle is not supported (First -> Second -> First)',
        ];
        yield 'a chain of aliases that closes' => [
            self::document(['First' => $aliasOf('Second'), 'Second' => $aliasOf('Third'), 'Third' => $aliasOf('First')]),
            'def First: a reference cycle is not supported (First -> Second -> Third -> First)',
        ];
    }

    /**
     * @param array<string, mixed> $definitions
     *
     * @return array<string, mixed>
     */
    private static function document(array $definitions): array
    {
        return ['$defs' => $definitions];
    }

    /**
     * Generates the document in a child, and returns what the child wrote to its stdout.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function generate(array $document): array
    {
        file_put_contents($this->dir.'/schema.json', json_encode($document, \JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/source.json', json_encode(['tag' => 'schema-v1'], \JSON_THROW_ON_ERROR));
        $logger = new RecordingLogger();
        $transport = ProcessTransport::start([
            \PHP_BINARY,
            '-d',
            'memory_limit='.self::MEMORY,
            \dirname(__DIR__, 2).'/Fixtures/generating.php',
            $this->dir.'/schema.json',
            $this->dir.'/source.json',
        ], null, [], $logger);

        try {
            /** @var array{int, list<string>} $result */
            $result = Loop::run(static function () use ($transport): array {
                $lines = [];
                while (null !== ($line = $transport->receive())) {
                    $lines[] = $line;
                }

                return [$transport->exitCode()->await(), $lines];
            });
        } finally {
            $transport->close();
        }

        // The child has exited and all it wrote to its stderr was forwarded: a child that lost its memory said so there.
        $this->assertSame(0, $result[0], implode("\n", [...$result[1], ...array_map(self::told(...), $logger->records)]));

        return $result[1];
    }

    /**
     * What a record says: the line of the child's stderr it forwarded, or else its message with its values filled in.
     *
     * @param array{level: string, message: string, context: array<string, mixed>} $record
     */
    private static function told(array $record): string
    {
        $line = $record['context']['line'] ?? null;
        if (\is_string($line)) {
            return $line;
        }

        $values = [];
        foreach ($record['context'] as $key => $value) {
            if (\is_scalar($value)) {
                $values['{'.$key.'}'] = (string) $value;
            }
        }

        return strtr($record['message'], $values);
    }
}
