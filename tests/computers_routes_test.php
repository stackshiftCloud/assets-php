<?php

declare(strict_types=1);

require __DIR__ . '/../src/ComputersError.php';
require __DIR__ . '/../src/ComputersClient.php';
require __DIR__ . '/../src/TeamsClient.php';

use StackShift\ComputersClient;
use StackShift\TeamsClient;

function guard(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Computers route coverage failed: ' . $message);
    }
}

$manifest = json_decode((string) file_get_contents(__DIR__ . '/computers-routes.json'), true, 512, JSON_THROW_ON_ERROR);

const P = '3f0c6a52-7d1e-4f53-9a3c-0d2b7f8e1a44';
const C = '11111111-1111-4111-8111-111111111111';
const S = '22222222-2222-4222-8222-222222222222';
const A = '33333333-3333-4333-8333-333333333333';
const K = '44444444-4444-4444-8444-444444444444';
const T = '55555555-5555-4555-8555-555555555555';
$size = ['vcpus' => 2, 'memory_bytes' => 4294967296, 'disk_bytes' => 21474836480];

$requests = [];
$record = static function (string $method, string $url, array $rawHeaders) use (&$requests): void {
    $headers = [];
    foreach ($rawHeaders as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $headers[strtolower($name)] = $value;
    }
    $requests[] = ['method' => $method, 'path' => preg_replace('#^/api/v1#', '', parse_url($url)['path']), 'headers' => $headers];
};
$transport = static function (string $method, string $url, array $headers, ?string $body) use ($record): array {
    $record($method, $url, $headers);
    return ['status' => 200, 'body' => '{"items":[],"conversations":[],"labels":[],"providers":[],"fanouts":[],"turns":[]}'];
};
$streamer = static function (string $method, string $url, array $headers, callable $onChunk, ?string $body = null) use ($record): int {
    $record($method, $url, $headers);
    $onChunk("id: 1\nevent: exit\ndata: {\"seq\":1}\n\nevent: end\ndata: {\"seq\":1}\n\n");
    return 200;
};
$c = new ComputersClient('csk_guard', 'https://api.stackshift.cloud/api/v1', $transport, $streamer);
$base = 'https://api.stackshift.cloud/api/v1';
$t = new TeamsClient('csk_guard', $base, $transport, $streamer);

