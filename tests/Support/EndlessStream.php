<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * A stream that always has data and never ends, standing in for the stderr of a process another process keeps
 * writing to: no real one can be relied on to write to a pipe faster than it is read.
 */
final class EndlessStream
{
    public const string SCHEME = 'acp-sdk-endless';

    /**
     * The bytes read from every such stream so far.
     */
    public static int $read = 0;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        self::$read += $count;

        return str_repeat('x', $count);
    }

    public function stream_eof(): bool
    {
        return false;
    }
}
