<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * The wire fixtures the SDK reads differently today from how upstream wrote them, each with its causes.
 *
 * A cause is either to be fixed, and names the plan item that removes it, or by design, and names the rule that
 * makes it. A fixture listed here must show exactly its causes: each of its causes must hold of what the SDK made
 * of it, and everything that differs must be accounted for by one of them. A fixture that is not listed here must
 * come back as it went in, as the class it names. A fix deletes the fixtures it makes false.
 *
 * @phpstan-import-type Reading from WireReading
 */
final class WireDifferences
{
    public const string NULL_DROPPED = 'to be fixed, finding 1 (the JsonNull PR): an explicit null is written as an absent member';

    public const string REQUIRED_NULLABLE = 'to be fixed, finding 1 (the JsonNull PR): a required member that accepts null is treated as optional, so a value without it reads';

    public const string SCOPE_UNVALIDATED = 'to be fixed, finding 7 (the union dispatch PR): a value that is an instance of none of the union\'s alternatives is accepted';

    public const string UNKNOWN_OVER_UNTAGGED = 'to be fixed, finding 8 (the union dispatch PR): a tag no tagged member claims goes to the Unknown class although an untagged member fits';

    public const string TOLERANT_MEMBER_ABSENT = 'by design, tolerance: a member of the wrong type is read as absent';

    public const string UNKNOWN_MEMBER_DROPPED = 'by design, tolerance: a member the definition does not declare is dropped';

    public const string INVALID_ITEMS_DROPPED = 'by design, tolerance: list items that do not read are dropped, and the rest keep their order';

    public const string UNKNOWN_VALUE_KEPT = 'by design, tolerance: a value the definition does not know, an enum value or a union tag, is kept as it came';

    public const string EMPTY_DEFAULT_WRITTEN = 'by design, tolerance: a list or a map that defaults on null is written as empty although it was absent';

    public const string EMPTY_OBJECT_AS_LIST = 'by design, the limitation the README names: an empty object arrives as an empty list and is written as one';

    /**
     * Each cause and the fixtures that are instances of a definition and show it, by their key.
     *
     * @var array<string, list<string>>
     */
    private const array TYPED = [
        self::NULL_DROPPED => [
            'docs/TerminalOutputResponse/1.json', 'docs/WaitForTerminalExitResponse/1.json',
            'rust/ClientCapabilities/2.json', 'rust/ClientCapabilities/4.json', 'rust/ClientCapabilities/14.json', 'rust/ClientCapabilities/15.json',
            'rust/ClientCapabilities/16.json', 'rust/ClientCapabilities/17.json', 'rust/ClientSessionCapabilities/2.json', 'rust/StateUpdate/3.json',
            'scope/CreateElicitationRequest/1.json', 'scope/CreateElicitationRequest/10.json', 'scope/CreateElicitationRequest/19.json',
        ],
        self::REQUIRED_NULLABLE => ['dispatch/CancelRequestNotification/1.json'],
        self::SCOPE_UNVALIDATED => [
            'scope/CreateElicitationRequest/4.json', 'scope/CreateElicitationRequest/13.json', 'scope/CreateElicitationRequest/22.json', 'rust/ElicitationPropertySchema/2.json',
        ],
        self::UNKNOWN_OVER_UNTAGGED => ['dispatch/SetSessionConfigOptionRequest/1.json'],
        self::TOLERANT_MEMBER_ABSENT => [
            'rust/InitializeRequest/1.json', 'rust/InitializeResponse/1.json', 'rust/AgentCapabilities/1.json', 'rust/SessionCapabilities/2.json',
            'rust/SessionCapabilities/3.json', 'rust/SessionCapabilities/4.json', 'rust/StateUpdate/2.json', 'rust/ClientCapabilities/5.json',
            'rust/ClientCapabilities/10.json', 'rust/ClientCapabilities/11.json', 'rust/ClientCapabilities/12.json', 'rust/AuthCapabilities/1.json',
        ],
        self::UNKNOWN_MEMBER_DROPPED => [
            'rust/SessionInfo/1.json', 'rust/ClientSessionCapabilities/3.json', 'rust/AgentCapabilities/2.json',
            'scope/CreateElicitationRequest/3.json', 'scope/CreateElicitationRequest/12.json',
        ],
        self::INVALID_ITEMS_DROPPED => ['rust/InitializeResponse/2.json'],
        self::EMPTY_DEFAULT_WRITTEN => ['rust/InitializeResponse/2.json'],
        self::UNKNOWN_VALUE_KEPT => [
            'rust/PromptResponse/2.json', 'rust/ElicitationSchema/2.json', 'rust/SessionUpdate/1.json', 'rust/SessionUpdate/2.json', 'rust/SessionUpdate/3.json',
        ],
        // rust/ElicitationPropertySchema/2.json shows this next to the unvalidated scope above.
        self::EMPTY_OBJECT_AS_LIST => ['rust/ElicitationPropertySchema/2.json'],
    ];

