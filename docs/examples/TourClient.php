<?php

use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Decline;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Amp\Cancellation;

/**
 * A client that decides on its own, so that no one has to be at the keyboard: it prints what the agent says, cancels
 * a turn once the agent says it is working, allows one tool call and refuses the others, and fills in a form, which
 * it says it can do at initialize.
 */
final class TourClient extends Client
{
    /**
     * What this client can do, said to the agent at initialize. The protocol forbids an agent from asking for a mode
     * the client did not say it could show: this client shows forms, so it says so.
     */
    public static function capabilities(): ClientCapabilities
    {
        return new ClientCapabilities(elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()));
    }

    public function __construct(private readonly ClientConnection $connection)
    {
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;

        if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            echo '  agent: ', $update->content->text, PHP_EOL;

            // A turn is cancelled from the client's side with session/cancel, as a client sends it when the user
            // presses Escape. It is called from a fiber, since the call waits for its line to be written.
            if (str_starts_with($update->content->text, 'Working')) {
                $this->connection->cancel(new CancelNotification($notification->sessionId));
            }
        } elseif ($update instanceof ToolCallUpdate) {
            // A property that may be omitted, or be a null the agent wrote, is read by asking for what it holds.
            $title = $update->title;
            $status = $update->status;
            echo '  tool call ', $update->toolCallId, ': ', \is_string($title) ? $title : '(untitled)', ', ', $status instanceof ToolCallStatus ? $status->value : 'of a status unknown here', PHP_EOL;
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        // The options are the agent's, and the user picks one. A client that waits for the user waits on the
        // cancellation too: it is requested once the turn is cancelled, and the request is answered as cancelled.
        foreach ($request->options as $option) {
            echo '  permission option: ', $option->name, PHP_EOL;
        }

        // This client decides alone: the tool call titled "ls" is allowed by picking its "allow" option.
        $toolCall = $request->toolCall;

        return 'ls' === $toolCall->title
            ? new RequestPermissionResponse(new Selected('allow'))
            : new RequestPermissionResponse(new Cancelled());
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        // Each variant carries the message, but the type given here is the union's: ask for the variant first.
        if (!$request instanceof Form) {
            return new Decline();
        }

        echo '  the agent asks: ', $request->message, PHP_EOL;

        // A real client shows the form and waits for the user, on the cancellation too. This one answers at once.
        return new Accept(content: ['name' => 'Ada']);
    }
}
