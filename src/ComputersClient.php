<?php

declare(strict_types=1);

namespace StackShift;

use RuntimeException;

final class ComputersClient
{
    private const GIB = 1073741824;
    private const BASE_URL = 'https://api.stackshift.cloud/api/v1';
    public const AGENT_PROVIDERS = ['claude', 'codex', 'gemini', 'opencode', 'cursor', 'copilot', 'amp', 'qwen'];

    /** @var callable(string, string, array<int, string>, ?string): array{status: int, body: string} */
    private $transport;

    /** @var callable(string, string, array<int, string>, callable(string): bool, ?string): int */
    private $streamer;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = self::BASE_URL,
        ?callable $transport = null,
        ?callable $streamer = null,
    ) {
        if (trim($apiKey) === '') {
            throw new RuntimeException('StackShift SDK requires an API key');
        }
        $this->transport = $transport ?? [self::class, 'curlTransport'];
        $this->streamer = $streamer ?? [$this, 'curlStream'];
    }

    public function ensureProject(): array
    {
        return $this->json('POST', '/computers/project');
    }

    public function templates(string $projectId): array
    {
        return $this->json('GET', '/computers/templates' . $this->query(['project_id' => $projectId]));
    }

    public function list(string $projectId, array $filters = []): array
    {
        return $this->json('GET', '/computers' . $this->query(['project_id' => $projectId] + $filters));
    }

    /** @return iterable<array> */
    public function listAll(string $projectId, array $filters = []): iterable
    {
        $cursor = null;
        do {
            $page = $this->list($projectId, $filters + ($cursor === null ? [] : ['cursor' => $cursor]));
            yield from $page['items'];
            $cursor = ($page['has_more'] ?? false) ? ($page['next_cursor'] ?? null) : null;
        } while ($cursor !== null);
    }

    public function get(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId));
    }

    public function update(string $computerId, array $changes): array
    {
        return $this->json('PATCH', $this->path($computerId), $changes);
    }

    public function createRaw(array $input, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', '/computers', $input, $this->idempotency($idempotencyKey));
    }

    public function create(string $projectId, string $template, array $options = []): array
    {
        $body = [
            'project_id' => $projectId,
            'name' => $options['name'] ?? $template . '-' . substr(bin2hex(random_bytes(4)), 0, 8),
            'template' => $template,
            'size' => [
                'vcpus' => $options['vcpus'] ?? 2,
                'memory_bytes' => (int) round(($options['memory_gb'] ?? 4) * self::GIB),
                'disk_bytes' => (int) round(($options['disk_gb'] ?? 20) * self::GIB),
            ],
        ] + array_intersect_key($options, array_flip(['region', 'from_snapshot_id', 'source', 'setup', 'internet', 'idle_policy', 'access', 'logins', 'max_run_seconds', 'archive_after_seconds', 'delete_after_seconds']));
        $created = $this->createRaw($body, $options['idempotency_key'] ?? null)['computer'];
        if (($options['wait'] ?? true) === false) {
            return $created;
        }
        return $this->wait($created['id'], 'running', $options['timeout'] ?? 300.0, $options['interval'] ?? 1.0);
    }

    public function delete(string $computerId, ?string $idempotencyKey = null, ?string $confirm = null): array
    {
        return $this->json('DELETE', $this->path($computerId), null, array_merge($this->idempotency($idempotencyKey), $this->confirmDelete($confirm ?? $computerId)));
    }

    public function fork(string $computerId, int $count, array $options = [], ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/fork', ['count' => $count] + array_intersect_key($options, array_flip(['mode', 'names', 'instructions'])), $this->idempotency($idempotencyKey));
    }

    public function pause(string $computerId, ?string $mode = null, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/pause', $mode === null ? null : ['mode' => $mode], $this->idempotency($idempotencyKey));
    }

    public function resume(string $computerId, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/resume', null, $this->idempotency($idempotencyKey));
    }

    public function restore(string $computerId, string $snapshotId, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/restore', ['snapshot_id' => $snapshotId], $this->idempotency($idempotencyKey));
    }

    public function snapshot(string $computerId, string $name, string $mode = 'machine', ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/snapshots', ['name' => $name, 'mode' => $mode], $this->idempotency($idempotencyKey));
    }

    public function listSnapshots(string $projectId, array $filters = []): array
    {
        return $this->json('GET', '/computers/snapshots' . $this->query(['project_id' => $projectId] + $filters));
    }

    public function deleteSnapshot(string $snapshotId, ?string $confirm = null): void
    {
        $this->json('DELETE', '/computers/snapshots/' . rawurlencode($snapshotId), null, $this->confirmDelete($confirm ?? $snapshotId));
    }

    public function wait(string $computerId, string $state = 'running', float $timeout = 300.0, float $interval = 1.0): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $computer = $this->get($computerId);
            if ($computer['state'] === $state) {
                return $computer;
            }
            if (in_array($computer['state'], ['failed', 'deleted'], true)) {
                throw new RuntimeException('computer is ' . $computer['state'] . (isset($computer['failure_code']) ? ' (' . $computer['failure_code'] . ')' : ''));
            }
            if (microtime(true) + $interval > $deadline) {
                throw new RuntimeException('computer is ' . $computer['state'] . ', not ' . $state);
            }
            usleep((int) ($interval * 1_000_000));
        }
    }

    public function exec(string $computerId, array $input): array
    {
        return $this->json('POST', $this->path($computerId) . '/exec', $input);
    }

    public function shell(string $computerId, string $line, array $options = []): array
    {
        return $this->exec($computerId, ['shell' => $line] + $options);
    }

    public function execStream(string $computerId, array $input, callable $handler): void
    {
        $this->stream('POST', $this->path($computerId) . '/exec', ['Accept: text/event-stream', 'Content-Type: application/json'], json_encode($input === [] ? new \stdClass() : $input, JSON_THROW_ON_ERROR), static function (array $message) use ($handler): bool {
            return $handler(['event' => $message['event'], 'data' => json_decode($message['data'], true, 512, JSON_THROW_ON_ERROR)]) !== false;
        });
    }

    public function sendStdin(string $computerId, string $commandId, string $data, bool $close = false): void
    {
        $this->send('POST', $this->path($computerId) . '/commands/' . rawurlencode($commandId) . '/stdin' . $this->query(['close' => $close ? 'true' : null]), $data, ['Content-Type: application/octet-stream']);
    }

    public function history(string $computerId, array $options = []): array
    {
        return $this->json('GET', $this->path($computerId) . '/history' . $this->query($options));
    }

    public function command(string $computerId, string $commandId = 'last'): array
    {
        return $this->json('GET', $this->path($computerId) . '/history/' . rawurlencode($commandId));
    }

    public function jobs(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/jobs');
    }

    public function jobLogs(string $computerId, string $jobId, ?int $offset = null): array
    {
        return $this->json('GET', $this->path($computerId) . '/jobs/' . rawurlencode($jobId) . '/logs' . $this->query(['offset' => $offset]));
    }

    /** @param callable(array): bool $handler return false to stop */
    public function followJobLogs(string $computerId, string $jobId, callable $handler, ?int $offset = null): void
    {
        $headers = ['Accept: text/event-stream'] + ($offset === null ? [] : [1 => 'Last-Event-ID: ' . $offset]);
        $this->stream('GET', $this->path($computerId) . '/jobs/' . rawurlencode($jobId) . '/logs' . $this->query(['offset' => $offset, 'follow' => '1']), $headers, null, static function (array $message) use ($handler): bool {
            return $handler(['event' => $message['event'], 'id' => $message['id'], 'data' => json_decode($message['data'], true, 512, JSON_THROW_ON_ERROR)]) !== false;
        });
    }

    public function waitJob(string $computerId, string $jobId, ?int $timeoutSeconds = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/jobs/' . rawurlencode($jobId) . '/wait' . $this->query(['timeout_seconds' => $timeoutSeconds]));
    }

    public function killJob(string $computerId, string $jobId, ?string $signal = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/jobs/' . rawurlencode($jobId) . '/kill', $signal === null ? [] : ['signal' => $signal]);
    }

    public function activityLeases(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/activity-leases');
    }

    public function putActivityLease(string $computerId, string $task, int $ttlSeconds): array
    {
        return $this->json('PUT', $this->path($computerId) . '/activity-leases/' . rawurlencode($task), ['ttl_seconds' => $ttlSeconds]);
    }

    public function releaseActivityLease(string $computerId, string $task): void
    {
        $this->json('DELETE', $this->path($computerId) . '/activity-leases/' . rawurlencode($task));
    }

    public function limits(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/limits');
    }

    public function metrics(string $computerId, ?string $since = null): array
    {
        return $this->json('GET', $this->path($computerId) . '/metrics' . $this->query(['since' => $since]));
    }

    public function createSshToken(string $computerId, ?int $ttlSeconds = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/ssh-tokens', $ttlSeconds === null ? [] : ['ttl_seconds' => $ttlSeconds]);
    }

    public function revokeSshTokens(string $computerId): void
    {
        $this->json('DELETE', $this->path($computerId) . '/ssh-tokens');
    }

    public function sshCertificate(string $computerId, string $publicKey): array
    {
        return $this->json('POST', '/computers/ssh/certificates', ['computer_id' => $computerId, 'public_key' => $publicKey]);
    }

    /**
     * Keys: prompt, provider, model, cwd, env, secret_binding_ids, attachments, forks (1..3), prompts (up to 3).
     * Returns a conversation, or a fan-out when forks or prompts is set.
     */
    public function promptAgent(string $computerId, array $input): array
    {
        return $this->json('POST', $this->path($computerId) . '/agent/prompt', $input);
    }

    public function attachAgentFile(string $computerId, string $localPath): string
    {
        $content = file_get_contents($localPath);
        if ($content === false) {
            throw new RuntimeException('cannot read ' . $localPath);
        }
        $remote = '/workspace/.stackshift/attachments/' . bin2hex(random_bytes(8)) . '/' . basename($localPath);
        $this->writeFile($computerId, $remote, $content);
        return $remote;
    }

    public function agentProviders(string $computerId, bool $refresh = false): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/providers' . $this->query(['refresh' => $refresh ? '1' : null]))['providers'];
    }

    public function agentModels(string $computerId, ?string $provider = null, ?string $secretBindingId = null): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/models' . $this->query(['provider' => $provider, 'secret_binding_id' => $secretBindingId]));
    }

    public function agentResult(string $computerId, string $conversationId, bool $wait = false): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/conversations/' . rawurlencode($conversationId) . '/result' . $this->query(['wait' => $wait ? '1' : null]));
    }

    public function agentTurns(string $computerId, ?int $limit = null): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/turns' . $this->query(['limit' => $limit]))['turns'];
    }

    public function agentFanouts(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/fanouts')['fanouts'];
    }

    public function agentFanout(string $computerId, string $fanoutId): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/fanouts/' . rawurlencode($fanoutId));
    }

    public function keepAgentFork(string $computerId, string $fanoutId, string $forkComputerId): array
    {
        return $this->json('POST', $this->path($computerId) . '/agent/fanouts/' . rawurlencode($fanoutId) . '/keep', ['computer_id' => $forkComputerId]);
    }

    public function agentConversations(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/conversations')['conversations'];
    }

    public function agentEvents(string $computerId, string $conversationId, array $options = []): array
    {
        return $this->json('GET', $this->path($computerId) . '/agent/conversations/' . rawurlencode($conversationId) . '/events' . $this->query(array_intersect_key($options, array_flip(['after_seq', 'limit']))));
    }

    /** @param callable(array): bool $handler return false to stop */
    public function followAgentEvents(string $computerId, string $conversationId, callable $handler, ?int $afterSeq = null, ?int $limit = null): void
    {
        $headers = ['Accept: text/event-stream'] + ($afterSeq === null ? [] : [1 => 'Last-Event-ID: ' . $afterSeq]);
        $this->stream('GET', $this->path($computerId) . '/agent/conversations/' . rawurlencode($conversationId) . '/events' . $this->query(['after_seq' => $afterSeq, 'limit' => $limit, 'follow' => '1']), $headers, null, static function (array $message) use ($handler): bool {
            return $message['event'] !== 'end' && $handler(json_decode($message['data'], true, 512, JSON_THROW_ON_ERROR)) !== false;
        });
    }

    public function steerAgent(string $computerId, string $conversationId, string $text): array
    {
        return $this->json('POST', $this->path($computerId) . '/agent/conversations/' . rawurlencode($conversationId) . '/steer', ['text' => $text]);
    }

    public function interruptAgent(string $computerId, string $conversationId): array
    {
        return $this->json('POST', $this->path($computerId) . '/agent/conversations/' . rawurlencode($conversationId) . '/interrupt');
    }

    public function startUpload(string $computerId, array $input, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/files/uploads', $input, $this->idempotency($idempotencyKey));
    }

    public function completeUpload(string $computerId, string $transferId, string $uploadId, array $parts): array
    {
        return $this->json('POST', $this->path($computerId) . '/files/uploads/' . rawurlencode($transferId) . '/complete', ['upload_id' => $uploadId, 'parts' => $parts]);
    }

    public function resumeUpload(string $computerId, string $transferId, string $uploadId, array $partMd5): array
    {
        return $this->json('POST', $this->path($computerId) . '/files/uploads/' . rawurlencode($transferId) . '/resume', ['upload_id' => $uploadId, 'part_md5' => $partMd5]);
    }

    public function startDownload(string $computerId, string $path, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/files/downloads', ['path' => $path], $this->idempotency($idempotencyKey));
    }

    public function transfer(string $computerId, string $transferId): array
    {
        return $this->json('GET', $this->path($computerId) . '/files/transfers/' . rawurlencode($transferId));
    }

    public function agentClaim(string $code): array
    {
        return $this->json('GET', '/auth/agent/claims/' . rawurlencode($code));
    }

    public function decideAgentClaim(string $code, bool $approve, ?array $scopes = null, ?string $projectId = null): array
    {
        return $this->json('POST', '/auth/agent/claims/' . rawurlencode($code) . '/decision', ['approve' => $approve]
            + ($scopes === null ? [] : ['scopes' => $scopes])
            + ($projectId === null ? [] : ['project_id' => $projectId]));
    }

    public static function registerAgent(array $input = [], ?string $baseUrl = null, ?callable $transport = null): array
    {
        return self::publicRequest('POST', '/auth/agent', $input === [] ? new \stdClass() : $input, $baseUrl, $transport);
    }

    public static function exchangeAgentClaim(string $claimToken, ?string $baseUrl = null, ?callable $transport = null): array
    {
        return self::publicRequest('POST', '/auth/agent/token', ['claim_token' => $claimToken], $baseUrl, $transport);
    }

    public static function waitForAgentKey(array $registration, ?string $baseUrl = null, ?callable $transport = null, ?callable $sleeper = null): array
    {
        $interval = max((float) ($registration['interval'] ?? 1), 1.0);
        $waited = 0.0;
        $sleeper ??= static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
        while (true) {
            try {
                return self::exchangeAgentClaim($registration['claim_token'], $baseUrl, $transport);
            } catch (ComputersError $error) {
                if ($error->errorCode === ComputersError::SLOW_DOWN) {
                    $interval += 5.0;
                } elseif ($error->errorCode !== ComputersError::AUTHORIZATION_PENDING) {
                    throw $error;
                }
            }
            if ($waited + $interval > (float) ($registration['expires_in'] ?? 900)) {
                throw new ComputersError('the owner did not decide before the claim expired', 400, ComputersError::EXPIRED_TOKEN);
            }
            $sleeper($interval);
            $waited += $interval;
        }
    }

    public function readFile(string $computerId, string $path): string
    {
        return $this->send('GET', $this->path($computerId) . '/files' . $this->query(['path' => $path]), null, ['Accept: application/octet-stream'])['body'];
    }

    public function writeFile(string $computerId, string $path, string $content, ?int $mode = null): void
    {
        $this->send('PUT', $this->path($computerId) . '/files' . $this->query(['path' => $path, 'mode' => $mode]), $content, ['Content-Type: application/octet-stream']);
    }

    public function listFiles(string $computerId, string $path): array
    {
        return $this->json('GET', $this->path($computerId) . '/files/list' . $this->query(['path' => $path]));
    }

    public function remove(string $computerId, string $path, bool $recursive = false): void
    {
        $this->send('DELETE', $this->path($computerId) . '/files' . $this->query(['path' => $path, 'recursive' => $recursive ? 'true' : null]), null, []);
    }

    public function mkdir(string $computerId, string $path, bool $parents = false): void
    {
        $this->json('POST', $this->path($computerId) . '/files/mkdir', ['path' => $path] + ($parents ? ['parents' => true] : []));
    }

    public function publishPort(string $computerId, int $port, string $visibility = 'private'): array
    {
        return $this->json('POST', $this->path($computerId) . '/ports', ['port' => $port, 'visibility' => $visibility]);
    }

    public function unpublishPort(string $computerId, int $port): void
    {
        $this->json('DELETE', $this->path($computerId) . '/ports/' . $port);
    }

    public function act(string $computerId, array $actions, string $actor = 'agent', ?string $stepId = null, ?string $task = null, ?string $nextStep = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/actions', ['actor' => $actor, 'step_id' => $stepId ?? $this->uuid(), 'actions' => $actions]
            + ($task === null ? [] : ['task' => $task])
            + ($nextStep === null ? [] : ['next_step' => $nextStep]));
    }

    public function click(string $computerId, int $x, int $y, array $options = []): array
    {
        return $this->one($computerId, ['type' => 'click', 'x' => $x, 'y' => $y] + $options);
    }

    public function type(string $computerId, string $text, array $options = []): array
    {
        return $this->one($computerId, ['type' => 'type', 'text' => $text] + $options);
    }

    public function key(string $computerId, string|array $chords, array $options = []): array
    {
        return $this->one($computerId, ['type' => 'key', 'keys' => (array) $chords] + $options);
    }

    public function scroll(string $computerId, int $x, int $y, int $dx = 0, int $dy = 0, array $options = []): array
    {
        return $this->one($computerId, ['type' => 'scroll', 'x' => $x, 'y' => $y, 'scroll_x' => $dx, 'scroll_y' => $dy] + $options);
    }

    public function drag(string $computerId, array $path, array $options = []): array
    {
        return $this->one($computerId, ['type' => 'drag', 'path' => $path] + $options);
    }

    public function openUrl(string $computerId, string $url): array
    {
        return $this->one($computerId, ['type' => 'open_url', 'url' => $url]);
    }

    public function fillLogin(string $computerId, string $login, bool $submit = false): array
    {
        return $this->one($computerId, ['type' => 'fill_login', 'login' => $login, 'submit' => $submit]);
    }

    public function screenshot(string $computerId, array $options = []): array
    {
        return $this->json('GET', $this->path($computerId) . '/screenshot' . $this->query($options));
    }

    public function takeOver(string $computerId): array
    {
        return $this->json('POST', $this->path($computerId) . '/take-over');
    }

    public function handBack(string $computerId): array
    {
        return $this->json('POST', $this->path($computerId) . '/hand-back');
    }

    public function steps(string $computerId, array $filters = []): array
    {
        return $this->json('GET', $this->path($computerId) . '/steps' . $this->query($filters));
    }

    public function downloadRecording(string $computerId, string $recordingId): string
    {
        return $this->send('GET', $this->path($computerId) . '/recordings/' . rawurlencode($recordingId), null, ['Accept: video/webm'])['body'];
    }

    public function processes(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/processes');
    }

    public function logs(string $computerId, array $filters = []): array
    {
        return $this->json('GET', $this->path($computerId) . '/logs' . $this->query($filters));
    }

    public function pauseAgent(string $computerId): array
    {
        return $this->json('POST', $this->path($computerId) . '/pause-agent');
    }

    public function resumeAgent(string $computerId): array
    {
        return $this->json('POST', $this->path($computerId) . '/resume-agent');
    }

    public function usage(string $projectId, array $filters = []): array
    {
        return $this->json('GET', '/computers/usage' . $this->query(['project_id' => $projectId] + $filters));
    }

    public function pricing(string $projectId, ?string $currency = null): array
    {
        return $this->json('GET', '/computers/pricing' . $this->query(['project_id' => $projectId, 'currency' => $currency]));
    }

    public function publicPricing(): array
    {
        return self::fetchPublicPricing($this->baseUrl, $this->transport);
    }

    public static function fetchPublicPricing(?string $baseUrl = null, ?callable $transport = null): array
    {
        return self::publicRequest('GET', '/computers/public-pricing', null, $baseUrl, $transport);
    }

    private static function publicRequest(string $method, string $path, array|\stdClass|null $body, ?string $baseUrl, ?callable $transport): array
    {
        $headers = ['Accept: application/json', 'User-Agent: StackShift-PHP/1.0'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $response = ($transport ?? [self::class, 'curlTransport'])($method, rtrim($baseUrl ?? self::BASE_URL, '/') . $path, $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        self::failOnError($response);
        $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) && array_key_exists('success', $decoded) && array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
    }

    private function stream(string $method, string $path, array $headers, ?string $body, callable $onMessage): void
    {
        $buffer = '';
        $raw = '';
        $stopped = false;
        $status = ($this->streamer)($method, $this->url($path), $this->headers($headers), function (string $chunk) use (&$buffer, &$raw, &$stopped, $onMessage): bool {
            if ($stopped) {
                return false;
            }
            if (strlen($raw) < 65536) {
                $raw .= $chunk;
            }
            $buffer = str_replace("\r\n", "\n", $buffer . $chunk);
            while (($boundary = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $boundary);
                $buffer = substr($buffer, $boundary + 2);
                $message = ['event' => '', 'id' => ''];
                $data = [];
                foreach (explode("\n", $block) as $line) {
                    if (str_starts_with($line, 'data:')) {
                        $data[] = ltrim(substr($line, 5), ' ');
                    } elseif (str_starts_with($line, 'event:')) {
                        $message['event'] = ltrim(substr($line, 6), ' ');
                    } elseif (str_starts_with($line, 'id:')) {
                        $message['id'] = ltrim(substr($line, 3), ' ');
                    }
                }
                $message['data'] = implode("\n", $data);
                if ($message['data'] === '' && $message['event'] !== 'end') {
                    continue;
                }
                if ($onMessage($message) === false) {
                    $stopped = true;
                    return false;
                }
            }
            return true;
        }, $body);
        if (!$stopped) {
            self::failOnError(['status' => $status, 'body' => $raw]);
        }
    }

    public function ciOverview(string $projectId): array
    {
        return $this->json('GET', '/computers/ci' . $this->query(['project_id' => $projectId]));
    }

    public function ciLabels(string $projectId): array
    {
        return $this->ciOverview($projectId)['labels'];
    }

    public function ciJobs(string $projectId, ?int $limit = null): array
    {
        return $this->json('GET', '/computers/ci/jobs' . $this->query(['project_id' => $projectId, 'limit' => $limit]))['items'];
    }

    public function ciConnect(string $projectId, int $installationId): array
    {
        return $this->json('POST', '/computers/ci/connections', ['project_id' => $projectId, 'installation_id' => $installationId]);
    }

    public function ciDisconnect(string $connectionId): void
    {
        $this->json('DELETE', '/computers/ci/connections/' . rawurlencode($connectionId));
    }

    public function ciConnectCircleCI(string $projectId, string $resourceClass, string $size, string $apiToken, ?string $snapshotName = null, ?int $maxConcurrentJobs = null): array
    {
        $body = ['project_id' => $projectId, 'resource_class' => $resourceClass, 'size' => $size, 'api_token' => $apiToken];
        if ($snapshotName !== null) {
            $body['snapshot_name'] = $snapshotName;
        }
        if ($maxConcurrentJobs !== null) {
            $body['max_concurrent_jobs'] = $maxConcurrentJobs;
        }
        return $this->json('POST', '/computers/ci/circleci/connections', $body);
    }

    public function ciDisconnectCircleCI(string $connectionId): void
    {
        $this->json('DELETE', '/computers/ci/circleci/connections/' . rawurlencode($connectionId));
    }

    public function regions(string $projectId): array
    {
        return $this->json('GET', '/computers/regions' . $this->query(['project_id' => $projectId]));
    }

    public function settings(string $projectId): array
    {
        return $this->json('GET', '/computers/settings' . $this->query(['project_id' => $projectId]));
    }

    public function saveSettings(string $projectId, array $changes): array
    {
        return $this->json('PUT', '/computers/settings' . $this->query(['project_id' => $projectId]), $changes);
    }

    public function system(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/system');
    }

    public function listWindows(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/windows');
    }

    public function setTask(string $computerId, ?string $task = null, ?string $nextStep = null): array
    {
        return $this->json('PUT', $this->path($computerId) . '/task', ($task === null ? [] : ['task' => $task]) + ($nextStep === null ? [] : ['next_step' => $nextStep]));
    }

    public function clearTask(string $computerId): void
    {
        $this->json('DELETE', $this->path($computerId) . '/task');
    }

    public function setup(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/setup');
    }

    public function startSetup(string $computerId, array $input, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($computerId) . '/setup', $input, $this->idempotency($idempotencyKey));
    }

    public function importImage(array $input, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', '/computers/images/import', $input, $this->idempotency($idempotencyKey));
    }

    public function recordings(string $computerId): array
    {
        return $this->json('GET', $this->path($computerId) . '/recordings');
    }

    public function askOwner(string $computerId, string $question, ?string $details = null, array $options = []): array
    {
        return $this->json('POST', $this->path($computerId) . '/approvals', ['question' => $question]
            + ($details === null ? [] : ['details' => $details])
            + array_intersect_key($options, array_flip(['kind', 'page_url', 'next_step'])));
    }

    public function approvals(string $computerId, ?string $status = null): array
    {
        return $this->json('GET', $this->path($computerId) . '/approvals' . $this->query(['status' => $status]));
    }

    public function decideApproval(string $approvalId, bool $approved): array
    {
        return $this->json('POST', '/computers/approvals/' . rawurlencode($approvalId) . '/decision', ['approved' => $approved]);
    }

    public function approval(string $approvalId): array
    {
        return $this->json('GET', '/computers/approvals/' . rawurlencode($approvalId));
    }

    public function waitForApproval(string $approvalId, float $timeout = 600.0, float $interval = 2.0): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $approval = $this->approval($approvalId);
            if ($approval['status'] !== 'pending' || microtime(true) + $interval > $deadline) {
                return $approval;
            }
            usleep((int) ($interval * 1_000_000));
        }
    }

    public function openSession(string $computerId, string $kind): array
    {
        return $this->json('POST', $this->path($computerId) . '/sessions', ['kind' => $kind]);
    }

    public function cdpUrl(string $computerId): string
    {
        return $this->socketUrl($this->openSession($computerId, 'cdp')['url']);
    }

    public function liveUrl(string $computerId): string
    {
        return $this->socketUrl($this->openSession($computerId, 'live')['url']);
    }

    public function viewLink(string $computerId): string
    {
        return $this->socketUrl($this->openSession($computerId, 'view_link')['url']);
    }

    public function terminalUrl(string $computerId, ?int $rows = null, ?int $columns = null): string
    {
        return $this->socketUrl($this->openSession($computerId, 'terminal')['url'], $rows, $columns);
    }

    public function socketUrl(string $url, ?int $rows = null, ?int $columns = null): string
    {
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $base = parse_url($this->baseUrl);
            $url = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . '/' . ltrim($url, '/');
        }
        $url = preg_replace(['#^https://#i', '#^http://#i'], ['wss://', 'ws://'], $url);
        if ($rows !== null && $columns !== null) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['rows' => $rows, 'columns' => $columns]);
        }
        return $url;
    }

    /** @param callable(array): bool $handler return false to stop */
    public function events(string $computerId, callable $handler, ?int $afterSeq = null, bool $reconnect = true): void
    {
        $last = $afterSeq;
        while (true) {
            $buffer = '';
            $stop = false;
            $headers = $this->headers(['Accept: text/event-stream'] + ($last === null ? [] : [1 => 'Last-Event-ID: ' . $last]));
            $status = ($this->streamer)('GET', $this->url($this->path($computerId) . '/events' . $this->query(['after_seq' => $last])), $headers, function (string $chunk) use (&$buffer, &$last, &$stop, $handler): bool {
                $buffer .= $chunk;
                while (($boundary = strpos($buffer, "\n\n")) !== false) {
                    $block = substr($buffer, 0, $boundary);
                    $buffer = substr($buffer, $boundary + 2);
                    $data = [];
                    foreach (explode("\n", $block) as $line) {
                        if (str_starts_with($line, 'data:')) {
                            $data[] = ltrim(substr($line, 5), ' ');
                        }
                    }
                    if ($data !== []) {
                        $event = json_decode(implode("\n", $data), true, 512, JSON_THROW_ON_ERROR);
                        $last = $event['seq'];
                        if ($handler($event) === false) {
                            $stop = true;
                            return false;
                        }
                    }
                }
                return true;
            });
            if ($stop) {
                return;
            }
            if ($status >= 400) {
                throw new ComputersError('computer event stream failed', $status);
            }
            if (!$reconnect) {
                return;
            }
            sleep(1);
        }
    }

    public function createKey(string $projectId, string $name, ?array $limits = null, ?array $scopes = null): array
    {
        return $this->json('POST', '/computers/keys', ['project_id' => $projectId, 'name' => $name] + ($limits === null ? [] : ['limits' => $limits]) + ($scopes === null ? [] : ['scopes' => $scopes]));
    }

    public function listKeys(string $projectId): array
    {
        return $this->json('GET', '/computers/keys' . $this->query(['project_id' => $projectId]));
    }

    public function revokeKey(string $keyId): void
    {
        $this->json('DELETE', '/computers/keys/' . rawurlencode($keyId));
    }

    private function one(string $computerId, array $action): array
    {
        $note = array_intersect_key($action, ['task' => true, 'next_step' => true]);
        $action = array_diff_key($action, $note);
        $result = $this->act($computerId, [$action], 'agent', null, $note['task'] ?? null, $note['next_step'] ?? null)['results'][0] ?? null;
        if ($result === null) {
            throw new RuntimeException('computer returned no action result');
        }
        if (!$result['ok']) {
            throw new ComputersError($result['error']['message'] ?? 'computer action ' . $result['type'] . ' failed', 200, $result['error']['code'] ?? null);
        }
        return $result;
    }

    private function path(string $computerId): string
    {
        return '/computers/' . rawurlencode($computerId);
    }

    private function query(array $values): string
    {
        $present = array_filter($values, static fn ($value) => $value !== null && $value !== '');
        return $present === [] ? '' : '?' . http_build_query($present);
    }

    private function confirmDelete(string $value): array
    {
        return ['X-StackShift-Confirm-Delete: ' . $value];
    }

    private function idempotency(?string $key): array
    {
        return ['Idempotency-Key: ' . ($key ?? $this->uuid())];
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/') . $path;
    }

    private function headers(array $extra): array
    {
        return array_merge(['Authorization: Bearer ' . $this->apiKey, 'User-Agent: StackShift-PHP/1.0'], $extra);
    }

    private function json(string $method, string $path, ?array $body = null, array $headers = []): mixed
    {
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $response = $this->send($method, $path, $body === null ? null : ($body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR)), $headers);
        return $response['body'] === '' ? null : json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{status: int, body: string} */
    private function send(string $method, string $path, ?string $body, array $headers): array
    {
        $response = ($this->transport)($method, $this->url($path), $this->headers($headers), $body);
        self::failOnError($response);
        return $response;
    }

    private static function failOnError(array $response): void
    {
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return;
        }
        $decoded = json_decode($response['body'], true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        throw new ComputersError(
            is_array($error) ? ($error['message'] ?? 'request failed') : "StackShift API request failed with {$response['status']}",
            $response['status'],
            is_array($error) ? ($error['code'] ?? null) : null,
            is_array($error) && ($error['retryable'] ?? false),
        );
    }

    private static function curlTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 0,
        ]);
        $raw = curl_exec($handle);
        if ($raw === false) {
            throw new RuntimeException(curl_error($handle));
        }
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return ['status' => $status, 'body' => (string) $raw];
    }

    private function curlStream(string $method, string $url, array $headers, callable $onChunk, ?string $body = null): int
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body, CURLOPT_TIMEOUT => 0,
            CURLOPT_WRITEFUNCTION => static fn ($h, string $chunk): int => $onChunk($chunk) ? strlen($chunk) : 0,
        ]);
        curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return $status;
    }
}
