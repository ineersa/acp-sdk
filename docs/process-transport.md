# Process transport

`Ineersa\AcpSdk\Transport\ProcessTransport` runs an agent as a subprocess and carries the protocol over its standard
input and output. The programs of the [getting started](getting-started.md) page and of the
[client](client.md#the-program-that-runs-the-tour) page use it; this page says what it does besides carrying.

## Starting

- `ProcessTransport::start()` takes the command, either as an array whose arguments are each escaped for the shell
  or as a string run as it is, with the shell of POSIX systems parsing it
  (`ProcessTransportTest::testTheCommandMayBeGivenAsAString`), then a working directory, an environment added to
  the one the command inherits (`ProcessTransportTest::testTheCommandRunsInTheDirectoryGivenWithTheEnvironmentAdded`,
  `ProcessTransportTest::testWithoutAnEnvironmentTheCommandInheritsTheOneOfThisProcess`), a
  `Psr\Log\LoggerInterface`, the exit grace period in seconds, 5 by default
  (`ProcessTransportTest::testANegativeGracePeriodIsRejectedBeforeAnythingIsStarted`), and the longest line read from
  the process (see [A line on the wire](#a-line-on-the-wire)). It needs `ext-posix` on POSIX.
- A command that cannot run is not an error of `start()`: nothing is read from it, it ends with the exit code
  127, and the line the shell wrote about it is logged
  (`ProcessTransportTest::testACommandThatCannotRunReportsItOnItsStderrAndEndsWithAFailure`).

## Standard error

What the process writes to its stderr is never dropped: each line goes to the logger at `info`, in the order it was
written however long the logger takes (it may suspend inside `log()`)
(`ProcessTransportStderrTest::testWhatTheProcessWritesToItsStderrIsForwardedLineByLine`,
`ProcessTransportStderrTest::testALoggerThatTakesItsTimeIsGivenTheLinesInOrderAndTheExitCodeWaitsForIt`), or to the
error log of PHP when there is none (`ProcessTransportStderrTest::testWithoutALoggerTheStderrGoesToTheErrorLogOfPhp`);
a logger that fails does not keep the stderr from being read
(`ProcessTransportTest::testALoggerThatFailsDoesNotKeepTheTransportFromWorking`). A process that ends with an exit
code other than 0 is reported at `warning`.

A process may write more to its stderr than a pipe holds while it is talked to, and a line it never ends is
forwarded in pieces (`ProcessTransportStderrTest::testAProcessMayWriteMoreToItsStderrThanAPipeHoldsWhileItIsTalkedTo`,
`ProcessTransportStderrTest::testALineOfStderrTheProcessNeverEndsIsForwardedInPieces`).

## Closing

- `close()` ends the input of the process, which is how an agent is asked to exit, and kills the process once the
  grace period has passed without it exiting
  (`ProcessTransportExitTest::testAProcessThatOutlivesItsInputIsKilledOnceItsGracePeriodHasPassed`).
- A transport that is dropped without being closed is closed the same way
  (`ProcessTransportExitTest::testATransportDroppedWhileItsProcessRunsEndsTheInputOfTheProcess`), also while its
  logger is still being handed a line, which is still forwarded
  (`ProcessTransportExitTest::testATransportDroppedWhileItsLoggerStillHoldsALineEndsItsProcessAndKeepsForwardingItsStderr`);
  a copy cannot be made of it (`ProcessTransportTest::testTheTransportCannotBeCopied`).
- A closed transport reads nothing more and refuses to write
  (`ProcessTransportTest::testAClosedTransportReadsNothingMoreAndRefusesToWrite`).

## The exit code

`exitCode()` returns an `Amp\Future` that resolves with the exit code, whether the process ended by itself or was
killed, once everything the process wrote to its stderr was handed to the logger.

Once the process has exited, what it left in its output is still delivered, then the reads end and the stderr is
closed without waiting for the ends of the pipes: a process the agent started may have inherited them and keep them
open for good (`ProcessTransportExitTest::testOnceTheProcessHasExitedItsOutputEndsThoughAProcessItStartedKeepsThePipesOpen`).
At most a mebibyte of its output and of its stderr is read past the exit, so what such a process writes from then on
is neither read nor forwarded
(`ProcessTransportStderrTest::testOnceTheProcessHasExitedNoMoreThanABoundedAmountOfStderrIsReadThoughAProcessItStartedKeepsWritingToIt`).
A request still pending when the process exits fails
(`ProcessTransportExitTest::testARequestPendingWhenTheProcessExitsFailsThoughAProcessItStartedKeepsItsOutputOpen`).

## A line on the wire

A message is one line, UTF-8, ended by a newline, and holds no newline of its own
(`StreamTransportTest::testSendRejectsAMessageWithNewlines`). `StreamTransport` reads a line
however the reads split it (`StreamTransportTest::testReadsMessagesSplitAcrossChunksAndSeveralPerChunk`,
`StreamTransportFramingTest::testAReadEndingAnywhereSplitsTheLinesTheSame`).

A line is limited to 16 MiB by default, `StreamTransport::DEFAULT_MAX_LINE_LENGTH`
(`StreamTransportFramingTest::testOneByteMoreThanSixteenMebibytesEndsTheReadsWithAStreamException`): a client sends
an image inline, in base64, so one image of 5 MB, about 6.7 MiB once encoded, fits with room. A longer line ends the
reads with an `Amp\ByteStream\StreamException` that names its length and the limit, such as `A line of 16777217
bytes exceeds the maximum line length of 16777216 bytes.`, which `run()` of the connection throws. The line is not
skipped and answered: the id of the request is inside the line that was refused, and an answer without it would
leave the request of the peer pending for ever. An agent reports that failure on its standard error (see
[Stdout belongs to the protocol](agent.md#stdout-belongs-to-the-protocol)).

The limit is raised, or lowered, where the transport is made: `StreamTransport::stdio($maxLineLength)` on the agent's
side (`StdioTransportTest::testStdioReadsALineUpToTheLimitItIsGivenAndEndsOnALongerOne`), the argument `maxLineLength`
of `ProcessTransport::start()` on the client's
(`ProcessTransportTest::testALineLongerThanTheLimitGivenEndsTheReadsWithAStreamException`), and the third argument of
the constructor of `StreamTransport`. It is a number of bytes, and one that is not positive is refused
(`ProcessTransportTest::testALimitThatIsNotPositiveIsRejectedBeforeAnythingIsStarted`).

## The standard streams of an agent

On the agent's side, `StreamTransport::stdio()` reads the standard input and writes the standard output of the
process, which stay open for as long as the process runs: closing the transport releases a write the output does not
take, and lets the process end, without closing the descriptors
(`StdioTransportTest::testClosingTheTransportReleasesAWriteTheOutputDoesNotTakeAndLetsTheProcessEnd`). An agent
whose client goes away while a prompt runs keeps its descriptors and ends cleanly
(`StdioTransportTest::testAnAgentWhoseClientGoesAwayWhileAPromptRunsKeepsItsStandardDescriptorsAndEndsCleanly`),
and serves a request piped to the process (`StdioTransportTest::testStdioServesARequestPipedToTheProcess`). It sets
`display_errors` to `stderr` when PHP would print its reports to the standard output, which carries the protocol
alone: what that covers and what it does not is under
[Stdout belongs to the protocol](agent.md#stdout-belongs-to-the-protocol).
