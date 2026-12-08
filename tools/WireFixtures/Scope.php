<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\WireFixtures;

/**
 * The elicitation-scope table of scripts/schema-tests/elicitation.test.mjs: one test that runs nine scopes under three
 * modes and says of each whether it is valid. The instances are expanded here as the test expands them.
 *
 * That test states its verdicts for the schema of protocol v2, which is stricter than the v1 schema this SDK is
 * generated from, so a verdict counts only where the v1 schema says the same.
 *
 * @internal
 */
final class Scope
{
    private const string FILE = 'scripts/schema-tests/elicitation.test.mjs';

    /** The lines of the test at the pinned commit, from its loop to the end of the table. A change there stops the fetch until the table is read again. */
    private const int FIRST_LINE = 5;

    private const int LINES = 32;

    private const string AS_READ = 'ca383419e027e40b1af25465ce75053cbc261eb651e8c43f0ee00aeb6fe9d14b';

    /** The modes the scopes are run under; the last is one the schema does not know. */
    private const array MODES = [
        ['mode' => 'form', 'requestedSchema' => ['type' => 'object', 'properties' => []]],
        ['mode' => 'url', 'url' => 'https://example.org', 'elicitationId' => 'e'],
        ['mode' => '_custom'],
    ];

    /** The nine scopes, the first three of which the test says are valid. */
    private const array SCOPES = [
        ['sessionId' => 's', 'toolCallId' => null],
        ['sessionId' => 's', 'toolCallId' => 't'],
        ['requestId' => 0, 'futureField' => true],
        [],
        ['sessionId' => 's', 'requestId' => 1],
        ['sessionId' => 's', 'requestId' => null],
        ['sessionId' => null, 'requestId' => 1],
        ['requestId' => 1, 'toolCallId' => 't'],
        ['requestId' => 1, 'toolCallId' => null],
    ];

    private const int VALID = 3;

    /**
     * @return list<array<string, mixed>>
     */
    public static function entries(string $tree): array
    {
        $lines = file($tree.'/'.self::FILE);
        if (false === $lines) {
            throw new \RuntimeException('could not read '.self::FILE.'.');
        }
        if (self::AS_READ !== hash('sha256', implode('', \array_slice($lines, self::FIRST_LINE - 1, self::LINES)))) {
            throw new \RuntimeException(self::FILE.' changed since its scope table was read; read it again.');
        }
        $entries = [];
        foreach (self::MODES as $mode) {
            if (isset($mode['requestedSchema'])) {
                $mode['requestedSchema']['properties'] = new \stdClass();
            }
            foreach (self::SCOPES as $i => $scope) {
                $entries[] = ['group' => 'scope', 'definition' => 'CreateElicitationRequest', 'pointer' => null, 'role' => 'instance',
                    'json' => json_encode((object) array_merge($mode, ['message' => 'Choose'], $scope), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
                    'upstream' => $i < self::VALID ? 'valid' : 'invalid', 'asserted' => true, 'reason' => null,
                    'source' => ['file' => self::FILE, 'line' => self::FIRST_LINE, 'test' => 'elicitation scope is selected by key presence']];
            }
        }

        return $entries;
    }

    private function __construct()
    {
    }
}
