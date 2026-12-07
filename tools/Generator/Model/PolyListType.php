<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * A list whose items are of any of the given classes.
 */
final readonly class PolyListType extends Type
{
    /**
     * @param list<string> $classes names of the item classes
     */
    public function __construct(
        public readonly array $classes,
        bool $nullable = false,
    ) {
        parent::__construct($nullable);
    }

    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($this->classes, $nullable);
    }
}