$calls = [
    'ensureComputerProject' => fn () => $c->ensureProject(),
    'listComputerTemplates' => fn () => $c->templates(P),
    'listComputers' => fn () => $c->list(P),
    'createComputer' => fn () => $c->createRaw(['project_id' => P, 'name' => 'n', 'template' => 'coding', 'size' => $size]),
    'getComputer' => fn () => $c->get(C),
    'updateComputer' => fn () => $c->update(C, ['name' => 'x']),
    'deleteComputer' => fn () => $c->delete(C),
    'forkComputer' => fn () => $c->fork(C, 1),
    'pauseComputer' => fn () => $c->pause(C),
    'resumeComputer' => fn () => $c->resume(C),
    'restoreComputer' => fn () => $c->restore(C, S),
    'createComputerSnapshot' => fn () => $c->snapshot(C, 's', 'disk'),
    'listComputerSnapshots' => fn () => $c->listSnapshots(P),
    'deleteComputerSnapshot' => fn () => $c->deleteSnapshot(S),
    'execComputer' => fn () => $c->exec(C, ['shell' => 'ls']),
    'sendComputerCommandStdin' => fn () => $c->sendStdin(C, 'cmd1', 'input'),
    'listComputerCommandHistory' => fn () => $c->history(C),
    'getComputerCommand' => fn () => $c->command(C, 'last'),
    'listComputerJobs' => fn () => $c->jobs(C),
    'getComputerJobLogs' => fn () => $c->jobLogs(C, 'job1'),
    'waitComputerJob' => fn () => $c->waitJob(C, 'job1'),
    'killComputerJob' => fn () => $c->killJob(C, 'job1'),
    'readComputerFile' => fn () => $c->readFile(C, 'a.txt'),
    'writeComputerFile' => fn () => $c->writeFile(C, 'a.txt', 'x'),
    'removeComputerFile' => fn () => $c->remove(C, 'a.txt'),
    'listComputerFiles' => fn () => $c->listFiles(C, '.'),
    'makeComputerFolder' => fn () => $c->mkdir(C, 'dir'),
    'getComputerSetup' => fn () => $c->setup(C),
    'startComputerSetup' => fn () => $c->startSetup(C, ['script' => ['content' => 'true']]),
    'importComputerImage' => fn () => $c->importImage(['project_id' => P, 'image' => 'node:22', 'name' => 'n']),
    'startComputerUpload' => fn () => $c->startUpload(C, ['path' => 'a', 'size_bytes' => 1, 'sha256' => 'x']),
    'completeComputerUpload' => fn () => $c->completeUpload(C, S, 'u', []),
    'resumeComputerUpload' => fn () => $c->resumeUpload(C, S, 'u', []),
    'startComputerDownload' => fn () => $c->startDownload(C, 'a'),
    'getComputerTransfer' => fn () => $c->transfer(C, S),
    'publishComputerPort' => fn () => $c->publishPort(C, 3000),
    'unpublishComputerPort' => fn () => $c->unpublishPort(C, 3000),
    'actComputer' => fn () => $c->act(C, []),
    'screenshotComputer' => fn () => $c->screenshot(C),
    'takeOverComputer' => fn () => $c->takeOver(C),
    'handBackComputer' => fn () => $c->handBack(C),
    'listComputerSteps' => fn () => $c->steps(C),
    'listComputerRecordings' => fn () => $c->recordings(C),
    'listComputerApprovals' => fn () => $c->approvals(C),
    'askComputerOwner' => fn () => $c->askOwner(C, 'q'),
    'getComputerApproval' => fn () => $c->approval(A),
    'decideComputerApproval' => fn () => $c->decideApproval(A, true),
    'pauseComputerAgent' => fn () => $c->pauseAgent(C),
    'resumeComputerAgent' => fn () => $c->resumeAgent(C),
    'listComputerProcesses' => fn () => $c->processes(C),
    'downloadComputerRecording' => fn () => $c->downloadRecording(C, 'r1'),
    'listComputerLogs' => fn () => $c->logs(C),
    'getComputerUsage' => fn () => $c->usage(P),
    'getComputerPricing' => fn () => $c->pricing(P),
    'getComputerPublicPricing' => ['public' => fn () => ComputersClient::fetchPublicPricing($base, $transport)],
    'listComputerRegions' => fn () => $c->regions(P),
    'getComputerSettings' => fn () => $c->settings(P),
    'saveComputerSettings' => fn () => $c->saveSettings(P, ['default_recording' => true]),
    'getComputerCI' => fn () => $c->ciOverview(P),
    'connectComputerCircleCI' => fn () => $c->ciConnectCircleCI(P, 'a/b', 'small', 'a'),
    'disconnectComputerCircleCI' => fn () => $c->ciDisconnectCircleCI(K),
    'listComputerCIJobs' => fn () => $c->ciJobs(P),
    'connectComputerCI' => fn () => $c->ciConnect(P, 1),
    'disconnectComputerCI' => fn () => $c->ciDisconnect(K),
    'openComputerSession' => fn () => $c->openSession(C, 'live'),
    'streamComputerEvents' => fn () => $c->events(C, static fn () => true, null, false),
    'promptComputerAgent' => fn () => $c->promptAgent(C, ['prompt' => 'hi']),
    'listComputerAgentProviders' => fn () => $c->agentProviders(C),
    'listComputerAgentModels' => fn () => $c->agentModels(C),
    'getComputerAgentResult' => fn () => $c->agentResult(C, 'conv1'),
    'listComputerAgentTurns' => fn () => $c->agentTurns(C),
    'listComputerAgentFanouts' => fn () => $c->agentFanouts(C),
    'getComputerAgentFanout' => fn () => $c->agentFanout(C, 'fan1'),
    'keepComputerAgentFork' => fn () => $c->keepAgentFork(C, 'fan1', S),
    'listComputerAgentConversations' => fn () => $c->agentConversations(C),
    'streamComputerAgentEvents' => fn () => $c->agentEvents(C, 'conv1'),
    'steerComputerAgent' => fn () => $c->steerAgent(C, 'conv1', 'go'),
    'interruptComputerAgent' => fn () => $c->interruptAgent(C, 'conv1'),
    'listComputerActivityLeases' => fn () => $c->activityLeases(C),
    'putComputerActivityLease' => fn () => $c->putActivityLease(C, 'task1', 60),
    'releaseComputerActivityLease' => fn () => $c->releaseActivityLease(C, 'task1'),
    'getComputerLimits' => fn () => $c->limits(C),
    'getComputerSystem' => fn () => $c->system(C),
    'listComputerWindows' => fn () => $c->listWindows(C),
    'setComputerTask' => fn () => $c->setTask(C, 't'),
    'clearComputerTask' => fn () => $c->clearTask(C),
    'getComputerMetrics' => fn () => $c->metrics(C),
    'createComputerSSHToken' => fn () => $c->createSshToken(C),
    'revokeComputerSSHTokens' => fn () => $c->revokeSshTokens(C),
    'createComputerSSHCertificate' => fn () => $c->sshCertificate(C, 'ssh-ed25519 AAAA'),
    'listComputerKeys' => fn () => $c->listKeys(P),
    'createComputerKey' => fn () => $c->createKey(P, 'k'),
    'revokeComputerKey' => fn () => $c->revokeKey(K),
    'registerComputerAgent' => ['public' => fn () => ComputersClient::registerAgent(['name' => 'agent'], $base, $transport)],
    'exchangeComputerAgentClaim' => ['public' => fn () => ComputersClient::exchangeAgentClaim('claim', $base, $transport)],
    'getComputerAgentClaim' => fn () => $c->agentClaim('KFXR-7Q2M'),
    'decideComputerAgentClaim' => fn () => $c->decideAgentClaim('KFXR-7Q2M', true),
    'listComputerTeams' => fn () => $t->list(P),
    'createComputerTeam' => fn () => $t->create(['project_id' => P, 'name' => 'n', 'job' => 'j', 'members' => [['name' => 'a', 'agent' => 'codex']]]),
    'getComputerTeam' => fn () => $t->get(T),
    'updateComputerTeam' => fn () => $t->update(T, ['job' => 'x']),
    'deleteComputerTeam' => fn () => $t->delete(T),
    'pauseComputerTeam' => fn () => $t->pause(T),
    'resumeComputerTeam' => fn () => $t->resume(T),
    'addComputerTeamMember' => fn () => $t->addMember(T, ['name' => 'a', 'agent' => 'codex']),
    'removeComputerTeamMember' => fn () => $t->removeMember(T, C),
    'listComputerTeamMessages' => fn () => $t->listMessages(T),
    'sendComputerTeamMessage' => fn () => $t->sendMessage(T, 'hi'),
    'streamComputerTeamMessages' => fn () => $t->streamMessages(T, static fn () => true, null, false),
    'listComputerTeamFiles' => fn () => $t->files(T),
    'getComputerTeamNetwork' => fn () => $t->network(T),
    'getComputerTeamActivity' => fn () => $t->activity(T),
];

