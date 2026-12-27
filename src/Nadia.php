<?php

declare(strict_types=1);

namespace UseNadia;

/**
 * Client for the UseNadia public API.
 *
 * Two layers, on purpose, the same as the Node and
 * Python SDKs:
 *
 *  - {@see Api} (`$nadia->api`) is generated from `openapi.public.json`: one
 *    method per operation, never edited by hand.
 *  - this class is the small hand-written surface: the common calls with the
 *    names of the other SDKs, typed errors, retries, uploads, and the
 *    multi-tenant helpers.
 *
 * Everything goes through {@see request()}: a response with a status >= 400
 * throws a {@see NadiaError} (a 402 never comes back looking like a success),
 * the transient ones are retried.
 *
 *     $nadia = new Nadia(getenv('NADIA_API_KEY'));
 *     $channels = $nadia->integrations();
 *
 * No dependency: PHP 8.1, `ext-curl` and `ext-json`.
 */
final class Nadia
{
    public const VERSION = '0.4.0';
    public const DEFAULT_BASE_URL = 'https://app.usenadia.com/api';

    /** The types the upload in parts takes; anything else goes whole. */
    private const DIRECT_TYPES = [
        'mp4' => 'video/mp4',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];
    /** Tries of one part, on a network error, a 5xx or a 429. */
    private const PART_TRIES = 3;
    /** Confirms of one upload: the first, then after sending what was missing. */
    private const UPLOAD_ROUNDS = 4;

    /** Every operation of the API, one method each (generated). */
    public readonly Api $api;

    /** What the API said about its rate limit on the last response. */
    public ?RateLimit $lastRateLimit = null;

    private readonly string $apiKey;
    private readonly string $baseUrl;
    /** @var \Closure(string, string, array<string, string>, ?string, int): array{0: int, 1: array<string, string>, 2: string} */
    private readonly \Closure $transport;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /**
     * @param string $apiKey Your API key (Settings › API).
     * @param string $baseUrl Defaults to `https://app.usenadia.com/api`.
     * @param int $retries Retries on 429, 5xx and a request that did not complete. Default 2, 0 to disable.
     * @param int $timeout Seconds, per request.
     * @param (callable(string, string, array<string, string>, ?string, int): array{0: int, 1: array<string, string>, 2: string})|null $transport
     *        Swap in your own HTTP (tests, proxies): receives the method, the URL, the headers, the body and the
     *        timeout, returns `[status, headers (names in lower case), body]`, throws {@see NadiaError} with status 0
     *        when nothing came back. cURL by default.
     * @param (callable(float): void)|null $sleep Called with the seconds to wait (retries, polling). `usleep` by default.
     * @param float $importPollInterval How {@see uploadFromUrl()} reads a long import again: every few seconds…
     * @param float $importTimeout …for 15 minutes at most (the server gives a download 10 minutes).
     */
    public function __construct(
        string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $retries = 2,
        private readonly int $timeout = 30,
        ?callable $transport = null,
        ?callable $sleep = null,
        private readonly float $importPollInterval = 3.0,
        private readonly float $importTimeout = 900.0,
    ) {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new \InvalidArgumentException('An API key is required.');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport !== null ? \Closure::fromCallable($transport) : $this->curlTransport(...);
        $this->sleep = $sleep !== null
            ? \Closure::fromCallable($sleep)
            : static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
        $this->api = new Api($this);
    }

    // ------------------------------------------------------------------ //

