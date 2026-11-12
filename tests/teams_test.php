<?php

declare(strict_types=1);

require __DIR__ . '/../src/ComputersError.php';
require __DIR__ . '/../src/ComputersClient.php';
require __DIR__ . '/../src/TeamsClient.php';
require __DIR__ . '/computers_fixture.php';

use StackShift\ComputersClient;
use StackShift\ComputersError;
use StackShift\TeamsClient;

final class TeamsMock
{
    public array $calls = [];
    public array $teams = [];
    public array $keys = [];
    public int $emptyPolls = 0;
    private int $next = 0;
    private int $messages = 0;

    public function __construct(private readonly ComputersMock $computers)
    {
    }

    private function id(): string
    {
        return sprintf('00000000-0000-4000-9000-%012d', ++$this->next);
    }

    private function reply(int $status, mixed $body): array
    {
        return ['status' => $status, 'body' => $body === null ? '' : json_encode($body)];
    }

    private function failure(int $status, string $code, string $message): array
    {
        return $this->reply($status, ['error' => ['code' => $code, 'message' => $message, 'retryable' => false]]);
    }

    private function member(array $input): array
    {
        return [
            'id' => $this->id(), 'name' => $input['name'], 'agent' => $input['agent'], 'role' => $input['role'] ?? '', 'computer_id' => $this->id(), 'computer_state' => 'creating',
            'status' => 'starting', 'hostname' => $input['name'] . '.team.internal', 'address' => '10.213.0.11',
            'size' => ['vcpus' => 2, 'memory_bytes' => 4294967296, 'disk_bytes' => 21474836480], 'template' => 'coding', 'joined_at' => gmdate('c'),
        ];
    }

    private function message(int $seq): array
    {
        return [
            'seq' => $seq, 'kind' => 'message', 'from' => ['kind' => 'member', 'member_id' => 'm1', 'name' => 'claude-fixer'],
            'to' => ['kind' => 'everyone'], 'text' => "message {$seq}", 'created_at' => gmdate('c'),
        ];
    }

