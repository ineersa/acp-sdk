# A Symfony AI agent and a command-line client

Both halves of the SDK talking to each other, in three files:

- `acp.php`, an ACP agent that answers with a model through [Symfony AI](https://github.com/symfony/ai): its
  `Agent` and `Toolbox`, on its generic platform, which speaks any OpenAI-compatible chat completions API. It keeps
  the conversation of each session,
  streams the answer to the client as it arrives, and stops the model's request when the client cancels the turn.
  The model has one tool, `read_file`, which reads a text file of the session's directory once the user allows it.
- `chat.php`, a line-based chat in the terminal. It starts an ACP agent as a process, `acp.php` by default or any
  other with `--agent`, prints the answer as it streams, cancels a turn on Ctrl+C, and asks you when the agent asks
  for a permission.
- `parallel.php`, a one-off showcase: it starts one agent, opens two sessions on it, and sends a prompt to each at
  the same moment, printing both answers line by line as they stream.

Each is one Symfony Console command in one file, to read top to bottom: no kernel, no container, no configuration
files.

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

A model that streams its reasoning, as `reasoning_content`, has it shown dimmed before the answer, as it arrives.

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

## A tool, with the user's permission

The model may call `read_file` with a path: a tool class, `ReadFile`, with Symfony AI's `#[AsTool]` attribute, which
the agent's `Toolbox` runs. Before each call, a listener of the toolbox's `ToolCallRequested` event reports the call to
the client and asks it for a permission, and the call runs only once it is allowed; it reads only inside the directory the session was opened in, which for `chat.php`
is the directory it runs in. A path that leads out of it, through `..`, an absolute path or a symbolic link, or that is
no file, is refused without asking, and the model is told why; so is a read the user rejects. At most 64 KiB
of a file are read. The model gets the results and is called again; after five rounds of tool calls in one turn
(Symfony AI's `maxToolCalls`) the turn ends with `max_turn_requests`.

Captured against a local model (llama.cpp, OpenAI-compatible) in a directory with a `notes.txt`. The lines of prose
before a tool call or an answer, such as "Simple answer.", are the model's thoughts, which the terminal shows dimmed:

```text
$ php chat.php --base-url http://127.0.0.1:8052 --model flash
Talking to symfony-ai-example. An empty line or end of input quits; Ctrl+C cancels a turn.
> What is the secret word in notes.txt?
The user is asking about a file called notes.txt. Let me try reading it.
[tool] Read notes.txt: pending
The agent asks: Read notes.txt
  1) Allow once (allow_once)
  2) Reject once (reject_once)
Choose 1-2: 1
[tool] Read notes.txt: in_progress
[tool] Read notes.txt: completed
Simple answer.
The secret word is **pineapple**.
[end_turn]
> Read notes.txt once more and quote it.
[tool] Read notes.txt: pending
The agent asks: Read notes.txt
  1) Allow once (allow_once)
  2) Reject once (reject_once)
Choose 1-2: 2
[tool] Read notes.txt: failed
I wasn't able to re-read the file — the read was declined, so I can't quote its current contents. Based on the earlier read, it said:
> "The secret word is pineapple."
But I can't verify that it hasn't changed. Would you like to try granting access again?
[end_turn]
```

Ctrl+C while the question waits cancels the turn, as it does during an answer.

## Two sessions at once

`parallel.php` sends two prompts at the same moment, in two sessions of one agent process, and prints each session's
thoughts (dimmed) and answer a line at a time, prefixed `[A]` or `[B]` in its own colour, then each turn's stop
reason. It takes the same
`--base-url`, `--completions-path`, `--model` and `--agent` options as `chat.php`, reads no input, and exits once both
turns ended. It allows no tools: a permission request is answered `cancelled`, with a line on
stderr, which ends that turn. An error in one session is printed for it, and the other goes on.

Captured against the local model, whose server runs two requests at once; the first line of each session is its
thought:

```text
$ php parallel.php --base-url http://127.0.0.1:8052 --model flash "Name 5 fruits, one per line, nothing else." "Name 5 rivers, one per line, nothing else."
[B] The user is asking for the names of 5 rivers, one per line, and nothing else.
[B] Nile
[A] Simple request, but should I check files? No, just answer.
[A] Apple
[B] Amazon
[B] Yangtze
[A] Banana
[A] Cherry
[A] Mango
[B] Mississippi
[B] Ganges
[B] [end_turn]
[A] Orange
[A] [end_turn]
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
| `session/new` | `newSession()`: a Symfony AI `Agent` for the session, with its system prompt (`SystemPromptInputProcessor`), its conversation in an `InMemoryMessageStore`, and a `Toolbox` holding `ReadFile` for the session's directory | `$connection->newSession()` |
| `session/prompt` | `prompt()`: `Agent::call()` with the stream option; of its execution's stream, each piece of the answer back as an `agent_message_chunk`, each piece of its reasoning as an `agent_thought_chunk` | the loop: `$connection->prompt()`, the pieces arrive in `TerminalClient::sessionUpdate()`, thoughts dimmed |
| The stop reason | `prompt()` maps the model's finish reason: `end_turn`, `max_tokens`, `refusal`; `cancelled` for a cancelled turn, `max_turn_requests` for the agent's `MaxIterationsExceededException` | printed after the answer |
| `session/cancel` | `cancel()` ends the turn: `Execution::cancel()` stops the model's HTTP request | the `SIGINT` handler sends it during a turn |
| A tool call | the `Toolbox` runs it; the listeners report a `tool_call` (`askPermission()` on `ToolCallRequested`), then `tool_call_update`s: in progress once allowed, then completed with the content (`ToolCallSucceeded`) or failed with the reason (`ToolCallFailed`, or the call denied) | `TerminalClient::sessionUpdate()` prints each in a line |
| `session/request_permission` | `askPermission()` asks before the tool runs, allow once or reject once, and calls `ToolCallRequested::deny()` unless allowed; a `cancelled` answer ends the turn | `TerminalClient::requestPermission()` asks the user |
| An error | `prompt()` throws a `JsonRpcException` with the provider's message, and logs it to stderr | printed as `The agent failed: ...`; the session goes on |
| Logs | `ConsoleLogger` on stderr, never stdout (`-v` for more) | the agent's stderr is shown through `ConsoleLogger` |

Why the agent never prints to its standard output, and sends PHP's own reports to its standard error from its first
line, is in [Stdout belongs to the protocol](../../docs/agent.md#stdout-belongs-to-the-protocol). The example is
checked by hand, not by the SDK's tests.

## What a real agent would add

The example leaves out what makes an agent robust rather than readable:

- Resolve the path again after the user answered, and read only the file they allowed: the file may change while
  the question waits.
- Tidy the stored conversation after a cancelled or failed turn. The agent's message store keeps the prompt but no
  answer; this example only adds "(The user cancelled this turn.)" after a cancelled one, so that the model does not
  take the next prompt for its continuation. A real agent would keep the part of the answer the user saw, and leave
  out a failed turn, whose prompt now stays unanswered in the conversation.
- Read files without blocking the event loop, through amp's file streams, so that a slow disk or a FIFO does not stall
  every session.
- Queue concurrent prompts in a session, or refuse them with a clear error; this one refuses them.