    /**
     * Any route of the public API with the facade's guarantees: a status
     * >= 400 throws {@see NadiaError}, the transient ones are retried. The
     * answer is the decoded JSON (`null` when there is none).
     *
     *     $nadia->request('DELETE', '/public/v1/webhooks/w1');
     *     $nadia->request('GET', '/public/v1/posts', query: ['startDate' => '…', 'endDate' => '…']);
     *
     * @param array<string, mixed> $query null values are left out, booleans sent as `true` / `false`
     * @param array<string, mixed>|null $body sent as JSON (an empty array as `{}`)
     * @param array<string, string|array{filename: string, content: string, contentType?: string}>|null $multipart
     *        a `multipart/form-data` body instead of `$body`: a string is a text field, an array a file
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        ?array $multipart = null,
        array $headers = [],
    ): mixed {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $queryString = self::queryString($query);
        if ($queryString !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . $queryString;
        }

        $requestHeaders = $headers + [
            // The API reads `Authorization: <key>`, with no `Bearer` prefix.
            'Authorization' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'usenadia-php/' . self::VERSION,
        ];
        $payload = null;
        if ($multipart !== null) {
            [$payload, $requestHeaders['Content-Type']] = self::multipartBody($multipart);
        } elseif ($body !== null) {
            $requestHeaders['Content-Type'] = 'application/json';
            $payload = $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $last = null;
        for ($attempt = 0; $attempt <= $this->retries; $attempt++) {
            try {
                [$status, $responseHeaders, $raw] = ($this->transport)(strtoupper($method), $url, $requestHeaders, $payload, $this->timeout);
            } catch (NadiaError $error) {
                $last = $error;
                if ($attempt === $this->retries) {
                    throw $error;
                }
                ($this->sleep)(2 ** $attempt * 0.5);
                continue;
            }

            $this->lastRateLimit = RateLimit::fromHeaders($responseHeaders);
            $decoded = self::decode($raw);
            if ($status >= 200 && $status < 300) {
                return $decoded;
            }

            $last = new NadiaError($status, $decoded, NadiaError::messageOf($decoded));
            if (!$last->isTransient() || $attempt === $this->retries) {
                throw $last;
            }
            // A 429 says when to come back; otherwise 0.5 s, 1 s, 2 s…
            $wait = $status === 429 && $this->lastRateLimit->retryAfter !== null
                ? (float) min($this->lastRateLimit->retryAfter, 60)
                : 2 ** $attempt * 0.5;
            ($this->sleep)($wait);
        }

        throw $last ?? new NadiaError(0, null, 'The request did not complete.');
    }

    // -- the five basic calls, same names as the Node SDK ----------------- //

    /**
     * Schedule, publish or draft a post on one or more channels
     * (`type`: `draft`, `schedule` or `now`).
     *
     * Sent with an `Idempotency-Key` (a new UUID unless you pass one), the
     * same on the retries of a timeout or a `5xx`: the post is created once.
     * Your own key makes a call you may run again safe the same way, for 24
     * hours.
     *
     * @param array<string, mixed> $body
     */
    public function post(array $body, ?string $idempotencyKey = null): mixed
    {
        return $this->request('POST', '/public/v1/posts', body: $body, headers: self::idempotency($idempotencyKey));
    }

    /**
     * Check a post as its creation does, and write nothing (`dry_run=true`):
     * `['dryRun' => true, 'posts' => [...]]`, what would be written, or the
     * same `NadiaError` as the creation. A server that answers otherwise
     * created the post: that is thrown, never taken for a dry run.
     *
     * @param array<string, mixed> $body
     */
    public function postDryRun(array $body, ?string $idempotencyKey = null): mixed
    {
        $headers = $idempotencyKey !== null ? ['Idempotency-Key' => $idempotencyKey] : [];
        $result = $this->request('POST', '/public/v1/posts', query: ['dry_run' => 'true'], body: $body, headers: $headers);
        if (!is_array($result) || ($result['dryRun'] ?? null) !== true) {
            throw new NadiaError(0, $result, 'This UseNadia server does not know dry runs yet: it CREATED the post (the answer is in NadiaError::$body). Delete it if you did not want it.');
        }
        return $result;
    }

