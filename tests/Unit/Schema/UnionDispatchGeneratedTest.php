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
 * The dispatch of a tagged union as the generator writes it, for the shapes the vendored schema lacks: two members
 * without a tag, and two members that take any tag. The classes each document gives are loaded here and read.
 */
final class UnionDispatchGeneratedTest extends GeneratingDocument
{
    /**
     * A tag no tagged member knows is left to the members without a tag in the order of the schema: the first that can
     * read the data takes it, and a later one is tried when it cannot.
     */
    public function testTheFirstMemberWithoutATagThatReadsTheDataTakesIt(): void
    {
        $union = $this->loaded('Order', [
            'Order' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['kind' => ['const' => 'known'], 'name' => ['type' => 'string']], 'required' => ['kind', 'name']],
                ['allOf' => [['$ref' => '#/$defs/First']]],
                ['allOf' => [['$ref' => '#/$defs/Second']]],
            ]],
            'First' => ['type' => 'object', 'properties' => ['shared' => ['type' => 'string']], 'required' => ['shared']],
            'Second' => ['type' => 'object', 'properties' => ['extra' => ['type' => 'string']], 'required' => ['extra']],
        ]);

        // both can read it: the first in the order of the schema
        $this->assertInstanceOf(self::variant($union, 'First'), $union::fromArray(['kind' => 'later', 'shared' => 's', 'extra' => 'e']));
        // only the second can: it is tried as well
        $this->assertInstanceOf(self::variant($union, 'Second'), $union::fromArray(['kind' => 'later', 'extra' => 'e']));
        // none can: the value is kept as it came
        $kept = $union::fromArray(['kind' => 'later']);
        $this->assertInstanceOf(self::variant($union, 'UnknownOrder'), $kept);
        $this->assertInstanceOf(\JsonSerializable::class, $kept);
        $this->assertSame(['kind' => 'later'], $kept->jsonSerialize());
    }

    /**
     * A string tag no tagged member knows is the members' that take any tag: each but the last is tried and passed
     * over, and the last one's reading is the union's. A value without a tag, or with one that is not a string, is kept.
     */
    public function testOfSeveralMembersTakingAnyTagTheLastOnesReadingIsTheUnions(): void
    {
        $union = $this->loaded('Wide', [
            'Wide' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['kind' => ['const' => 'known']], 'required' => ['kind']],
                ['title' => 'Wide one', 'type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'a' => ['type' => 'string']], 'required' => ['kind', 'a']],
                ['title' => 'Wide two', 'type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'b' => ['type' => 'string']], 'required' => ['kind', 'b']],
            ]],
        ]);

        $this->assertInstanceOf(self::variant($union, 'WideOne'), $union::fromArray(['kind' => 'later', 'a' => '1']));
        $this->assertInstanceOf(self::variant($union, 'WideTwo'), $union::fromArray(['kind' => 'later', 'b' => '2']));
        foreach ([['a' => '1'], ['kind' => 42, 'a' => '1']] as $data) {
            $kept = $union::fromArray($data);
            $this->assertInstanceOf(self::variant($union, 'UnknownWide'), $kept);
            $this->assertInstanceOf(\JsonSerializable::class, $kept);
            $this->assertSame($data, $kept->jsonSerialize());
        }

        // the last one is not passed over: its refusal is the union's
        $this->expectException(\InvalidArgumentException::class);
        // a member without a tag of its own names the union in its refusals
        $this->expectExceptionMessage('Wide.b is required.');
        $union::fromArray(['kind' => 'later']);
    }

    /**
     * The schema would need the payload's alternatives and the member's own to hold, each with alternatives of its own:
     * one list of ways cannot say that, so the generator refuses the member, naming it.
     */
    public function testAPayloadAndAMemberThatBothFoldAlternativesInAreRefused(): void
    {
        $this->assertSame(
            ['refused: Both member 0: a payload and a member that both fold alternatives in is not supported'],
            $this->generate([
                '$defs' => [
                    'Both' => ['oneOf' => [[
                        'title' => 'Member',
                        'type' => 'object',
                        'properties' => ['kind' => ['const' => 'm']],
                        'required' => ['kind'],
                        'allOf' => [['$ref' => '#/$defs/Payload']],
                        'anyOf' => [['allOf' => [['$ref' => '#/$defs/X']]]],
                    ]]],
                    'Payload' => ['type' => 'object', 'properties' => [], 'anyOf' => [['allOf' => [['$ref' => '#/$defs/P']]], ['allOf' => [['$ref' => '#/$defs/Q']]]]],
                    'P' => ['type' => 'object', 'properties' => ['p' => ['type' => 'string']], 'required' => ['p']],
                    'Q' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => ['q']],
                    'X' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']],
                ],
                'properties' => ['r' => ['$ref' => '#/$defs/Both']],
            ]),
        );
    }

    /**
     * The name of one of the union's classes: the union's own, or a variant's.
     *
     * @return class-string
     */
    private static function variant(string $union, string $variant): string
    {
        /** @var class-string $class */
        $class = $union.'\\'.$variant;

        return $class;
    }
}
