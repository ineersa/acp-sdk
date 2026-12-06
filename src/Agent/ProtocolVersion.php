<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Agent;

/**
 * The protocol versions this SDK speaks: stable v1.
 */
final class ProtocolVersion
{
    /**
     * The latest version supported, and the only one so far.
     */
    public const LATEST = 1;

    /**
     * The version to answer an initialize request with: the version the client asked for when it is supported,
     * the latest supported version otherwise.
     */
    public static function negotiate(int $requested): int
    {
        return self::LATEST === $requested ? $requested : self::LATEST;
    }
}