    public function __invoke(string $method, string $url, array $rawHeaders, ?string $payload): array
    {
        $path = preg_replace('#^/api/v1#', '', parse_url($url)['path']);
        if (!str_starts_with($path, '/computers/teams')) {
            return ($this->computers)($method, $url, $rawHeaders, $payload);
        }
        $headers = [];
        foreach ($rawHeaders as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }
        parse_str(parse_url($url)['query'] ?? '', $query);
        $body = ($headers['content-type'] ?? '') === 'application/json' && $payload !== null ? json_decode($payload, true) : null;
        $this->calls[] = compact('method', 'path', 'query', 'headers', 'body', 'payload');
        if (!str_starts_with($headers['authorization'] ?? '', 'Bearer ')) {
            return $this->failure(401, 'unauthorized', 'missing bearer token');
        }
        $parts = explode('/', trim(substr($path, strlen('/computers/teams')), '/'));
        $teamId = $parts[0];
        $sub = implode('/', array_slice($parts, 1));
        if ($teamId === '') {
            return $this->collection($method, $headers, $query, $body);
        }
        if (!isset($this->teams[$teamId])) {
            return $this->failure(404, 'team_not_found', 'team not found');
        }
        $team = &$this->teams[$teamId];
        return match (true) {
            $sub === '' && $method === 'GET' => $this->reply(200, $team),
            $sub === '' && $method === 'PATCH' => (function () use (&$team, $body) {
                foreach ($body as $key => $value) {
                    $team[$key] = $value;
                }
                return $this->reply(200, $team);
            })(),
            $sub === '' && $method === 'DELETE' => (function () use (&$team, $headers, $teamId) {
                if (($headers['x-stackshift-confirm-delete'] ?? '') !== $teamId) {
                    return $this->failure(428, 'confirmation_required', 'confirm the delete');
                }
                $team['state'] = 'deleting';
                return $this->reply(200, $team);
            })(),
            $sub === 'pause' => (function () use (&$team) {
                $team['state'] = 'paused';
                $team['pause_reason'] = 'person';
                return $this->reply(200, $team);
            })(),
            $sub === 'resume' => (function () use (&$team) {
                $team['state'] = 'working';
                unset($team['pause_reason']);
                return $this->reply(200, $team);
            })(),
            $sub === 'members' && $method === 'POST' => (function () use (&$team, $headers, $body) {
                if (!isset($headers['idempotency-key'])) {
                    return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
                }
                $member = $this->member($body);
                $team['members'][] = $member;
                return $this->reply(201, $member);
            })(),
            str_starts_with($sub, 'members/') && $method === 'DELETE' => (function () use (&$team, $sub) {
                $memberId = substr($sub, strlen('members/'));
                $kept = array_values(array_filter($team['members'], static fn ($m) => $m['id'] !== $memberId));
                if (count($kept) === count($team['members'])) {
                    return $this->failure(404, 'member_not_found', 'member not found');
                }
                $team['members'] = $kept;
                return $this->reply(204, null);
            })(),
            $sub === 'messages' && $method === 'POST' => (function () use ($body) {
                $message = $this->message(++$this->messages);
                $message['text'] = $body['text'];
                $message['to'] = isset($body['to']) ? ['kind' => 'member', 'name' => $body['to']] : ['kind' => 'everyone'];
                return $this->reply(201, $message);
            })(),
            $sub === 'messages' => (function () use ($query) {
                $after = (int) ($query['after_seq'] ?? 0);
                if (isset($query['wait']) && $this->emptyPolls > 0) {
                    $this->emptyPolls--;
                    return $this->reply(200, ['items' => [], 'next_seq' => $after, 'has_more' => false]);
                }
                $items = [];
                foreach ([1, 2, 3] as $seq) {
                    if ($seq > $after) {
                        $items[] = $this->message($seq);
                    }
                }
                return $this->reply(200, ['items' => $items, 'next_seq' => $items === [] ? $after : 3, 'has_more' => false]);
            })(),
            $sub === 'files' => $this->reply(200, ['path' => $query['path'] ?? '/shared', 'used_bytes' => 12, 'capacity_bytes' => 10737418240, 'entries' => [['name' => 'refund-fix.patch', 'path' => '/shared/refund-fix.patch', 'type' => 'file', 'size_bytes' => 12, 'modified_at' => gmdate('c'), 'changed_by' => 'claude-fixer']]]),
            $sub === 'network' => $this->reply(200, ['domain' => 'team.internal', 'members' => [['member_id' => 'm1', 'name' => 'claude-fixer', 'hostname' => 'claude-fixer.team.internal', 'address' => '10.213.0.11', 'ports' => [['port' => 3000, 'process' => 'node']]]]]),
            $sub === 'activity' => $this->reply(200, ['members' => [['member_id' => 'm1', 'name' => 'claude-fixer', 'cwd' => '/shared/repo', 'command' => 'claude', 'lines' => ['a', 'b', 'c']]]]),
            default => $this->failure(404, 'invalid_request', "no route {$method} {$path}"),
        };
    }

    private function collection(string $method, array $headers, array $query, ?array $body): array
    {
        if ($method === 'GET') {
            $items = array_values(array_filter($this->teams, static fn ($t) => $t['project_id'] === $query['project_id']));
            $limit = (int) ($query['limit'] ?? 1);
            $start = (int) ($query['cursor'] ?? 0);
            $more = $start + $limit < count($items);
            return $this->reply(200, ['items' => array_slice($items, $start, $limit), 'has_more' => $more] + ($more ? ['next_cursor' => (string) ($start + $limit)] : []));
        }
        $key = $headers['idempotency-key'] ?? null;
        if (!$key) {
            return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
        }
        if (isset($this->keys[$key])) {
            return $this->reply(201, $this->keys[$key]);
        }
        $team = [
            'id' => $this->id(), 'project_id' => $body['project_id'], 'name' => $body['name'], 'job' => $body['job'], 'state' => 'starting', 'stop_rule' => $body['stop_rule'] ?? 'quiet',
            'quiet_after_seconds' => 1800, 'spend_limit' => $body['spend_limit'] ?? null, 'spent' => ['amount_minor' => 0, 'currency' => 'NGN'],
            'shared' => ['enabled' => true, 'path' => '/shared', 'capacity_bytes' => 10737418240], 'network' => ['enabled' => true, 'domain' => 'team.internal'],
            'ask_before_acting' => false, 'repository' => null, 'members' => array_map(fn ($m) => $this->member($m), $body['members']), 'running_count' => 0,
            'created_at' => gmdate('c'), 'updated_at' => gmdate('c'),
        ];
        $this->teams[$team['id']] = $team;
        $this->keys[$key] = $team;
        return $this->reply(201, $team);
    }

