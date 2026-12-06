<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema\Support;

/**
 * Builds schema-valid example payloads from the vendored schema document.
 *
 * Every property of an object is filled in, required or not, so that a round trip
 * exercises every generated constructor parameter.
 */
final class SchemaExamples
{
    /**
     * Tag value used for wildcard union members, i.e. values a newer peer may send.
     */
    public const UNKNOWN_TAG = 'something_new';

    /**
     * @param array<string, mixed> $document decoded schema document
     */
    public function __construct(
        private readonly array $document,
    ) {
    }

    /**
     * Example payload for a plain object definition, with every property filled in.
     *
     * Marker objects without properties are represented by an empty \stdClass, as an
     * empty PHP array would encode as a JSON list.
     *
     * @return array<string, mixed>|\stdClass
     */
    public function objectExample(string $name): array|\stdClass
    {
        return $this->definition($name);
    }

    /**
     * Example payload for the member of a union definition at the given position.
     *
     * @return array<string, mixed>
     */
    public function unionMemberExample(string $name, int $index): array
    {
        $def = $this->document['$defs'][$name] ?? null;
        \assert(\is_array($def));
        $member = ($def['anyOf'] ?? $def['oneOf'])[$index] ?? null;
        \assert(\is_array($member), "Union {$name} has no member {$index}.");

        return $this->memberValue($def, $member, $this->discriminatorOf($def));
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function value(array $schema): mixed
    {
        if (isset($schema['$ref'])) {
            return $this->definition(substr((string) $schema['$ref'], \strlen('#/$defs/')));
        }
        if (\array_key_exists('const', $schema)) {
            return $schema['const'];
        }
        if (isset($schema['enum'])) {
            return $schema['enum'][0];
        }
        if (isset($schema['anyOf']) || isset($schema['oneOf'])) {
            return $this->unionValue($schema);
        }
        if (isset($schema['allOf'])) {
            $merged = [];
            foreach ($schema['allOf'] as $sub) {
                \assert(\is_array($sub));
                $value = $this->value($sub);
                if (!\is_array($value)) {
                    return $value;
                }
                $merged += $value;
            }

            return isset($schema['properties']) ? $merged + $this->objectValue($schema) : $merged;
        }

        $type = null;
        foreach ((array) ($schema['type'] ?? []) as $candidate) {
            if ('null' !== $candidate) {
                $type = (string) $candidate;

                break;
            }
        }

        return match ($type) {
            'object' => $this->objectValue($schema),
            'array' => [$this->value($schema['items'] ?? ['type' => 'string'])],
            'string' => 'uri' === ($schema['format'] ?? null) ? 'https://example.test/' : 'str',
            'integer' => 1,
            'number' => 1.5,
            'boolean' => true,
            default => isset($schema['properties']) ? $this->objectValue($schema) : 'str',
        };
    }

    private function definition(string $name): mixed
    {
        $def = $this->document['$defs'][$name] ?? null;
        \assert(\is_array($def), "Unknown definition {$name}.");

        return $this->value($def);
    }

    /**
     * Picks a member of an inline or top-level union: the first tagged one, otherwise the
     * first object-shaped one, otherwise the first member that is not null.
     *
     * @param array<string, mixed> $schema
     */
    private function unionValue(array $schema): mixed
    {
        $members = $schema['anyOf'] ?? $schema['oneOf'];
        $disc = $this->discriminatorOf($schema);
        $fallback = null;
        foreach ($members as $member) {
            \assert(\is_array($member));
            if ('tagged' === $this->kindOf($member, $disc)) {
                return $this->memberValue($schema, $member, $disc);
            }
            $fallback ??= isset($member['allOf']) || isset($member['properties']) || 'object' === ($member['type'] ?? null) ? $member : null;
        }
        if (null !== $fallback) {
            return $this->memberValue($schema, $fallback, $disc);
        }
        foreach ($members as $member) {
            if ('null' !== ($member['type'] ?? null)) {
                return $this->value($member);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $union  the union definition (or inline union schema)
     * @param array<string, mixed> $member the chosen member schema
     * @param string|null          $disc   discriminator property name, when tagged
     *
     * @return array<string, mixed>
     */
    private function memberValue(array $union, array $member, ?string $disc): array
    {
        $data = $this->objectValue($member);
        \assert(\is_array($data));
        if (null !== $disc && 'wildcard' === $this->kindOf($member, $disc)) {
            $data[$disc] = self::UNKNOWN_TAG;
        }
        foreach ($union['properties'] ?? [] as $name => $prop) {
            \assert(\is_array($prop));
            $data[(string) $name] = $this->value($prop);
        }

        return $data;
    }

    /**
     * Merges the object shape of a schema: allOf references, alternatives of wildcard
     * members, declared properties and one entry for schema-typed additional properties.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>|\stdClass
     */
    private function objectValue(array $schema): array|\stdClass
    {
        $data = [];
        $merge = function (array $sub) use (&$data): void {
            if (isset($sub['$ref'])) {
                $value = $this->definition(substr((string) $sub['$ref'], \strlen('#/$defs/')));
                if (\is_array($value)) {
                    $data += $value;
                }
            } elseif (isset($sub['allOf']) || isset($sub['properties'])) {
                $data += $this->objectValue($sub);
            }
        };
        foreach ($schema['allOf'] ?? [] as $sub) {
            \assert(\is_array($sub));
            $merge($sub);
        }
        foreach ($schema['anyOf'] ?? [] as $alternative) {
            \assert(\is_array($alternative));
            foreach ($alternative['allOf'] ?? [] as $sub) {
                \assert(\is_array($sub));
                $merge($sub);
            }
        }
        foreach ($schema['properties'] ?? [] as $name => $prop) {
            \assert(\is_array($prop));
            $data[(string) $name] = $this->value($prop);
        }
        if (isset($schema['additionalProperties']) && \is_array($schema['additionalProperties'])) {
            $data['key'] = $this->value($schema['additionalProperties']);
        }
        if ([] === $data) {
            // an empty PHP array would encode as a JSON list, not as an object
            return \array_key_exists('additionalProperties', $schema) ? ['key' => 'str'] : new \stdClass();
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function discriminatorOf(array $schema): ?string
    {
        if (isset($schema['discriminator']['propertyName'])) {
            return (string) $schema['discriminator']['propertyName'];
        }
        $candidates = [];
        foreach ($schema['anyOf'] ?? $schema['oneOf'] ?? [] as $member) {
            \assert(\is_array($member));
            foreach ($member['properties'] ?? [] as $name => $prop) {
                if (\is_array($prop) && \array_key_exists('const', $prop)) {
                    $candidates[] = (string) $name;
                }
            }
        }
        $candidates = array_values(array_unique($candidates));

        return 1 === \count($candidates) ? $candidates[0] : null;
    }

    /**
     * @param array<string, mixed> $member
     *
     * @return 'tagged'|'untagged'|'wildcard'
     */
    private function kindOf(array $member, ?string $disc): string
    {
        $tagSchema = null !== $disc ? ($member['properties'][$disc] ?? null) : null;
        if (!\is_array($tagSchema)) {
            return 'untagged';
        }
        if (\array_key_exists('const', $tagSchema)) {
            return 'tagged';
        }

        return 'string' === ($tagSchema['type'] ?? null) ? 'wildcard' : 'untagged';
    }
}
