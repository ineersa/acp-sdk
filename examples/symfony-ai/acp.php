<?php

// The agent: an ACP agent that answers with a model, through Symfony AI. A client starts it as a process and speaks
// to it over its standard input and output, so the standard output carries the protocol alone: PHP reports to the
// standard error, from the first line on (see docs/agent.md, "Stdout belongs to the protocol").
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';

use Amp\{Cancellation, CancelledException, DeferredCancellation};
use Ineersa\AcpSdk\Agent\{Agent as AcpAgent, AgentConnection, ProtocolVersion};
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\{
    AgentCapabilities, CancelNotification, ContentBlock\Text, Error, ErrorCode, Implementation, InitializeRequest,
    InitializeResponse, NewSessionRequest, NewSessionResponse, PermissionOption, PermissionOptionKind,
    PromptRequest, PromptResponse, RequestPermissionOutcome\Selected, RequestPermissionRequest, SessionNotification,
    SessionUpdate, SessionUpdate\AgentMessageChunk, SessionUpdate\AgentThoughtChunk, StopReason,
    ToolCallContent\Content, ToolCallLocation, ToolCallStatus, ToolCallUpdate, ToolKind
};
use Ineersa\AcpSdk\Transport\StreamTransport;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\{
    Agent, Exception\MaxIterationsExceededException, Execution\Execution, Execution\Update\Progress,
    InputProcessor\SystemPromptInputProcessor, MessageStore\InMemoryMessageStore
};
use Symfony\AI\Agent\Toolbox\{
    Attribute\AsTool, Event\ToolCallFailed, Event\ToolCallRequested, Event\ToolCallSucceeded,
    Exception\ToolExecutionExceptionInterface, FaultTolerantToolbox, Toolbox
};
use Symfony\AI\Platform\{
    Bridge\Generic\Factory, FinishReason\FinishReason, FinishReason\FinishReasonCase, Message\Message,
    Message\MessageBag, Platform, Result\Stream\Delta\TextDelta, Result\Stream\Delta\ThinkingDelta
};
use Symfony\Component\Console\{
    Input\InputInterface, Input\InputOption, Logger\ConsoleLogger, Output\ConsoleOutputInterface,
    Output\OutputInterface, SingleCommandApplication
};
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\Uid\Uuid;

/**
 * The model's one tool. Symfony AI's toolbox describes it to the model from the attribute and the comment of its
 * parameter, and calls it when the model asks, once the user allowed it.
 */
#[AsTool('read_file', 'Reads a text file of the project the user works in.')]
final class ReadFile
{
    /** The most of a file the model is given. */
    private const int MAX_READ = 64 * 1024;

    /** The file the user allowed the next call to read, as it was resolved when they were asked. */
    public ?string $allowed = null;

    /** @param string $directory the session's directory, with its symbolic links resolved */
    public function __construct(public readonly string $directory)
    {
    }

    /**
     * @param string $path The path of the file, relative to the project
     */
    public function __invoke(string $path): string
    {
        // Resolved again: read only if the path still names the file the user allowed, which may have changed while
        // they answered.
        $file = $this->resolve($path);
        if ($file !== $this->allowed) {
            throw new ReadFileException('The file '.$path.' changed while the user was asked.');
        }
        $content = (string) file_get_contents($file, length: self::MAX_READ + 1);
        $cut = self::MAX_READ < strlen($content);
        // A cut may split a character: mb_strcut keeps whole ones only.
        $content = mb_strcut($content, 0, self::MAX_READ, 'UTF-8');
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new ReadFileException('The file '.$path.' is not UTF-8 text.');
        }

        return $content.($cut ? "\n[The file is longer: only its first 64 KiB are shown.]" : '');
    }

    /**
     * The file a path names, when it is a readable file inside the directory: the path is resolved, symbolic links
     * included, then compared with the directory.
     */
    public function resolve(string $path): string
    {
        // PHP caches what it resolved: the cache is cleared, so that the path is resolved as it is now.
        clearstatcache(true);
        $file = str_contains($path, "\0") ? false : realpath(str_starts_with($path, '/') ? $path : $this->directory.'/'.$path);

        return match (true) {
            false === $file || !is_file($file) || !is_readable($file) => throw new ReadFileException('There is no readable file '.$path.'.'),
            !str_starts_with($file, rtrim($this->directory, '/').'/') => throw new ReadFileException('The file '.$path.' is outside the project, which is all this tool reads.'),
            default => $file,
        };
    }
}

/**
 * A read refused. The toolbox gives the model getToolCallResult() in place of the file's content: the reason, marked
 * as an error so that the model does not take it for the content.
 */
final class ReadFileException extends RuntimeException implements ToolExecutionExceptionInterface
{
    public function getToolCallResult(): string
    {
        return 'Error: '.$this->getMessage().' The file was not read.';
    }
}

/**
 * The ACP side: one Symfony AI agent per session, whose answer and thoughts are streamed to the client as they come,
 * and whose tool calls are reported to the client and allowed by the user.
 */
