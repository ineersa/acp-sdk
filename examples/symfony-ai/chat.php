<?php

// The client: a line-based chat in the terminal with an ACP agent it starts as a process. By default the agent is
// acp.php next to this file; --agent runs any other one. A client owns its standard output: it prints there.

require __DIR__.'/vendor/autoload.php';

use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\BufferException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Sync\LocalMutex;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\LogLevel;
use Revolt\EventLoop;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;

use function Amp\async;
use function Amp\ByteStream\getStdin;

/**
 * The terminal side of the conversation: prints what the agent streams, and asks the user when the agent asks for
 * a permission.
 */
final class TerminalClient extends Client
{
    /** Set while a turn runs: Ctrl+C cancels it, and a permission question waiting for the user with it. */
    public ?DeferredCancellation $turn = null;

    /** What the line being printed holds: 'thought', 'answer', or '' at the start of a line. */
    private string $printing = '';

    /** Held while a permission question waits for the user's answer. */
    private readonly LocalMutex $asking;

    public function __construct(
        private readonly BufferedReader $stdin,
        private readonly OutputInterface $output,
    ) {
        $this->asking = new LocalMutex();
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        // Pieces of the answer and of the model's thoughts are printed as they arrive, and a tool call and each change
        // of its status in a line. Other updates (plans, for one) are not shown. What the agent sends is never read as
        // console markup such as <info>: it is printed raw, or escaped.
        $update = $notification->update;
        if ($update instanceof AgentThoughtChunk && $update->content instanceof Text) {
            $this->startPrinting('thought');
            $this->output->write('<fg=gray>'.OutputFormatter::escape($update->content->text).'</>');
        } elseif ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            $this->startPrinting('answer');
            $this->output->write($update->content->text, false, OutputInterface::OUTPUT_RAW);
        } elseif ($update instanceof SessionUpdate\ToolCall || $update instanceof SessionUpdate\ToolCallUpdate) {
            $this->startPrinting('');
            $title = is_string($update->title) ? $update->title : $update->toolCallId;
            $status = $update->status instanceof ToolCallStatus ? $update->status->value : (is_string($update->status) ? $update->status : 'updated');
            $this->output->writeln('<comment>'.OutputFormatter::escape("[tool] {$title}: {$status}").'</comment>');
        }
    }

    /**
     * Ends the line of the thoughts or the answer when something else is printed next: '' for a line of its own.
     */
    public function startPrinting(string $what): void
    {
        if ($what !== $this->printing && '' !== $this->printing) {
            $this->output->writeln('');
        }
        $this->printing = $what;
    }

    /**
     * Says the line was left open, by a note printed after it: what comes next starts on a new one.
     */
    public function continueLine(): void
    {
        $this->printing = '' === $this->printing ? 'note' : $this->printing;
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        // Each request runs in a fiber of its own: an agent asking two at once gets its questions one after the other.
        $lock = $this->asking->acquire();
        try {
            return $this->ask($request, $cancellation);
        } finally {
            $lock->release();
        }
    }

    private function ask(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $title = is_string($request->toolCall->title) ? $request->toolCall->title : 'may it go on?';
        $this->startPrinting('');
        $this->output->writeln('<comment>The agent asks: '.OutputFormatter::escape($title).'</comment>');
        foreach ($request->options as $i => $option) {
            $kind = $option->kind instanceof PermissionOptionKind ? $option->kind->value : $option->kind;
            $this->output->writeln(OutputFormatter::escape(sprintf('  %d) %s (%s)', $i + 1, $option->name, $kind)));
        }

        // The request ends when the agent withdraws it, or when the user cancels the turn with Ctrl+C.
        $cancellation = null === $this->turn ? $cancellation : new CompositeCancellation($cancellation, $this->turn->getCancellation());
        try {
            while (true) {
                $this->output->write('Choose 1-'.count($request->options).': ');
                $line = $this->readLine($cancellation);
                if (null === $line) {
                    break;
                }
                $option = $request->options[(int) $line - 1] ?? null;
                if (null !== $option && ctype_digit(trim($line))) {
                    return new RequestPermissionResponse(new Selected($option->optionId));
                }
            }
        } catch (CancelledException) {
        }

        // The answer the protocol has for a question nobody answered.
        return new RequestPermissionResponse(new Cancelled());
    }

    /**
     * The next line the user typed, without its line feed, or null once the input ended. It waits without blocking
     * the event loop: the agent's updates are still printed meanwhile, and Ctrl+C still handled.
     */
    public function readLine(?Cancellation $cancellation = null): ?string
    {
        try {
            return rtrim($this->stdin->readUntil("\n", $cancellation), "\r");
        } catch (BufferException $e) {
            // The input ended: what was typed after the last line feed, if anything, is the last line.
            return '' === $e->getBuffer() ? null : $e->getBuffer();
        }
    }
}

