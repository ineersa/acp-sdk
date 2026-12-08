<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * What differs between a JSON value as it was read and the same value as it was written back, member order aside.
 *
 * An empty object and an empty list differ, as do a null and an absent member, an integer and the string that spells
 * it, and a list that lost an item. Each difference is one line: the path of the member, what was read, an arrow,
 * and what was written, where "absent" stands for a member that one of the two does not have. Nothing is cut short:
 * a line says all that was written. A number is compared as what it is: an integer and the float of the same value
 * differ, as `1` and `1.0` do on the wire.
 */
final class JsonDiff
{
    /**
     * @param mixed $read    a value decoded with json_decode($json, false)
     * @param mixed $written the same after the SDK read and wrote it, decoded the same way
     *
     * @return list<string> sorted
     */
    public static function between(mixed $read, mixed $written): array
    {
        $differences = [];
        self::walk($read, $written, '', $differences);
        sort($differences);

        return $differences;
    }

    /**
     * @param list<string> $differences
     */
    private static function walk(mixed $read, mixed $written, string $path, array &$differences): void
    {
        $at = '' === $path ? 'the value' : $path;
        $kind = self::kind($read);
        if ($kind !== self::kind($written) || ('value' === $kind && $read !== $written)) {
            $differences[] = "{$at}: ".self::show($read).' -> '.self::show($written);

            return;
        }
        if ('value' === $kind) {
            return;
        }
        $readMembers = self::members($read);
        $writtenMembers = self::members($written);
        if ('list' === $kind) {
            if (\count($readMembers) !== \count($writtenMembers)) {
                $differences[] = "{$at}: ".\count($readMembers).' items -> '.\count($writtenMembers).' items';
            }
        } else {
            foreach ($readMembers + $writtenMembers as $name => $_) {
                $inRead = \array_key_exists($name, $readMembers);
                $inWritten = \array_key_exists($name, $writtenMembers);
                if (!$inRead || !$inWritten) {
                    $differences[] = "{$at}/{$name}: ".($inRead ? self::show($readMembers[$name]) : 'absent').' -> '.($inWritten ? self::show($writtenMembers[$name]) : 'absent');
                }
            }
        }
        foreach (array_intersect_key($readMembers, $writtenMembers) as $name => $member) {
            self::walk($member, $writtenMembers[$name], "{$at}/{$name}", $differences);
        }
    }

    /** @return 'object'|'list'|'value' */
    private static function kind(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            return 'object';
        }

        return \is_array($value) ? (array_is_list($value) ? 'list' : 'object') : 'value';
    }

    /**
     * The members of an object by name, or the items of a list by position.
     *
     * @return array<string|int, mixed>
     */
    private static function members(mixed $value): array
    {
        return $value instanceof \stdClass ? get_object_vars($value) : (array) $value;
    }

    private static function show(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);
            ksort($members);
            $value = (object) $members;
        } elseif (\is_array($value) && !array_is_list($value)) {
            ksort($value);
        }
        $text = json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        // A whole float would be spelled as the integer of the same value.
        return \is_float($value) && !str_contains($text, '.') ? $text.'.0' : $text;
    }

    private function __construct()
    {
    }
}
