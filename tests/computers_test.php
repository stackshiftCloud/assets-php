<?php

declare(strict_types=1);

require __DIR__ . '/../src/ComputersError.php';
require __DIR__ . '/../src/ComputersClient.php';
require __DIR__ . '/computers_fixture.php';

use StackShift\ComputersClient;
use StackShift\ComputersError;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Computers SDK contract failed: ' . $message);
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
$mock = new ComputersMock(polls: 2);
$client = new ComputersClient('csk_fixture', 'https://api.stackshift.cloud/api/v1', $mock, [$mock, 'stream']);
$last = static fn () => $mock->calls[array_key_last($mock->calls)];

check($client->templates($project)[0]['slug'] === 'agent-desktop', 'templates');
$computer = $client->create($project, 'agent-desktop', ['vcpus' => 4, 'memory_gb' => 8, 'idempotency_key' => 'create-1', 'interval' => 0.0]);
$create = array_values(array_filter($mock->calls, static fn ($c) => $c['method'] === 'POST' && $c['path'] === '/computers'))[0];
check($create['headers']['idempotency-key'] === 'create-1', 'create idempotency key');
check($create['body']['size'] === ['vcpus' => 4, 'memory_bytes' => 8 * 1073741824, 'disk_bytes' => 20 * 1073741824], 'create size');
check($computer['state'] === 'running', 'create waits for running');
check($client->createRaw($create['body'], 'create-1')['replayed'] === true, 'replayed create');
$id = $computer['id'];

check($client->shell($id, 'npm test', ['cwd' => '/workspace/app'])['stdout'] === 'ran npm test', 'shell');
check($last()['body'] === ['shell' => 'npm test', 'cwd' => '/workspace/app'], 'shell body');
check($client->exec($id, ['command' => ['ls', '-l']])['stdout'] === 'ran ls -l', 'exec command');

$client->writeFile($id, 'a.txt', "h\xC3\xA9llo", 493);
check($last()['method'] === 'PUT' && $last()['query']['mode'] === '493' && $last()['headers']['content-type'] === 'application/octet-stream', 'write file request');
check($last()['payload'] === "h\xC3\xA9llo", 'write file raw body');
check($client->readFile($id, 'a.txt') === "h\xC3\xA9llo", 'read file bytes');
$missing = throws(fn () => $client->readFile($id, 'missing'));
check($missing !== null && $missing->status === 404, 'missing file error');
check(count($client->listFiles($id, '.')) === 1, 'list files');

$port = $client->publishPort($id, 3000, 'public');
check($last()['body'] === ['port' => 3000, 'visibility' => 'public'] && str_contains($port['url'], '3000'), 'publish port');
$client->unpublishPort($id, 3000);
check($last()['path'] === "/computers/{$id}/ports/3000", 'unpublish port');

$client->click($id, 640, 360, ['screenshot' => true]);
check($last()['body']['actions'] === [['type' => 'click', 'x' => 640, 'y' => 360, 'screenshot' => true]], 'click');
check($last()['body']['actor'] === 'agent' && $last()['body']['step_id'] !== '', 'actor and step');
$client->type($id, 'hello');
$client->key($id, 'ctrl+c');
check($last()['body']['actions'] === [['type' => 'key', 'keys' => ['ctrl+c']]], 'key');
$client->scroll($id, 10, 10, 0, 3);
check($last()['body']['actions'][0]['scroll_y'] === 3, 'scroll');
$client->fillLogin($id, 'github', true);
check($last()['body']['actions'][0] === ['type' => 'fill_login', 'login' => 'github', 'submit' => true], 'fill login');
check($client->screenshot($id, ['max_width' => 640])['media_type'] === 'image/png' && $last()['query']['max_width'] === '640', 'screenshot');
$focus = $client->act($id, [['type' => 'focus_window', 'window_id' => 'x']]);
check($focus['results'][0]['ok'] === false && $focus['results'][0]['error']['code'] === 'window_not_found', 'action failure result');