(new SingleCommandApplication())
    ->setName('chat')
    ->setDescription('Chat with an ACP agent: this project\'s acp.php by default, or any other with --agent.')
    ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'The command of another ACP agent to run, as a shell would run it')
    ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the base URL of the API, before /v1/chat/completions', 'https://api.openai.com')
    ->addOption('completions-path', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the path of the chat completions endpoint', '/v1/chat/completions')
    ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the model to answer with', 'gpt-4o-mini')
    ->setCode(static function (InputInterface $input, OutputInterface $output): int {
        // What the agent writes to its stderr is shown on this one's, as are this client's own warnings.
        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $logger = new ConsoleLogger($stderr, [LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL]);

        // The agent's command. acp.php gets the API key from OPENAI_API_KEY, which it inherits from this process.
        $command = $input->getOption('agent')
            ?? [PHP_BINARY, __DIR__.'/acp.php', '--base-url', $input->getOption('base-url'), '--completions-path', $input->getOption('completions-path'), '--model', $input->getOption('model')];

        $transport = ProcessTransport::start($command, logger: $logger);
        $client = new TerminalClient(new BufferedReader(getStdin()), $output);
        $connection = new ClientConnection(static fn (): TerminalClient => $client, $transport, $logger);

        // Ctrl+C: during a turn it cancels the turn, at the prompt it quits. The agent does not receive it, since
        // ProcessTransport starts it in the background, where the terminal's interrupt does not reach.
        $quit = new DeferredCancellation();
        $sessionId = null;
        $interrupt = EventLoop::onSignal(SIGINT, static function () use ($client, $connection, $quit, &$sessionId, $output): void {
            if (null !== $client->turn && null !== $sessionId) {
                $output->write(' <comment>[cancelling]</comment>');
                $client->continueLine();
                $client->turn->cancel();
                $connection->cancel(new CancelNotification($sessionId));
            } else {
                $quit->cancel();
            }
        });

        try {
            // Reads what the agent writes, in its own fiber, while the lines below call it.
            async($connection->run(...))->ignore();

            $initialized = $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
            $name = is_object($initialized->agentInfo) ? $initialized->agentInfo->name : 'the agent';
            $sessionId = $connection->newSession(new NewSessionRequest(getcwd() ?: sys_get_temp_dir(), []))->await()->sessionId;
            $output->writeln("Talking to {$name}. An empty line or end of input quits; Ctrl+C cancels a turn.");

            while (true) {
                $output->write('<info>> </info>');
                try {
                    $line = $client->readLine($quit->getCancellation());
                } catch (CancelledException) {
                    break;
                }
                if (null === $line || '' === trim($line)) {
                    break;
                }

                // One turn: the answer streams through sessionUpdate() while this waits for the stop reason.
                $client->turn = new DeferredCancellation();
                try {
                    $stopReason = $connection->prompt(new PromptRequest($sessionId, [new Text($line)]))->await()->stopReason;
                    $client->startPrinting('');
                    $output->writeln('<comment>['.($stopReason instanceof StopReason ? $stopReason->value : $stopReason).']</comment>');
                } catch (JsonRpcException $e) {
                    // An error of the agent's, with its own message: the session goes on.
                    $client->startPrinting('');
                    $output->writeln('<error>The agent failed: '.OutputFormatter::escape($e->getMessage()).'</error>');
                } finally {
                    $client->turn = null;
                }
            }
        } finally {
            EventLoop::cancel($interrupt);
            // Closing ends the input of the agent, which asks it to exit; one still running after 5 seconds is killed.
            $transport->close();
            $code = $transport->exitCode()->await();
        }

        $output->writeln("The agent exited with {$code}.", OutputInterface::VERBOSITY_VERBOSE);

        return 0;
    })
    ->run();
