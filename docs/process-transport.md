# Process transport

`Ineersa\AcpSdk\Transport\ProcessTransport` runs an agent as a subprocess and carries the protocol over its standard
input and output. The programs of the [getting started](../README.md#getting-started) page and of the
[client](client.md#the-program-that-runs-the-tour) page use it; this page says what it does besides carrying.

## Starting

- `ProcessTransport::start()` takes the command, either as an array whose arguments are each escaped for the shell
  or as a string run as it is, with the shell of POSIX systems parsing it
  (`ProcessTransportTest::testTheCommandMayBeGivenAsAString`), then a working directory, an environment added to
  the one the command inherits (`ProcessTransportTest::testTheCommandRunsInTheDirectoryGivenWithTheEnvironmentAdded`,
  `ProcessTransportTest::testWithoutAnEnvironmentTheCommandInheritsTheOneOfThisProcess`), a
  `Psr\Log\LoggerInterface` and the exit grace period in seconds, 5 by default
  (`ProcessTransportTest::testANegativeGracePeriodIsRejectedBeforeAnythingIsStarted`). It needs `ext-posix` on POSIX.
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
`StreamTransportFramingTest::testAReadEndingAnywhereSplitsTheLinesTheSame`), and limits a line to 4 MiB by default
(`StreamTransportFramingTest::testOneByteMoreThanFourMebibytesEndsTheReadsWithAStreamException`).

## The standard streams of an agent

On the agent's side, `StreamTransport::stdio()` reads the standard input and writes the standard output of the
process, which stay open for as long as the process runs: closing the transport releases a write the output does not
take, and lets the process end, without closing the descriptors
(`StdioTransportTest::testClosingTheTransportReleasesAWriteTheOutputDoesNotTakeAndLetsTheProcessEnd`). An agent
whose client goes away while a prompt runs keeps its descriptors and ends cleanly
(`StdioTransportTest::testAnAgentWhoseClientGoesAwayWhileAPromptRunsKeepsItsStandardDescriptorsAndEndsCleanly`),
and serves a request piped to the process (`StdioTransportTest::testStdioServesARequestPipedToTheProcess`).
