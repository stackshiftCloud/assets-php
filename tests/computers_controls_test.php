<?php

declare(strict_types=1);

require __DIR__ . '/../src/ComputersError.php';
require __DIR__ . '/../src/ComputersClient.php';

use StackShift\ComputersClient;
use StackShift\ComputersError;

function control(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Computers controls contract failed: ' . $message);
    }
}

function refused(callable $run): ?ComputersError
{
    try {
        $run();
    } catch (ComputersError $error) {
        return $error;
    }
    return null;
}

const C = '11111111-1111-4111-8111-111111111111';

$calls = [];
$polls = 0;
$jsonReply = static fn (int $status, mixed $body): array => ['status' => $status, 'body' => $body === null ? '' : json_encode($body)];
$failure = static fn (int $status, string $code, string $message): array => $jsonReply($status, ['error' => ['code' => $code, 'message' => $message, 'retryable' => false]]);

$transport = function (string $method, string $url, array $rawHeaders, ?string $payload) use (&$calls, &$polls, $jsonReply, $failure): array {
    $headers = [];
    foreach ($rawHeaders as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $headers[strtolower($name)] = $value;
    }
    $parts = parse_url($url);
    $path = preg_replace('#^/api/v1#', '', $parts['path']);
    parse_str($parts['query'] ?? '', $query);
    $body = ($headers['content-type'] ?? '') === 'application/json' && $payload !== null ? json_decode($payload, true) : null;
    $calls[] = compact('method', 'path', 'query', 'headers', 'body', 'payload');
    if ($path === '/auth/agent') {
        return $jsonReply(201, ['claim_token' => 'ct', 'user_code' => 'KFXR-7Q2M', 'verification_uri' => 'u', 'verification_uri_complete' => 'uc', 'expires_in' => 86400, 'interval' => 1, 'scopes' => ['computers:use']]);
    }
    if ($path === '/auth/agent/token') {
        $polls++;
        return match (true) {
            $body['claim_token'] === 'denied' => $failure(400, 'access_denied', 'denied'),
            $body['claim_token'] === 'never' => $failure(400, 'authorization_pending', 'pending'),
            $polls === 1, $polls === 3 => $failure(400, 'authorization_pending', 'pending'),
            $polls === 2 => $failure(400, 'slow_down', 'slow'),
            default => $jsonReply(200, ['success' => true, 'data' => ['key' => 'csk_new', 'key_id' => 'k', 'prefix' => 'csk_', 'name' => 'agent', 'project_id' => 'p', 'scopes' => ['computers:use']]]),
        };
    }
    if (!str_starts_with($headers['authorization'] ?? '', 'Bearer ')) {
        return $failure(401, 'unauthorized', 'missing bearer token');
    }
    return match (true) {
        str_ends_with($path, '/agent/providers') => $jsonReply(200, ['providers' => [['provider' => 'gemini', 'name' => 'Gemini CLI', 'installed' => true, 'signed_in' => false, 'login_command' => ['gemini'], 'model_keys' => ['gemini']]]]),
        str_ends_with($path, '/agent/models') => $jsonReply(200, ['models' => [['id' => 'gpt-5', 'name' => 'gpt-5']], 'source' => 'provider']),
        str_ends_with($path, '/agent/turns') => $jsonReply(200, ['turns' => [['id' => 't1', 'status' => 'running']]]),
        str_ends_with($path, '/agent/fanouts') => $jsonReply(200, ['fanouts' => [['id' => 'f1', 'forks' => []]]]),
        str_ends_with($path, '/agent/conversations') => $jsonReply(200, ['conversations' => [['id' => 'conv1', 'provider' => 'claude', 'status' => 'idle']]]),
        str_ends_with($path, '/stdin'), str_ends_with($path, '/task'), $method === 'DELETE' => $jsonReply(204, null),
        default => $jsonReply(200, ['ok' => true]),
    };
};

