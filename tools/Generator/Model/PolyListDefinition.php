<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * A union of list shapes: a list of items, each of any of the given classes.
 */
final readonly class PolyListDefinition extends Definition
{
    /**
     * @param list<string> $classes names of the item classes
     */
    public function __construct(
        string $name,
        string $description,
        public readonly array $classes,
    ) {
        parent::__construct($name, $description);
    }
}
