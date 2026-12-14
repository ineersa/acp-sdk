<?php

// The agent: an ACP agent that answers with a model, through Symfony AI. A client starts it as a process and speaks
// to it over its standard input and output, so the standard output carries the protocol alone: PHP reports to the
// standard error, from the first line on (see docs/agent.md, "Stdout belongs to the protocol").
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';

use Amp\{
    Cancellation, CancelledException, CompositeCancellation, DeferredCancellation
};
use Ineersa\AcpSdk\{
    Agent\Agent, Agent\AgentConnection, Agent\ProtocolVersion, JsonRpc\JsonRpcException, Transport\StreamTransport
};
use Ineersa\AcpSdk\Schema\{
    AgentCapabilities, CancelNotification, ContentBlock\Text, Error, ErrorCode, Implementation, InitializeRequest,
    InitializeResponse, NewSessionRequest, NewSessionResponse, PermissionOption, PermissionOptionKind,
    PromptRequest, PromptResponse, RequestPermissionOutcome\Selected, RequestPermissionRequest, SessionNotification,
    SessionUpdate, SessionUpdate\AgentMessageChunk, SessionUpdate\AgentThoughtChunk, StopReason,
    ToolCallContent\Content, ToolCallLocation, ToolCallStatus, ToolCallUpdate, ToolKind
};
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\{
    Bridge\Generic\Factory, FinishReason\FinishReason, FinishReason\FinishReasonCase, Message\Message,
    Message\MessageBag, Platform, Result\Stream\Delta\TextDelta, Result\Stream\Delta\ThinkingDelta,
    Result\Stream\Delta\ToolCallComplete, Result\ToolCall, Tool\ExecutionReference, Tool\Tool
};
use Symfony\Component\Console\{
    Input\InputInterface, Input\InputOption, Logger\ConsoleLogger, Output\ConsoleOutputInterface,
    Output\OutputInterface, SingleCommandApplication
};
use Symfony\Component\HttpClient\AmpHttpClient;

/**
 * Keeps one conversation per session, sends it to the model on each prompt, and streams the answer back to the
 * client as it arrives. The model may read files of the session's directory, once the user allows each read.
 */
final class SymfonyAiAgent extends Agent
{
    /** The model calls in one turn at most: past them, the turn ends with StopReason::MaxTurnRequests. */
    private const int MAX_ROUNDS = 5;

    /** The most of a file the model is given. */
    private const int MAX_READ = 64 * 1024;

    /** @var array<string, array{cwd: string, conversation: MessageBag}> each session: its directory and conversation */
    private array $sessions = [];

    /** @var array<string, DeferredCancellation> the turn running in each session, which cancel() ends */
    private array $turns = [];

    /** The one tool the model is offered, described as Symfony AI sends it in the request. */
    private readonly Tool $readFile;

    public function __construct(
        private readonly AgentConnection $connection,
        private readonly Platform $platform,
        private readonly string $model,
        private readonly LoggerInterface $logger,
    ) {
        // The execution reference is for Symfony AI's own toolbox, which this agent does not use: it runs the tool
        // itself, in readFile(), so that it can ask the user first.
        $this->readFile = new Tool(new ExecutionReference(self::class, 'readFile'), 'read_file', 'Reads a text file of the project the user works in.', [
            'type' => 'object',
            'properties' => ['path' => ['type' => 'string', 'description' => 'The path of the file, relative to the project']],
            'required' => ['path'],
        ]);
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        // No capabilities beyond the defaults: text prompts, no session loading.
        return new InitializeResponse(
            ProtocolVersion::negotiate($request->protocolVersion),
            new AgentCapabilities(),
            agentInfo: new Implementation('symfony-ai-example', '0.1.0'),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        $sessionId = bin2hex(random_bytes(8));
        $this->sessions[$sessionId] = [
            // The directory the tool may read in, with its symbolic links resolved, as the paths it is compared with.
            'cwd' => realpath($request->cwd) ?: throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'No directory '.$request->cwd.'.')),
            'conversation' => new MessageBag(Message::forSystem('You are a helpful assistant. Answer briefly. You can read the files of the project the user works in.')),
        ];

