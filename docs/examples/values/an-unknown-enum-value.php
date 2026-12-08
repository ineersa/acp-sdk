<?php

use Ineersa\AcpSdk\Schema\ToolCallUpdate;

// An enum property is typed as the enum or as the raw value: what a newer protocol sends is kept, not refused.
$update = ToolCallUpdate::fromArray(['toolCallId' => 'call-1', 'kind' => 'telepathy', 'status' => 'completed']);

// A known value is a case of the enum; an unknown one is the string as it came.
$show = static fn (mixed $value): string => $value instanceof \BackedEnum ? $value->name : var_export($value, true);
echo $show($update->kind), ', ', $show($update->status), PHP_EOL;

// And it is written back as it came.
echo json_encode($update), PHP_EOL;