$streamCalls = [];
$streamer = function (string $method, string $url, array $rawHeaders, callable $onChunk, ?string $payload = null) use (&$streamCalls): int {
    $headers = [];
    foreach ($rawHeaders as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $headers[strtolower($name)] = $value;
    }
    $parts = parse_url($url);
    $path = preg_replace('#^/api/v1#', '', $parts['path']);
    parse_str($parts['query'] ?? '', $query);
    $streamCalls[] = compact('method', 'path', 'query', 'headers', 'payload');
    if (str_ends_with($path, '/exec')) {
        if (str_contains((string) $payload, 'broken')) {
            $onChunk(json_encode(['error' => ['code' => 'computer_invalid_state', 'message' => 'computer is paused', 'retryable' => false]]));
            return 409;
        }
        foreach (["event: start\ndata: {\"id\":\"cmd1\"}\n\n", ": ping\n\n", "event: stdout\r\ndata: {\"data\":\"hi\\n\"}\r\n\r\n", "event: exit\ndata: {\"process_id\":\"cmd1\",\"exit_code\":0,\"timed_out\":false,\"duration_ms\":4}\n\n"] as $chunk) {
            if ($onChunk($chunk) === false) {
                break;
            }
        }
        return 200;
    }
    if (str_contains($path, '/jobs/')) {
        $onChunk("id: 5\nevent: stdout\ndata: {\"da");
        $onChunk("ta\":\"a\"}\n\nid: 9\nevent: exit\ndata: {\"id\":\"job1\",\"state\":\"exited\"}\n\n");
        return 200;
    }
    if (str_contains($path, '/agent/conversations/')) {
        $onChunk("id: 1\nevent: output\ndata: {\"seq\":1,\"kind\":\"output\",\"text\":\"working\"}\n\nevent: end\ndata: {}\n\nid: 2\nevent: output\ndata: {\"seq\":2,\"kind\":\"output\",\"text\":\"never\"}\n\n");
        return 200;
    }
    return 404;
};

$client = new ComputersClient('csk_controls', 'https://api.stackshift.cloud/api/v1', $transport, $streamer);
$last = static function () use (&$calls) { return $calls[array_key_last($calls)]; };
$lastStream = static function () use (&$streamCalls) { return $streamCalls[array_key_last($streamCalls)]; };

$client->sendStdin(C, 'cmd1', "yes\n", true);
control([$last()['method'], $last()['path'], $last()['query']['close'], $last()['headers']['content-type'], $last()['payload']] === ['POST', '/computers/' . C . '/commands/cmd1/stdin', 'true', 'application/octet-stream', "yes\n"], 'send stdin');
$client->sendStdin(C, 'cmd1', "\x01\x02");
control(!isset($last()['query']['close']) && $last()['payload'] === "\x01\x02", 'send stdin binary without close');

$seen = [];
$client->execStream(C, ['shell' => 'echo hi', 'stdin_open' => true, 'stdin' => 'seed'], function (array $event) use (&$seen) { $seen[] = $event; return true; });
control(array_column($seen, 'event') === ['start', 'stdout', 'exit'], 'exec stream events');
control($seen[1]['data'] === ['data' => "hi\n"] && $seen[2]['data']['exit_code'] === 0, 'exec stream data');
control($lastStream()['method'] === 'POST' && $lastStream()['headers']['accept'] === 'text/event-stream' && json_decode($lastStream()['payload'], true) === ['shell' => 'echo hi', 'stdin_open' => true, 'stdin' => 'seed'], 'exec stream request');
$firstOnly = [];
$client->execStream(C, ['shell' => 'echo hi'], function (array $event) use (&$firstOnly) { $firstOnly[] = $event['event']; return false; });
control($firstOnly === ['start'], 'exec stream stops when the handler returns false');
$streamFailure = refused(fn () => $client->execStream(C, ['shell' => 'broken'], static fn () => true));
control($streamFailure !== null && $streamFailure->status === 409 && $streamFailure->errorCode === 'computer_invalid_state', 'exec stream failure');

