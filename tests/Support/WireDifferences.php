<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * The wire fixtures the SDK reads differently today from how upstream wrote them, each with its causes and with
 * every difference.
 *
 * A cause is either to be fixed, and names the plan item that removes it, or by design, and names the rule that
 * makes it. A fixture listed here must show exactly its causes: each of its causes must hold of what the SDK made
 * of it, and what the SDK wrote back must differ from what went in exactly as listed, nowhere else. A cause excuses
 * the members and items its fixtures name here, not whatever else may have the same shape. A fixture that is not
 * listed here must come back as it went in, as the class it names. A fix deletes the fixtures it makes false.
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
     * Each fixture that is an instance of a definition and is read differently, by its key: its causes, and every
     * difference between what went in and what the SDK wrote back, as JsonDiff writes it, uncut.
     *
     * @var array<string, array{causes: list<string>, differences: list<string>}>
     */
    private const array TYPED = [
        'docs/TerminalOutputResponse/1.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/exitStatus/signal: null -> absent']],
        'docs/WaitForTerminalExitResponse/1.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/signal: null -> absent']],
        'rust/ClientCapabilities/2.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/subagents: null -> absent']],
        'rust/ClientCapabilities/4.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/elicitation: null -> absent']],
        'rust/ClientCapabilities/14.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/session: null -> absent']],
        'rust/ClientCapabilities/15.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/session/configOptions: null -> absent']],
        'rust/ClientCapabilities/16.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/session/configOptions/boolean: null -> absent']],
        'rust/ClientCapabilities/17.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/plan: null -> absent']],
        'rust/ClientSessionCapabilities/2.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/compaction: null -> absent']],
        'rust/StateUpdate/3.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/stopReason: null -> absent']],
        'scope/CreateElicitationRequest/1.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/toolCallId: null -> absent']],
        'scope/CreateElicitationRequest/10.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/toolCallId: null -> absent']],
        'scope/CreateElicitationRequest/19.json' => ['causes' => [self::NULL_DROPPED], 'differences' => ['the value/toolCallId: null -> absent']],
        'dispatch/CancelRequestNotification/1.json' => ['causes' => [self::REQUIRED_NULLABLE], 'differences' => []],
        'scope/CreateElicitationRequest/4.json' => ['causes' => [self::SCOPE_UNVALIDATED], 'differences' => []],
        'scope/CreateElicitationRequest/13.json' => ['causes' => [self::SCOPE_UNVALIDATED], 'differences' => []],
        'scope/CreateElicitationRequest/22.json' => ['causes' => [self::SCOPE_UNVALIDATED], 'differences' => []],
        // It shows an empty object written as a list, next to the scope it does not validate.
        'rust/ElicitationPropertySchema/2.json' => ['causes' => [self::SCOPE_UNVALIDATED, self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value: {} -> []']],
        'dispatch/SetSessionConfigOptionRequest/1.json' => ['causes' => [self::UNKNOWN_OVER_UNTAGGED], 'differences' => []],
        'rust/InitializeRequest/1.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/clientCapabilities: false -> absent']],
        'rust/InitializeResponse/1.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/agentCapabilities: false -> absent']],
        'rust/AgentCapabilities/1.json' => [
            'causes' => [self::TOLERANT_MEMBER_ABSENT],
            'differences' => [
                'the value/auth: false -> absent',
                'the value/loadSession: "yes" -> absent',
                'the value/mcpCapabilities/http: "yes" -> absent',
                'the value/promptCapabilities/embeddedContext: {} -> absent',
                'the value/promptCapabilities/image: "yes" -> absent',
                'the value/sessionCapabilities: false -> absent',
            ],
        ],
        'rust/SessionCapabilities/2.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/systemPrompt: "yes" -> absent']],
        'rust/SessionCapabilities/3.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/systemPrompt/mode/override: true -> absent']],
        'rust/SessionCapabilities/4.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/systemPrompt/mode: "override" -> absent']],
        'rust/StateUpdate/2.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/stopReason: false -> absent']],
        'rust/ClientCapabilities/5.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/elicitation: false -> absent']],
        'rust/ClientCapabilities/10.json' => [
            'causes' => [self::TOLERANT_MEMBER_ABSENT],
            'differences' => [
                'the value/fs/readTextFile: "yes" -> absent',
                'the value/terminal: {} -> absent',
            ],
        ],
        'rust/ClientCapabilities/11.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/fs: false -> absent']],
        'rust/ClientCapabilities/12.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/auth: false -> absent']],
        'rust/AuthCapabilities/1.json' => ['causes' => [self::TOLERANT_MEMBER_ABSENT], 'differences' => ['the value/terminal: {} -> absent']],
        'rust/SessionInfo/1.json' => ['causes' => [self::UNKNOWN_MEMBER_DROPPED], 'differences' => ['the value/archived: "yes" -> absent']],
        'rust/ClientSessionCapabilities/3.json' => ['causes' => [self::UNKNOWN_MEMBER_DROPPED], 'differences' => ['the value/cursors: {} -> absent']],
        'scope/CreateElicitationRequest/3.json' => ['causes' => [self::UNKNOWN_MEMBER_DROPPED], 'differences' => ['the value/futureField: true -> absent']],
        'scope/CreateElicitationRequest/12.json' => ['causes' => [self::UNKNOWN_MEMBER_DROPPED], 'differences' => ['the value/futureField: true -> absent']],
        'rust/InitializeResponse/2.json' => [
            'causes' => [self::INVALID_ITEMS_DROPPED, self::EMPTY_DEFAULT_WRITTEN],
            'differences' => [
                'the value/authMethods/0/args: ["auth","--port",8123] -> absent',
                'the value/authMethods/0/env: absent -> {}',
                'the value/authMethods/0/id: "bad-args" -> "null-config"',
                'the value/authMethods/1/env: {"AUTH_MODE":"device","DEBUG":1} -> absent',
                'the value/authMethods/1/id: "bad-env" -> "agent"',
                'the value/authMethods/1/name: "Log in" -> "Agent login"',
                'the value/authMethods/1/type: "terminal" -> absent',
                'the value/authMethods: 4 items -> 2 items',
            ],
        ],
        'rust/PromptResponse/2.json' => ['causes' => [self::UNKNOWN_VALUE_KEPT], 'differences' => []],
        'rust/ElicitationSchema/2.json' => ['causes' => [self::UNKNOWN_VALUE_KEPT], 'differences' => []],
        'rust/SessionUpdate/1.json' => ['causes' => [self::UNKNOWN_VALUE_KEPT], 'differences' => []],
        'rust/SessionUpdate/2.json' => ['causes' => [self::UNKNOWN_VALUE_KEPT], 'differences' => []],
        'rust/SessionUpdate/3.json' => ['causes' => [self::UNKNOWN_VALUE_KEPT], 'differences' => []],
    ];

    /**
     * Each whole message that is read differently, by its key: its causes, and every difference.
     *
     * @var array<string, array{causes: list<string>, differences: list<string>}>
     */
    private const array MESSAGES = [
        'docs/InitializeResponse/1.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/result/agentCapabilities/auth/logout: {} -> []']],
        'docs/InitializeResponse/4.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/result/agentCapabilities/sessionCapabilities/delete: {} -> []']],
        'docs/InitializeResponse/5.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/result/agentCapabilities/sessionCapabilities/list: {} -> []']],
        'docs/InitializeResponse/7.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/result/agentCapabilities/sessionCapabilities/resume: {} -> []']],
        'docs/InitializeResponse/8.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/result/agentCapabilities/sessionCapabilities/close: {} -> []']],
        'docs/InitializeResponse/9.json' => [
            'causes' => [self::EMPTY_OBJECT_AS_LIST],
            'differences' => [
                'the value/result/agentCapabilities/sessionCapabilities/systemPrompt/mode/override: {} -> []',
            ],
        ],
        'docs/InitializeRequest/4.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/params/clientCapabilities/subagents: {} -> []']],
        'docs/SessionNotification/23.json' => ['causes' => [self::EMPTY_OBJECT_AS_LIST], 'differences' => ['the value/params/update/capabilities/cancel: {} -> []']],
    ];

    /**
     * The causes a fixture that is an instance of a definition is listed with.
     *
     * @return list<string>
     */
    public static function typed(string $key): array
    {
        return self::TYPED[$key]['causes'] ?? [];
    }

    /**
     * The causes a whole message is listed with.
     *
     * @return list<string>
     */
    public static function message(string $key): array
    {
        return self::MESSAGES[$key]['causes'] ?? [];
    }

    /**
     * Every difference between what went in and what the SDK wrote back, for a fixture that is an instance of a
     * definition and is listed with its causes; none for one that is not, which must come back as it went in.
     *
     * @return list<string>
     */
    public static function typedDifferences(string $key): array
    {
        return self::TYPED[$key]['differences'] ?? [];
    }

    /**
     * Every difference for a whole message that is listed with its causes; none for one that is not. A fixture of the
     * documentation is both an instance and a message, and is listed for each reading apart.
     *
     * @return list<string>
     */
    public static function messageDifferences(string $key): array
    {
        return self::MESSAGES[$key]['differences'] ?? [];
    }

    /**
     * Every fixture listed, by its key, for the fixtures that are not listed any more to be noticed.
     *
     * @return list<string>
     */
    public static function typedKeys(): array
    {
        return array_keys(self::TYPED);
    }

    /**
     * Every whole message listed, by its key, for the messages that are not listed any more to be noticed.
     *
     * @return list<string>
     */
    public static function messageKeys(): array
    {
        return array_keys(self::MESSAGES);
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
}
