<?php

declare(strict_types=1);

namespace UseNadia;

/**
 * Thrown for every response with a status >= 400, and for a request that
 * never completed (status 0: DNS, TLS, connection reset).
 */
class NadiaError extends \RuntimeException
{
    /**
     * @param int $status HTTP status, 0 when no response came.
     * @param mixed $body The decoded JSON body, or the text when it is not JSON.
     */
    public function __construct(
        public readonly int $status,
        public readonly mixed $body = null,
        ?string $message = null,
    ) {
        parent::__construct($message ?? "UseNadia API responded {$status}", $status);
    }

    /**
     * True when retrying later could plausibly work: a rate limit, a server
     * hiccup, or a request that never completed.
     */
    public function isTransient(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }

    /**
     * Reads the API's error message without assuming its shape: `{"msg": "…"}`
     * is the documented one, a request the validation layer refuses comes back
     * as `{"message": ["field must be …", …]}`.
     */
    public static function messageOf(mixed $body): ?string
    {
        if (!is_array($body)) {
            return null;
        }
        if (isset($body['msg']) && is_string($body['msg'])) {
            return $body['msg'];
        }
        $message = $body['message'] ?? null;
        if (is_string($message)) {
            return $message;
        }
        if (is_array($message) && $message !== []) {
            return implode('; ', array_map(static fn ($m) => is_scalar($m) ? (string) $m : json_encode($m), $message));
        }

        return null;
    }
}
