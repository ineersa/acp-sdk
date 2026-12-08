<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Transport\ProcessTransport;

/**
 * Runs the generator on a document in a child process, and returns what the child wrote to its stdout.
 *
 * The child runs under a memory limit: a generator that loses control dies there, in a fraction of a second, instead
 * of taking the memory of the test process with it. The bound in time is the watchdog of Loop, which fails the test
 * after ten seconds; the transport is then closed, which kills the child.
 */
final class Generating
{
    /**
     * The memory the child may use: many times what generating a small document needs, a fraction of what the test
     * process holds, and reached by a generator that lost control in well under a second.
     */
    public const string MEMORY = '64M';

    /**
     * Writes the document and its source where the child reads them, and generates.
     *
     * @param array<string, mixed> $document the content of schema.json
     *
     * @return array{int, list<string>} the exit code of the child, and the lines it wrote to its stdout
     */
    public static function run(string $dir, array $document, RecordingLogger $logger): array
    {
        file_put_contents($dir.'/schema.json', json_encode($document, \JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/source.json', json_encode(['tag' => 'schema-v1'], \JSON_THROW_ON_ERROR));
        $transport = ProcessTransport::start([
            \PHP_BINARY,
            '-d',
            'memory_limit='.self::MEMORY,
            \dirname(__DIR__).'/Fixtures/generating.php',
            $dir.'/schema.json',
            $dir.'/source.json',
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

        return $result;
    }

    /**
     * What the child said, on its stdout and in its stderr, for the message of an assertion on its exit code. It has
     * exited and all it wrote to its stderr was forwarded: a child that lost its memory said so there.
     *
     * @param list<string> $lines
     */
    public static function said(array $lines, RecordingLogger $logger): string
    {
        return implode("\n", [...$lines, ...array_map(self::told(...), $logger->records)]);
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

    private function __construct()
    {
    }
}
