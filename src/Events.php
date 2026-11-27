<?php

declare(strict_types=1);

namespace StackShift;

final class Events
{
    public static function verify(string $rawBody, ?string $signatureHeader, string $secret, int $toleranceSeconds = 300, ?int $timestamp = null, ?int $now = null): array
    {
        if ($secret === '') {
            throw new EventSignatureError('invalid_signature', 'The signing secret is empty.');
        }
        $header = trim((string) $signatureHeader);
        if ($header === '') {
            throw new EventSignatureError('missing_signature', 'The StackShift-Signature header is missing.');
        }
        $parts = self::parts($header);
        $signedAt = $timestamp ?? (isset($parts['t']) && ctype_digit($parts['t']) ? (int) $parts['t'] : null);
        if ($signedAt === null) {
            throw new EventSignatureError('invalid_signature', 'The StackShift-Signature header has no timestamp.');
        }
        $expected = hash_hmac('sha256', $signedAt . '.' . $rawBody, $secret);
        $provided = $parts['v1'] ?? '';
        if ($provided === '' || !hash_equals($expected, $provided)) {
            throw new EventSignatureError('invalid_signature', 'The StackShift-Signature header does not match the body.');
        }
        if ($toleranceSeconds > 0 && abs(($now ?? time()) - $signedAt) > $toleranceSeconds) {
            throw new EventSignatureError('expired', 'The StackShift-Signature timestamp is outside the allowed tolerance.');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new EventSignatureError('invalid_body', 'The event body is not valid JSON.');
        }
        return $event;
    }

    private static function parts(string $header): array
    {
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] ??= $value;
        }
        return $parts;
    }
}
