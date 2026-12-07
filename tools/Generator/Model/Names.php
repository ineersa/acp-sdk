<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * The names the generator gives to what it generates: variant classes, enum cases and local variables.
 *
 * @internal
 */
final class Names
{
    /**
     * PHP keywords that cannot be used as class names.
     */
    private const array RESERVED = ['Abstract', 'And', 'Array', 'As', 'Break', 'Callable', 'Case', 'Catch', 'Class', 'Clone', 'Const', 'Continue', 'Declare', 'Default', 'Die', 'Do', 'Echo', 'Else', 'Elseif', 'Empty', 'Enddeclare', 'Endfor', 'Endforeach', 'Endif', 'Endswitch', 'Endwhile', 'Enum', 'Eval', 'Exit', 'Extends', 'Final', 'Finally', 'Fn', 'For', 'Foreach', 'Function', 'Global', 'Goto', 'If', 'Implements', 'Include', 'Include_once', 'Instanceof', 'Insteadof', 'Interface', 'Isset', 'List', 'Match', 'Namespace', 'New', 'Object', 'Or', 'Parent', 'Print', 'Private', 'Protected', 'Public', 'Readonly', 'Require', 'Require_once', 'Return', 'Self', 'Static', 'String', 'Switch', 'Throw', 'Trait', 'Try', 'Unset', 'Use', 'Var', 'While', 'Xor', 'Yield'];

    /**
     * The name of a union member's variant class: its tag, its title, or the payload it stands for. A name that is a
     * reserved word is followed by the discriminator's name, such as `StringType`.
     *
     * @param array<string, mixed> $member
     */
    public static function variant(string $kind, string $tag, array $member, ?string $payload, ?string $disc, string $ctx): string
    {
        $base = match ($kind) {
            UnionMember::TAGGED => self::pascal($tag),
            UnionMember::WILDCARD => self::pascal(isset($member['title']) ? Assert::string($member['title']) : 'other'),
            default => isset($member['title']) ? self::pascal(Assert::string($member['title'])) : ($payload ?? Assert::fail($ctx, 'untagged member without a title or payload')),
        };
        if (\in_array($base, self::RESERVED, true)) {
            $base .= self::pascal($disc ?? 'type');
        }

        return $base;
    }

    /**
     * The parts of a value run together, each starting with an upper-case letter: `tool_call_id` becomes `ToolCallId`.
     */
    public static function pascal(string $value): string
    {
        preg_match_all('/[A-Za-z0-9]+/', $value, $matches);

        return implode('', array_map(static fn (string $part): string => ucfirst($part), $matches[0]));
    }

    /**
     * Local variable that receives a parsed property; names used by the generated method itself get a suffix.
     */
    public static function localVariable(Property $p): string
    {
        return '$'.$p->name.(\in_array($p->name, ['data', 'v', 'item', 'key', 'additional', 'candidate', 'candidateValues'], true) ? 'Value' : '');
    }

    private function __construct()
    {
    }
}