final class SymfonyAiAgent extends AcpAgent
{
    /** The tool rounds of one turn at most: past them, the turn ends with StopReason::MaxTurnRequests. */
    private const int MAX_ROUNDS = 5;

    /** @var array<string, array{agent: Agent, conversation: Uuid, toolCall: ?ToolCallUpdate}> each session: its agent, the id its conversation is stored under, and the tool call running */
    private array $sessions = [];

    /** @var array<string, DeferredCancellation> the turn running in each session, which cancel() ends */
    private array $turns = [];

    /** @var array<string, Execution> the agent's execution of that turn */
    private array $executions = [];

    /** The conversations: each agent loads its own before a turn and saves it after, tool exchanges included. */
    private readonly InMemoryMessageStore $store;

    public function __construct(
        private readonly AgentConnection $connection,
        private readonly Platform $platform,
        private readonly string $model,
        private readonly LoggerInterface $logger,
    ) {
        $this->store = new InMemoryMessageStore();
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
        // The directory the tool may read in, with its symbolic links resolved, as the paths it is compared with.
        $tool = new ReadFile(realpath($request->cwd) ?: throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'No directory '.$request->cwd.'.')));

        // The toolbox dispatches an event before each tool call and after it: the permission and the reports to the
        // client hang on them.
        $events = new EventDispatcher();
        $events->addListener(ToolCallRequested::class, fn (ToolCallRequested $event) => $this->askPermission($sessionId, $tool, $event));
        $events->addListener(ToolCallSucceeded::class, fn (ToolCallSucceeded $event) => $this->report($sessionId, ToolCallStatus::Completed, (string) $event->getResult()->getResult()));
        $events->addListener(ToolCallFailed::class, fn (ToolCallFailed $event) => $this->report($sessionId, ToolCallStatus::Failed, $event->getException()->getMessage()));

        $this->sessions[$sessionId] = [
            // A failed call reaches the model as the result of the call, which FaultTolerantToolbox makes of the error.
            'agent' => new Agent(
                $this->platform,
                $this->model,
                [new SystemPromptInputProcessor('You are a helpful assistant. Answer briefly. You can read the files of the project the user works in.')],
                toolbox: new FaultTolerantToolbox(new Toolbox([$tool], eventDispatcher: $events)),
                maxToolCalls: self::MAX_ROUNDS,
                messageStore: $this->store,
            ),
            'conversation' => Uuid::v7(),
            'toolCall' => null,
        ];

        return new NewSessionResponse(sessionId: $sessionId);
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $sessionId = $request->sessionId;
        $session = $this->sessions[$sessionId]
            ?? throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'No session '.$sessionId.'.'));

        if (isset($this->turns[$sessionId])) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidRequest, 'A turn is already running in session '.$sessionId.'.'));
        }

        // The prompt is a list of content blocks; this agent reads the text ones.
        $text = '';
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                $text .= $block->text;
            }
        }

        // The turn ends early on a session/cancel, which reaches cancel() below, or on the cancellation of the request
        // ($/cancel_request, or the connection closing): both cancel the turn, which stops the agent.
        $turn = $this->turns[$sessionId] = new DeferredCancellation();
        $subscription = $cancellation->subscribe(fn () => $this->endTurn($sessionId));

        // The agent adds the prompt to the conversation stored under this id, and the whole goes to the model.
        $before = $this->store->load($session['conversation']);
        $execution = $session['agent']->call(MessageBag::forId($session['conversation'], Message::ofUser($text)), ['stream' => true]);
        // Cancelling the execution stops its HTTP request to the model, which ends the stream below. It is called
        // directly by endTurn(): a subscription would run later, once the agent may have started another request.
        $this->executions[$sessionId] = $execution;

        $answer = '';
        $stopReason = StopReason::EndTurn;
        try {
            // Each update of the execution: a call of the model starting, a piece of its answer, a tool call.
            foreach ($execution as $update) {
                $delta = $update instanceof Progress ? $update->getPayload() : null;
                if ($update instanceof Progress && Progress::STAGE_TOOL_CALL === $update->getStage()) {
                    // The text so far goes with the tool calls, which the agent stores: the answer starts again.
                    $answer = '';
                } elseif ($delta instanceof TextDelta && '' !== $delta->getText()) {
                    $answer .= $delta->getText();
                    $this->update($sessionId, new AgentMessageChunk(new Text($delta->getText())));
                } elseif ($delta instanceof ThinkingDelta && '' !== $delta->getThinking()) {
                    // The model's reasoning, for a model that sends it: shown to the client as it comes, apart from
                    // the answer.
                    $this->update($sessionId, new AgentThoughtChunk(new Text($delta->getThinking())));
                }
            }

            // Why the model stopped is in the metadata of the result, once it was read.
            $finishReason = $execution->getMetadata()->get('finish_reason');
            $stopReason = match ($finishReason instanceof FinishReason ? $finishReason->getCase() : null) {
                FinishReasonCase::LENGTH => StopReason::MaxTokens,
                FinishReasonCase::CONTENT_FILTER => StopReason::Refusal,
                default => StopReason::EndTurn,
            };
        } catch (MaxIterationsExceededException) {
            $stopReason = StopReason::MaxTurnRequests;
        } catch (Throwable $e) {
            // A failure of the provider reaches the client as it is, with the provider's own message, and the agent's
            // stderr, which the client may show or log.
            $this->logger->error('The model request failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $this->restore($before);

            throw new JsonRpcException(new Error(ErrorCode::InternalError, $e->getMessage()));
        } finally {
            $cancellation->unsubscribe($subscription);
            unset($this->turns[$sessionId], $this->executions[$sessionId]);
        }

        if ($turn->getCancellation()->isRequested()) {
            // The agent stored the prompt and the finished tool rounds, but not an answer cut short: it is added, so
            // that the model knows what the user saw.
            $stored = $this->store->load($session['conversation']);
            if ('' !== $answer) {
                $this->store->save($stored->with(Message::ofAssistant($answer)));
            } elseif (count($stored->getMessages()) === count($before->getMessages()) + 1) {
                // Cancelled before any answer or tool call: for the model the turn did not happen, prompt included.
                $this->restore($before);
            }

            return new PromptResponse(stopReason: StopReason::Cancelled);
        }

        return new PromptResponse(stopReason: $stopReason);
    }

    public function cancel(CancelNotification $notification): void
    {
        // The prompt still running in the session returns StopReason::Cancelled itself.
        // A session without a running turn has nothing to cancel.
        $this->endTurn($notification->sessionId);
    }

    /**
     * Ends the turn running in a session: the question to the user, if one waits, and the agent's execution.
     */
    private function endTurn(string $sessionId): void
    {
        ($this->turns[$sessionId] ?? null)?->cancel();
        ($this->executions[$sessionId] ?? null)?->cancel();
    }

    /**
     * Before the toolbox runs a call: reports it to the client, then asks the user, and denies the call unless they
     * allow it. A denied call is not run, and the model gets the reason.
     */
    private function askPermission(string $sessionId, ReadFile $tool, ToolCallRequested $event): void
    {
        $call = $event->getToolCall();
        $path = (string) ($call->getArguments()['path'] ?? '');
        $toolCall = new ToolCallUpdate(toolCallId: $call->getId(), title: 'Read '.$path, kind: ToolKind::Read, status: ToolCallStatus::Pending);
        $this->sessions[$sessionId]['toolCall'] = $toolCall;
        $this->update($sessionId, new SessionUpdate\ToolCall($call->getId(), 'Read '.$path, kind: ToolKind::Read, status: ToolCallStatus::Pending, locations: [new ToolCallLocation($tool->directory.'/'.$path)], rawInput: $call->getArguments()));

        $tool->allowed = null;
        $turn = $this->turns[$sessionId];
        try {
            // A path outside the directory, or no readable file, is refused without a question to the user.
            $file = $tool->resolve($path);
            $allow = new PermissionOption('allow', 'Allow once', PermissionOptionKind::AllowOnce);
            $reject = new PermissionOption('reject', 'Reject once', PermissionOptionKind::RejectOnce);
            $outcome = $this->connection->requestPermission(new RequestPermissionRequest($sessionId, $toolCall, [$allow, $reject]), $turn->getCancellation())->await()->outcome;
        } catch (ReadFileException $e) {
            $this->report($sessionId, ToolCallStatus::Failed, $e->getMessage());
            $event->deny($e->getToolCallResult());

            return;
        } catch (CancelledException) {
            // The turn was cancelled while the question waited.
            $outcome = null;
        }

        if (!$outcome instanceof Selected) {
            // "cancelled" is the client's answer for a turn the user cancelled before answering: the turn ends.
            $this->endTurn($sessionId);
            $event->deny('The turn was cancelled.');
        } elseif ('allow' !== $outcome->optionId) {
            $this->report($sessionId, ToolCallStatus::Failed, 'The user refused to let you read '.$path.'.');
            $event->deny((new ReadFileException('The user refused to let you read '.$path.'.'))->getToolCallResult());
        } else {
            $tool->allowed = $file;
            $this->report($sessionId, ToolCallStatus::InProgress);
        }
    }

    /**
     * Reports a change of the running tool call's status to the client, with what it gave, the content or the reason.
     */
    private function report(string $sessionId, ToolCallStatus $status, ?string $content = null): void
    {
        $toolCall = $this->sessions[$sessionId]['toolCall'];
        $this->update($sessionId, new SessionUpdate\ToolCallUpdate($toolCall->toolCallId, status: $status, title: $toolCall->title, content: null === $content ? null : [new Content(new Text($content))]));
    }

    /** Puts a conversation back as it was before a turn that is to be left out. */
    private function restore(MessageBag $conversation): void
    {
        $this->store->delete($conversation->getId());
        $this->store->save($conversation);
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
