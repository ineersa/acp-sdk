<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Interpret;

/**
 * The schema document as it was read: nothing is interpreted yet.
 */
final readonly class Document
{
    /**
     * @param array<string, array<string, mixed>> $definitions by name, as the schema declares them
     * @param array<string, mixed>                $root        the document without its definitions
     */
    public function __construct(
        public readonly string $tag,
        public readonly array $definitions,
        public readonly array $root,
    ) {
    }
}
