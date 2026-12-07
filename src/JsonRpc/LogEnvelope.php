<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

/**
 * What may be logged of a message that cannot be read. The message itself is payload, which is not for the logs.
 *
 * @internal for Connection
 */
final class LogEnvelope
{
    /**
     * The method and id of the message when they have the type the wire gives them, and its length.
     *
     * @param array<string, mixed> $data
     *
     * @return array{method?: string, id?: string|int, bytes: int}
     */
    public static function of(string $line, array $data): array
    {
        $context = [];
        $method = $data['method'] ?? null;
        $id = $data['id'] ?? null;
        if (\is_string($method)) {
            $context['method'] = self::excerpt($method);
        }
        if (\is_int($id) || \is_string($id)) {
            $context['id'] = \is_int($id) ? $id : self::excerpt($id);
        }
        $context['bytes'] = \strlen($line);

        return $context;
    }

    /**
     * The start of a long value, cut between characters, with control characters made visible: a value that comes
     * from the peer must not forge lines in the logs.
     */
    private static function excerpt(string $value): string
    {
        $value = addcslashes($value, "\0..\37\177");

        if (\strlen($value) <= 200) {
            return $value;
        }

        return (string) preg_replace('/[\x80-\xFF]+\z/', '', substr($value, 0, 200)).'...';
    }
}
