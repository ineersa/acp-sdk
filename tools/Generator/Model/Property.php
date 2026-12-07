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
 * Requiredness and nullability are kept apart: the schema has properties that are both, and a
 * required nullable property has to be written even when it is null.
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
     * Optional: not required, or nullable.
     */
    public function optional(): bool
    {
        return !$this->required || $this->nullable;
    }

    /**
     * The same property as optional: any single alternative makes the object that carries it valid.
     */
    public function asOptional(): self
    {
        return !$this->required ? $this : new self($this->json, $this->name, $this->type, false, $this->nullable, $this->tolerant, $this->skipInvalid, $this->defaultOnNull, $this->default, $this->hasDefault, $this->description);
    }
}
