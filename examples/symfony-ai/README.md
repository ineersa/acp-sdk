# A Symfony AI agent and a command-line client

Both halves of the SDK talking to each other, in two files:

- `acp.php`, an ACP agent that answers with a model through [Symfony AI](https://github.com/symfony/ai)'s generic
  platform, which speaks any OpenAI-compatible chat completions API. It keeps the conversation of each session,
  streams the answer to the client as it arrives, and stops the model's request when the client cancels the turn.
- `chat.php`, a line-based chat in the terminal. It starts an ACP agent as a process, `acp.php` by default or any
  other with `--agent`, prints the answer as it streams, cancels a turn on Ctrl+C, and asks you when the agent asks
  for a permission.

Each is one Symfony Console command in one file, to read top to bottom: no kernel, no container, no configuration
files. The agent has no tools.

## Install

From a clone of this repository:

```bash
cd examples/symfony-ai
composer install
```

The SDK comes from the repository itself, through a Composer `path` repository pointing at `../..`, so the example
always runs the code next to it. Its `vendor/` and `composer.lock` are not committed, like the SDK's own: Composer
resolves them on install. It needs PHP 8.3 or later, and `chat.php` needs `ext-pcntl` or `ext-uv`, to catch Ctrl+C:
without either it does not start.

## Chat with a model

```bash
export OPENAI_API_KEY=...   # not needed for a local server
php chat.php --base-url https://api.openai.com --model gpt-4o-mini
```

`--base-url` is the address of the API before `/v1/chat/completions`, and `--model` the model to answer with; for a
provider that serves elsewhere, `--completions-path` gives the path after the base URL, such as `--completions-path
/api/paas/v4/chat/completions`. `chat.php` passes the three to `acp.php`, which reads the key from `OPENAI_API_KEY`
(or its own `--api-key`). An empty line or the end of the input quits; Ctrl+C during an answer cancels the turn and
keeps the session, Ctrl+C at the prompt quits.

A model that streams its reasoning, as `reasoning_content`, has it shown dimmed before the answer, as it arrives; it is
not kept in the conversation.

A session captured against a local test server that repeats what it was sent, so that the second answer shows the
model received the first exchange; the third turn was cancelled with Ctrl+C:

```text
$ php chat.php --base-url http://127.0.0.1:8765 --model stub-model -v
Talking to symfony-ai-example. An empty line or end of input quits; Ctrl+C cancels a turn.
> My name is Ada
You said: My name is Ada. That is the first thing you said.
[end_turn]
> What is my name?
You said: What is my name?. Before that you said: My name is Ada.
[end_turn]
> Tell me something long
word1 word2 word3 word4 word5 word6 word7 word8 word9 word10 word11 word12 word13 word14 word15 word16 word17 word18 word19 word20 word21 word22 word23 word24 word25 word26 word27 word28 word29 word30 word31 word32 word33 word34 ^C [cancelling]
[cancelled]
> Did you hear me?
You said: Did you hear me?. Before that you said: My name is Ada / What is my name? / Tell me something long.
[end_turn]
> ^CThe agent exited with 0.
```

When the provider refuses, its own message reaches the client, and the agent's stderr, which `chat.php` shows,
says the same; the agent's standard output carries nothing but protocol:

```text
$ php chat.php --base-url http://127.0.0.1:8765 --model no-such-model
Talking to symfony-ai-example. An empty line or end of input quits; Ctrl+C cancels a turn.
> Hello
[info] The process 2511698 wrote to its stderr: [error] The model request failed: Unexpected response code 404: "{"error":{"message":"The model `no-such-model` does not exist or you do not have access to it.","type":"invalid_request_error","param":null,"code":"model_not_found"}}"
The agent failed: Unexpected response code 404: "{"error":{"message":"The model `no-such-model` does not exist or you do not have access to it.","type":"invalid_request_error","param":null,"code":"model_not_found"}}"
>
```

## Drive another agent

`--agent` runs any ACP agent instead of `acp.php`, given as a command a shell runs. The SDK's tour agent asks for a
permission, which `chat.php` puts to you; Ctrl+C while it waits cancels the turn:

```text
$ php chat.php --agent 'php /path/to/tour-agent.php'
Talking to the agent. An empty line or end of input quits; Ctrl+C cancels a turn.
> permission
I will list the files.
The agent asks: ls
  1) Allow once (allow_once)
  2) Reject once (reject_once)
Choose 1-2: 1
The directory holds one file: README.md.
[end_turn]
```

`tour-agent.php` and `minimal-agent.php` are under the SDK's `docs/examples/`; pasted into a project with the SDK
installed, as [getting started](../../docs/getting-started.md) says, each runs this way.

## Where each step happens

| Step | `acp.php` (agent) | `chat.php` (client) |
| --- | --- | --- |
| The connection over the standard streams | `StreamTransport::stdio()` and `AgentConnection`, at the bottom | `ProcessTransport::start()` and `ClientConnection`, in the command |
| `initialize` | `SymfonyAiAgent::initialize()` | `$connection->initialize()` |
| `session/new` | `newSession()`: a new conversation with its system message | `$connection->newSession()` |
| `session/prompt` | `prompt()`: the conversation goes to the model, each piece of the answer back as an `agent_message_chunk`, each piece of its reasoning as an `agent_thought_chunk` | the loop: `$connection->prompt()`, the pieces arrive in `TerminalClient::sessionUpdate()`, thoughts dimmed |
| The stop reason | `prompt()` maps the model's finish reason: `end_turn`, `max_tokens`, `refusal`, or `cancelled` | printed after the answer |
| `session/cancel` | `cancel()` ends the turn, which stops the model's HTTP request | the `SIGINT` handler sends it during a turn |
| `session/request_permission` | not asked: the agent has no tools | `TerminalClient::requestPermission()` |
| An error | `prompt()` throws a `JsonRpcException` with the provider's message, and logs it to stderr | printed as `The agent failed: ...`; the session goes on |
| Logs | `ConsoleLogger` on stderr, never stdout (`-v` for more) | the agent's stderr is shown through `ConsoleLogger` |

Why the agent never prints to its standard output, and sends PHP's own reports to its standard error from its first
line, is in [Stdout belongs to the protocol](../../docs/agent.md#stdout-belongs-to-the-protocol). The example is
checked by hand, not by the SDK's tests.