    public function stream(string $method, string $url, array $headers, callable $onChunk): int
    {
        $after = 0;
        foreach ($headers as $line) {
            if (str_starts_with($line, 'Last-Event-ID: ')) {
                $after = (int) substr($line, 15);
            }
        }
        $this->calls[] = ['method' => $method, 'path' => preg_replace('#^/api/v1#', '', parse_url($url)['path']), 'query' => [], 'after' => $after, 'headers' => $headers];
        $onChunk(": ping\n\n");
        foreach ([1, 2, 3] as $seq) {
            if ($seq > $after) {
                $event = json_encode($this->message($seq));
                if (!$onChunk("event: message\ndata: {$event}\n\n")) {
                    break;
                }
                $onChunk(": ping\n\n");
            }
        }
        return 200;
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Teams SDK contract failed: ' . $message);
    }
}

function throws(callable $run): ?ComputersError
{
    try {
        $run();
    } catch (ComputersError $error) {
        return $error;
    }
    return null;
}

$project = '3f0c6a52-7d1e-4f53-9a3c-0d2b7f8e1a44';
$mock = new TeamsMock(new ComputersMock());
$client = new TeamsClient('csk_fixture', 'https://api.stackshift.cloud/api/v1', $mock, [$mock, 'stream']);
$last = static fn () => $mock->calls[array_key_last($mock->calls)];

$input = [
    'project_id' => $project, 'name' => 'checkout-fix', 'job' => 'Refunds fail on partial orders.',
    'repository' => ['repository' => 'github.com/northwind/api', 'revision' => 'main'],
    'members' => [
        ['name' => 'claude-fixer', 'agent' => 'claude-code', 'role' => 'writes the fix'],
        ['name' => 'codex-reviewer', 'agent' => 'codex', 'size' => ['vcpus' => 2, 'memory_bytes' => 4294967296]],
    ],
    'stop_rule' => 'done', 'spend_limit' => ['amount_minor' => 2000000, 'currency' => 'NGN'],
];
$team = $client->create($input, 'team-key');
check($team['state'] === 'starting' && count($team['members']) === 2 && $team['members'][0]['hostname'] === 'claude-fixer.team.internal', 'create');
check($last()['method'] === 'POST' && $last()['path'] === '/computers/teams' && $last()['headers']['idempotency-key'] === 'team-key' && $last()['headers']['authorization'] === 'Bearer csk_fixture', 'create request');
check($last()['body']['stop_rule'] === 'done' && $last()['body']['spend_limit']['amount_minor'] === 2000000, 'create body');
check($client->create($input, 'team-key')['id'] === $team['id'], 'replayed create');
$client->create($input);
check(strlen($last()['headers']['idempotency-key']) === 36, 'generated key');
$id = $team['id'];

check(count($client->list($project)['items']) === 1, 'list');
check($last()['query']['project_id'] === $project, 'list query');
check(count(iterator_to_array($client->listAll($project), false)) === 2, 'list all pages');
check($client->get($id)['name'] === 'checkout-fix', 'get');

$client->update($id, ['job' => 'Fix refunds.', 'stop_rule' => 'never', 'ask_before_acting' => true, 'spend_limit' => ['amount_minor' => 5, 'currency' => 'USD']]);
check($last()['method'] === 'PATCH' && $last()['body']['stop_rule'] === 'never' && $last()['body']['spend_limit']['currency'] === 'USD', 'update');
$client->update($id, ['spend_limit' => null]);
check($last()['payload'] === '{"spend_limit":null}', 'clear spend limit');

