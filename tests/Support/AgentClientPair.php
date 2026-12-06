<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\Pipe;
use Amp\Future;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Transport\StreamTransport;

use function Amp\async;

/**
 * An agent and a client joined by in-memory pipes: what one sends, the other receives.
 *
 * Everything runs in the event loop: call these methods from a closure given to Loop::run().
 */
final class AgentClientPair
{
    public readonly AgentConnection $agentConnection;

    public readonly ClientConnection $clientConnection;

    /**
     * @param callable(AgentConnection): Agent   $agent
     * @param callable(ClientConnection): Client $client
     */
    private function __construct(callable $agent, callable $client)
    {
        $toAgent = new Pipe(1 << 20);
        $toClient = new Pipe(1 << 20);

        $this->agentConnection = new AgentConnection($agent, new StreamTransport($toAgent->getSource(), $toClient->getSink()));
        $this->clientConnection = new ClientConnection($client, new StreamTransport($toClient->getSource(), $toAgent->getSink()));
    }

    /**
     * @template TAgent of Agent
     * @template TClient of Client
     *
     * @param callable(AgentConnection): TAgent   $agent
     * @param callable(ClientConnection): TClient $client
     *
     * @return array{self, TAgent, TClient}
     */
    public static function create(callable $agent, callable $client): array
    {
        /** @var \ArrayObject<string, TAgent> $agents */
        $agents = new \ArrayObject();
        /** @var \ArrayObject<string, TClient> $clients */
        $clients = new \ArrayObject();
        $pair = new self(
            static fn (AgentConnection $connection): Agent => $agents['agent'] = $agent($connection),
            static fn (ClientConnection $connection): Client => $clients['client'] = $client($connection),
        );
        /** @var TAgent|null $agentInstance */
        $agentInstance = $agents['agent'] ?? null;
        /** @var TClient|null $clientInstance */
        $clientInstance = $clients['client'] ?? null;

        if (!$agentInstance instanceof Agent || !$clientInstance instanceof Client) {
            throw new \LogicException('The agent or the client was not created.');
        }

        return [$pair, $agentInstance, $clientInstance];
    }

    /**
     * Reads for both sides.
     *
     * @return array{Future<mixed>, Future<mixed>} complete once each side has closed
     */
    public function start(): array
    {
        return [
            async($this->agentConnection->run(...)),
            async($this->clientConnection->run(...)),
        ];
    }

    /**
     * Closes both sides.
     */
    public function close(): void
    {
        $this->agentConnection->close();
        $this->clientConnection->close();
    }
}