        return new NewSessionResponse(sessionId: $sessionId);
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $sessionId = $request->sessionId;
        $session = $this->sessions[$sessionId]
            ?? throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'No session '.$sessionId.'.'));

        // The prompt is a list of content blocks; this agent reads the text ones.
        $text = '';
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                $text .= $block->text;
            }
        }
        $conversation = $session['conversation']->with(Message::ofUser($text));

        // The turn ends on a session/cancel, which reaches cancel() below, or on the cancellation of the request.
        $turn = $this->turns[$sessionId] = new DeferredCancellation();
        $cancellation = new CompositeCancellation($cancellation, $turn->getCancellation());

        $answer = '';
        $steps = 0;
        $stopReason = StopReason::MaxTurnRequests;
        try {
            // The model answers, or asks for tools; their results go back to it, and it is asked again.
            for ($round = 1; $round <= self::MAX_ROUNDS && !$cancellation->isRequested(); ++$round) {
                [$answer, $toolCalls, $stopReason] = $this->askModel($sessionId, $conversation, $cancellation);
                if ([] === $toolCalls) {
                    break;
                }

                // The model's request and the results go into the conversation together, once all ran: a provider
                // refuses a tool call left without its result.
                $exchange = [Message::ofAssistant($answer, ...$toolCalls)];
                foreach ($toolCalls as $toolCall) {
                    $result = $this->readFile($sessionId, $session['cwd'], $toolCall, $cancellation);
                    if (null === $result) {
                        break 2;
                    }
                    $exchange[] = Message::ofToolCall($toolCall, $result);
                }
                foreach ($exchange as $message) {
                    $conversation = $conversation->with($message);
                }
                $answer = '';
                ++$steps;
                $stopReason = StopReason::MaxTurnRequests;
            }
        } catch (Throwable $e) {
            if (!$cancellation->isRequested()) {
                // A failure of the provider reaches the client as it is, with the provider's own message, and the
                // agent's stderr, which the client may show or log.
                $this->logger->error('The model request failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

                throw new JsonRpcException(new Error(ErrorCode::InternalError, $e->getMessage()));
            }
            // Stopping the request is how a cancelled turn ends: what failed then is that stop.
        } finally {
            unset($this->turns[$sessionId]);
        }

        if ($cancellation->isRequested()) {
            $stopReason = StopReason::Cancelled;
        }

        // The turn joins the conversation the next prompt sends: its tool exchanges, and the answer, whole or as far
        // as it came. A turn that gave neither, cancelled before its first piece say, is left out whole, prompt
        // included: for the model it did not happen, and no empty answer is sent, which some providers refuse.
        if ('' !== $answer) {
            $this->sessions[$sessionId]['conversation'] = $conversation->with(Message::ofAssistant($answer));
        } elseif (0 < $steps) {
            $this->sessions[$sessionId]['conversation'] = $conversation;
        }

        return new PromptResponse(stopReason: $stopReason);
    }

    public function cancel(CancelNotification $notification): void
    {
        // The prompt still running in the session returns StopReason::Cancelled itself.
        // A session without a running turn has nothing to cancel.
        ($this->turns[$notification->sessionId] ?? null)?->cancel();
    }

    /**
     * One call of the model, its answer and thoughts streamed to the client as they come.
     *
     * @return array{string, list<ToolCall>, StopReason} the answer, the tools it asks for, and why it stopped
     */
    private function askModel(string $sessionId, MessageBag $conversation, Cancellation $cancellation): array
    {
        // The whole conversation goes to the model each time: that is how it sees the earlier turns.
        $result = $this->platform->invoke($this->model, $conversation, ['stream' => true, 'tools' => [$this->readFile]]);

        // Cancelling stops the HTTP request to the model, which ends the stream below.
        $subscription = $cancellation->subscribe(static fn () => $result->getRawResult()->getObject()->cancel());

        $answer = '';
        $toolCalls = [];
        try {
            foreach ($result->asStream() as $delta) {
                if ($delta instanceof TextDelta && '' !== $delta->getText()) {
                    $answer .= $delta->getText();
                    // Each piece of the answer goes to the client as soon as it arrives.
                    $this->update($sessionId, new AgentMessageChunk(new Text($delta->getText())));
                } elseif ($delta instanceof ThinkingDelta && '' !== $delta->getThinking()) {
                    // The model's reasoning, for a model that sends it: shown to the client as it comes, but not part
                    // of the answer, nor of the conversation.
                    $this->update($sessionId, new AgentThoughtChunk(new Text($delta->getThinking())));
                } elseif ($delta instanceof ToolCallComplete) {
                    $toolCalls = array_values($delta->getToolCalls());
                }
            }
        } catch (Throwable $e) {
            if (!$cancellation->isRequested()) {
                throw $e;
            }

            // Stopping the request is how a cancelled turn ends: the answer as far as it came is kept, no tool runs.
            return [$answer, [], StopReason::Cancelled];
        } finally {
            $cancellation->unsubscribe($subscription);
        }

        // Why the model stopped is not in the stream but in the metadata of the result, once it was read.
        $finishReason = $result->getMetadata()->get('finish_reason');
        $stopReason = match ($finishReason instanceof FinishReason ? $finishReason->getCase() : null) {
            FinishReasonCase::LENGTH => StopReason::MaxTokens,
            FinishReasonCase::CONTENT_FILTER => StopReason::Refusal,
            default => StopReason::EndTurn,
        };

        return [$answer, $toolCalls, $stopReason];
    }

    /**
     * Runs one read_file call the way ACP has a tool call go: reported, allowed by the user, then reported done.
     *
     * @return string|null what the model is told, or null once the turn was cancelled
     */
    private function readFile(string $sessionId, string $cwd, ToolCall $call, Cancellation $cancellation): ?string
    {
        $path = (string) ($call->getArguments()['path'] ?? '');
        $id = $call->getId();
        $title = 'Read '.$path;
        $candidate = str_starts_with($path, '/') ? $path : $cwd.'/'.$path;
        $this->update($sessionId, new SessionUpdate\ToolCall($id, $title, kind: ToolKind::Read, status: ToolCallStatus::Pending, locations: [new ToolCallLocation($candidate)], rawInput: $call->getArguments()));

        // Only a file of the session's directory is read: the path is resolved, symbolic links included, then
        // compared with the directory. Such a refusal needs no question to the user. PHP caches what it resolved: the
        // cache is cleared, so that a path is resolved as it is now.
        clearstatcache(true);
        $file = str_contains($path, "\0") ? false : realpath($candidate);
        $error = match (true) {
            false === $file || !is_file($file) || !is_readable($file) => 'There is no readable file '.$path.'.',
            !str_starts_with($file, rtrim($cwd, '/').'/') => 'The file '.$path.' is outside the project, which is all this tool reads.',
            default => null,
        };

        if (null === $error) {
            $toolCall = new ToolCallUpdate(toolCallId: $id, title: $title, kind: ToolKind::Read, status: ToolCallStatus::Pending);
            $allow = new PermissionOption('allow', 'Allow once', PermissionOptionKind::AllowOnce);
            $reject = new PermissionOption('reject', 'Reject once', PermissionOptionKind::RejectOnce);
            try {
                $outcome = $this->connection->requestPermission(new RequestPermissionRequest($sessionId, $toolCall, [$allow, $reject]), $cancellation)->await()->outcome;
            } catch (CancelledException) {
                return null;
            }

            // "cancelled" is the client's answer for a turn the user cancelled before answering: the turn ends.
            if (!$outcome instanceof Selected) {
                ($this->turns[$sessionId] ?? null)?->cancel();

                return null;
            }
            $error = 'allow' === $outcome->optionId ? null : 'The user refused to let you read '.$path.'.';
        }

        // The user may have taken their time: the path is resolved again, and read only if it still is the same file.
        clearstatcache(true);
        if (null === $error && ($file !== realpath($candidate) || !is_file($file))) {
            $error = 'The file '.$path.' changed while the user was asked.';
        }

        if (null === $error) {
            $this->update($sessionId, new SessionUpdate\ToolCallUpdate($id, status: ToolCallStatus::InProgress, title: $title));
            $content = (string) file_get_contents($file, length: self::MAX_READ + 1);
            $cut = self::MAX_READ < strlen($content);
            $content = substr($content, 0, self::MAX_READ);
            // A cut may split a character: the bytes of it that were read are dropped.
            for ($i = 0; $i < 3 && !preg_match('//u', $content); ++$i) {
                $content = substr($content, 0, -1);
            }
            $error = preg_match('//u', $content) ? null : 'The file '.$path.' is not UTF-8 text.';
        }

        if (null !== $error) {
            $this->update($sessionId, new SessionUpdate\ToolCallUpdate($id, status: ToolCallStatus::Failed, title: $title, content: [new Content(new Text($error))]));

            // Marked as an error: the model is not to take it for the content of the file.
            return 'Error: '.$error.' The file was not read.';
        }

        $result = $content.($cut ? "\n[The file is longer: only its first 64 KiB are shown.]" : '');
        $this->update($sessionId, new SessionUpdate\ToolCallUpdate($id, status: ToolCallStatus::Completed, title: $title, content: [new Content(new Text($result))]));

        return $result;
    }

    private function update(string $sessionId, SessionUpdate $update): void
    {
        $this->connection->sessionUpdate(new SessionNotification($sessionId, $update));
    }
}

