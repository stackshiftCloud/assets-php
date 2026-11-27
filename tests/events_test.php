<?php

declare(strict_types=1);

require __DIR__ . '/../src/EventSignatureError.php';
require __DIR__ . '/../src/Events.php';

use StackShift\EventSignatureError;
use StackShift\Events;

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAILED: {$label}\n");
        exit(1);
    }
}

function codeOf(callable $call): ?string
{
    try {
        $call();
    } catch (EventSignatureError $error) {
        return $error->errorCode;
    }
    return null;
}

$secret = 'whsec_test';
$event = ['id' => 'evt_1', 'type' => 'deploy.failed', 'version' => 1, 'data' => []];
$body = json_encode($event);
$sign = fn (int $at, string $key = 'whsec_test') => "t={$at},v1=" . hash_hmac('sha256', "{$at}.{$body}", $key);
$now = time();

check(Events::verify($body, $sign($now), $secret) === $event, 'valid');
check(codeOf(fn () => Events::verify($body, $sign($now, 'other'), $secret)) === 'invalid_signature', 'bad signature');
check(codeOf(fn () => Events::verify($body, null, $secret)) === 'missing_signature', 'missing');
check(codeOf(fn () => Events::verify($body, $sign($now - 1000), $secret)) === 'expired', 'expired');
check(Events::verify($body, $sign($now - 1000), $secret, 2000) === $event, 'custom tolerance');
check(codeOf(fn () => Events::verify($body, "t={$now},v1=" . hash_hmac('sha256', "{$now}.{$body}", ''), '')) === 'invalid_signature', 'empty secret');

echo "Events SDK verification passed\n";