$client->takeOver($id);
$locked = throws(fn () => $client->click($id, 1, 1));
check($locked !== null && $locked->status === 423 && $locked->errorCode === 'input_locked', 'input locked');
$client->handBack($id);
$client->click($id, 1, 1);

$forks = $client->fork($id, 2, ['names' => ['a', 'b']]);
check(array_column($forks['forks'], 'name') === ['a', 'b'] && $forks['forks'][0]['parent_id'] === $id, 'fork');
check($client->pause($id, 'memory')['computer']['state'] === 'paused', 'pause');
check($client->resume($id)['computer']['state'] === 'running', 'resume');
$snapshot = $client->snapshot($id, 'before');
check($snapshot['mode'] === 'machine', 'snapshot default mode');
check(count($client->listSnapshots($project, ['computer_id' => $id])['items']) === 1, 'list snapshots');
$client->restore($id, $snapshot['id']);
$client->deleteSnapshot($snapshot['id']);

$refused = throws(fn () => $client->askOwner($id, 'Send it?'));
check($refused !== null && $refused->errorCode === 'approvals_disabled' && $refused->status === 409, 'approvals disabled');
$client->update($id, ['access' => ['approvals' => true]]);
$approval = $client->askOwner($id, 'Send it?', 'to bob', ['page_url' => 'https://example.com/pay']);
check($approval['kind'] === 'approve' && $last()['body']['page_url'] === 'https://example.com/pay', 'ask with page url');
check($client->waitForApproval($approval['id'], 5.0, 0.0)['status'] === 'approved', 'approval decided');

$help = $client->askOwner($id, 'Solve this captcha', null, ['kind' => 'help']);
check($help['kind'] === 'help' && $last()['body']['kind'] === 'help', 'help card');
check($client->get($id)['needs_you'] === true, 'needs_you');
check(count($client->approvals($id, 'pending')) === 1 && $last()['query']['status'] === 'pending', 'list approvals');
check($client->decideApproval($help['id'], true)['status'] === 'approved' && $last()['body'] === ['approved' => true], 'decide approval');
$answered = throws(fn () => $client->decideApproval($help['id'], false));
check($answered !== null && $answered->status === 409 && $answered->errorCode === 'computer_invalid_state', 'already answered');
check($client->pauseAgent($id)['agent_paused'] === true, 'pause agent');
$stopped = throws(fn () => $client->click($id, 1, 1));
check($stopped !== null && $stopped->status === 423, 'paused agent refused');
check($client->resumeAgent($id)['agent_paused'] === false, 'resume agent');
$client->steps($id, ['order' => 'latest', 'before_seq' => 10, 'limit' => 5]);
check([$last()['query']['order'], $last()['query']['before_seq'], $last()['query']['limit']] === ['latest', '10', '5'], 'steps query');
check($client->downloadRecording($id, $client->recordings($id)[0]['recording_id']) === "\x07\x08\x09", 'download recording');
check($client->processes($id)['processes'][0]['name'] === 'chrome', 'processes');
$agentLogs = $client->logs($id, ['source' => 'agent', 'limit' => 10])['entries'];
check(count($agentLogs) === 1 && $agentLogs[0]['source'] === 'agent', 'logs');
$usage = $client->usage($project, ['month' => '2026-11', 'currency' => 'NGN']);
check($usage['month'] === '2026-11' && $usage['items'][0]['lines'][0]['kind'] === 'running', 'usage');
$badMonth = throws(fn () => $client->usage($project, ['month' => 'nov']));
check($badMonth !== null && $badMonth->errorCode === 'invalid_request', 'usage month error');
check($client->pricing($project, 'NGN')['currency'] === 'NGN', 'pricing');