    /**
     * Take a scheduled post off the schedule: it goes back to draft and keeps
     * its date (PUT /public/v1/posts/{id}/status with `schedule` puts it
     * back). Allowed until a minute before its time; a published post, one
     * whose time has come or one waiting for an approval throw a `NadiaError`
     * that says what to do. Cancelling twice changes nothing the second time.
     */
    public function cancelPost(string $id): mixed
    {
        try {
            return $this->request('POST', '/public/v1/posts/' . rawurlencode($id) . '/cancel');
        } catch (NadiaError $e) {
            $body = is_array($e->body) ? $e->body : [];
            $notFound = in_array('Post not found', [$body['msg'] ?? null, $body['message'] ?? null], true);
            if (in_array($e->status, [404, 405], true) && !$notFound) {
                throw new NadiaError($e->status, $e->body, 'This UseNadia server cannot cancel a post yet (no POST /public/v1/posts/{id}/cancel): nothing was changed. Use PUT /public/v1/posts/{id}/status with {"status": "draft"}.');
            }
            throw $e;
        }
    }

    /**
     * List posts in a date range (`startDate` and `endDate` are required).
     *
     * @param array<string, mixed> $query
     */
    public function postList(array $query = []): mixed
    {
        return $this->request('GET', '/public/v1/posts', query: $query);
    }

    /** List your connected channels. */
    public function integrations(?string $workspace = null): mixed
    {
        return $this->request('GET', '/public/v1/integrations', query: ['workspace' => $workspace]);
    }

    /**
     * Delete a post and everything scheduled with it. A post not published yet
     * leaves the calendar. A published post is online: pass
     * `deleteOnPlatform: true` to delete it on its platform and in UseNadia,
     * for good; without it, a {@see NadiaError} (409) says so and nothing is
     * deleted.
     */
    public function deletePost(string $id, bool $deleteOnPlatform = false): mixed
    {
        return $this->request(
            'DELETE',
            '/public/v1/posts/' . rawurlencode($id),
            query: $deleteOnPlatform ? ['deleteOnPlatform' => 'true'] : [],
        );
    }

    // -- the rest of the surface ------------------------------------------ //

    /** Check the API key. Throws {@see NadiaError} with status 401 if invalid. */
    public function isConnected(): bool
    {
        $this->request('GET', '/public/v1/is-connected');

        return true;
    }

    /** Next free slot in a channel's schedule. */
    public function findSlot(string $integrationId): mixed
    {
        return $this->request('GET', '/public/v1/find-slot/' . rawurlencode($integrationId));
    }

    /** Direct message conversations of a channel. */
    public function inbox(string $integrationId, ?int $limit = null): mixed
    {
        return $this->request('GET', '/public/v1/inbox/' . rawurlencode($integrationId), query: ['limit' => $limit]);
    }

    // -- the content board: one card per video, idea to numbers ------------ //

    /**
     * The cards of the board, with the posts scheduled from each. Filters
     * combine: `stage`, `tag`, `externalId`; `fields` (`'id,title,stage'`)
     * leaves the scripts out.
     *
     * @param array<string, mixed> $filters
     */
    public function contents(array $filters = []): mixed
    {
        return $this->request('GET', '/public/v1/contents', query: $filters);
    }

    /** One card. */
    public function content(string $id): mixed
    {
        return $this->request('GET', '/public/v1/contents/' . rawurlencode($id));
    }

    /**
     * Create a card. Leave `stage` out: deprecated, the API removes it on 2027-01-23.
     *
     * @param array<string, mixed> $body `title` and, optionally, `hook`, `script`, `tags`, `externalId`…
     */
    public function createContent(array $body): mixed
    {
        return $this->request('POST', '/public/v1/contents', body: $body);
    }

    /**
     * Create or update the card holding `externalId` (your own id). Re-running
     * an import never duplicates.
     *
     * @param array<string, mixed> $body `externalId`, `title`, …
     */
    public function upsertContent(array $body): mixed
    {
        return $this->request('POST', '/public/v1/contents/upsert', body: $body);
    }

    /**
     * Update a card: only the fields sent change, `null` clears one.
     *
     * @param array<string, mixed> $body
     */
    public function updateContent(string $id, array $body): mixed
    {
        return $this->request('PUT', '/public/v1/contents/' . rawurlencode($id), body: $body);
    }

