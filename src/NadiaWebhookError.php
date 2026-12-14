<?php

declare(strict_types=1);

namespace UseNadia;

/** Why {@see Webhooks::parse()} refused a delivery. */
final class NadiaWebhookError extends \RuntimeException
{
    public const MISSING_HEADER = 'missing_header';
    public const BAD_SIGNATURE = 'bad_signature';
    public const STALE = 'stale';
    public const BAD_BODY = 'bad_body';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
