# acp-sdk

Agent Client Protocol (ACP) SDK for PHP: agent and client sides.

Work in progress. This repository currently ships the **schema layer** only: PHP
value objects for every type of [ACP v1](https://github.com/agentclientprotocol/agent-client-protocol),
generated from the official JSON schema. JSON-RPC, the transports and the
`Agent` / `Client` implementations follow later.

## Requirements

- PHP 8.3 or later
- No runtime dependencies

## Installation

```bash
composer require ineersa/acp-sdk
```

## Schema values

Every type of the protocol lives under the `Ineersa\AcpSdk\Schema` namespace:

- plain objects are immutable classes with readonly properties, e.g. `ToolCallUpdate`;
- unions are an abstract base (`SessionUpdate`) with one final subclass per variant
  (`SessionUpdate\AgentMessageChunk`, ...) and an `Unknown…` subclass for data
  that matches no variant;
- enums are native backed enums, e.g. `ToolKind`.

Build a value from decoded JSON with `fromArray()` and turn it back into
JSON-serializable data with `jsonSerialize()`:

```php
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;

$update = ToolCallUpdate::fromArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
$wire = json_encode($update, JSON_THROW_ON_ERROR);

// Unions pick their variant from the discriminator property:
$sessionUpdate = SessionUpdate::fromArray(['sessionUpdate' => 'agent_message_chunk', /* ... */]);
assert($sessionUpdate instanceof AgentMessageChunk);
```

The `_meta` property is exposed as `$meta` and written back as `_meta`.

### Tolerance towards other protocol versions

A peer may send data that this version of the schema does not know. `fromArray()`
follows these rules instead of failing on it:

- a required property that is missing or has the wrong type throws `\InvalidArgumentException`;
- an optional property with the wrong type is treated as absent (`null`);
- an unknown enum value is kept as the raw `string`/`int` next to the enum cases
  (`ToolKind::Read` or `'something_new'`) and serialized back as received;
- an unknown union variant is kept verbatim in `Union\UnknownUnion`, whose `$data`
  holds the original array, and serialized back as received;
- list items that fail to build are dropped; lists and maps that the schema marks
  as defaulting on `null` become an empty array;
- unknown properties are dropped.

## Generated code

`src/Schema/` is generated; never edit it by hand.

| Command | Purpose |
| --- | --- |
| `php tools/generate-schema.php` or `make generate` | regenerate `src/Schema/` from `resources/schema/v1/schema.json` |
| `php tools/generate-schema.php --check` or `make check-generated` | exit with 1 when the generated code is stale (run in CI) |
| `php tools/fetch-schema.php schema-vX.Y.Z` or `make fetch-schema tag=schema-vX.Y.Z` | vendor another schema release |

The vendored schema lives in `resources/schema/v1/` (`schema.json`, `meta.json`
and the upstream `LICENSE`); `source.json` next to them records the tag, the
commit and the SHA-256 of each file. Generation works offline from this copy.

To upgrade: run `make fetch-schema tag=schema-vX.Y.Z`, then `make generate`, review
the diff and commit the schema and the generated code together.

## Development

```bash
make ci-stable   # composer update --prefer-stable, then cs, phpstan, tests, deptrac, check-generated
make ci-lowest   # the same with the lowest allowed development dependencies
```

## License

Apache-2.0. The vendored schema comes from
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol),
Apache-2.0, Copyright 2025 Zed Industries, Inc. and contributors.