$client->history(C, ['limit' => 5, 'cursor' => 'c1']);
control([$last()['path'], $last()['query']['limit'], $last()['query']['cursor']] === ['/computers/' . C . '/history', '5', 'c1'], 'history');
$client->command(C);
control($last()['path'] === '/computers/' . C . '/history/last', 'command defaults to last');
$client->command(C, 'cmd1');
control($last()['path'] === '/computers/' . C . '/history/cmd1', 'command by id');
$client->jobs(C);
control($last()['path'] === '/computers/' . C . '/jobs', 'jobs');
$client->jobLogs(C, 'job1', 12);
control([$last()['path'], $last()['query']['offset']] === ['/computers/' . C . '/jobs/job1/logs', '12'], 'job logs offset');

$logs = [];
$client->followJobLogs(C, 'job1', function (array $event) use (&$logs) { $logs[] = $event; return true; }, 4);
control(array_column($logs, 'event') === ['stdout', 'exit'] && array_column($logs, 'id') === ['5', '9'], 'follow job logs events');
control($logs[0]['data'] === ['data' => 'a'] && $logs[1]['data']['state'] === 'exited', 'follow job logs data across chunks');
control($lastStream()['query'] === ['offset' => '4', 'follow' => '1'] && $lastStream()['headers']['last-event-id'] === '4' && $lastStream()['headers']['accept'] === 'text/event-stream', 'follow job logs request');

$client->waitJob(C, 'job1', 30);
control([$last()['method'], $last()['path'], $last()['query']['timeout_seconds']] === ['POST', '/computers/' . C . '/jobs/job1/wait', '30'], 'wait job');
$client->killJob(C, 'job1');
control($last()['payload'] === '{}' && $last()['headers']['content-type'] === 'application/json', 'kill job sends an empty object');
$client->killJob(C, 'job1', 'KILL');
control($last()['body'] === ['signal' => 'KILL'], 'kill job signal');

$client->activityLeases(C);
control($last()['path'] === '/computers/' . C . '/activity-leases', 'activity leases');
$client->putActivityLease(C, 'lint run', 60);
control([$last()['method'], $last()['path'], $last()['body']] === ['PUT', '/computers/' . C . '/activity-leases/lint%20run', ['ttl_seconds' => 60]], 'put activity lease');
$client->releaseActivityLease(C, 'lint run');
control([$last()['method'], $last()['path']] === ['DELETE', '/computers/' . C . '/activity-leases/lint%20run'], 'release activity lease');
$client->limits(C);
control($last()['path'] === '/computers/' . C . '/limits', 'limits');
$client->metrics(C, '2026-11-10T00:00:00Z');
control($last()['query']['since'] === '2026-11-10T00:00:00Z', 'metrics since');
$client->metrics(C);
control(!isset($last()['query']['since']), 'metrics without since');

$client->createSshToken(C);
control($last()['payload'] === '{}', 'ssh token sends an empty object');
$client->createSshToken(C, 600);
control($last()['body'] === ['ttl_seconds' => 600], 'ssh token ttl');
$client->revokeSshTokens(C);
control([$last()['method'], $last()['path']] === ['DELETE', '/computers/' . C . '/ssh-tokens'], 'revoke ssh tokens');
$client->sshCertificate(C, 'ssh-ed25519 AAAA');
control([$last()['path'], $last()['body']] === ['/computers/ssh/certificates', ['computer_id' => C, 'public_key' => 'ssh-ed25519 AAAA']], 'ssh certificate');

$client->ensureProject();
control([$last()['method'], $last()['path']] === ['POST', '/computers/project'], 'ensure project');

