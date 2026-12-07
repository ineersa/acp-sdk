<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * A type alias: a resolved scalar type, or the name of the definition it stands for.
 *
 * Exactly one of the two is set.
 */
final readonly class AliasDefinition extends Definition
{
    public function __construct(
        string $name,
        string $description,
        public readonly ?Type $type,
        public readonly ?string $target,
    ) {
        parent::__construct($name, $description);
    }
}