$paused = $client->pause($id);
check($paused['state'] === 'paused' && $paused['pause_reason'] === 'person', 'pause');
$resumed = $client->resume($id);
check($resumed['state'] === 'working' && !isset($resumed['pause_reason']), 'resume');

$member = $client->addMember($id, ['name' => 'gemini-tests', 'agent' => 'gemini', 'model_secret_id' => 'secret-1'], 'member-key');
check($member['name'] === 'gemini-tests' && $last()['path'] === "/computers/teams/{$id}/members" && $last()['headers']['idempotency-key'] === 'member-key', 'add member');
check($last()['body']['model_secret_id'] === 'secret-1', 'add member body');
$client->removeMember($id, $member['id'], true);
check($last()['method'] === 'DELETE' && $last()['path'] === "/computers/teams/{$id}/members/{$member['id']}" && $last()['query']['keep_computer'] === 'true', 'remove member keep computer');
$client->removeMember($id, $team['members'][1]['id']);
check(!isset($last()['query']['keep_computer']), 'remove member default');
$gone = throws(fn () => $client->removeMember($id, 'nope'));
check($gone !== null && $gone->status === 404 && $gone->errorCode === 'member_not_found', 'member not found');

$sent = $client->sendMessage($id, 'Patch is ready.', ['to' => 'codex-reviewer', 'file' => '/shared/refund-fix.patch', 'as_member' => 'claude-fixer', 'ignored' => true]);
check($sent['seq'] === 1 && $sent['to']['name'] === 'codex-reviewer', 'send');
check($last()['body'] === ['text' => 'Patch is ready.', 'to' => 'codex-reviewer', 'file' => '/shared/refund-fix.patch', 'as_member' => 'claude-fixer'], 'send body');

$page = $client->listMessages($id, ['after_seq' => 1, 'limit' => 50, 'wait' => 5]);
check(count($page['items']) === 2 && $page['next_seq'] === 3, 'list messages');
check($last()['query'] === ['after_seq' => '1', 'limit' => '50', 'wait' => '5'], 'list messages query');

$mock->emptyPolls = 1;
$waited = $client->waitForMessages($id, 0, 60.0);
check(count($waited['items']) === 3 && $waited['next_seq'] === 3 && $last()['query']['wait'] === '25', 'wait for messages');
$mock->emptyPolls = 1000;
$quiet = $client->waitForMessages($id, 3, 0.5);
check($quiet['items'] === [] && $quiet['next_seq'] === 3, 'wait times out');

$seen = [];
$client->streamMessages($id, function (array $message) use (&$seen) { $seen[] = $message['seq']; return true; }, null, false);
check($seen === [1, 2, 3], 'stream');
check($last()['path'] === "/computers/teams/{$id}/messages/stream", 'stream path');
$seen = [];
$client->streamMessages($id, function (array $message) use (&$seen) { $seen[] = $message['seq']; return true; }, 2, false);
check($seen === [3] && $last()['after'] === 2, 'stream resume');
$seen = [];
$client->streamMessages($id, function (array $message) use (&$seen) { $seen[] = $message['seq']; return false; }, null, true);
check($seen === [1], 'stream stop');

$files = $client->files($id);
check($files['used_bytes'] === 12 && $files['entries'][0]['changed_by'] === 'claude-fixer' && $last()['query']['path'] === '/shared', 'files');
check($client->network($id)['members'][0]['ports'][0]['port'] === 3000, 'network');
check(count($client->activity($id)['members'][0]['lines']) === 3, 'activity');

$deleted = $client->delete($id);
check($deleted['state'] === 'deleting' && $last()['headers']['x-stackshift-confirm-delete'] === $id, 'delete');
$missing = throws(fn () => $client->get('00000000-0000-4000-9000-999999999999'));
check($missing !== null && $missing->status === 404 && $missing->errorCode === 'team_not_found', 'team not found');

check((new ComputersClient('csk_fixture', 'https://api.stackshift.cloud/api/v1', new ComputersMock()))->templates($project)[0]['slug'] === 'agent-desktop', 'computers client unaffected');

echo "Teams SDK requests passed\n";