$client->promptAgent(C, ['prompt' => 'fix the tests', 'provider' => 'claude']);
control([$last()['path'], $last()['body']] === ['/computers/' . C . '/agent/prompt', ['prompt' => 'fix the tests', 'provider' => 'claude']], 'prompt agent');
$conversations = $client->agentConversations(C);
control(count($conversations) === 1 && $conversations[0]['id'] === 'conv1', 'agent conversations unwrap');
$client->agentEvents(C, 'conv1', ['after_seq' => 3, 'limit' => 10, 'ignored' => 'x']);
control($last()['query'] === ['after_seq' => '3', 'limit' => '10'], 'agent events query');
$events = [];
$client->followAgentEvents(C, 'conv1', function (array $event) use (&$events) { $events[] = $event['seq']; return true; }, 0);
control($events === [1], 'follow agent events stops on end');
control($lastStream()['query'] === ['after_seq' => '0', 'follow' => '1'] && $lastStream()['headers']['last-event-id'] === '0', 'follow agent events request');
control(in_array('qwen', ComputersClient::AGENT_PROVIDERS, true) && count(ComputersClient::AGENT_PROVIDERS) === 8, 'agent provider list');
$client->promptAgent(C, ['prompts' => ['a', 'b'], 'provider' => 'codex', 'attachments' => ['/workspace/.stackshift/attachments/a/b.png']]);
control($last()['body'] === ['prompts' => ['a', 'b'], 'provider' => 'codex', 'attachments' => ['/workspace/.stackshift/attachments/a/b.png']], 'prompt agent fan-out body');
$providers = $client->agentProviders(C, true);
control($providers[0]['provider'] === 'gemini' && $last()['path'] === '/computers/' . C . '/agent/providers' && $last()['query'] === ['refresh' => '1'], 'agent providers');
$models = $client->agentModels(C, 'codex', 'b1');
control($models['source'] === 'provider' && [$last()['method'], $last()['path'], $last()['query']] === ['GET', '/computers/' . C . '/agent/models', ['provider' => 'codex', 'secret_binding_id' => 'b1']], 'agent models');
$client->agentResult(C, 'conv1', true);
control([$last()['method'], $last()['path'], $last()['query']] === ['GET', '/computers/' . C . '/agent/conversations/conv1/result', ['wait' => '1']], 'agent result');
control($client->agentTurns(C, 20)[0]['id'] === 't1' && $last()['path'] === '/computers/' . C . '/agent/turns' && $last()['query'] === ['limit' => '20'], 'agent turns unwrap');
control($client->agentFanouts(C)[0]['id'] === 'f1' && $last()['path'] === '/computers/' . C . '/agent/fanouts', 'agent fanouts unwrap');
$client->agentFanout(C, 'f1');
control($last()['path'] === '/computers/' . C . '/agent/fanouts/f1', 'agent fanout');
$client->keepAgentFork(C, 'f1', 'fork1');
control([$last()['method'], $last()['path'], $last()['body']] === ['POST', '/computers/' . C . '/agent/fanouts/f1/keep', ['computer_id' => 'fork1']], 'keep agent fork');
$spec = tempnam(sys_get_temp_dir(), 'spec');
file_put_contents($spec, 'hello');
$remote = $client->attachAgentFile(C, $spec);
control(preg_match('#^/workspace/\.stackshift/attachments/[0-9a-f]+/' . preg_quote(basename($spec), '#') . '$#', $remote) === 1 && $last()['method'] === 'PUT' && $last()['query']['path'] === $remote && $last()['payload'] === 'hello', 'attach agent file');
unlink($spec);
$client->steerAgent(C, 'conv1', 'use pnpm');
control($last()['body'] === ['text' => 'use pnpm'], 'steer agent');
$client->interruptAgent(C, 'conv1');
control([$last()['method'], $last()['path']] === ['POST', '/computers/' . C . '/agent/conversations/conv1/interrupt'], 'interrupt agent');