check($client->cdpUrl($id) === 'wss://api.stackshift.cloud/api/v1/computers/sessions/cdp/tok', 'cdp url');
check($last()['body'] === ['kind' => 'cdp'], 'cdp session kind');
check(str_contains($client->terminalUrl($id, 30, 100), 'rows=30&columns=100'), 'terminal url');
check(str_contains($client->liveUrl($id), 'sessions/live') && str_contains($client->viewLink($id), 'sessions/view_link'), 'live urls');
check($client->socketUrl('http://127.0.0.1:9/x') === 'ws://127.0.0.1:9/x', 'plain socket url');

$seen = [];
$client->events($id, function (array $event) use (&$seen) { $seen[] = $event['seq']; return true; }, null, false);
check($seen === [1, 2, 3], 'events');
$seen = [];
$client->events($id, function (array $event) use (&$seen) { $seen[] = $event['seq']; return true; }, 2, false);
check($seen === [3], 'events resume');
$seen = [];
$client->events($id, function (array $event) use (&$seen) { $seen[] = $event['seq']; return false; }, null, true);
check($seen === [1], 'events stop');

$key = $client->createKey($project, 'agent', ['max_running' => 2]);
check($key['secret'] === 'csk_secret' && count($client->listKeys($project)) === 1, 'keys');
$client->revokeKey($key['id']);

