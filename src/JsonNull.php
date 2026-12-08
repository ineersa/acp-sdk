<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk;

/**
 * An explicit null on the wire, kept by every property that may be omitted and may be null, because on some of
 * them a null does not mean the same as an omitted member.
 *
 * A generated class types a property that may be omitted and may be null as `T|JsonNull|null`: `null` is an
 * omitted member, and `JsonNull::VALUE` a member the peer wrote as `null`. Give the marker to a constructor to
 * write a `null`. The class's `wasNull()` tells it from an omitted member, which is the same as comparing the
 * property with `JsonNull::VALUE`. `jsonSerialize()` writes it as `null` again, so a value read from one peer
 * and sent to another keeps it.
 *
 * Whether the two differ, the schema says in the property's own description, for instance: "Omitted means
 * unchanged. `null` clears it."
 */
enum JsonNull
{
    case VALUE;
}
