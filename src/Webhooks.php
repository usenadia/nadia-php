<?php

declare(strict_types=1);

namespace UseNadia;

/**
 * Verify the webhooks UseNadia sends you.
 *
 * Every delivery is signed the Standard Webhooks way
 * (https://www.standardwebhooks.com):
 *
 *  - `webhook-id`        the event's id (also the envelope's `id`), the same on
 *                        every retry and every resend
 *  - `webhook-timestamp` when this attempt was signed, in epoch seconds
 *  - `webhook-signature` `v1,` + base64 HMAC-SHA256 of
 *                        `<webhook-id>.<webhook-timestamp>.<raw body>`, keyed
 *                        with the base64 after `whsec_` of the secret; maybe
 *                        several, space-separated
 *
 * Verify against the **raw** body, byte for byte as received
 * (`file_get_contents('php://input')`): a body decoded then encoded again no
 * longer matches its signature.
 *
 * The contract is pinned by a fixture shared with the server and the other
 * SDKs.
 */
final class Webhooks
{
    public const SIGNATURE_HEADER = 'webhook-signature';
    public const TIMESTAMP_HEADER = 'webhook-timestamp';
    public const ID_HEADER = 'webhook-id';

    /**
     * True when `$signature` holds the one UseNadia computes for this
     * delivery (compared in constant time).
     *
     * `$tolerance` (seconds) also rejects a delivery whose timestamp is
     * further than that from `$now` (the current time by default): protection
     * against a replayed request. `null` checks the signature only.
     */
    public static function verifySignature(
        string $secret,
        ?string $id,
        string|int|null $timestamp,
        ?string $signature,
        string $body,
        ?int $tolerance = null,
        ?int $now = null,
    ): bool {
        return self::check($secret, $id, $timestamp, $signature, $body, $tolerance, $now) === null;
    }

    /**
     * Verifies a delivery, then returns its envelope
     * (`type`, `id`, `timestamp`, `workspace_id`, `data`), or throws
     * {@see NadiaWebhookError}. Unlike {@see verifySignature()}, the
     * timestamp is checked by default (300 s); `$tolerance = null` turns it off.
     *
     * `$headers` takes `getallheaders()`, a PSR-7 `getHeaders()`, or `$_SERVER`.
     *
     *     $event = Webhooks::parse($secret, getallheaders(), file_get_contents('php://input'));
     *
     * @param array<string, string|string[]> $headers
     * @return array{type: string, id: string, timestamp: string, workspace_id: ?string, data: mixed, test?: bool}
     */
    public static function parse(
        string $secret,
        array $headers,
        string $body,
        ?int $tolerance = 300,
        ?int $now = null,
    ): array {
        $error = self::check(
            $secret,
            self::header($headers, self::ID_HEADER),
            self::header($headers, self::TIMESTAMP_HEADER),
            self::header($headers, self::SIGNATURE_HEADER),
            $body,
            $tolerance,
            $now,
        );
        if ($error !== null) {
            throw $error;
        }

        $envelope = json_decode($body, true);
        if (!is_array($envelope) || array_is_list($envelope)) {
            throw new NadiaWebhookError(NadiaWebhookError::BAD_BODY, 'The body is not a JSON object.');
        }

        return $envelope;
    }

    private static function check(
        string $secret,
        ?string $id,
        string|int|null $timestamp,
        ?string $signature,
        string $body,
        ?int $tolerance,
        ?int $now,
    ): ?NadiaWebhookError {
        if ($secret === '' || $id === null || $id === '' || $signature === null || trim($signature) === '' || $timestamp === null || trim((string) $timestamp) === '') {
            return new NadiaWebhookError(
                NadiaWebhookError::MISSING_HEADER,
                'webhook-id, webhook-timestamp or webhook-signature is missing.',
            );
        }
        $ts = trim((string) $timestamp);

        if ($tolerance !== null) {
            if (!ctype_digit($ts) || abs(($now ?? time()) - (int) $ts) > $tolerance) {
                return new NadiaWebhookError(NadiaWebhookError::STALE, "Timestamp outside the {$tolerance}s tolerance.");
            }
        }

        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", self::signingKey($secret), true));
        foreach (explode(' ', trim($signature)) as $part) {
            [$version, $sig] = array_pad(explode(',', $part, 2), 2, '');
            if ($version === 'v1' && $sig !== '' && hash_equals($expected, $sig)) {
                return null;
            }
        }

        return new NadiaWebhookError(NadiaWebhookError::BAD_SIGNATURE, 'Signature does not match.');
    }

    /** The key of the secret: the base64 after `whsec_` (Standard Webhooks). */
    private static function signingKey(string $secret): string
    {
        $raw = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $key = base64_decode($raw, true);

        return $key === false ? $raw : $key;
    }

    /**
     * A header by name, whatever its case: `getallheaders()` keeps the sender's,
     * PSR-7 gives lists, `$_SERVER` spells it `HTTP_WEBHOOK_ID`.
     *
     * @param array<string, string|string[]> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        $wanted = [strtolower($name), 'http_' . str_replace('-', '_', strtolower($name))];
        foreach ($headers as $key => $value) {
            if (in_array(strtolower((string) $key), $wanted, true)) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }
}
