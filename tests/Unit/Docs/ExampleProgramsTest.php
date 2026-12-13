<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Docs;

use Amp\ByteStream\StreamException;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Tests\Support\Samples;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;

/**
 * The programs of the examples are shown on pages, for a reader to copy from there into the root of a project that
 * requires this package. These tests do just that, in a directory of their own with an autoloader that is this
 * repository's: what a page shows is what is run, and what a program prints is held to the output shown under it.
 */
final class ExampleProgramsTest extends TestCase
{
    public function testTheMinimalAgentAndTheMinimalClientRunAsPasted(): void
    {
        $this->printWhatTheDocsSay('minimal-client.php');
    }

    public function testTheTourRunsItsCourse(): void
    {
        $this->printWhatTheDocsSay('tour-client.php');
    }

    public function testAConnectionOverTheStandardStreamsAnswersWithWhatItsHandlerReturns(): void
    {
        $project = self::pasted();

        try {
            [$answer, $exitCode, $stderr] = Loop::run(static function () use ($project): array {
                $logger = new RecordingLogger();
                $transport = ProcessTransport::start([\PHP_BINARY, 'over-stdio.php'], $project, [], $logger);

                try {
                    // A request, as a line; the answer is a line.
                    $transport->send('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
                    $answer = $transport->receive();

                    // Ending the input is how a peer says goodbye: run() returns, and the program with it.
                    $transport->close();

                    return [$answer, $transport->exitCode()->await(), $logger->records];
                } finally {
                    $transport->close();
                }
            });
        } finally {
            self::remove($project);
        }

        // The whole line, as the page quotes it: an empty object nested in the result goes out as an object.
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"agentCapabilities":{}}}', $answer);
        $this->assertSame(0, $exitCode);
        $this->assertSame([], $stderr);
    }

    public function testTheMinimalAgentReportsALineLongerThanItTakesOnItsStderrAndExitsWithAFailure(): void
    {
        $project = self::pasted();

        try {
            [$output, $exitCode, $stderr] = Loop::run(static function () use ($project): array {
                $logger = new RecordingLogger();
                $transport = ProcessTransport::start([\PHP_BINARY, 'minimal-agent.php'], $project, [], $logger);

                try {
                    try {
                        $transport->send(str_repeat('a', StreamTransport::DEFAULT_MAX_LINE_LENGTH + 1));
                    } catch (StreamException) {
                        // The agent may stop reading, and exit, before the whole line was written to it.
                    }

                    $output = [];
                    while (null !== ($line = $transport->receive())) {
                        $output[] = $line;
                    }

                    return [$output, $transport->exitCode()->await(), $logger->records];
                } finally {
                    $transport->close();
                }
            });
        } finally {
            self::remove($project);
        }

        $this->assertSame([], $output, 'Nothing of the failure reached the output.');
        $this->assertSame(1, $exitCode);
        $this->assertSame('The connection ended: A line of 16777217 bytes exceeds the maximum line length of 16777216 bytes.', $stderr[0]['context']['line'] ?? null);
    }

    /**
     * Pastes the programs into a project, runs one as a reader does, and holds what it printed to the output shown
     * for it.
     */
    private function printWhatTheDocsSay(string $program): void
    {
        $transcript = Samples::outputOf('docs/examples/'.$program);
        $project = self::pasted();

        try {
            [$lines, $exitCode, $stderr] = self::runProgram($project, $program);
        } finally {
            self::remove($project);
        }

        $this->assertSame($transcript, $lines, "{$program} does not print what the docs say.");
        $this->assertSame(0, $exitCode, "{$program} did not exit with 0.");
        $this->assertSame([], $stderr, "{$program} wrote to its stderr.");
    }

    /**
     * A project with the programs of the examples in its root, as their pages show them, and an autoloader that is
     * this repository's: what a reader has who copies them from the documentation into a project that requires
     * ineersa/acp-sdk.
     */
    private static function pasted(): string
    {
        $project = sys_get_temp_dir().'/acp-sdk-examples-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($project.'/vendor', 0700, true);

        foreach (Samples::PROGRAMS as $program) {
            // What the page shows, and not the file: ExamplesTest holds the two together, and this runs what was shown.
            file_put_contents($project.'/'.basename($program), Samples::shown($program));
        }

        file_put_contents($project.'/vendor/autoload.php', "<?php\n\nrequire '".Samples::ROOT."/vendor/autoload.php';\n");

        return $project;
    }

    /**
     * Runs a program of the project as a reader does, and returns what it printed, line by line.
     *
     * @return array{list<string>, int, list<array<string, mixed>>} the lines of its output, its exit code, and what it wrote to its stderr
     */
    private static function runProgram(string $project, string $program): array
    {
        return Loop::run(static function () use ($project, $program): array {
            $logger = new RecordingLogger();
            $transport = ProcessTransport::start([\PHP_BINARY, $program], $project, [], $logger);

            try {
                $lines = [];
                while (null !== ($line = $transport->receive())) {
                    $lines[] = $line;
                }
                $exitCode = $transport->exitCode()->await();

                return [$lines, $exitCode, $logger->records];
            } finally {
                $transport->close();
            }
        });
    }

    private static function remove(string $project): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($project, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($project);
    }
}