(new SingleCommandApplication())
    ->setName('acp')
    ->setDescription('An ACP agent on stdio that answers with a model of an OpenAI-compatible chat completions API.')
    ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'The base URL of the API, before /v1/chat/completions', 'https://api.openai.com')
    ->addOption('completions-path', null, InputOption::VALUE_REQUIRED, 'The path of the chat completions endpoint, after the base URL', '/v1/chat/completions')
    ->addOption('model', null, InputOption::VALUE_REQUIRED, 'The model to answer with', 'gpt-4o-mini')
    ->addOption('api-key', null, InputOption::VALUE_REQUIRED, 'The API key; OPENAI_API_KEY when not given, and none for a server that needs none')
    ->setCode(static function (InputInterface $input, OutputInterface $output): int {
        // Every log line goes to the standard error, never to the standard output. -v shows more.
        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $logger = new ConsoleLogger($stderr);

        $apiKey = $input->getOption('api-key') ?? (getenv('OPENAI_API_KEY') ?: null);

        // Symfony AI's generic platform speaks any OpenAI-compatible chat completions API. Its HTTP client is the one
        // that runs on amp, as the SDK does: a model streaming its answer leaves the agent free to read the client's
        // messages meanwhile, a cancellation among them.
        $platform = Factory::createPlatform($input->getOption('base-url'), $apiKey, new AmpHttpClient(), supportsEmbeddings: false, completionsPath: $input->getOption('completions-path'));

        $connection = new AgentConnection(
            static fn (AgentConnection $connection): SymfonyAiAgent => new SymfonyAiAgent($connection, $platform, $input->getOption('model'), $logger),
            StreamTransport::stdio(),
            $logger,
        );

        $logger->info('Listening on stdio, with the model {model} at {url}.', ['model' => $input->getOption('model'), 'url' => $input->getOption('base-url')]);

        // Reads what the client sends for as long as its input lasts. Why the connection ended, when it failed, goes
        // to the standard error, and the exit code says so.
        try {
            $connection->run();
        } catch (Throwable $e) {
            $logger->error('The connection ended: {message}', ['message' => $e->getMessage()]);

            return 1;
        }

        return 0;
    })
    ->run();
