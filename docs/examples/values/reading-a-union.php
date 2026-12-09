<?php

use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\SessionUpdate;

// A tag a variant knows gives that variant.
echo SessionUpdate::fromArray(['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Hi']])::class, PHP_EOL;

// A tag that is a string no variant knows goes to the variant that takes any tag, where the union has one.
$mode = CreateElicitationRequest::fromArray(['mode' => 'voice', 'message' => 'Speak?', 'sessionId' => 'sess_1']);
echo $mode::class, ' -> ', json_encode($mode), PHP_EOL;

// On a union whose variant has no tag of its own, such a tag is left to that variant when it can read the value.
// The tag is not written back, since the variant declares none.
$server = McpServer::fromArray(['type' => 'acp', 'name' => 'docs', 'command' => 'npx', 'args' => []]);
echo $server::class, ' -> ', json_encode($server), PHP_EOL;

// A value no variant takes is kept as it came, in the Unknown… class of the union, and written back as it came.
$kept = SessionUpdate::fromArray(['sessionUpdate' => 'hologram', 'frames' => 3]);
echo $kept::class, ' -> ', json_encode($kept), PHP_EOL;
