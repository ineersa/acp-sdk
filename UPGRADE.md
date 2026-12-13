# Upgrading

## 0.3.0

### A line may be 16 MiB long by default, and the limit can be set on stdio

`StreamTransport::DEFAULT_MAX_LINE_LENGTH` is 16 MiB, where it was 4 MiB: a line of up to 16 MiB is read where it ended
the reads before, so that a prompt holding an image inline in base64 does not end the connection. A longer line still
ends the reads with an `Amp\ByteStream\StreamException`, which `run()` of the connection throws: it is not skipped.
`StreamTransport::stdio()` takes the limit as its argument, and `ProcessTransport::start()` as its argument
`maxLineLength`; both were fixed at the default before. Code that relied on the 4 MiB limit passes `4 * 1024 * 1024`.

### `StreamTransport::stdio()` sets `display_errors` to `stderr`

When `display_errors` prints to the standard output (on, the default of the command line, or `stdout`),
`StreamTransport::stdio()` sets it to `stderr`, since the standard output of an agent carries the protocol alone. It
leaves it as it is when it is off or `stderr` already. An agent that relied on reading PHP's reports from its standard
output reads them from its standard error. The documentation says more, under
[Stdout belongs to the protocol](docs/agent.md#stdout-belongs-to-the-protocol).

## 0.2.0

### A nullable property can hold `JsonNull::VALUE`

A generated class types a property that the schema lets be omitted and be `null` as
`T|JsonNull|null`. `null` is an omitted member, as before. `JsonNull::VALUE` is a `null` the peer
wrote: `fromArray()` keeps it, and `jsonSerialize()` writes it as `null` again. Before, such a
`null` was read as an omitted member and went back out as no member at all.

This breaks code that reads values built by `fromArray()`:

- `null !== $value->title` no longer means "there is a title". It holds for a `null` the peer wrote
  as well. Ask for what the property holds instead: `$value->title instanceof SomeClass` or
  `\is_string($value->title)` for a value, and `$value->wasNull('title')` for a `null` the peer wrote.
- a nullable property used as a string, a list or a map without such a check fails at run time
  when a peer writes `null` where it did not before.
- under PHPStan, every read of one of these properties sees `JsonNull` in its type.

Code that builds values itself is not affected unless it chooses to be: `new X(title: null)` still
omits the member, and `new X(title: JsonNull::VALUE)` writes `"title": null`.

`CancelRequestNotification::$requestId` is required now, as the schema requires it:
`new CancelRequestNotification()` without the argument is an `ArgumentCountError` (it wrote `{}`),
`new CancelRequestNotification(requestId: null)` writes `{"requestId": null}`, and
`CancelRequestNotification::fromArray([])` throws.

The documentation says more, under [Omitted and null](docs/schema-values.md#omitted-and-null).

### How a union picks its variant

`fromArray()` on a union follows the schema more closely. What changes for a reader:

- **Three unions read a tag that no variant knows by their variant without a tag.**
  `SetSessionConfigOptionRequest` with `{"type": "id", "sessionId": "s1", "configId": "mode", "value": "dark"}`
  is `SetSessionConfigOptionRequest\ValueId`, `AuthMethod` with `{"type": "oauth", "id": "a", "name": "n"}`
  is `AuthMethod\Agent`, and `McpServer` with `{"type": "acp", "name": "s", "command": "x"}` is
  `McpServer\Stdio`. Before, each was the union's `Unknown…` class with the data as it came. Such a
  variant writes the value back **without the tag**: `jsonSerialize()` gives
  `{"sessionId": "s1", "configId": "mode", "value": "dark"}` for the first and `{"id": "a", "name": "n"}`
  for the second. To tell a kind this schema does not know, read the tag from the data before `fromArray()`.
- **An elicitation without a scope is refused.** A form, url or other elicitation needs a `sessionId`
  or a `requestId`, as the schema requires: `CreateElicitationRequest::fromArray()` throws an
  `InvalidArgumentException` where it built a variant before. A client answers an `elicitation/create`
  that lacks one with `-32602 Invalid params`, with that message in `error.data`, so the agent's
  `createElicitation()` fails with that error. Nothing checks an elicitation on its way out: a value
  built with `new Form(...)` is sent as it was built, and it is the client that refuses it. An agent
  that asks for an elicitation has to give a scope.
- **The variant that takes any tag is read like any other variant.** Its own refusals are the union's:
  an elicitation in a mode that no variant knows with `"message": 42` throws, where the value was kept
  in the `Unknown…` class.
- **A tag that is not a string is left to the variants without a tag.** `AuthMethod` with
  `{"type": 42, "id": "a", "name": "n"}` is `AuthMethod\Agent`, and a `MultiSelectItems` value with
  `"type": 42` is read by `MultiSelectItems\Titled` when it fits. Before, each was the `Unknown…` class
  with the data as it came, tag included; such a variant writes the value back without the tag. On a
  union that has no variant without a tag, the value stays in the `Unknown…` class.

Nothing else moves: a value without a tag is read by the variant without a tag when one accepts it, and
is otherwise kept in the `Unknown…` class as before. The documentation says more, under
[Tolerance towards other protocol versions](docs/schema-values.md#tolerance-towards-other-protocol-versions).

### Also changed since 0.1.1

- **`Connection::register()` refuses a second handler for a method** with an `InvalidArgumentException`
  (`A handler for m is already registered.`). Before, the second call returned quietly and replaced the first
  handler.
- **An invalid request is answered with `-32600` and the message `Invalid Request`**, as the JSON-RPC 2.0
  specification writes it. Before, the message was `Invalid request`.
- **A written `null` in a list that the schema says to read as an empty list** is read as `[]` and written back
  as one, in the seven optional list properties concerned (for example `CreateTerminalRequest::$args`). Before,
  it was read as an omitted member and not written back.