check(count(iterator_to_array($client->listAll($project, ['limit' => 2]), false)) === count($mock->computers), 'list all pages');
$system = $client->system($id);
check($last()['path'] === "/computers/{$id}/system", 'system path');
check([$system['live'], $system['os_name'], $system['services'][0]['unit'], $system['listening'][0]['published'], $system['listening'][0]['port']] === [true, 'Debian GNU/Linux', 'ssh.service', true, 3000], 'system facts');
check($client->listWindows($id)['windows'][0]['id'] === 'w1' && $last()['path'] === "/computers/{$id}/windows", 'list windows');
$saved = $client->setTask($id, 'Book the flight', 'Open the airline site');
check($last()['method'] === 'PUT' && $last()['body'] === ['task' => 'Book the flight', 'next_step' => 'Open the airline site'] && $saved['task'] === 'Book the flight', 'set task');
$client->setTask($id, null, 'Pick a seat');
check($last()['body'] === ['next_step' => 'Pick a seat'], 'set next step only');
$tasked = $client->get($id);
check([$tasked['task'], $tasked['next_step'], is_string($tasked['task_updated_at'])] === ['Book the flight', 'Pick a seat', true], 'task on computer');
$client->clearTask($id);
check($last()['method'] === 'DELETE' && !isset($client->get($id)['task']), 'clear task');
$client->click($id, 2, 2, ['task' => 'Pay', 'next_step' => 'Confirm']);
check($last()['body']['task'] === 'Pay' && $last()['body']['next_step'] === 'Confirm' && $last()['body']['actions'] === [['type' => 'click', 'x' => 2, 'y' => 2]], 'task on action');
$client->click($id, 3, 3);
check(!array_key_exists('task', $last()['body']) && !array_key_exists('next_step', $last()['body']), 'no task unless given');
$regions = $client->regions($project);
check($regions['items'][0]['slug'] === 'eu' && $regions['items'][0]['default'] === true && $last()['query']['project_id'] === $project, 'regions');
$defaults = $client->settings($project);
check([$defaults['plan'], $defaults['spend_cap'], $defaults['notifications']['push_available']] === ['pro', null, true], 'settings');
$capped = $client->saveSettings($project, ['spend_cap' => ['amount_minor' => 500000, 'currency' => 'NGN'], 'default_approvals' => true, 'notifications' => ['push' => true]]);
check($last()['method'] === 'PUT' && $last()['body'] === ['spend_cap' => ['amount_minor' => 500000, 'currency' => 'NGN'], 'default_approvals' => true, 'notifications' => ['push' => true]], 'save settings body');
check([$capped['spend_cap']['amount_minor'], $capped['default_approvals'], $capped['notifications']['push'], $capped['notifications']['email']] === [500000, true, true, true], 'save settings result');
check($client->saveSettings($project, ['spend_cap' => null])['spend_cap'] === null && $last()['payload'] === '{"spend_cap":null}', 'clear spend cap sends null');
$prices = $client->publicPricing();
check([$last()['path'], $prices['ngn']['currency'], $prices['usd']['egress_gb'], $prices['free_plan']['running_hours_per_month'], $prices['running_limits'][1]['computers']] === ['/computers/public-pricing', 'NGN', 0.02, 4, 25], 'public pricing');
check($client->pricing($project, 'USD')['egress_gb'] === 0.02, 'pricing egress');
$imported = $client->importImage([
    'project_id' => $project, 'image' => 'node:22', 'name' => 'node-22', 'keep_builder' => true, 'computer_name' => 'node-22-builder', 'internet' => ['mode' => 'none'],
    'idle_policy' => ['pause_after_seconds' => 600, 'mode' => 'disk'], 'access' => ['keys' => true, 'approvals' => true], 'logins' => ['github'],
    'max_run_seconds' => 3600, 'archive_after_seconds' => 86400, 'delete_after_seconds' => 604800,
], 'import-1');
check($last()['headers']['idempotency-key'] === 'import-1' && $last()['body']['internet'] === ['mode' => 'none'], 'import image request');
check([$last()['body']['logins'], $last()['body']['delete_after_seconds'], $last()['body']['computer_name']] === [['github'], 604800, 'node-22-builder'], 'import image fields');
check([$imported['computer']['name'], $imported['computer']['internet']['mode'], $imported['setup']['kind'], $imported['setup']['import']['keep_builder']] === ['node-22-builder', 'none', 'image', true], 'import image result');
check($client->setup($imported['computer']['id'])['id'] === $imported['setup']['id'], 'get setup');
$badImport = throws(fn () => $client->importImage(['project_id' => $project, 'image' => 'node:22', 'name' => '']));
check($badImport !== null && $badImport->errorCode === 'invalid_request', 'import image validation');
$asked = $client->askOwner($id, 'Wire the money?', null, ['kind' => 'help', 'next_step' => 'Send the receipt']);
check($last()['body']['next_step'] === 'Send the receipt', 'ask next step');
check([$asked['next_step'], $asked['notified_channels'], is_string($asked['notified_at'])] === ['Send the receipt', ['in_app', 'email'], true], 'approval notification fields');
$client->decideApproval($asked['id'], true);
$tooLong = throws(fn () => $client->setTask($id, str_repeat('x', 2001)));
check($tooLong !== null && $tooLong->errorCode === 'invalid_request', 'task too long');
foreach ([['limit_exceeded', 429, 'isLimitExceeded'], ['capacity_busy', 429, 'isCapacityBusy'], ['spend_cap_reached', 402, 'isSpendCapReached']] as [$code, $status, $predicate]) {
    $error = new ComputersError('x', $status, $code);
    check($error->$predicate() && ComputersError::LIMIT_EXCEEDED === 'limit_exceeded' && ComputersError::CAPACITY_BUSY === 'capacity_busy' && ComputersError::SPEND_CAP_REACHED === 'spend_cap_reached', "error predicate {$code}");
    check(!(new ComputersError('x', 400, 'invalid_request'))->$predicate(), "predicate false {$code}");
}

