<?php

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;

// A value is built with named arguments, one per property of the schema, and written back with jsonSerialize().
$prompt = new PromptRequest(sessionId: 'sess_1', prompt: [new Text('List the files')], meta: ['traceId' => 'abc-123']);
echo json_encode($prompt, JSON_UNESCAPED_SLASHES), PHP_EOL;

// A value is read from what json_decode() gave for the wire, with fromArray(). A union takes the class of
// the variant its tag names.
$wire = json_decode('{"sessionUpdate": "agent_message_chunk", "content": {"type": "text", "text": "Hi"}, "_meta": {"traceId": "abc-123"}}', true);
$update = SessionUpdate::fromArray($wire);
echo $update::class, PHP_EOL;

// Inside the value, a content block is a union too. The base type of a union declares no property of its
// variants, not even `_meta`: ask for the variant before reading one.
if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
    echo $update->content::class, ': ', $update->content->text, PHP_EOL;

    // The `_meta` member of the wire is the property $meta, and is written back as `_meta` with everything it held.
    echo json_encode($update->meta), PHP_EOL;
}
