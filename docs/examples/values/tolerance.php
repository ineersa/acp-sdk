<?php

use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;

// An optional property of the wrong type is read as absent, and a property the schema does not know is dropped.
echo json_encode(ToolCallUpdate::fromArray(['toolCallId' => 'call-1', 'title' => 42, 'mood' => 'cheerful'])), PHP_EOL;
echo json_encode(PromptRequest::fromArray(['sessionId' => 'sess_1', 'prompt' => [], '_meta' => 'not a map'])), PHP_EOL;

// In a list the schema marks so, an item that cannot be built is dropped; the others are kept.
$call = ToolCallUpdate::fromArray(['toolCallId' => 'call-1', 'content' => [['type' => 'text', 'text' => 'kept'], 'not even an object']]);
// The content may be absent, or a null the peer wrote: ask for what it holds.
$kept = $call->content;
echo \is_array($kept) ? \count($kept) : 0, ' item kept: ', json_encode($kept), PHP_EOL;

// A required property that is missing, or of the wrong type, is refused, naming the property.
foreach ([['sessionId' => 'sess_1'], ['sessionId' => 'sess_1', 'prompt' => 'not a list']] as $data) {
    try {
        PromptRequest::fromArray($data);
    } catch (\InvalidArgumentException $exception) {
        echo $exception->getMessage(), PHP_EOL;
    }
}
