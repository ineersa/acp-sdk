<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Support;

/**
 * Checks every stage fails through: loudly, naming the place in the schema.
 *
 * @internal
 */
final class Assert
{
    /**
     * @return array<array-key, mixed>
     */
    public static function array(mixed $value, string $ctx = ''): array
    {
        if (!\is_array($value)) {
            self::fail($ctx, 'expected an object or array');
        }

        return $value;
    }

    public static function string(mixed $value, string $ctx = ''): string
    {
        if (!\is_string($value)) {
            self::fail($ctx, 'expected a string');
        }

        return $value;
    }

    public static function fail(string $ctx, string $message): never
    {
        throw new \RuntimeException("{$ctx}: {$message}");
    }

    private function __construct()
    {
    }
}
