<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\WireFixtures;

/**
 * The JSON blocks of the stable v1 documentation pages, docs/protocol/v1/*.mdx. The draft/ directory is left out:
 * upstream files it under "Draft: In Progress and May Change", and it documents schema.unstable.json.
 *
 * A block that is a message names its definition through its method. A response names none, so it is read as the
 * response definition that validates its result and declares every member the result has, the one of the request
 * above it on the page preferred; one that fits none or several is kept and says so. A block that is no message is
 * an object, and the heading above it says which definition it is an instance of.
 *
 * @internal
 */
final class Docs
{
    public const string DIRECTORY = 'docs/protocol/v1';

    private const string BLOCK = '/^```json[^\n]*\n(.*?)^```/ms';

    /**
     * The objects that are instances of a definition, by the line their block starts on. Each label was read from the
     * heading above the block, and a label that stops validating stops the fetch.
     */
    private const array INSTANCES = [
        'authentication.mdx' => [84 => 'AuthMethod', 95 => 'AuthMethod'],
        'content.mdx' => [24 => 'ContentBlock', 46 => 'ContentBlock', 79 => 'ContentBlock', 108 => 'ContentBlock', 172 => 'ContentBlock'],
        'session-config-options.mdx' => [197 => 'SessionConfigOption'],
        'session-setup.mdx' => [496 => 'McpServer', 541 => 'McpServer', 592 => 'McpServer'],
        'tool-calls.mdx' => [280 => 'ToolCallContent', 294 => 'ToolCallContent', 319 => 'ToolCallContent', 341 => 'ToolCallContent', 370 => 'ToolCallLocation'],
    ];

    /** The objects that show one member of a definition rather than an instance of it. */
    private const array FRAGMENTS = [
        'elicitation.mdx' => [29],
        'session-config-options.mdx' => [150, 179],
    ];

    /**
     * @param array<string, \stdClass>      $defs     the definitions of the vendored schema
     * @param array<string, list<string>>   $byMethod the definitions that carry a method, by method
     * @param callable(string, mixed): bool $valid    whether a value is an instance of a definition
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(string $tree, array $defs, array $byMethod, callable $valid): array
    {
        $entries = [];
        foreach (glob($tree.'/'.self::DIRECTORY.'/*.mdx') ?: [] as $page) {
            $text = (string) file_get_contents($page);
            preg_match_all(self::BLOCK, $text, $blocks, \PREG_OFFSET_CAPTURE);
            $file = self::DIRECTORY.'/'.basename($page);
            $above = null;
            foreach ($blocks[1] as [$body, $offset]) {
                $line = substr_count(substr($text, 0, $offset), "\n");
                $value = json_decode($body, false, 512, \JSON_THROW_ON_ERROR);
                if (!$value instanceof \stdClass) {
                    throw new \RuntimeException("{$file}:{$line} is not a JSON object.");
                }
                $entry = ['group' => 'docs', 'definition' => null, 'pointer' => null, 'role' => '', 'json' => $body,
                    'source' => ['file' => $file, 'line' => $line, 'test' => null], 'upstream' => null, 'asserted' => true, 'reason' => null];
                $members = get_object_vars($value);
                $method = $members['method'] ?? null;
                if (\is_string($method)) {
                    $names = array_values(array_filter($byMethod[$method] ?? [], static fn (string $name): bool => !str_ends_with($name, 'Response')));
                    $entry['role'] = \array_key_exists('id', $members) ? 'request' : 'notification';
                    $entry['definition'] = $names[0] ?? null;
                    $entry['pointer'] = 'params';
                    if ([] === $names) {
                        $entry['asserted'] = false;
                        $entry['reason'] = 'a method the schema does not define';
                    }
                    if (\array_key_exists('id', $members)) {
                        $above = $method;
                    }
                } elseif (\array_key_exists('result', $members) || \array_key_exists('error', $members)) {
                    $entry = self::response($entry, $members, $defs, $byMethod, $valid, $above);
                } else {
                    $entry = self::object($entry, $entry['source']['file'], $line);
                    if (\is_string($entry['definition']) && !$valid($entry['definition'], $value)) {
                        throw new \RuntimeException("{$file}:{$line} is not an instance of {$entry['definition']}, the definition it is labelled with.");
                    }
                }
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, mixed>          $entry
     * @param array<string, mixed>          $members  the members of the message
     * @param array<string, \stdClass>      $defs
     * @param array<string, list<string>>   $byMethod
     * @param callable(string, mixed): bool $valid
     *
     * @return array<string, mixed>
     */
    private static function response(array $entry, array $members, array $defs, array $byMethod, callable $valid, ?string $above): array
    {
        if (\array_key_exists('error', $members)) {
            $entry['role'] = 'error response';
            $entry['definition'] = 'Error';
            $entry['pointer'] = 'error';

            return $entry;
        }
        $entry['role'] = 'response';
        $entry['pointer'] = 'result';
        $result = $members['result'];
        if (!$result instanceof \stdClass) {
            throw new \RuntimeException("{$entry['source']['file']}:{$entry['source']['line']} has a result that is not an object.");
        }
        $keys = array_map('strval', array_keys(get_object_vars($result)));
        $fits = [];
        foreach ($defs as $name => $definition) {
            if (!str_ends_with($name, 'Response') || !($definition->properties ?? null) instanceof \stdClass) {
                continue;
            }
            $declared = array_map('strval', array_keys(get_object_vars($definition->properties)));
            if ([] === array_diff($keys, $declared) && $valid($name, $result)) {
                $fits[] = $name;
            }
        }
        $preferred = null === $above ? [] : array_values(array_filter($byMethod[$above] ?? [], static fn (string $name): bool => str_ends_with($name, 'Response')));
        $entry['definition'] = ([] !== $preferred && \in_array($preferred[0], $fits, true)) ? $preferred[0] : (1 === \count($fits) ? $fits[0] : null);
        if (null === $entry['definition']) {
            $entry['asserted'] = false;
            $entry['reason'] = 'no response definition fits it alone: '.([] === $fits ? 'none declares every member of the result and validates it' : implode(', ', $fits).' do');
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private static function object(array $entry, string $file, int $line): array
    {
        $page = basename($file);
        $entry['role'] = 'object';
        $entry['definition'] = self::INSTANCES[$page][$line] ?? null;
        if (null !== $entry['definition']) {
            return $entry;
        }
        if (\in_array($line, self::FRAGMENTS[$page] ?? [], true)) {
            $entry['role'] = 'fragment';
            $entry['asserted'] = false;
            $entry['reason'] = 'a fragment: it shows members of a definition rather than an instance of it';

            return $entry;
        }
        throw new \RuntimeException("{$file}:{$line} is an object no label names; read the page and add it to Docs::INSTANCES or Docs::FRAGMENTS.");
    }

    private function __construct()
    {
    }
}
