# acp-sdk

Agent Client Protocol (ACP) SDK for PHP: agent and client sides.

[ACP](https://agentclientprotocol.com) is the protocol editors such as Zed and JetBrains IDEs use to talk to coding
agents.

An agent and a client of [ACP v1](https://github.com/agentclientprotocol/agent-client-protocol), spoken to over
newline-delimited JSON-RPC 2.0 on amp v3, with a value object for every type of the protocol, generated from the
official JSON schema. The package is at 0.x; what changes from one version to the next is written in
[UPGRADE.md](UPGRADE.md).

## Contents

On this page: [What is in the package](#what-is-in-the-package), [Used in](#used-in), [Requirements](#requirements),
[Installation](#installation), [Getting started](#getting-started), [Supported protocol](#supported-protocol),
[Stability](#stability), [Development](#development) and [License](#license).

The pages under `docs/`, in the order a newcomer reads them:

| Page | What it covers |
| --- | --- |
| [Getting started](docs/getting-started.md) | a minimal client and the agent it runs, both whole; amp in one page; a longer tour |
| [Schema values](docs/schema-values.md) | building and reading a value, tolerance towards other protocol versions, omitted and `null`, the `{}` and `[]` limitation |
| [JSON-RPC connection](docs/connection.md) | handlers, errors, sending, cancellation, closing, logging |
| [Stdout belongs to the protocol](docs/agent.md#stdout-belongs-to-the-protocol) | what an agent may not write to its standard output, where its logs and PHP's errors go, debugging |
| [Agent](docs/agent.md) | what an agent is asked, calling the client, the tour agent |
| [Client](docs/client.md) | what a client is asked, calling the agent, cancelling a turn, the tour client |
| [Process transport](docs/process-transport.md) | running an agent as a subprocess |
| [Testing an agent or a client](docs/testing.md) | in-process, with PHPUnit, the SDK and amp |
| [Schema and wire fixtures](docs/schema.md) | the generated code, regenerating, the fixtures upstream wrote |
| [A Symfony AI agent and a command-line client](examples/symfony-ai/README.md) | a complete example to run: an agent answering with a model, and a terminal chat that drives it or any other agent |

Every statement those pages make is held by a test, and the page names it.

## What is in the package

- `Ineersa\AcpSdk\Schema`: a value object for every type of the protocol, generated from the official JSON schema
  (see [Supported protocol](#supported-protocol));
- `Ineersa\AcpSdk\JsonRpc` and `Ineersa\AcpSdk\Transport`: one symmetric `Connection` over any `Transport`, with
  `StreamTransport` for one message per line over a pair of amp streams, and `ProcessTransport` to run an agent as
  a subprocess;
- `Ineersa\AcpSdk\Agent`: the abstract `Agent`, bound to a connection by `AgentConnection`;
- `Ineersa\AcpSdk\Client`: the abstract `Client`, bound to a connection by `ClientConnection`.

## Used in

The `hatfield acp` agent of [ineersa/agent-core](https://github.com/ineersa/agent-core) is built on this SDK, and is
driven daily by a TypeScript ACP client, Hatfield 360.

## Requirements

- PHP 8.3 or later
- `amphp/amp` ^3, `amphp/byte-stream` ^2.1.2, `amphp/process` ^2.1.2, `revolt/event-loop` ^1, `psr/log` ^3;
  `amphp/pipeline` before 1.2.1 and 1.2.2 are excluded, closing a connection over a pipe fails with them,
  and killing a process makes `amphp/process` before 2.1.2 write `Killed` to its stderr
- `ext-posix` to run an agent with `ProcessTransport` on POSIX (suggested)

## Installation

```bash
composer require ineersa/acp-sdk
```

## Getting started

A client and the agent it runs are two programs, both complete: [minimal-client.php](docs/examples/minimal-client.php)
and [minimal-agent.php](docs/examples/minimal-agent.php). Paste them into the root of your project, where Composer's
`vendor/` directory is, and run the client:

```bash
php minimal-client.php
```

<!-- output: docs/examples/minimal-client.php -->
```text
You said: Hello!
The turn ended: end_turn
The agent exited with 0
```

> **The standard output of an agent carries the protocol alone.** A warning, an `echo` or a `var_dump()` there breaks
> the connection: read [Stdout belongs to the protocol](docs/agent.md#stdout-belongs-to-the-protocol) before writing one.

An agent is a class with four methods at least, bound to an `AgentConnection`. In `minimal-agent.php`, this method does
the work, `prompt()`:

<!-- excerpt: docs/examples/minimal-agent.php -->
```php
    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                // A session update is a notification: nobody answers it, and the call returns once its line is written.
                $this->connection->sessionUpdate(new SessionNotification(
                    $request->sessionId,
                    new AgentMessageChunk(new Text('You said: '.$block->text)),
                ));
            }
        }

        return new PromptResponse(stopReason: StopReason::EndTurn);
    }
```

A client is a class with two methods, `sessionUpdate` and `requestPermission`, bound to a `ClientConnection`; its
program starts the agent as a process and calls it through typed methods that return an `Amp\Future`.

Both programs whole, with what each part does, the little of amp they need, and a longer tour through a tool call the
client allows, a form, a cancelled turn and an error, are on [Getting started](docs/getting-started.md).

## Supported protocol

ACP v1, from the stable schema. The code under `src/Schema/` is generated from the official JSON schema at the tag
`schema-v1.35.0` of
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol), vendored
under `resources/schema/v1/`. `ProtocolVersion::LATEST` is 1. The unstable v1 schema and v2 are not supported.
The tag is held by `VendoredSchemaTest::testSourceRecordsAnUpstreamRelease`, which refuses one that is not
`schema-v1.x.y`, and the version by `ProtocolVersionTest::testTheLatestVersionIsTheStableProtocolVersion1`; and
`ExamplesTest::testTheReadmeNamesTheSchemaTagTheCodeIsGeneratedFrom` holds this page to the tag `source.json`
records.

## Stability

The package is before 1.0.

- A minor version (0.1 to 0.2) may break compatibility. Each break is listed in [UPGRADE.md](UPGRADE.md), with what
  to change.
- A patch version (0.2.0 to 0.2.1) changes no public behaviour.
- A class or a method marked `@internal` is not public API, and may change in any version.
- A new method of the protocol arrives in a minor version. [UPGRADE.md](UPGRADE.md) says whether an implementation
  of `Agent` or of `Client` has to add anything for it.

## Development

```bash
make ci-stable   # composer update --prefer-stable, then cs, phpstan, tests, deptrac, check-generated
make ci-lowest   # the same with the lowest allowed development dependencies
```

The pages show samples that are files under `docs/examples/` and `tests/Unit/Docs/`, or an excerpt of one, and
`tests/Unit/Docs/ExamplesTest.php` holds each page to the file it shows: after changing a sample, paste it again
under the comment that names it.

## License

Apache-2.0. The vendored schema and the wire fixtures under `tests/Fixtures/wire/` come from
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol),
Apache-2.0, Copyright 2025 Zed Industries, Inc. and contributors.
