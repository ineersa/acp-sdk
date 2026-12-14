<?php

// Two sessions at once: one agent process, two sessions on it, both prompts sent at the same moment. Each answer is
// printed line by line, prefixed [A] or [B], so the two interleave as they stream. Not interactive.

require __DIR__.'/vendor/autoload.php';

use Amp\Cancellation;
use Ineersa\AcpSdk\Client\{Client, ClientConnection};
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\{
    ClientCapabilities, ContentBlock\Text, InitializeRequest, NewSessionRequest, PromptRequest,
    RequestPermissionOutcome\Cancelled, RequestPermissionRequest, RequestPermissionResponse, SessionNotification,
    SessionUpdate\AgentMessageChunk, StopReason
};
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\LogLevel;
use Symfony\Component\Console\{
    Formatter\OutputFormatter, Input\InputArgument, Input\InputInterface, Input\InputOption, Logger\ConsoleLogger,
    Output\ConsoleOutputInterface, Output\OutputInterface, SingleCommandApplication
};

use function Amp\async;
use function Amp\Future\await;

/**
 * Prints each session's answer a line at a time, with the session's label. Thoughts and other updates are not shown.
 */
final class LineClient extends Client
{
    /** @var array<string, array{label: string, buffer: string}> each session: its label, and its line so far */
    public array $sessions = [];

    public function __construct(private readonly OutputInterface $output, private readonly OutputInterface $stderr) {}

    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;
        if (!$update instanceof AgentMessageChunk || !$update->content instanceof Text || !isset($this->sessions[$notification->sessionId])) {
            return;
        }
        $session = &$this->sessions[$notification->sessionId];
        $session['buffer'] .= $update->content->text;
        // Every whole line is printed; the rest waits for its line feed, or for the end of the turn.
        while (false !== ($end = strpos($session['buffer'], "\n"))) {
            $this->line($session['label'], OutputFormatter::escape(substr($session['buffer'], 0, $end)));
            $session['buffer'] = substr($session['buffer'], $end + 1);
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->stderr->writeln('The agent asked for a permission: this showcase allows no tools, the turn is cancelled.');

        return new RequestPermissionResponse(new Cancelled());
    }

    /** Ends a session's turn: what is left of its answer, then the stop reason or the error, in the label's colour. */
    public function end(string $sessionId, string $last): void
    {
        $session = $this->sessions[$sessionId];
        if ('' !== $session['buffer']) {
            $this->line($session['label'], OutputFormatter::escape($session['buffer']));
        }
        $this->line($session['label'], $last);
    }

    private function line(string $label, string $text): void
    {
        $this->output->writeln('<fg='.('A' === $label ? 'cyan' : 'magenta').">[{$label}]</> {$text}");
    }
}

(new SingleCommandApplication())
    ->setName('parallel')
    ->setDescription('Send two prompts at once, in two sessions of one agent, and print both answers as they stream.')
    ->addArgument('first', InputArgument::REQUIRED, 'The prompt of session A')
    ->addArgument('second', InputArgument::REQUIRED, 'The prompt of session B')
    ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'The command of another ACP agent to run, as a shell would run it')
    ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the base URL of the API', 'https://api.openai.com')
    ->addOption('completions-path', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the path of the chat completions endpoint', '/v1/chat/completions')
    ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Passed to acp.php: the model to answer with', 'gpt-4o-mini')
    ->setCode(static function (InputInterface $input, OutputInterface $output): int {
        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $logger = new ConsoleLogger($stderr, [LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL]);
        $command = $input->getOption('agent')
            ?? [PHP_BINARY, __DIR__.'/acp.php', '--base-url', $input->getOption('base-url'), '--completions-path', $input->getOption('completions-path'), '--model', $input->getOption('model')];

        $transport = ProcessTransport::start($command, logger: $logger);
        $client = new LineClient($output, $stderr);
        $connection = new ClientConnection(static fn (): LineClient => $client, $transport, $logger);
        try {
            async($connection->run(...))->ignore();
            $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

            // Two sessions first; then both prompts are sent before either answer is awaited, so the agent runs the
            // two turns side by side.
            $prompts = [];
            foreach (['A' => $input->getArgument('first'), 'B' => $input->getArgument('second')] as $label => $prompt) {
                $sessionId = $connection->newSession(new NewSessionRequest(getcwd() ?: sys_get_temp_dir(), []))->await()->sessionId;
                $client->sessions[$sessionId] = ['label' => $label, 'buffer' => ''];
                $prompts[$sessionId] = $prompt;
            }
            $turns = [];
            foreach ($prompts as $sessionId => $prompt) {
                $sessionId = (string) $sessionId;
                $turns[] = $connection->prompt(new PromptRequest($sessionId, [new Text($prompt)]))
                    ->map(static fn ($response) => $client->end($sessionId, '<comment>['.($response->stopReason instanceof StopReason ? $response->stopReason->value : $response->stopReason).']</comment>'))
                    // This session's error is printed, and the other one goes on.
                    ->catch(static fn (JsonRpcException $e) => $client->end($sessionId, '<error>The agent failed: '.OutputFormatter::escape($e->getMessage()).'</error>'));
            }
            await($turns);
        } finally {
            $transport->close();
            $transport->exitCode()->await();
        }

        return 0;
    })
    ->run();