    /**
     * Move a card to another column (to the bottom unless `$position` is given).
     *
     * @deprecated The idea box has no columns any more: the API removes it on 2027-01-23.
     */
    public function moveContent(string $id, string $stage, ?float $position = null): mixed
    {
        return $this->request(
            'PUT',
            '/public/v1/contents/' . rawurlencode($id) . '/move',
            body: $position === null ? ['stage' => $stage] : ['stage' => $stage, 'position' => $position],
        );
    }

    /**
     * Tie a card to a post scheduled from it (the post's `group`). A card
     * holds several posts: each call adds one. The card moves to `PUBLISHED`
     * when the first of them goes live.
     */
    public function linkContentPost(string $id, string $postGroup): mixed
    {
        return $this->request('PUT', '/public/v1/contents/' . rawurlencode($id) . '/post', body: ['postGroup' => $postGroup]);
    }

    /** Delete a card. */
    public function deleteContent(string $id): mixed
    {
        return $this->request('DELETE', '/public/v1/contents/' . rawurlencode($id));
    }

    /** The numbers of the published cards, keyed by card id. */
    public function contentsPerformance(): mixed
    {
        return $this->request('GET', '/public/v1/contents/performance');
    }

    // -- multi-tenant: one workspace per person you serve ------------------ //

    /** Your workspaces. */
    public function workspaces(): mixed
    {
        return $this->request('GET', '/public/v1/workspaces');
    }

    /**
     * Create a workspace (`name` is required and unique in the organization;
     * `type`, `timezone`, `language`, `about`, `website`… are optional).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createWorkspace(array $input): array
    {
        return $this->request('POST', '/public/v1/workspaces', body: $input);
    }

    /**
     * The workspace of this name, created when there is none. A workspace
     * carries no id of yours: its name is the key (the API refuses a second
     * one with the same name), so use something stable such as your tenant's
     * id. Safe to call again: it never makes a second one.
     *
     * @param array<string, mixed> $input same fields as {@see createWorkspace()}
     * @return array<string, mixed>
     */
    public function getOrCreateWorkspace(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('A workspace needs a name.');
        }

