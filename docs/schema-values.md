# Schema values

Every type of the protocol lives under the `Ineersa\AcpSdk\Schema` namespace, generated from the
official JSON schema of ACP v1:

- plain objects are immutable classes with readonly properties, e.g. `ToolCallUpdate`;
- unions are an abstract base (`SessionUpdate`) with one final subclass per variant
  (`SessionUpdate\AgentMessageChunk`, ...) and an `Unknown…` subclass for data
  that matches no variant;
- enums are native backed enums, e.g. `ToolKind`;
- a property that may be omitted and may be `null` is typed `T|JsonNull|null`: `null` is an omitted member and
  `JsonNull::VALUE` a `null` the peer wrote (see [Omitted and null](#omitted-and-null)).

Every generated type round-trips a schema-valid example through `fromArray()` and `jsonSerialize()`, and what it
writes back validates against the official schema again (`ContractTest`).

## Building and reading

A value is built with named arguments, one per property of the schema, and written back with `jsonSerialize()`,
which gives what `json_encode()` takes. A value is read from what `json_decode()` gave for the wire with
`fromArray()`. The `_meta` member of the wire is the property `$meta`, and is written back as `_meta`, on every
class that has one; the base type of a union declares none of the properties of its variants, `_meta` included, so
ask for the variant first. The scripts
of this page are run as the [getting started](getting-started.md#the-scripts-of-the-other-pages) page says.

<!-- sample: docs/examples/values/building-and-reading.php -->
```php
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
```

<!-- output: docs/examples/values/building-and-reading.php -->
```text
{"sessionId":"sess_1","prompt":[{"type":"text","text":"List the files"}],"_meta":{"traceId":"abc-123"}}
Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk
Ineersa\AcpSdk\Schema\ContentBlock\Text: Hi
{"traceId":"abc-123"}
```

## Tolerance towards other protocol versions

A peer may send data that this version of the schema does not know. `fromArray()` follows these rules instead of
failing on it:

- a required property that is missing or has the wrong type throws `\InvalidArgumentException`; the one that
  also accepts `null` (`CancelRequestNotification::$requestId`) must be there, its value alone may be `null`
  (see [Omitted and null](#omitted-and-null)). Held by `ToleranceTest::testMissingRequiredPropertyIsRejected`,
  `ToleranceTest::testRequiredPropertyOfWrongTypeIsRejected` and
  `JsonNullTest::testARequiredMemberThatMayBeNullMustBeThere`;
- an optional property with the wrong type is treated as absent (`null`)
  (`ToleranceTest::testInvalidOptionalValueBecomesNull`);
- an unknown enum value is kept as the raw `string`/`int` next to the enum cases
  (`ToolKind::Read` or `'something_new'`) and serialized back as received (`UnknownDataTest`);
- a union is read by the variant its tag selects (`'form'` gives
  `CreateElicitationRequest\Form`), or, when that tag is a string no variant knows, by the variant
  that takes any tag (`CreateElicitationRequest\Other`), and otherwise, also for a tag that is not
  a string, by the first variant without a tag that accepts the data
  (`McpServer\Stdio` for `{"type": "acp", "name": "s", "command": "x"}`). The rules above apply to
  that variant, and one more does: a value that is an instance of none of the alternatives a variant
  folds in is refused (an elicitation needs a `sessionId` or a `requestId`). A variant without a tag
  writes the value back without the tag it came with (`UnionDispatchTest`);
- a value that no variant takes is kept verbatim in the union's `Unknown…` subclass
  (`SessionUpdate\UnknownSessionUpdate` for a session update), whose `$data` holds
  the original array, and serialized back as received, an empty object in it aside
  (see the limitation below)
  (`UnionDispatchTest::testATagNoVariantKnowsGoesToTheVariantThatTakesAnyTagOrIsKept`);
- list items that fail to build are dropped (`ToleranceTest::testInvalidListItemsAreSkipped`); a list or
  a map that the schema marks as defaulting on `null` becomes an empty array when the peer writes `null`,
  and, when it is required, also when the peer leaves it out
  (`ToleranceTest::testOptionalPropertyDefaultedOnNullReadsAWrittenNullAsEmptyAndAMissingOneAsAbsent`,
  `ToleranceTest::testRequiredListDefaultedOnNullBecomesEmpty`,
  `ToleranceTest::testRequiredMapDefaultedOnNullBecomesEmpty`);
- unknown properties are dropped (`ToleranceTest::testUnknownPropertiesAreDropped`).

<!-- sample: docs/examples/values/tolerance.php -->
```php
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
```

<!-- output: docs/examples/values/tolerance.php -->
```text
{"toolCallId":"call-1"}
{"sessionId":"sess_1","prompt":[]}
1 item kept: [{"type":"text","text":"kept"}]
PromptRequest.prompt is required.
PromptRequest.prompt must be an array.
```

### Reading a union

The three ways a union picks its variant:

<!-- sample: docs/examples/values/reading-a-union.php -->
```php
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
```

<!-- output: docs/examples/values/reading-a-union.php -->
```text
Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk
Ineersa\AcpSdk\Schema\CreateElicitationRequest\Other -> {"message":"Speak?","mode":"voice","sessionId":"sess_1"}
Ineersa\AcpSdk\Schema\McpServer\Stdio -> {"name":"docs","command":"npx","args":[],"env":[]}
Ineersa\AcpSdk\Schema\SessionUpdate\UnknownSessionUpdate -> {"sessionUpdate":"hologram","frames":3}
```

### An unknown enum value

<!-- sample: docs/examples/values/an-unknown-enum-value.php -->
```php
<?php

use Ineersa\AcpSdk\Schema\ToolCallUpdate;

// An enum property is typed as the enum or as the raw value: what a newer protocol sends is kept, not refused.
$update = ToolCallUpdate::fromArray(['toolCallId' => 'call-1', 'kind' => 'telepathy', 'status' => 'completed']);

// A known value is a case of the enum; an unknown one is the string as it came.
$show = static fn (mixed $value): string => $value instanceof \BackedEnum ? $value->name : var_export($value, true);
echo $show($update->kind), ', ', $show($update->status), PHP_EOL;

// And it is written back as it came.
echo json_encode($update), PHP_EOL;
```

<!-- output: docs/examples/values/an-unknown-enum-value.php -->
```text
'telepathy', Completed
{"toolCallId":"call-1","kind":"telepathy","status":"completed"}
```

The tests also read what upstream wrote, the messages and values of the protocol's documentation and of the
schema's own tests, and hold that the SDK reads each as upstream and the schema say
(`WireFixtureReadTest::testAValueIsReadAsUpstreamAndTheSchemaSayItIs`); see
[Schema and wire fixtures](schema.md#wire-fixtures).

## Omitted and null

Where the schema lets a property be omitted and be `null`, the two do not always mean the same: of
`SessionUpdate\SubagentUpdate::$title` it says "Omitted means unchanged. `null` clears it." Such a property is
typed `string|JsonNull|null`:

- `null` is an omitted member, as before;
- `JsonNull::VALUE` is a `null` the peer wrote: `fromArray()` keeps it, and `jsonSerialize()` writes it as `null`
  again. It is read back with the class's `wasNull()`, which is the same as comparing the property with
  `JsonNull::VALUE`.

<!-- sample: docs/examples/values/omitted-and-null.php -->
```php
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
```

<!-- output: docs/examples/values/omitted-and-null.php -->
```text
{"sessionUpdate":"subagent_update","sessionId":"sess_1"}
{"sessionUpdate":"subagent_update","sessionId":"sess_1"}
{"sessionUpdate":"subagent_update","sessionId":"sess_1","title":null}
the peer wrote null; there is no title
{"requestId":null}
CancelRequestNotification.requestId is required.
```

**What this means for a reader of decoded values.** A nullable property of a value built by `fromArray()` can
hold `JsonNull::VALUE`, so `null !== $update->title` no longer means "there is a title": it holds for a `null`
the peer wrote as well. Ask for what the property holds: `\is_string($update->title)` for the title, or
`$update->capabilities instanceof SubagentSessionCapabilities` for the capabilities, and `$update->wasNull('title')`
for a `null` the peer wrote. `wasNull()`, which a class has when it has a nullable property, takes the PHP name of
the property (`meta` for `_meta`) and throws `\InvalidArgumentException` for a name the class does not have or a
property that may not be null (`JsonNullTest::testWasNullRefusesANameTheClassDoesNotHave`,
`JsonNullTest::testWasNullRefusesAPropertyThatIsNotNullable`). That every nullable property of every class keeps a
`null` the peer wrote is `JsonNullTest::testEveryNullablePropertyOfEveryClassKeepsAWireNull`.

`CancelRequestNotification::$requestId` is required and accepts `null`: it has no default and is always written.
`new CancelRequestNotification(requestId: null)` is `{"requestId": null}`, and `fromArray([])` throws
(`JsonNullTest::testSendingAnOmittedMemberANullAndAValue`,
`JsonNullTest::testTheRequiredMemberHasNoDefault`).

A property that may be omitted but may not be `null` in the schema keeps the type it had (`?T`, or `mixed`), and
a `null` the peer wrote on it is read as an omitted member
(`ToleranceTest::testANullIsKeptWhereTheSchemaAllowsItAndReadAsOmittedWhereItDoesNot`).

## A known limitation: `{}` and `[]`

Incoming JSON is decoded to PHP arrays, so an empty JSON object and an empty
JSON list arrive as the same value, `[]`. A `mixed` value, such as the `rawInput`
or `rawOutput` of a tool call, is written back as it was decoded, a `null` being
treated as absent: an empty object goes back out as a list. An object whose keys are `0`, `1`, ... arrives as a list
as well, so a result of that shape is refused for a typed call (`The result of <method> must be an object.`).

<!-- sample: docs/examples/values/empty-object-and-empty-list.php -->
```php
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
```

<!-- output: docs/examples/values/empty-object-and-empty-list.php -->
```text
{"toolCallId":"call-1","rawInput":[]}
{"toolCallId":"call-1","rawInput":["a","b"]}
{"toolCallId":"call-1","rawInput":{}}
```

What the SDK shapes itself is not affected: an empty `params` or `result` goes
out as `{}`, and so does the `_meta` of a value the SDK builds
(`ConnectionTest::testEmptyParamsAreSentAsAnEmptyObject`, `ToleranceTest::testEmptyMetaSerializesAsEmptyObject`).
Inside a value it keeps verbatim, an unknown union variant for one, an empty object is still
written as a list. To send an empty object in a `mixed` value, give it as
`(object) []` or `new \stdClass()`.
