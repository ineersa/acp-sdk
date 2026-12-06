<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Transport;

/**
 * Carries messages between the two ends of a connection.
 *
 * A transport only frames messages; it knows nothing about their content.
 */
interface Transport
{
    /**
     * Resolves with the next message without its framing, or with null once the stream has ended.
     */
    public function receive(): ?string;

    /**
     * Sends one message.
     */
    public function send(string $message): void;

    /**
     * Closes the transport: reads end immediately and further writes fail.
     */
    public function close(): void;
}
