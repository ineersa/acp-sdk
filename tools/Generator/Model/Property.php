<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * One property of an object or of a union member.
 *
 * Requiredness and nullability are kept apart, because the schema has properties that are both. The generated code
 * does not keep them apart yet: a nullable property is treated like an optional one (see optional()), required or
 * not, so a required nullable property is accepted when it is missing or null and is left out when it is null.
 */
final readonly class Property
{
    /**
     * @param mixed $default the schema's default, when it declares one
     */
    public function __construct(
        public readonly string $json,
        public readonly string $name,
        public readonly Type $type,
        public readonly bool $required,
        public readonly bool $nullable,
        public readonly bool $tolerant,
        public readonly bool $skipInvalid,
        public readonly bool $defaultOnNull,
        public readonly mixed $default,
        public readonly bool $hasDefault,
        public readonly string $description,
    ) {
    }

    /**
     * Optional, as the generated code treats it: not required, or nullable.
     */
    public function optional(): bool
    {
        return !$this->required || $this->nullable;
    }

    /**
     * Adds the property to the list unless one with the same JSON name is in it already.
     *
     * @param list<Property> $props
     */
    public static function addUnlessNamed(array &$props, self $prop): void
    {
        foreach ($props as $existing) {
            if ($existing->json === $prop->json) {
                return;
            }
        }

        $props[] = $prop;
    }

    /**
     * The same property as optional: any single alternative makes the object that carries it valid.
     */
    public function asOptional(): self
    {
        return !$this->required ? $this : new self($this->json, $this->name, $this->type, false, $this->nullable, $this->tolerant, $this->skipInvalid, $this->defaultOnNull, $this->default, $this->hasDefault, $this->description);
    }
}