$script = $client->startSetup($id, ['script' => ['content' => "echo hi\n", 'cwd' => '/workspace']], 'setup-1');
check($last()['method'] === 'POST' && $last()['path'] === "/computers/{$id}/setup" && $last()['headers']['idempotency-key'] === 'setup-1', 'start setup request');
check($last()['body'] === ['script' => ['content' => "echo hi\n", 'cwd' => '/workspace']] && $script['kind'] === 'script' && $script['state'] === 'pending', 'start setup script');
check($client->startSetup($id, ['devcontainer' => ['workspace_folder' => '/workspace/app', 'config_path' => '.devcontainer.json']])['kind'] === 'devcontainer', 'start setup devcontainer');
$cloned = $client->startSetup($id, ['source' => ['repository' => 'https://github.com/acme/app.git', 'revision' => 'main', 'path' => 'setup.sh', 'directory' => '/workspace/app', 'token' => 'ghp_secret']]);
check($last()['body']['source']['token'] === 'ghp_secret' && $cloned['kind'] === 'source' && !isset($cloned['spec']['source']['token']), 'start setup source');
check($last()['headers']['idempotency-key'] !== '', 'start setup default key');
check($client->setup($id)['id'] === $cloned['id'], 'setup follows latest');
$badSetup = throws(fn () => $client->startSetup($id, ['script' => ['content' => 'x'], 'source' => ['repository' => 'r']]));
check($badSetup !== null && $badSetup->status === 400 && $badSetup->errorCode === 'invalid_request', 'setup needs exactly one input');
$prepared = $client->create($project, 'coding', [
    'wait' => false, 'source' => ['repository' => 'https://github.com/acme/private.git', 'token' => 'ghp_x'], 'setup' => ['script' => ['content' => 'make']],
    'max_run_seconds' => 3600, 'archive_after_seconds' => 86400, 'delete_after_seconds' => 604800,
]);
check($last()['body']['source']['token'] === 'ghp_x' && $last()['body']['setup'] === ['script' => ['content' => 'make']], 'create source token and setup');
check([$last()['body']['max_run_seconds'], $last()['body']['archive_after_seconds'], $last()['body']['delete_after_seconds']] === [3600, 86400, 604800], 'create lifecycle limits');
check($client->setup($prepared['id'])['kind'] === 'script', 'create setup runs');
$client->update($prepared['id'], ['max_run_seconds' => 0, 'delete_after_seconds' => 60]);
check($last()['method'] === 'PATCH' && $last()['body'] === ['max_run_seconds' => 0, 'delete_after_seconds' => 60], 'update lifecycle limits');

$overview = $client->ciOverview($project);
check($last()['path'] === '/computers/ci' && $last()['query']['project_id'] === $project, 'ci overview request');
check([$overview['connections'][0]['repositories'][0]['full_name'], $overview['installations'][0]['installation_id'], count($overview['jobs'])] === ['acme/app', 43, 1], 'ci overview');
check(in_array('stackshift-small-mem', $client->ciLabels($project), true) && in_array('stackshift-medium-mem', $client->ciLabels($project), true), 'ci labels');
$jobs = $client->ciJobs($project, 1);
check(count($jobs) === 1 && $jobs[0]['size'] === 'small-mem' && $last()['path'] === '/computers/ci/jobs' && $last()['query']['limit'] === '1', 'ci jobs');
check(count($client->ciJobs($project)) === 2 && !isset($last()['query']['limit']), 'ci jobs default limit');
$connection = $client->ciConnect($project, 43);
check($last()['body'] === ['project_id' => $project, 'installation_id' => 43] && $connection['id'] === 'conn-2', 'ci connect');
$client->ciDisconnect($connection['id']);
check($last()['method'] === 'DELETE' && $last()['path'] === '/computers/ci/connections/conn-2', 'ci disconnect');
$circle = $client->ciConnectCircleCI($project, 'acme/stackshift', 'small', 'at', null, 3);
check($last()['path'] === '/computers/ci/circleci/connections' && $last()['body']['resource_class'] === 'acme/stackshift' && $last()['body']['max_concurrent_jobs'] === 3 && $circle['id'] === 'circle-1', 'circleci connect');
$client->ciDisconnectCircleCI($circle['id']);
check($last()['method'] === 'DELETE' && $last()['path'] === '/computers/ci/circleci/connections/circle-1', 'circleci disconnect');
$badCreate = throws(fn () => $client->createRaw([]));
check($badCreate !== null && $badCreate->errorCode === 'invalid_request', 'empty create body is sent as an object and refused');