    /**
     * Each cause and the whole messages that show it, by their key.
     *
     * @var array<string, list<string>>
     */
    private const array MESSAGES = [
        self::EMPTY_OBJECT_AS_LIST => [
            'docs/InitializeResponse/1.json', 'docs/InitializeResponse/4.json', 'docs/InitializeResponse/5.json', 'docs/InitializeResponse/7.json',
            'docs/InitializeResponse/8.json', 'docs/InitializeResponse/9.json', 'docs/InitializeRequest/4.json', 'docs/SessionNotification/23.json',
        ],
    ];

    /**
     * The causes a fixture that is an instance of a definition is listed with.
     *
     * @return list<string>
     */
    public static function typed(string $key): array
    {
        return self::causes(self::TYPED, $key);
    }

    /**
     * The causes a whole message is listed with.
     *
     * @return list<string>
     */
    public static function message(string $key): array
    {
        return self::causes(self::MESSAGES, $key);
    }

    /**
     * Every fixture listed, by its key, for the fixtures that are not listed any more to be noticed.
     *
     * @return list<string>
     */
    public static function typedKeys(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::TYPED))));
    }

    /**
     * Every whole message listed, by its key, for the messages that are not listed any more to be noticed.
     *
     * @return list<string>
     */
    public static function messageKeys(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::MESSAGES))));
    }

    /**
     * Whether what the SDK made of a fixture shows a cause.
     *
     * @param Reading $reading
     */
    public static function holds(string $cause, array $reading): bool
    {
        return match ($cause) {
            self::NULL_DROPPED => $reading['accepted'] && [] !== self::lines($reading, '/: null -> absent$/'),
            self::REQUIRED_NULLABLE => $reading['accepted'] && 'invalid' === $reading['schema'] && 'refuses' === $reading['upstream'] && [] === $reading['differences'],
            self::SCOPE_UNVALIDATED => $reading['accepted'] && 'invalid' === $reading['schema'],
            self::UNKNOWN_OVER_UNTAGGED => $reading['accepted'] && true === $reading['untaggedFits']
                && str_ends_with((string) $reading['class'], '\\Unknown'.(string) $reading['definition']),
            self::TOLERANT_MEMBER_ABSENT => 'invalid' === $reading['schema'] && true === $reading['validAgain'] && [] !== self::lines($reading, '/: (?!null -> absent).+ -> absent$/'),
            self::UNKNOWN_MEMBER_DROPPED => 'valid' === $reading['schema'] && [] !== self::lines($reading, '/: (?!null -> absent).+ -> absent$/'),
            self::INVALID_ITEMS_DROPPED => [] !== self::lines($reading, '/: \d+ items -> \d+ items$/'),
            self::UNKNOWN_VALUE_KEPT => $reading['accepted'] && 'invalid' === $reading['schema'] && [] === $reading['differences'],
            self::EMPTY_DEFAULT_WRITTEN => [] !== self::lines($reading, '/: absent -> (\{\}|\[\])$/'),
            self::EMPTY_OBJECT_AS_LIST => [] !== self::lines($reading, '/: \{\} -> \[\]$/'),
            default => throw new \LogicException("Unknown cause: {$cause}"),
        };
    }

    /**
     * Whether a cause explains one line of what differs.
     *
     * @param Reading $reading
     */
    public static function accountsFor(string $cause, string $difference, array $reading): bool
    {
        return match ($cause) {
            self::NULL_DROPPED => 1 === preg_match('/: null -> absent$/', $difference),
            self::TOLERANT_MEMBER_ABSENT, self::UNKNOWN_MEMBER_DROPPED => 1 === preg_match('/: (?!null -> absent).+ -> absent$/', $difference),
            self::INVALID_ITEMS_DROPPED => self::isInAShorterList($difference, $reading),
            self::EMPTY_OBJECT_AS_LIST => 1 === preg_match('/: \{\} -> \[\]$/', $difference),
            self::EMPTY_DEFAULT_WRITTEN => 1 === preg_match('/: absent -> (\{\}|\[\])$/', $difference),
            default => false,
        };
    }

    /**
     * @param array<string, list<string>> $listed
     *
     * @return list<string>
     */
    private static function causes(array $listed, string $key): array
    {
        $causes = [];
        foreach ($listed as $cause => $keys) {
            if (\in_array($key, $keys, true)) {
                $causes[] = (string) $cause;
            }
        }

        return $causes;
    }

    /**
     * The lines of what differs that match a pattern.
     *
     * @param Reading $reading
     *
     * @return list<string>
     */
    private static function lines(array $reading, string $pattern): array
    {
        return array_values((array) preg_grep($pattern, $reading['differences']));
    }

    /**
     * Whether a line is that a list lost items, or is about a member of such a list, whose items moved up.
     * Not a member that was absent and is written as an empty list or map: that is the default's doing.
     *
     * @param Reading $reading
     */
    private static function isInAShorterList(string $difference, array $reading): bool
    {
        if (1 === preg_match('/: absent -> (\{\}|\[\])$/', $difference)) {
            return false;
        }
        foreach (self::lines($reading, '/^(.+): \d+ items -> \d+ items$/') as $count) {
            $list = substr($count, 0, (int) strrpos($count, ':'));
            if ($difference === $count || str_starts_with($difference, $list.'/')) {
                return true;
            }
        }

        return false;
    }
}
