<?php

use Ineersa\AcpSdk\JsonNull;
use Ineersa\AcpSdk\Schema\CancelRequestNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\SubagentUpdate;

// Of SubagentUpdate::$title the schema says: "Omitted means unchanged. `null` clears it."
$written = static fn (SubagentUpdate $update): string => json_encode($update, JSON_THROW_ON_ERROR);
echo $written(new SubagentUpdate(sessionId: 'sess_1')), PHP_EOL;
echo $written(new SubagentUpdate(sessionId: 'sess_1', title: null)), PHP_EOL;
echo $written(new SubagentUpdate(sessionId: 'sess_1', title: JsonNull::VALUE)), PHP_EOL;

// Reading: a null the peer wrote is kept as JsonNull::VALUE, and wasNull() tells it from an omitted member.
$update = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => null]);
if ($update instanceof SubagentUpdate) {
    echo $update->wasNull('title') ? 'the peer wrote null' : 'no member', '; ', \is_string($update->title) ? 'there is a title' : 'there is no title', PHP_EOL;
}

// A required property that accepts null has no default: it is always written.
echo json_encode(new CancelRequestNotification(requestId: null)), PHP_EOL;
try {
    CancelRequestNotification::fromArray([]);
} catch (\InvalidArgumentException $exception) {
    echo $exception->getMessage(), PHP_EOL;
}
