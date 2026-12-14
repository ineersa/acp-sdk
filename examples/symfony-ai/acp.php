<?php

// The agent: an ACP agent that answers with a model, through Symfony AI. A client starts it as a process and speaks
// to it over its standard input and output, so the standard output carries the protocol alone: PHP reports to the
// standard error, from the first line on (see docs/agent.md, "Stdout belongs to the protocol").
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;
use Symfony\Component\HttpClient\AmpHttpClient;

/**
 * Keeps one conversation per session, sends it to the model on each prompt, and streams the answer back to the
 * client as it arrives.
 */
final class SymfonyAiAgent extends Agent
{
    /** @var array<string, MessageBag> the conversation of each session, which every prompt sends whole */
    private array $conversations = [];

    /** @var array<string, DeferredCancellation> the turn running in each session, which cancel() ends */
    private array $turns = [];

    public function __construct(
        private readonly AgentConnection $connection,
        private readonly Platform $platform,
        private readonly string $model,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        // No capabilities beyond the defaults: text prompts, no session loading, no tools.
        return new InitializeResponse(
            ProtocolVersion::negotiate($request->protocolVersion),
            new AgentCapabilities(),
            agentInfo: new Implementation('symfony-ai-example', '0.1.0'),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        $sessionId = bin2hex(random_bytes(8));
        $this->conversations[$sessionId] = new MessageBag(Message::forSystem('You are a helpful assistant. Answer briefly.'));

        return new NewSessionResponse(sessionId: $sessionId);
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $sessionId = $request->sessionId;
        $conversation = $this->conversations[$sessionId]
            ?? throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'No session '.$sessionId.'.'));

        // The prompt is a list of content blocks; this agent reads the text ones.
        $text = '';
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                $text .= $block->text;
            }
        }
        $conversation = $conversation->with(Message::ofUser($text));

        // The turn ends early in two ways: a session/cancel notification, which reaches cancel() below, or the
        // cancellation of the request itself ($/cancel_request, or the connection closing). Both are joined.
        $turn = $this->turns[$sessionId] = new DeferredCancellation();
        $cancellation = new CompositeCancellation($cancellation, $turn->getCancellation());

        $answer = '';
        $stopReason = StopReason::EndTurn;
        $subscription = null;
        try {
            // The whole conversation goes to the model each time: that is how it sees the earlier turns.
            $result = $this->platform->invoke($this->model, $conversation, ['stream' => true]);

            // Cancelling stops the HTTP request to the model, which ends the stream below.
            $subscription = $cancellation->subscribe(static fn () => $result->getRawResult()->getObject()->cancel());

            foreach ($result->asStream() as $delta) {
                if ($delta instanceof TextDelta && '' !== $delta->getText()) {
                    $answer .= $delta->getText();
                    // Each piece of the answer goes to the client as soon as it arrives.
                    $this->connection->sessionUpdate(new SessionNotification(
                        $sessionId,
                        new AgentMessageChunk(new Text($delta->getText())),
                    ));
                } elseif ($delta instanceof ThinkingDelta && '' !== $delta->getThinking()) {
                    // The model's reasoning, for a model that sends it: shown to the client as it comes, but not part
                    // of the answer, nor of the conversation.
                    $this->connection->sessionUpdate(new SessionNotification(
                        $sessionId,
                        new AgentThoughtChunk(new Text($delta->getThinking())),
                    ));
                }
            }

            // Why the model stopped is not in the stream but in the metadata of the result, once it was read.
            $finishReason = $result->getMetadata()->get('finish_reason');
            if ($finishReason instanceof FinishReason) {
                $stopReason = match ($finishReason->getCase()) {
                    FinishReasonCase::LENGTH => StopReason::MaxTokens,
                    FinishReasonCase::CONTENT_FILTER => StopReason::Refusal,
                    default => StopReason::EndTurn,
                };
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
            if (null !== $subscription) {
                $cancellation->unsubscribe($subscription);
            }
            unset($this->turns[$sessionId]);
        }

        if ($cancellation->isRequested()) {
            $stopReason = StopReason::Cancelled;
        }

        // The answer, whole or as far as it came, is part of the conversation the next prompt sends. A turn that gave
        // no text, cancelled before its first piece say, is left out whole, prompt included: for the model it did not
        // happen, and no empty answer is sent, which some providers refuse.
        if ('' !== $answer) {
            $this->conversations[$sessionId] = $conversation->with(Message::ofAssistant($answer));
        }

        return new PromptResponse(stopReason: $stopReason);
    }

    public function cancel(CancelNotification $notification): void
    {
        // The prompt still running in the session returns StopReason::Cancelled itself.
        // A session without a running turn has nothing to cancel.
        ($this->turns[$notification->sessionId] ?? null)?->cancel();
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
