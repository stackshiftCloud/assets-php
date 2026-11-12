<?php

declare(strict_types=1);

namespace StackShift;

use RuntimeException;

final class TeamsClient
{
    private const LONG_POLL_SECONDS = 25;

    /** @var callable(string, string, array<int, string>, ?string): array{status: int, body: string} */
    private $transport;

    /** @var callable(string, string, array<int, string>, callable(string): bool): int */
    private $streamer;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.stackshift.cloud/api/v1',
        ?callable $transport = null,
        ?callable $streamer = null,
    ) {
        if (trim($apiKey) === '') {
            throw new RuntimeException('StackShift SDK requires an API key');
        }
        $this->transport = $transport ?? [$this, 'curlTransport'];
        $this->streamer = $streamer ?? [$this, 'curlStream'];
    }

    public function create(array $input, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', '/computers/teams', $input, $this->idempotency($idempotencyKey));
    }

    public function list(string $projectId, array $filters = []): array
    {
        return $this->json('GET', '/computers/teams' . $this->query(['project_id' => $projectId] + $filters));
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

    public function get(string $teamId): array
    {
        return $this->json('GET', $this->path($teamId));
    }

    public function update(string $teamId, array $changes): array
    {
        return $this->json('PATCH', $this->path($teamId), $changes);
    }

    public function delete(string $teamId): array
    {
        return $this->json('DELETE', $this->path($teamId), null, ['X-StackShift-Confirm-Delete: ' . $teamId]);
    }

    public function pause(string $teamId): array
    {
        return $this->json('POST', $this->path($teamId) . '/pause');
    }

    public function resume(string $teamId): array
    {
        return $this->json('POST', $this->path($teamId) . '/resume');
    }

    public function addMember(string $teamId, array $member, ?string $idempotencyKey = null): array
    {
        return $this->json('POST', $this->path($teamId) . '/members', $member, $this->idempotency($idempotencyKey));
    }

    public function removeMember(string $teamId, string $memberId, bool $keepComputer = false): void
    {
        $this->json('DELETE', $this->path($teamId) . '/members/' . rawurlencode($memberId) . $this->query(['keep_computer' => $keepComputer ? 'true' : null]));
    }

    public function sendMessage(string $teamId, string $text, array $options = []): array
    {
        return $this->json('POST', $this->path($teamId) . '/messages', ['text' => $text] + array_intersect_key($options, array_flip(['to', 'file', 'as_member'])));
    }

    public function listMessages(string $teamId, array $filters = []): array
    {
        return $this->json('GET', $this->path($teamId) . '/messages' . $this->query(array_intersect_key($filters, array_flip(['after_seq', 'limit', 'wait']))));
    }

    public function waitForMessages(string $teamId, int $afterSeq = 0, float $timeout = 0.0): array
    {
        $deadline = $timeout > 0 ? microtime(true) + $timeout : null;
        while (true) {
            $wait = self::LONG_POLL_SECONDS;
            if ($deadline !== null) {
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < 1) {
                    return ['items' => [], 'next_seq' => $afterSeq, 'has_more' => false];
                }
                $wait = min($wait, $remaining);
            }
            $page = $this->listMessages($teamId, ['after_seq' => $afterSeq, 'wait' => $wait]);
            if ($page['items'] !== []) {
                return $page;
            }
            $afterSeq = max($afterSeq, $page['next_seq'] ?? $afterSeq);
        }
    }

    /** @param callable(array): bool $handler return false to stop */
    public function streamMessages(string $teamId, callable $handler, ?int $afterSeq = null, bool $reconnect = true): void
    {
        $last = $afterSeq;
        while (true) {
            $buffer = '';
            $stop = false;
            $headers = $this->headers(['Accept: text/event-stream'] + ($last === null ? [] : [1 => 'Last-Event-ID: ' . $last]));
            $status = ($this->streamer)('GET', $this->url($this->path($teamId) . '/messages/stream' . $this->query(['after_seq' => $last])), $headers, function (string $chunk) use (&$buffer, &$last, &$stop, $handler): bool {
                $buffer .= $chunk;
                while (($boundary = strpos($buffer, "\n\n")) !== false) {
                    $block = substr($buffer, 0, $boundary);
                    $buffer = substr($buffer, $boundary + 2);
                    $name = '';
                    $data = [];
                    foreach (explode("\n", $block) as $line) {
                        if (str_starts_with($line, 'event:')) {
                            $name = trim(substr($line, 6));
                        } elseif (str_starts_with($line, 'data:')) {
                            $data[] = ltrim(substr($line, 5), ' ');
                        }
                    }
                    if ($data !== [] && ($name === '' || $name === 'message')) {
                        $message = json_decode(implode("\n", $data), true, 512, JSON_THROW_ON_ERROR);
                        $last = $message['seq'];
                        if ($handler($message) === false) {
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
                throw new ComputersError('team message stream failed', $status);
            }
            if (!$reconnect) {
                return;
            }
            sleep(1);
        }
    }

    public function files(string $teamId, string $path = '/shared'): array
    {
        return $this->json('GET', $this->path($teamId) . '/files' . $this->query(['path' => $path]));
    }

    public function network(string $teamId): array
    {
        return $this->json('GET', $this->path($teamId) . '/network');
    }

    public function activity(string $teamId): array
    {
        return $this->json('GET', $this->path($teamId) . '/activity');
    }

    private function path(string $teamId): string
    {
        return '/computers/teams/' . rawurlencode($teamId);
    }

    private function query(array $values): string
    {
        $present = array_filter($values, static fn ($value) => $value !== null && $value !== '');
        return $present === [] ? '' : '?' . http_build_query($present);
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
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $decoded = json_decode($response['body'], true);
            $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
            throw new ComputersError(
                is_array($error) ? ($error['message'] ?? 'request failed') : "StackShift API request failed with {$response['status']}",
                $response['status'],
                is_array($error) ? ($error['code'] ?? null) : null,
                is_array($error) && ($error['retryable'] ?? false),
            );
        }
        return $response;
    }

    private function curlTransport(string $method, string $url, array $headers, ?string $body): array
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

    private function curlStream(string $method, string $url, array $headers, callable $onChunk): int
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 0,
            CURLOPT_WRITEFUNCTION => static fn ($h, string $chunk): int => $onChunk($chunk) ? strlen($chunk) : 0,
        ]);
        curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return $status;
    }
}
