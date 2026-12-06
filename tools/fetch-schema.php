<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools;

const UPSTREAM_REPOSITORY = 'https://github.com/agentclientprotocol/agent-client-protocol';
const UPSTREAM_LICENSE = 'Apache-2.0';
const VENDORED_DIR = __DIR__.'/../resources/schema/v1';

// Vendored file name => path in the upstream repository.
const UPSTREAM_FILES = ['schema.json' => 'schema/v1/schema.json', 'meta.json' => 'schema/v1/meta.json', 'LICENSE' => 'LICENSE'];

/**
 * Vendors the stable v1 schema of an upstream release into resources/schema/v1.
 *
 * Usage: php tools/fetch-schema.php <tag>
 *
 * Downloads the schema, its meta file and the license at the given release tag, records the
 * tag, commit and SHA-256 checksums in source.json, and asks for the code to be regenerated.
 *
 * @internal
 *
 * @param list<string> $argv
 */
function fetchSchema(array $argv): int
{
    $tag = $argv[1] ?? null;
    if (!\is_string($tag) || 1 !== preg_match('/^schema-v\d+\.\d+\.\d+$/', $tag)) {
        fwrite(\STDERR, "Usage: php tools/fetch-schema.php <tag>\n  <tag> is a schema release tag such as schema-v1.35.0.\n");

        return 1;
    }

    try {
        $commit = fetchCommit($tag);
        $downloads = [];
        foreach (UPSTREAM_FILES as $name => $path) {
            $downloads[$name] = fetch("https://raw.githubusercontent.com/agentclientprotocol/agent-client-protocol/{$tag}/{$path}");
        }
        $document = json_decode($downloads['schema.json'], true);
        if (!\is_array($document) || !isset($document['$defs']) || !str_contains($downloads['LICENSE'], 'Apache License')) {
            throw new \RuntimeException("{$tag} does not look like a stable v1 schema release under the Apache License.");
        }
    } catch (\RuntimeException $e) {
        fwrite(\STDERR, 'Error: '.$e->getMessage()."\n");

        return 1;
    }

    $files = [];
    foreach ($downloads as $name => $content) {
        file_put_contents(VENDORED_DIR.'/'.$name, $content);
        $files[$name] = ['source' => UPSTREAM_FILES[$name], 'sha256' => hash('sha256', $content)];
    }
    file_put_contents(VENDORED_DIR.'/source.json', renderSource($tag, $commit, $files));

    echo "Vendored {$tag} ({$commit}). Now run `php tools/generate-schema.php` and commit both.\n";

    return 0;
}

/**
 * Resolves a release tag to the commit it points to through the GitHub API.
 */
function fetchCommit(string $tag): string
{
    $response = json_decode(fetch('https://api.github.com/repos/agentclientprotocol/agent-client-protocol/commits/'.urlencode($tag)), true);
    if (!\is_array($response) || !\is_string($response['sha'] ?? null) || 40 !== \strlen($response['sha'])) {
        throw new \RuntimeException("could not resolve commit of tag {$tag}.");
    }

    return $response['sha'];
}

/**
 * @param array<string, array{source: string, sha256: string}> $files
 */
function renderSource(string $tag, string $commit, array $files): string
{
    $json = (string) json_encode([
        'repository' => UPSTREAM_REPOSITORY,
        'tag' => $tag,
        'commit' => $commit,
        'license' => UPSTREAM_LICENSE,
        'files' => $files,
    ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);

    // two-space indentation
    return (string) preg_replace_callback('/^(?: {4})+/m', static fn (array $match): string => str_repeat(' ', intdiv(\strlen($match[0]), 2)), $json)."\n";
}

function fetch(string $url): string
{
    $context = stream_context_create(['http' => [
        'header' => "User-Agent: ineersa/acp-sdk (schema vendoring)\r\n",
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = $http_response_header[0] ?? 'no response';
    if (!\is_string($body) || 1 !== preg_match('#^HTTP/\S+ 200#', (string) $status)) {
        throw new \RuntimeException("could not download {$url} ({$status}).");
    }

    return $body;
}

if (\PHP_SAPI === 'cli' && isset($argv[0]) && __FILE__ === realpath($argv[0])) {
    exit(fetchSchema($argv));
}