$operations = array_column($manifest['routes'], 'operationId');
$uncovered = array_values(array_diff($operations, array_keys($calls)));
guard($uncovered === [], 'OpenAPI routes with no SDK method: ' . implode(', ', $uncovered));
$stale = array_values(array_diff(array_keys($calls), $operations));
guard($stale === [], 'guard entries for routes that no longer exist: ' . implode(', ', $stale));

$pattern = static fn (string $path): string => '#^' . preg_replace('#\\\\\{[^}]+\\\\\}#', '[^/]+', preg_quote($path, '#')) . '$#';

foreach ($manifest['routes'] as $route) {
    $call = $calls[$route['operationId']];
    $public = is_array($call);
    $run = $public ? $call['public'] : $call;
    $before = count($requests);
    $run();
    $sent = array_slice($requests, $before);
    $hit = null;
    foreach ($sent as $request) {
        if ($request['method'] === $route['method'] && preg_match($pattern($route['path']), $request['path']) === 1) {
            $hit = $request;
            break;
        }
    }
    guard($hit !== null, "{$route['operationId']} did not send {$route['method']} {$route['path']}; sent " . json_encode(array_map(static fn ($r) => $r['method'] . ' ' . $r['path'], $sent)));
    if ($public) {
        guard(!isset($hit['headers']['authorization']), "{$route['operationId']} must not send the API key");
    }
}

$openapi = __DIR__ . '/../../../stackshift_server/openapi/computers.yaml';
if (is_file($openapi)) {
    $known = [];
    foreach ($manifest['routes'] as $route) {
        $known[$route['method'] . ' ' . $route['path']] = true;
    }
    $skipped = array_column($manifest['excluded'], 'path');
    $path = null;
    $missing = [];
    foreach (explode("\n", (string) file_get_contents($openapi)) as $line) {
        if (preg_match('#^  (/\S*):\s*$#', $line, $match)) {
            $path = $match[1];
        }
        if ($path !== null && preg_match('#^    (get|post|put|patch|delete):\s*$#', $line, $match) && !in_array($path, $skipped, true) && !isset($known[strtoupper($match[1]) . ' ' . $path])) {
            $missing[] = strtoupper($match[1]) . ' ' . $path;
        }
    }
    guard($missing === [], 'computers-routes.json is stale: run python3 packages/computers-routes.py; missing ' . implode(', ', $missing));
}

echo "Computers SDK route coverage passed\n";
