<?php

use Ineersa\AcpSdk\Schema\ToolCallUpdate;

// Incoming JSON is decoded to arrays, so an empty object and an empty list arrive as the same value, and an
// empty object goes back out as a list.
$update = ToolCallUpdate::fromArray(json_decode('{"toolCallId": "call-1", "rawInput": {}}', true));
echo json_encode($update), PHP_EOL;

// An object whose keys are 0, 1, ... arrives as a list as well.
$update = ToolCallUpdate::fromArray(json_decode('{"toolCallId": "call-1", "rawInput": {"0": "a", "1": "b"}}', true));
echo json_encode($update), PHP_EOL;

// To send an empty object in such a value, give it as one.
echo json_encode(new ToolCallUpdate(toolCallId: 'call-1', rawInput: (object) [])), PHP_EOL;
