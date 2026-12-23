<?php

declare(strict_types=1);

namespace UseNadia;

/**
 * What the API said about its rate limit on the last response
 * (`X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`,
 * `Retry-After`). A field the response did not carry is `null`.
 */
final class RateLimit
{
    public function __construct(
        public readonly ?int $limit = null,
        public readonly ?int $remaining = null,
        /** Seconds until the window ends (`X-RateLimit-Reset` counts down, it is not a date). */
        public readonly ?int $reset = null,
        /** Seconds to wait, on a 429. */
        public readonly ?int $retryAfter = null,
    ) {
    }

    /** @param array<string, string> $headers Response headers, names in lower case. */
    public static function fromHeaders(array $headers): self
    {
        $int = static function (string $name) use ($headers): ?int {
            $value = $headers[$name] ?? null;

            return $value !== null && is_numeric($value) ? (int) ceil((float) $value) : null;
        };

        return new self($int('x-ratelimit-limit'), $int('x-ratelimit-remaining'), $int('x-ratelimit-reset'), $int('retry-after'));
    }
}
