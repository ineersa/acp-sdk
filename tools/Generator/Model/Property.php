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
 * Requiredness and nullability are kept apart, because the schema has properties that are both, and the generated
 * code tells the four kinds apart: a property that is not required may be left out (omittable()), one that may be
 * null has a PHP type that admits null (optional()), and one that is both keeps a null the peer wrote as
 * JsonNull::VALUE (keepsNull()), which is not an omitted member. A property that is required and may be null is
 * written even when it is null.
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
     * Whether the PHP type of the property admits null: it is not required, and null is an omitted member; or it may
     * be null.
     */
    public function optional(): bool
    {
        return !$this->required || $this->nullable;
    }

    /**
     * Whether the member may be left out on the wire: the property is not required. Its constructor parameter has a
     * default, and jsonSerialize() writes the member only when the value is not null.
     */
    public function omittable(): bool
    {
        return !$this->required;
    }

    /**
     * Whether an explicit null on the wire is kept as such: the property is not required and may be null, so a null
     * the peer wrote means something else than an omitted member. The property then holds JsonNull::VALUE.
     */
    public function keepsNull(): bool
    {
        return !$this->required && $this->nullable;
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