$client->startUpload(C, ['path' => 'big.bin', 'size_bytes' => 10, 'sha256' => 'aa'], 'upload-1');
control($last()['headers']['idempotency-key'] === 'upload-1' && $last()['path'] === '/computers/' . C . '/files/uploads', 'start upload');
$client->completeUpload(C, 't1', 'u1', [['number' => 1, 'etag' => '"e"']]);
control($last()['path'] === '/computers/' . C . '/files/uploads/t1/complete' && $last()['body'] === ['upload_id' => 'u1', 'parts' => [['number' => 1, 'etag' => '"e"']]], 'complete upload');
$client->resumeUpload(C, 't1', 'u1', ['md5a', 'md5b']);
control($last()['path'] === '/computers/' . C . '/files/uploads/t1/resume' && $last()['body'] === ['upload_id' => 'u1', 'part_md5' => ['md5a', 'md5b']], 'resume upload');
$client->startDownload(C, 'out.csv');
control($last()['body'] === ['path' => 'out.csv'] && $last()['headers']['idempotency-key'] !== '', 'start download');
$client->transfer(C, 't1');
control($last()['path'] === '/computers/' . C . '/files/transfers/t1', 'transfer');
$client->remove(C, 'app/tmp', true);
control([$last()['method'], $last()['query']['path'], $last()['query']['recursive']] === ['DELETE', 'app/tmp', 'true'], 'remove recursive');
$client->mkdir(C, 'app/tmp', true);
control($last()['body'] === ['path' => 'app/tmp', 'parents' => true], 'mkdir parents');
$client->mkdir(C, 'x');
control($last()['body'] === ['path' => 'x'], 'mkdir plain');

$client->createKey('p', 'agent', ['max_running' => 2], ['computers:read', 'computers:use']);
control($last()['body'] === ['project_id' => 'p', 'name' => 'agent', 'limits' => ['max_running' => 2], 'scopes' => ['computers:read', 'computers:use']], 'create key scopes');
$client->agentClaim('KFXR-7Q2M');
control($last()['path'] === '/auth/agent/claims/KFXR-7Q2M', 'agent claim');
$client->decideAgentClaim('KFXR-7Q2M', true, ['computers:use'], 'p');
control($last()['body'] === ['approve' => true, 'scopes' => ['computers:use'], 'project_id' => 'p'], 'decide agent claim');
$client->decideAgentClaim('KFXR-7Q2M', false);
control($last()['body'] === ['approve' => false], 'decline agent claim');

$registration = ComputersClient::registerAgent([], null, $transport);
control($last()['payload'] === '{}' && !isset($last()['headers']['authorization']) && $registration['user_code'] === 'KFXR-7Q2M', 'register agent has no key');
control(ComputersClient::registerAgent(['name' => 'ci', 'scopes' => ['computers:use']], null, $transport)['claim_token'] === 'ct' && $last()['body'] === ['name' => 'ci', 'scopes' => ['computers:use']], 'register agent body');

$polls = 0;
$slept = [];
$sleeper = static function (float $seconds) use (&$slept): void { $slept[] = $seconds; };
$issued = ComputersClient::waitForAgentKey($registration, null, $transport, $sleeper);
control($issued['key'] === 'csk_new' && $polls === 4, 'wait for agent key polls until approved');
control($slept === [1.0, 6.0, 6.0], 'wait for agent key backs off five seconds on slow_down');
$exchanges = array_values(array_filter($calls, static fn ($call) => $call['path'] === '/auth/agent/token'));
control(count($exchanges) >= 4 && array_reduce($exchanges, static fn ($carry, $call) => $carry && !isset($call['headers']['authorization']), true), 'claim exchange never sends the key');
$denied = refused(fn () => ComputersClient::waitForAgentKey(['claim_token' => 'denied', 'interval' => 1, 'expires_in' => 60], null, $transport, $sleeper));
control($denied !== null && $denied->errorCode === ComputersError::ACCESS_DENIED, 'wait for agent key surfaces access_denied');
$slept = [];
$expired = refused(fn () => ComputersClient::waitForAgentKey(['claim_token' => 'never', 'interval' => 2, 'expires_in' => 7], null, $transport, $sleeper));
control($expired !== null && $expired->errorCode === ComputersError::EXPIRED_TOKEN && $slept === [2.0, 2.0, 2.0], 'wait for agent key expires');
control(ComputersClient::exchangeAgentClaim('ct', null, $transport)['key'] === 'csk_new', 'exchange unwraps the envelope');

echo "Computers SDK controls passed\n";
