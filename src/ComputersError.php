<?php

declare(strict_types=1);

namespace StackShift;

use RuntimeException;

final class ComputersError extends RuntimeException
{
    public const LIMIT_EXCEEDED = 'limit_exceeded';
    public const CAPACITY_BUSY = 'capacity_busy';
    public const SPEND_CAP_REACHED = 'spend_cap_reached';
    public const INSUFFICIENT_FUNDS = 'insufficient_funds';
    public const CAPACITY_UNAVAILABLE = 'capacity_unavailable';
    public const INPUT_LOCKED = 'input_locked';
    public const APPROVALS_DISABLED = 'approvals_disabled';
    public const CLAIM_NOT_FOUND = 'claim_not_found';
    public const AUTHORIZATION_PENDING = 'authorization_pending';
    public const SLOW_DOWN = 'slow_down';
    public const EXPIRED_TOKEN = 'expired_token';
    public const ACCESS_DENIED = 'access_denied';
    public const INVALID_GRANT = 'invalid_grant';

    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message, $status);
    }

    public function isLimitExceeded(): bool
    {
        return $this->errorCode === self::LIMIT_EXCEEDED;
    }

    public function isCapacityBusy(): bool
    {
        return $this->errorCode === self::CAPACITY_BUSY;
    }

    public function isSpendCapReached(): bool
    {
        return $this->errorCode === self::SPEND_CAP_REACHED;
    }
}