        $found = $this->findWorkspace($name);
        if ($found !== null) {
            return $found;
        }
        try {
            return $this->createWorkspace(['name' => $name] + $input);
        } catch (NadiaError $error) {
            // Created by someone else between the two calls.
            if ($error->status === 409 && ($found = $this->findWorkspace($name)) !== null) {
                return $found;
            }
            throw $error;
        }
    }

    /**
     * Headless connection of a channel: the URL to send the person to (the
     * platform's authorization page). Once it is over — success or failure —
     * UseNadia's return page sends them to `$redirectUrl`, with `added` and
     * one `integration` per channel added, or `error` in its query: read it
     * with {@see parseConnectReturn()}. Your own state (a tenant id, a nonce)
     * goes in `$redirectUrl`'s own query: it comes back as it was.
     *
     * @param string $provider The platform's identifier, as in `integrations()`
     *        (`instagram-standalone`, `tiktok`, `linkedin`…).
     * @param string|null $workspace The workspace the channel goes into (an id
     *        from {@see workspaces()}); the first one when left out.
     * @param string|null $refresh Reconnect an existing channel: its account id on the platform.
     * @return array{url: string}
     */
    public function connectLink(string $provider, ?string $workspace = null, ?string $redirectUrl = null, ?string $refresh = null): array
    {
        return $this->request('GET', '/public/v1/social/' . rawurlencode($provider), query: [
            'workspace' => $workspace,
            'redirectUrl' => $redirectUrl,
            'refresh' => $refresh,
        ]);
    }

    /**
     * Reads where {@see connectLink()} brought the person back: the full URL
     * or just its query string. `integration` can repeat, which `$_GET`
     * cannot show (the last one wins), hence this helper.
     *
     * @return array{added: ?string, integrations: list<string>, refused: int, error: ?string, query: array<string, string>}
     *         `refused` is how many of the Pages picked could not be added (0
     *         when none); `error` is one of `cancelled`, `not_in_plan`, `account_in_use`,
     *         `waitlist`, `refused`, `failed`, `page_failed`, `channel_limit`;
     *         `query` holds every other parameter (your own state).
     */
    public static function parseConnectReturn(string $urlOrQuery): array
    {
        $query = str_contains($urlOrQuery, '?') ? (string) parse_url($urlOrQuery, PHP_URL_QUERY) : ltrim($urlOrQuery, '?');
        $result = ['added' => null, 'integrations' => [], 'refused' => 0, 'error' => null, 'query' => []];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $value = urldecode($value);
            match ($key) {
                'added' => $result['added'] = $value,
                'integration' => $result['integrations'][] = $value,
                'refused' => $result['refused'] = (int) $value,
                'error' => $result['error'] = $value,
                default => $result['query'][$key] = $value,
            };
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function findWorkspace(string $name): ?array
    {
        $list = $this->workspaces();
        foreach (is_array($list) ? $list : [] as $workspace) {
            if (is_array($workspace) && isset($workspace['name']) && strcasecmp(trim((string) $workspace['name']), $name) === 0) {
                return $workspace;
            }
        }

        return null;
    }

    // -- uploads: in parts straight to the storage when the server
    // offers it, the whole file through the API otherwise ------------------ //

    /**
     * The type a file of this name is sent in parts as (`video/mp4`,
     * `image/jpeg`…), or `null` when {@see upload()} sends it whole through
     * `POST /public/v1/upload` (HEIC, MOV, AVIF…).
     */
    public static function uploadContentType(string $filename): ?string
    {
        $dot = strrpos($filename, '.');

        return $dot === false ? null : (self::DIRECT_TYPES[strtolower(substr($filename, $dot + 1))] ?? null);
    }

    /**
     * Upload a file from disk and get a path usable in a post.
     *
     * An MP4, JPEG, PNG, WebP or GIF goes in parts of 20 MB straight to the
     * storage (`POST /public/v1/uploads`, then its confirm): a part cut by the
     * network is sent again, and so are the parts the confirm says are
     * missing, before confirming once more. A server that does not take parts
     * answers a single PUT, which is done instead; a server without that
     * route and any other type (HEIC… which the server converts to JPEG) go
     * through `POST /public/v1/upload`, the whole file in one request: there
     * the server takes an image up to 10 MB and an MP4 up to 25 MB only
     * (`413 FILE_TOO_LARGE` beyond). A MOV or an M4V is refused there (`415`):
     * convert it to MP4 first.
     *
     * Returns the media: `id` and `path` always (what a post takes as
     * `image[].path`), plus `size`, `duration`, `width`, `height`, `codec` when
     * it went in parts or in a single PUT.
     *
     * @return array<string, mixed>
     */
    public function upload(string $path, ?string $filename = null, ?string $idempotencyKey = null): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("Cannot read the file {$path}.");
        }

        return $this->send(new UploadSource($path, null, $filename ?? basename($path), (int) filesize($path)), self::idempotency($idempotencyKey));
    }

    /**
     * Upload a file you already hold in memory, with its name.
     *
     * @return array<string, mixed>
     */
    public function uploadBytes(string $bytes, string $filename, ?string $idempotencyKey = null): array
    {
        return $this->send(new UploadSource(null, $bytes, $filename, strlen($bytes)), self::idempotency($idempotencyKey));
    }

    /**
     * Import a file from a public HTTPS URL into the media library
     * (`POST /public/v1/upload-from-url`): the path of the URL ends in `.png`,
     * `.jpg`, `.jpeg`, `.gif`, `.webp` or `.mp4`.
     *
     * A long import (not done within 25 s) is answered `202` by the server and
     * goes on there; it is read again here (`GET
     * /public/v1/upload-from-url/{importId}`) until it ends. Returns the media
     * either way; a failed import throws the {@see NadiaError} the server
     * would have answered at once (its status and `msg`).
     *
     * @return array<string, mixed>
     */
    public function uploadFromUrl(string $url, ?string $idempotencyKey = null): array
    {
        $current = $this->request('POST', '/public/v1/upload-from-url', body: ['url' => $url], headers: self::idempotency($idempotencyKey));
        if (!self::isUrlImport($current)) {
            return $current;
        }

        $waited = 0.0;
        $deadline = microtime(true) + $this->importTimeout;
        while (($current['status'] ?? null) === 'running') {
            if ($waited >= $this->importTimeout || microtime(true) >= $deadline) {
                throw new NadiaError(
                    504,
                    $current,
                    "The import from a URL {$current['id']} did not end within " . (int) round($this->importTimeout)
                        . ' s: read it again with GET /public/v1/upload-from-url/{importId}.',
                );
            }
            ($this->sleep)($this->importPollInterval);
            $waited += $this->importPollInterval;
            $current = $this->request('GET', '/public/v1/upload-from-url/' . rawurlencode((string) $current['id']));
        }

        if (($current['status'] ?? null) === 'done' && !empty($current['media'])) {
            return $current['media'];
        }
        $error = $current['error'] ?? ['statusCode' => 500, 'msg' => 'The import from a URL failed.'];
        throw new NadiaError((int) $error['statusCode'], ['msg' => $error['msg']], (string) $error['msg']);
    }

    /**
     * @param array<string, string> $idempotency the Idempotency-Key of the request that opens the upload
     * @return array<string, mixed>
     */
    private function send(UploadSource $source, array $idempotency): array
    {
        $type = self::uploadContentType($source->name);
        if ($type === null) {
            return $this->uploadWhole($source, $idempotency);
        }

        try {
            $opened = $this->request('POST', '/public/v1/uploads', body: [
                'filename' => $source->name,
                'contentType' => $type,
                'size' => $source->size,
            ], headers: $idempotency);
        } catch (NadiaError $error) {
            // No such route: a server from before the upload in parts.
            if ($error->status === 404 || $error->status === 405) {
                return $this->uploadWhole($source, $idempotency);
            }
            throw $error;
        }

        $parts = (int) ($opened['parts'] ?? 0);
        if ($parts > 0) {
            $this->sendParts($opened, $source, range(1, $parts));
        } else {
            $this->sendWhole($opened, $source);
        }

        for ($round = 1;; $round++) {
            try {
                return $this->request('POST', '/public/v1/uploads/' . rawurlencode((string) $opened['uploadId']) . '/confirm');
            } catch (NadiaError $error) {
                if ($error->status !== 409 || $round >= self::UPLOAD_ROUNDS) {
                    throw $error;
                }
                $missing = self::missingParts($error->body);
                if ($missing !== [] && $parts > 0) {
                    // What the storage did not get: only those, then confirm again.
                    $this->sendParts($opened, $source, $missing);
                } elseif (str_starts_with($error->getMessage(), 'CONFIRM_IN_PROGRESS')) {
                    ($this->sleep)(3.0);
                } else {
                    throw $error;
                }
            }
        }
    }

    /**
     * The whole file in one multipart request: `POST /public/v1/upload`.
     *
     * @param array<string, string> $idempotency
     * @return array<string, mixed>
     */
    private function uploadWhole(UploadSource $source, array $idempotency): array
    {
        return $this->request('POST', '/public/v1/upload', multipart: [
            'file' => ['filename' => $source->name, 'content' => $source->read(0, $source->size)],
        ], headers: $idempotency);
    }

    /**
     * The `Idempotency-Key` of a request that creates (plan 178): the
     * caller's, else a new UUID v4, the same on every retry of `request()`.
     *
     * @return array<string, string>
     */
    private static function idempotency(?string $key): array
    {
        if ($key === null || $key === '') {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
            $key = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        }

        return ['Idempotency-Key' => $key];
    }

    /**
     * Each part to `<uploadUrl>/<n>`, one after the other, each retried.
     *
     * @param array<string, mixed> $opened
     * @param list<int> $numbers
     */
    private function sendParts(array $opened, UploadSource $source, array $numbers): void
    {
        $size = (int) $opened['partSize'];
        foreach ($numbers as $n) {
            $start = ($n - 1) * $size;
            $this->put($opened['uploadUrl'] . '/' . $n, $source->read($start, min($size, $source->size - $start)), [
                'Content-Type' => 'application/octet-stream',
            ]);
        }
    }

    /**
     * The single PUT of a server that takes no parts.
     *
     * @param array<string, mixed> $opened
     */
    private function sendWhole(array $opened, UploadSource $source): void
    {
        $headers = [];
        foreach ((array) ($opened['headers'] ?? []) as $name => $value) {
            if (strtolower((string) $name) !== 'content-length') {
                $headers[(string) $name] = (string) $value;
            }
        }
        $this->put((string) $opened['uploadUrl'], $source->read(0, $source->size), $headers);
    }

    /**
     * A PUT of raw bytes, without the API key (the URL is the credential):
     * three tries on a network error, a 5xx or a 429, none on anything else.
     *
     * @param array<string, string> $headers
     */
    private function put(string $url, string $content, array $headers): void
    {
        $last = null;
        for ($attempt = 1; $attempt <= self::PART_TRIES; $attempt++) {
            try {
                [$status, , $raw] = ($this->transport)('PUT', $url, $headers, $content, $this->timeout);
                if ($status >= 200 && $status < 300) {
                    return;
                }
                $body = self::decode($raw);
                $last = new NadiaError($status, $body, NadiaError::messageOf($body) ?? "The upload answered {$status}");
                if (!$last->isTransient()) {
                    throw $last;
                }
            } catch (NadiaError $error) {
                if (!$error->isTransient()) {
                    throw $error;
                }
                $last = $error;
            }
            if ($attempt < self::PART_TRIES) {
                ($this->sleep)((float) $attempt);
            }
        }
        throw $last;
    }

    // -- helpers ------------------------------------------------------------ //

    /** @return list<int> The parts a 409 `UPLOAD_INCOMPLETE` names. */
    private static function missingParts(mixed $body): array
    {
        $found = is_array($body) ? ($body['missingParts'] ?? null) : null;

        return is_array($found) ? array_values(array_filter($found, static fn ($n) => is_int($n) && $n > 0)) : [];
    }

    /** An import answered 202, not yet a media (a media has a `path`). */
    private static function isUrlImport(mixed $value): bool
    {
        return is_array($value) && isset($value['id'], $value['status']) && is_string($value['id']) && is_string($value['status']) && !array_key_exists('path', $value);
    }

    private static function decode(string $raw): mixed
    {
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
    }

    /** @param array<string, mixed> $query */
    private static function queryString(array $query): string
    {
        $clean = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $clean[$key] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_array($value) => implode(',', array_map('strval', $value)),
                default => (string) $value,
            };
        }

        return http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, string|array{filename: string, content: string, contentType?: string}> $fields
     * @return array{0: string, 1: string} the body and its Content-Type
     */
    private static function multipartBody(array $fields): array
    {
        $boundary = '----usenadia' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $field) {
            $body .= "--{$boundary}\r\n";
            if (is_array($field)) {
                $filename = str_replace(['"', "\r", "\n"], '', $field['filename']);
                $body .= "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\n"
                    . 'Content-Type: ' . ($field['contentType'] ?? 'application/octet-stream') . "\r\n\r\n" . $field['content'] . "\r\n";
            } else {
                $body .= "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$field}\r\n";
            }
        }

        return [$body . "--{$boundary}--\r\n", "multipart/form-data; boundary={$boundary}"];
    }

    /**
     * cURL, the default transport.
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function curlTransport(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The cURL extension is required (or pass your own `transport`).');
        }
        // `Expect:` empty: cURL would otherwise wait a second for a `100 Continue`
        // before every part of an upload.
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $responseHeaders = [];
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeout)),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($handle);
        if ($raw === false) {
            $message = curl_error($handle);
            curl_close($handle);
            throw new NadiaError(0, null, "The request did not complete: {$message}");
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [$status, $responseHeaders, (string) $raw];
    }
}
