<?php

declare(strict_types=1);

final class ComputersMock
{
    public array $calls = [];
    public array $computers = [];
    public array $snapshots = [];
    public array $approvals = [];
    public array $files = [];
    public array $idempotent = [];
    public array $reads = [];
    public array $setups = [];
    public array $settings = [
        'plan' => 'pro', 'can_edit' => true, 'running_now' => 1, 'spend_cap' => null, 'spent_this_month' => ['amount_minor' => 1250, 'currency' => 'NGN'],
        'default_idle_policy' => null, 'default_recording' => true, 'default_approvals' => false,
        'notifications' => ['email' => true, 'push' => false, 'slack' => false, 'email_address' => 'owner@example.com', 'slack_configured' => false, 'push_available' => true, 'push_devices' => 1],
    ];
    public int $publicPricingCalls = 0;
    public string $holder = 'agent';
    private int $next = 0;

    public function __construct(private readonly int $polls = 1)
    {
    }

    private function id(): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', ++$this->next);
    }

    private function now(): string
    {
        return gmdate('c');
    }

    private function reply(int $status, mixed $body): array
    {
        return ['status' => $status, 'body' => $body === null ? '' : json_encode($body)];
    }

    private function failure(int $status, string $code, string $message): array
    {
        return $this->reply($status, ['error' => ['code' => $code, 'message' => $message, 'retryable' => false]]);
    }

    private function view(array &$record): array
    {
        $this->reads[$record['id']] = ($this->reads[$record['id']] ?? 0) + 1;
        if ($record['state'] === 'creating' && $this->reads[$record['id']] > $this->polls) {
            $record['state'] = 'running';
        }
        return $record;
    }

    private function make(array $body, array $extra = []): array
    {
        return $extra + [
            'id' => $this->id(), 'project_id' => $body['project_id'], 'name' => $body['name'], 'region' => 'eu', 'template' => $body['template'],
            'template_version' => '1', 'size' => $body['size'], 'state' => 'creating', 'internet' => ['mode' => 'open'],
            'idle_policy' => ['pause_after_seconds' => 0, 'mode' => 'memory'], 'access' => $body['access'] ?? ['keys' => true],
            'input_holder' => 'agent', 'ssh_command' => 'ssh x@y', 'needs_you' => false, 'agent_paused' => false, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];
    }

    private function confirmed(array $headers, array $accepted): bool
    {
        $given = $headers['x-stackshift-confirm-delete'] ?? '';
        return $given !== '' && in_array($given, array_filter($accepted), true);
    }

    private function mutate(array $headers, callable $build): array
    {
        $key = $headers['idempotency-key'] ?? null;
        if (!$key) {
            return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
        }
        if (isset($this->idempotent[$key])) {
            return $this->reply(202, $this->idempotent[$key] + ['replayed' => true]);
        }
        $answer = $build();
        $this->idempotent[$key] = $answer;
        return $this->reply(202, $answer + ['replayed' => false]);
    }

    public function __invoke(string $method, string $url, array $rawHeaders, ?string $payload): array
    {
        $headers = [];
        foreach ($rawHeaders as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }
        $parts = parse_url($url);
        $path = preg_replace('#^/api/v1#', '', $parts['path']);
        parse_str($parts['query'] ?? '', $query);
        $body = ($headers['content-type'] ?? '') === 'application/json' && $payload !== null ? json_decode($payload, true) : null;
        $this->calls[] = compact('method', 'path', 'query', 'headers', 'body', 'payload');
        if ($path === '/computers/public-pricing') {
            if (isset($headers['authorization'])) {
                return $this->failure(400, 'invalid_request', 'public pricing must not carry credentials');
            }
        } elseif (!str_starts_with($headers['authorization'] ?? '', 'Bearer ')) {
            return $this->failure(401, 'unauthorized', 'missing bearer token');
        }

        if ($method === 'GET' && $path === '/computers/templates') {
            return $this->reply(200, [['slug' => 'agent-desktop', 'name' => 'Agent desktop', 'description' => 'd', 'version' => '1', 'desktop' => true, 'default_disk_bytes' => 21474836480, 'min_disk_bytes' => 21474836480, 'max_disk_bytes' => 549755813888, 'sizes' => []]]);
        }
        if ($path === '/computers' && $method === 'GET') {
            $items = array_values(array_filter($this->computers, static fn ($c) => $c['project_id'] === $query['project_id']));
            $limit = (int) ($query['limit'] ?? 2);
            $start = (int) ($query['cursor'] ?? 0);
            $page = [];
            foreach (array_slice(array_keys($items), $start, $limit) as $index) {
                $page[] = $this->view($this->computers[$items[$index]['id']]);
            }
            $more = $start + $limit < count($items);
            return $this->reply(200, ['items' => $page, 'has_more' => $more] + ($more ? ['next_cursor' => (string) ($start + $limit)] : []));
        }
        if ($path === '/computers' && $method === 'POST') {
            if (!isset($body['project_id'], $body['template'], $body['size'])) {
                return $this->failure(400, 'invalid_request', 'project_id, name, template and size are required');
            }
            return $this->mutate($headers, function () use ($body) {
                $record = $this->make($body) + array_intersect_key($body, array_flip(['max_run_seconds', 'archive_after_seconds', 'delete_after_seconds']));
                $this->computers[$record['id']] = $record;
                if (isset($body['setup'])) {
                    $this->setups[$record['id']] = $this->makeSetup($record, $body['setup'], $record['project_id']);
                }
                return ['computer' => $record, 'operation_id' => $this->id()];
            });
        }
        if ($method === 'GET' && $path === '/computers/snapshots') {
            return $this->reply(200, ['items' => array_values($this->snapshots), 'has_more' => false]);
        }
        if ($method === 'DELETE' && str_starts_with($path, '/computers/snapshots/')) {
            $snapshotId = substr($path, strlen('/computers/snapshots/'));
            if (!$this->confirmed($headers, [$snapshotId, $this->snapshots[$snapshotId]['name'] ?? null])) {
                return $this->failure(428, 'confirmation_required', 'send the exact id or name in X-StackShift-Confirm-Delete');
            }
            unset($this->snapshots[$snapshotId]);
            return $this->reply(204, null);
        }
        if ($method === 'GET' && str_starts_with($path, '/computers/approvals/')) {
            $approval = &$this->approvals[substr($path, strlen('/computers/approvals/'))];
            $approval['polls'] = ($approval['polls'] ?? 0) + 1;
            if ($approval['polls'] >= 2) {
                $approval['status'] = 'approved';
            }
            return $this->reply(200, $approval);
        }
        if ($method === 'GET' && $path === '/computers/pricing') {
            return $this->reply(200, ['currency' => $query['currency'] ?? 'USD', 'vcpu_hour' => 0.01, 'memory_gib_hour' => 0.002, 'disk_gb_month' => 0.1, 'snapshot_gb_month' => 0.05, 'egress_gb' => 0.02, 'effective_at' => $this->now()]);
        }
        if ($method === 'GET' && $path === '/computers/public-pricing') {
            $price = fn (string $currency, float $rate) => ['currency' => $currency, 'vcpu_hour' => 0.035 * $rate, 'memory_gib_hour' => 0.012 * $rate, 'disk_gb_month' => 0.13 * $rate, 'snapshot_gb_month' => 0.1 * $rate, 'egress_gb' => 0.02 * $rate, 'effective_at' => $this->now()];
            $this->publicPricingCalls++;
            return $this->reply(200, ['ngn' => $price('NGN', 1500.0), 'usd' => $price('USD', 1.0), 'free_plan' => ['computers' => 1, 'vcpus' => 4, 'memory_bytes' => 8 * 1073741824, 'running_hours_per_month' => 4], 'running_limits' => [['plan' => 'free', 'computers' => 1], ['plan' => 'pro', 'computers' => 25]]]);
        }
        if ($method === 'GET' && $path === '/computers/regions') {
            return $this->reply(200, ['items' => [['slug' => 'eu', 'name' => 'Helsinki, Finland', 'default' => true], ['slug' => 'us', 'name' => 'Ashburn, USA', 'default' => false]]]);
        }
        if ($path === '/computers/settings') {
            if ($method === 'PUT') {
                if (is_array($body['spend_cap'] ?? null) && !in_array($body['spend_cap']['currency'] ?? '', ['NGN', 'USD'], true)) {
                    return $this->failure(400, 'invalid_request', 'currency must be NGN or USD');
                }
                foreach (['spend_cap', 'default_idle_policy', 'default_recording', 'default_approvals'] as $field) {
                    if (array_key_exists($field, $body)) {
                        $this->settings[$field] = $body[$field];
                    }
                }
                $this->settings['notifications'] = array_replace($this->settings['notifications'], $body['notifications'] ?? []);
            }
            return $this->reply(200, $this->settings);
        }
        if ($method === 'GET' && $path === '/computers/ci') {
            return $this->reply(200, [
                'connections' => [['id' => 'conn-1', 'project_id' => $query['project_id'], 'installation_id' => 42, 'account_login' => 'acme', 'repositories' => [['full_name' => 'acme/app', 'private' => true]]]],
                'installations' => [['installation_id' => 43, 'account_login' => 'acme-labs', 'account_type' => 'Organization']],
                'circleci_connections' => [],
                'sizes' => [['name' => 'small', 'vcpus' => 2, 'memory_bytes' => 4 * 1024 ** 3]],
                'jobs' => [$this->ciJob($query['project_id'])],
                'labels' => ['stackshift-small', 'stackshift-small-mem', 'stackshift-medium', 'stackshift-medium-mem', 'stackshift-large', 'stackshift-xlarge'],
            ]);
        }
        if ($method === 'GET' && $path === '/computers/ci/jobs') {
            return $this->reply(200, ['items' => array_slice([$this->ciJob($query['project_id']), $this->ciJob($query['project_id'])], 0, (int) ($query['limit'] ?? 50))]);
        }
        if ($method === 'POST' && $path === '/computers/ci/connections') {
            if (!isset($body['project_id'], $body['installation_id']) || !is_int($body['installation_id'])) {
                return $this->failure(400, 'invalid_request', 'project_id and installation_id are required');
            }
            return $this->reply(201, ['id' => 'conn-2', 'project_id' => $body['project_id'], 'installation_id' => $body['installation_id'], 'account_login' => 'acme-labs']);
        }
        if ($method === 'POST' && $path === '/computers/ci/circleci/connections') {
            if (!isset($body['project_id'], $body['resource_class'], $body['api_token'])) {
                return $this->failure(400, 'invalid_request', 'project_id, resource_class and api_token are required');
            }
            return $this->reply(201, ['id' => 'circle-1', 'project_id' => $body['project_id'], 'resource_class' => $body['resource_class'], 'size' => $body['size'], 'max_concurrent_jobs' => $body['max_concurrent_jobs'] ?? 2, 'created_at' => $this->now()]);
        }
        if ($method === 'DELETE' && str_starts_with($path, '/computers/ci/circleci/connections/')) {
            return $this->reply(204, null);
        }
        if ($method === 'DELETE' && str_starts_with($path, '/computers/ci/connections/')) {
            return $this->reply(204, null);
        }
        if ($method === 'POST' && $path === '/computers/images/import') {
            if (!isset($headers['idempotency-key'])) {
                return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
            }
            if (empty($body['image']) || empty($body['name'])) {
                return $this->failure(400, 'invalid_request', 'image and name are required');
            }
            $record = $this->make([
                'project_id' => $body['project_id'], 'name' => $body['computer_name'] ?? $body['name'] . '-builder', 'template' => $body['template'] ?? 'coding',
                'size' => $body['size'] ?? ['vcpus' => 2, 'memory_bytes' => 4 * 1073741824, 'disk_bytes' => 20 * 1073741824], 'access' => $body['access'] ?? null,
            ], ['internet' => $body['internet'] ?? ['mode' => 'open']]);
            $this->computers[$record['id']] = $record;
            $setup = [
                'id' => $this->id(), 'computer_id' => $record['id'], 'project_id' => $body['project_id'], 'kind' => 'image', 'spec' => ['image' => $body['image']], 'state' => 'running',
                'steps' => [['name' => 'pull', 'state' => 'running']], 'image' => ['reference' => $body['image'], 'service' => !($body['no_entrypoint'] ?? false)],
                'import' => ['name' => $body['name'], 'state' => 'waiting', 'keep_builder' => ($body['keep_builder'] ?? false) === true], 'log' => '', 'log_bytes' => 0, 'created_at' => $this->now(), 'updated_at' => $this->now(),
            ];
            $this->setups[$record['id']] = $setup;
            return $this->reply(202, ['computer' => $record, 'setup' => $setup]);
        }
        if ($method === 'GET' && $path === '/computers/usage') {
            if (!preg_match('/^\d{4}-\d{2}$/', $query['month'] ?? '2026-11')) {
                return $this->failure(400, 'invalid_request', 'month must be YYYY-MM');
            }
            return $this->reply(200, ['month' => $query['month'] ?? '2026-11', 'currency' => $query['currency'] ?? 'USD', 'total' => 1.5, 'items' => [['computer_id' => $query['computer_id'] ?? 'c', 'running_seconds' => 3600, 'total' => 1.5, 'lines' => [['kind' => 'running', 'detail' => '4 vCPU', 'amount' => 1.5]]]]]);
        }
        if ($method === 'POST' && preg_match('#^/computers/approvals/([^/]+)/decision$#', $path, $decision)) {
            $approval = &$this->approvals[$decision[1]];
            if ($approval['status'] !== 'pending') {
                return $this->failure(409, 'computer_invalid_state', 'already answered');
            }
            $approval['status'] = $body['approved'] ? 'approved' : 'declined';
            return $this->reply(200, $approval);
        }
        if ($path === '/computers/keys') {
            if ($method === 'GET') {
                return $this->reply(200, [['id' => $this->id(), 'project_id' => $query['project_id'], 'name' => 'k', 'prefix' => 'csk_', 'created_at' => $this->now()]]);
            }
            return $this->reply(201, ['id' => $this->id(), 'project_id' => $body['project_id'], 'name' => $body['name'], 'prefix' => 'csk_', 'created_at' => $this->now(), 'secret' => 'csk_secret']);
        }
        if ($method === 'DELETE' && str_starts_with($path, '/computers/keys/')) {
            return $this->reply(204, null);
        }
        if (!preg_match('#^/computers/([^/]+)(/.*)?$#', $path, $match) || !isset($this->computers[$match[1]])) {
            return $this->failure(404, 'computer_not_found', 'computer not found');
        }
        $record = &$this->computers[$match[1]];
        $sub = $match[2] ?? '';
        $result = function () use (&$record) { return ['computer' => $this->view($record), 'operation_id' => $this->id()]; };

        return match (true) {
            $sub === '' && $method === 'GET' => $this->reply(200, $this->view($record)),
            $sub === '' && $method === 'PATCH' => (function () use (&$record, $body, $result) { $record = array_replace($record, $body); return $this->reply(200, $result() + ['replayed' => false]); })(),
            $sub === '' && $method === 'DELETE' => $this->confirmed($headers, [$record['id'], $record['name']])
                ? $this->mutate($headers, function () use (&$record, $result) { $record['state'] = 'deleting'; return $result(); })
                : $this->failure(428, 'confirmation_required', 'send the exact id or name in X-StackShift-Confirm-Delete'),
            $sub === '/fork' => $this->mutate($headers, function () use (&$record, $body) {
                $forks = [];
                for ($i = 0; $i < $body['count']; $i++) {
                    $fork = $this->make(['project_id' => $record['project_id'], 'name' => $body['names'][$i] ?? $record['name'] . '-' . ($i + 1), 'template' => $record['template'], 'size' => $record['size']], ['parent_id' => $record['id'], 'fork_mode' => 'live']);
                    $this->computers[$fork['id']] = $fork;
                    $forks[] = $fork;
                }
                return ['source' => $this->view($record), 'forks' => $forks, 'operation_id' => $this->id()];
            }),
            $sub === '/pause' => $this->mutate($headers, function () use (&$record, $result) { $record['state'] = 'paused'; return $result(); }),
            $sub === '/resume' => $this->mutate($headers, function () use (&$record, $result) { $record['state'] = 'running'; return $result(); }),
            $sub === '/restore' => $this->mutate($headers, function () use (&$record, $result, $body) { $record['state'] = 'running'; $record['from_snapshot_id'] = $body['snapshot_id']; return $result(); }),
            $sub === '/snapshots' => (function () use ($record, $body, $headers) {
                if (!isset($headers['idempotency-key'])) {
                    return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
                }
                $snapshot = ['id' => $this->id(), 'project_id' => $record['project_id'], 'computer_id' => $record['id'], 'name' => $body['name'], 'mode' => $body['mode'], 'status' => 'pending', 'template' => $record['template'], 'template_version' => '1', 'size' => $record['size'], 'stored_bytes' => 0, 'computers_started' => 0, 'created_at' => $this->now()];
                $this->snapshots[$snapshot['id']] = $snapshot;
                return $this->reply(202, $snapshot);
            })(),
            $sub === '/exec' => $this->reply(200, ['process_id' => 'p0', 'exit_code' => 0, 'stdout' => 'ran ' . ($body['shell'] ?? implode(' ', $body['command'] ?? [])), 'stderr' => '', 'timed_out' => false]),
            $sub === '/files' && $method === 'GET' => isset($this->files[$query['path']]) ? ['status' => 200, 'body' => $this->files[$query['path']]] : $this->failure(404, 'invalid_request', 'no such file'),
            $sub === '/files' && $method === 'PUT' => (function () use ($query, $payload) { $this->files[$query['path']] = $payload; return $this->reply(204, null); })(),
            $sub === '/files/list' => $this->reply(200, array_map(fn ($p, $c) => ['name' => $p, 'path' => $p, 'type' => 'file', 'size_bytes' => strlen($c)], array_keys($this->files), $this->files)),
            $sub === '/ports' && $method === 'POST' => $this->reply(201, ['port' => $body['port'], 'visibility' => $body['visibility'], 'url' => "https://{$body['port']}-x.sandbox.stackshift.cloud"]),
            str_starts_with($sub, '/ports/') && $method === 'DELETE' => $this->reply(204, null),
            $sub === '/pause-agent' => (function () use (&$record) { $record['agent_paused'] = true; return $this->reply(200, $this->view($record)); })(),
            $sub === '/resume-agent' => (function () use (&$record) { $record['agent_paused'] = false; return $this->reply(200, $this->view($record)); })(),
            $sub === '/system' && $method === 'GET' => (function () use ($record) {
                $live = $record['state'] === 'running';
                return $this->reply(200, [
                    'computer_id' => $record['id'], 'live' => $live, 'region' => $record['region'], 'region_name' => 'Helsinki, Finland', 'os_name' => 'Debian GNU/Linux', 'os_version' => '13', 'kernel' => '6.12.0',
                    'services' => $live ? [['unit' => 'ssh.service', 'description' => 'OpenBSD Secure Shell server', 'active' => 'active', 'sub' => 'running', 'enabled' => true]] : [],
                    'listening' => $live ? [['port' => 3000, 'address' => '0.0.0.0', 'protocol' => 'tcp', 'process' => 'node', 'published' => true, 'url' => 'https://3000-x.sandbox.stackshift.cloud']] : [],
                    'idle' => false,
                ] + ($live ? ['read_at' => $this->now()] : []));
            })(),
            $sub === '/windows' && $method === 'GET' => $record['state'] !== 'running'
                ? $this->failure(409, 'computer_invalid_state', 'computer is not running')
                : $this->reply(200, ['windows' => [['id' => 'w1', 'title' => 't', 'app' => 'a', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1, 'focused' => true]]]),
            $sub === '/task' && $method === 'PUT' => (function () use (&$record, $body) {
                if (strlen($body['task'] ?? '') > 2000 || strlen($body['next_step'] ?? '') > 2000) {
                    return $this->failure(400, 'invalid_request', 'text is too long');
                }
                foreach (['task', 'next_step'] as $field) {
                    if (isset($body[$field])) {
                        $record[$field] = $body[$field];
                    }
                }
                $record['task_updated_at'] = $this->now();
                return $this->reply(200, ['task' => $record['task'] ?? '', 'next_step' => $record['next_step'] ?? '', 'updated_at' => $record['task_updated_at']]);
            })(),
            $sub === '/task' && $method === 'DELETE' => (function () use (&$record) {
                unset($record['task'], $record['next_step'], $record['task_updated_at']);
                return $this->reply(204, null);
            })(),
            $sub === '/setup' && $method === 'POST' => (function () use (&$record, $body, $headers) {
                if (!isset($headers['idempotency-key'])) {
                    return $this->failure(400, 'invalid_request', 'Idempotency-Key is required');
                }
                if (count(array_intersect_key($body ?? [], array_flip(['script', 'devcontainer', 'source']))) !== 1) {
                    return $this->failure(400, 'invalid_request', 'exactly one of script, devcontainer or source is required');
                }
                $this->setups[$record['id']] = $this->makeSetup($record, $body, $record['project_id']);
                return $this->reply(202, $this->setups[$record['id']]);
            })(),
            $sub === '/setup' && $method === 'GET' => isset($this->setups[$record['id']]) ? $this->reply(200, $this->setups[$record['id']]) : $this->failure(404, 'invalid_request', 'no setup'),
            $sub === '/processes' => $this->reply(200, ['processes' => [['pid' => 1, 'name' => 'chrome', 'cpu_percent' => 12.5, 'memory_bytes' => 1024]], 'memory_used_bytes' => 1, 'memory_total_bytes' => 2, 'disk_used_bytes' => 3, 'disk_total_bytes' => 4]),
            $sub === '/logs' => $this->reply(200, ['entries' => array_values(array_filter([['time' => $this->now(), 'source' => 'console', 'line' => 'boot'], ['time' => $this->now(), 'source' => 'agent', 'line' => 'hello']], static fn ($e) => !isset($query['source']) || $e['source'] === $query['source'])), 'next_cursor' => 'c2']),
            str_starts_with($sub, '/recordings/') && $method === 'GET' => ['status' => 200, 'body' => "\x07\x08\x09"],
            $sub === '/actions' => $this->actions($body, $record['agent_paused'] ?? false),
            $sub === '/screenshot' => $this->reply(200, ['media_type' => 'image/png', 'width' => 1280, 'height' => 800, 'scale' => 1, 'data' => 'bW9jaw==', 'taken_at' => $this->now()]),
            $sub === '/take-over' => (function () { $this->holder = 'human'; return $this->reply(200, ['holder' => 'human']); })(),
            $sub === '/hand-back' => (function () { $this->holder = 'agent'; return $this->reply(200, ['holder' => 'agent']); })(),
            $sub === '/steps' => $this->reply(200, ['steps' => [['seq' => 1, 'step_id' => 's', 'actor' => 'agent', 'action' => ['type' => 'click'], 'ok' => true, 'started_at' => $this->now(), 'duration_ms' => 3]], 'next_seq' => (int) ($query['before_seq'] ?? $query['after_seq'] ?? 0) + 1]),
            $sub === '/recordings' => $this->reply(200, [['recording_id' => 'r1', 'path' => '/r1.webm', 'started_at' => $this->now(), 'size_bytes' => 3]]),
            $sub === '/approvals' && $method === 'GET' => $this->reply(200, array_values(array_filter($this->approvals, static fn ($a) => $a['computer_id'] === $record['id'] && (!isset($query['status']) || $a['status'] === $query['status'])))),
            $sub === '/approvals' => (function () use (&$record, $body) {
                $kind = $body['kind'] ?? 'approve';
                if ($kind === 'approve' && !($record['access']['approvals'] ?? false)) {
                    return $this->failure(409, 'approvals_disabled', 'approvals are off');
                }
                $approval = ['id' => $this->id(), 'computer_id' => $record['id'], 'kind' => $kind, 'question' => $body['question'], 'page_url' => $body['page_url'] ?? null, 'next_step' => $body['next_step'] ?? null, 'status' => 'pending', 'created_at' => $this->now(), 'notified_at' => $this->now(), 'notified_channels' => ['in_app', 'email']];
                $this->approvals[$approval['id']] = $approval;
                $record['needs_you'] = true;
                return $this->reply(201, $approval);
            })(),
            $sub === '/sessions' => $this->reply(201, ['id' => $this->id(), 'computer_id' => $record['id'], 'kind' => $body['kind'], 'url' => "/api/v1/computers/sessions/{$body['kind']}/tok", 'token' => 'tok', 'expires_at' => $this->now()]),
            default => $this->failure(404, 'invalid_request', "no route {$method} {$path}"),
        };
    }

    private function makeSetup(array $record, array $input, string $projectId): array
    {
        $kind = array_key_first(array_intersect_key($input, array_flip(['script', 'devcontainer', 'source'])));
        $spec = $input;
        unset($spec['source']['token']);
        return [
            'id' => $this->id(), 'computer_id' => $record['id'], 'project_id' => $projectId, 'kind' => $kind ?? 'script', 'spec' => $spec, 'state' => 'pending',
            'steps' => [], 'log' => '', 'log_bytes' => 0, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];
    }

    private function ciJob(string $projectId): array
    {
        return [
            'provider' => 'github', 'id' => $this->id(), 'project_id' => $projectId, 'github_job_id' => 1, 'github_run_id' => 2, 'repository' => 'acme/app', 'workflow_name' => 'ci', 'job_name' => 'test',
            'labels' => ['stackshift-small-mem'], 'size' => 'small-mem', 'state' => 'queued', 'queued_at' => $this->now(),
        ];
    }

    private function actions(array $body, bool $paused = false): array
    {
        if (($this->holder === 'human' || $paused) && $body['actor'] === 'agent') {
            return $this->failure(423, 'input_locked', 'a person holds the controls');
        }
        $results = [];
        foreach ($body['actions'] as $action) {
            $entry = ['type' => $action['type'], 'ok' => $action['type'] !== 'focus_window'];
            if ($action['type'] === 'focus_window') {
                $entry['error'] = ['code' => 'window_not_found', 'message' => 'no window'];
            }
            if ($action['screenshot'] ?? false) {
                $entry['screenshot'] = ['media_type' => 'image/png', 'width' => 1024, 'height' => 768, 'scale' => 1, 'data' => 'bW9jaw==', 'taken_at' => $this->now()];
            }
            $results[] = $entry;
        }
        return $this->reply(200, ['step_id' => $body['step_id'], 'results' => $results]);
    }

    public function stream(string $method, string $url, array $headers, callable $onChunk): int
    {
        $after = 0;
        foreach ($headers as $line) {
            if (str_starts_with($line, 'Last-Event-ID: ')) {
                $after = (int) substr($line, 15);
            }
        }
        $this->calls[] = ['method' => $method, 'path' => parse_url($url)['path'], 'after' => $after];
        $onChunk(": keepalive\n\n");
        foreach ([1, 2, 3] as $seq) {
            if ($seq > $after) {
                $event = json_encode(['seq' => $seq, 'type' => 'state_changed', 'computer_id' => 'c', 'state' => 'running', 'time' => $this->now()]);
                if (!$onChunk("id: {$seq}\nevent: state_changed\ndata: {$event}\n\n")) {
                    break;
                }
            }
        }
        return 200;
    }
}