$callsBefore = count($mock->calls);
$keyless = ComputersClient::fetchPublicPricing('https://api.stackshift.cloud/api/v1/', $mock);
$sent = $mock->calls[$callsBefore];
check(count($mock->calls) === $callsBefore + 1 && $sent['path'] === '/computers/public-pricing' && !isset($sent['headers']['authorization']), 'static public pricing sends no authorization');
check($keyless['ngn']['currency'] === 'NGN' && $keyless['free_plan']['computers'] === 1, 'static public pricing result');
$client->publicPricing();
check(!isset($last()['headers']['authorization']) && $last()['path'] === '/computers/public-pricing', 'instance public pricing sends no key');
$wrapped = ComputersClient::fetchPublicPricing(null, static fn (string $method, string $url, array $headers, ?string $body): array => [
    'status' => 200,
    'body' => json_encode(['success' => true, 'data' => ['ngn' => ['currency' => 'NGN'], 'url' => $url, 'auth' => array_values(array_filter($headers, static fn ($h) => stripos($h, 'authorization') === 0))]]),
]);
check($wrapped['ngn']['currency'] === 'NGN' && $wrapped['url'] === 'https://api.stackshift.cloud/api/v1/computers/public-pricing' && $wrapped['auth'] === [], 'public pricing envelope and default base url');
$unpublished = throws(fn () => ComputersClient::fetchPublicPricing(null, static fn () => ['status' => 503, 'body' => json_encode(['error' => ['code' => 'node_unavailable', 'message' => 'prices are not published yet', 'retryable' => true]])]));
check($unpublished !== null && $unpublished->status === 503 && $unpublished->errorCode === 'node_unavailable' && $unpublished->retryable === true, 'public pricing error');

$unconfirmed = throws(fn () => $client->delete($id, null, 'wrong'));
check($unconfirmed !== null && $unconfirmed->status === 428 && $unconfirmed->errorCode === 'confirmation_required', 'delete needs confirmation');
$spare = $client->create($project, 'coding', ['wait' => false, 'name' => 'spare']);
$client->delete($spare['id'], 'delete-spare', 'spare');
check($last()['headers']['x-stackshift-confirm-delete'] === 'spare' && $last()['headers']['idempotency-key'] === 'delete-spare', 'delete confirm by name');
$kept = $client->snapshot($id, 'keep');
$wrongSnapshot = throws(fn () => $client->deleteSnapshot($kept['id'], 'wrong'));
check($wrongSnapshot !== null && $wrongSnapshot->status === 428 && isset($client->listSnapshots($project)['items'][0]), 'snapshot delete needs confirmation');
$client->deleteSnapshot($kept['id']);
check($last()['headers']['x-stackshift-confirm-delete'] === $kept['id'], 'snapshot delete confirms id by default');
$client->deleteSnapshot($client->snapshot($id, 'by-name')['id'], 'by-name');
check($last()['headers']['x-stackshift-confirm-delete'] === 'by-name', 'snapshot delete confirms name');

check($client->delete($id)['computer']['state'] === 'deleting', 'delete');
check($last()['headers']['x-stackshift-confirm-delete'] === $id, 'delete confirms id by default');
$gone = throws(fn () => $client->get('00000000-0000-4000-8000-999999999999'));
check($gone !== null && $gone->status === 404 && $gone->errorCode === 'computer_not_found', 'not found');

$slow = new ComputersMock(polls: 1000);
$slowClient = new ComputersClient('k', 'https://api.stackshift.cloud/api/v1', $slow);
$timeout = null;
try {
    $slowClient->create($project, 'coding', ['timeout' => 0.02, 'interval' => 0.01]);
} catch (RuntimeException $error) {
    $timeout = $error;
}
check($timeout !== null && str_contains($timeout->getMessage(), 'not running'), 'wait times out');

echo "Computers SDK requests passed\n";
