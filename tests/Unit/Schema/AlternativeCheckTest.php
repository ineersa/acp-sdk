<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\GeneratingDocument;

/**
 * Folding an object's alternative shapes into optional properties keeps every property and loses the "at least one of
 * them" the schema states: the generated reading states it again.
 *
 * On the vendored schema the check reaches the three elicitation variants alone (the idle state update folds
 * alternatives in too, and one of them requires nothing), so the other shapes are generated here from documents written
 * for them, each in a child process under a memory limit.
 */
final class AlternativeCheckTest extends GeneratingDocument
{
    /**
     * One way is declared in the alternative itself, by the members it requires; the other by a shape it names.
     */
    public function testAnObjectIsRefusedWhenNoAlternativeHolds(): void
    {
        $class = $this->generated([
            ['type' => 'object', 'properties' => ['left' => ['type' => 'string']], 'required' => ['left']],
            ['allOf' => [['$ref' => '#/$defs/Other']]],
        ], [
            'Other' => ['type' => 'object', 'properties' => ['right' => ['type' => 'string']], 'required' => ['right']],
        ]);

        $this->assertStringContainsString('At least one of the alternatives folded in must hold: a left or a right must be there.', $class);
        $this->assertStringContainsString('if (null === $left && null === $right) {', $class);
        $this->assertStringContainsString("throw new \\InvalidArgumentException('Thing needs a left or a right.');", $class);
    }

    /**
     * The shape of the elicitation scope: a shape the alternative names through a nested anyOf, one of them.
     */
    public function testEachShapeNamedThroughANestedAnyOfIsAWayOfItsOwn(): void
    {
        $class = $this->generated([
            ['anyOf' => [['allOf' => [['$ref' => '#/$defs/BySession']]], ['allOf' => [['$ref' => '#/$defs/ByRequest']]]]],
        ], [
            'BySession' => ['type' => 'object', 'properties' => ['sessionId' => ['type' => 'string']], 'required' => ['sessionId']],
            'ByRequest' => ['type' => 'object', 'properties' => ['requestId' => ['type' => 'string']], 'required' => ['requestId']],
        ]);

        $this->assertStringContainsString('if (null === $sessionId && null === $requestId) {', $class);
        $this->assertStringContainsString("throw new \\InvalidArgumentException('Thing needs a sessionId or a requestId.');", $class);
    }

    /**
     * An alternative that requires nothing is a way that always holds: every object satisfies the alternatives, so
     * the reading refuses none.
     */
    public function testAnAlternativeThatRequiresNothingMakesEveryObjectValid(): void
    {
        $class = $this->generated([
            ['type' => 'object', 'properties' => ['left' => ['type' => 'string']], 'required' => ['left']],
            ['type' => 'object', 'properties' => ['middle' => ['type' => 'string']]],
        ], []);

        $this->assertStringContainsString('$left = ', $class, 'The properties of both alternatives are folded in.');
        $this->assertStringContainsString('$middle = ', $class);
        $this->assertStringNotContainsString('must hold', $class);
        $this->assertStringNotContainsString(' needs a ', $class);
    }

    public function testAnObjectWithoutAlternativesCarriesNoCheck(): void
    {
        $class = $this->generated([], []);

        $this->assertStringNotContainsString('must hold', $class);
        $this->assertStringNotContainsString(' needs a ', $class);
    }

    /**
     * Generates a document whose root names one object with the alternatives given, and returns the text of its class.
     *
     * @param list<array<string, mixed>>          $alternatives the alternative shapes of the object
     * @param array<string, array<string, mixed>> $definitions  further definitions the alternatives name
     */
    private function generated(array $alternatives, array $definitions): string
    {
        $thing = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']];
        $lines = $this->generate([
            '$defs' => ['Thing' => $alternatives ? [...$thing, 'anyOf' => $alternatives] : $thing] + $definitions,
            'properties' => ['r' => ['$ref' => '#/$defs/Thing']],
        ]);

        $this->assertSame('generated: src/Schema/Thing.php', $lines[0] ?? null);

        return implode("\n", \array_slice($lines, 1));
    }
}
