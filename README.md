# usenadia/usenadia-php

PHP SDK for the **UseNadia** public API (`/public/v1`) — schedule posts, manage
channels and workspaces, connect a channel without any UI of ours, check the
signature of a webhook. No dependency: PHP 8.1+, `ext-curl`, `ext-json`.

[UseNadia](https://usenadia.com) schedules your posts and answers comments and DMs on your social channels. Documentation: [usenadia.com/docs/cli/sdk](https://usenadia.com/docs/cli/sdk) · [API reference](https://usenadia.com/docs/public-api).

```bash
composer require usenadia/usenadia-php
```

Your API key is in the app, **Settings → API**.

## Quick start

The block below is not just an example: it is run as written against the real
API before every release. It drafts a
post on your first Instagram channel, far in the future, reads it back, then
deletes it.

<!-- smoke:start -->
```php
<?php

use UseNadia\Nadia;
use UseNadia\NadiaError;

$nadia = new Nadia(getenv('NADIA_API_KEY'));

$nadia->isConnected(); // throws NadiaError (401) on a bad key

$channels = $nadia->integrations();
$instagram = current(array_filter($channels, fn ($c) => $c['identifier'] === 'instagram-standalone'));

$created = $nadia->post([
    'type' => 'draft', // 'schedule' to publish at `date`, 'now' to publish now
    'date' => '2030-06-01T09:00:00.000Z',
    'shortLink' => false,
    'tags' => [],
    'posts' => [[
        'integration' => ['id' => $instagram['id']],
        'value' => [['content' => 'Drafted from the PHP SDK', 'image' => []]],
        'settings' => ['post_type' => 'post'],
    ]],
]);
$postId = $created[0]['postId'];

$drafts = $nadia->postList([
    'startDate' => '2030-06-01T00:00:00.000Z',
    'endDate' => '2030-06-02T00:00:00.000Z',
])['posts'];

$nadia->deletePost($postId); // the API never asks for a confirmation

try {
    $nadia->postList(); // startDate and endDate are required
} catch (NadiaError $error) {
    echo $error->status, ' ', $error->getMessage(); // 400 startDate must be a valid ISO 8601 date string; ...
}
```
<!-- smoke:end -->

Arguments are arrays with the field names of the API, answers are the decoded
JSON (arrays). Each channel has its own `settings` (TikTok:
`content_posting_method`, duet, stitch…; Instagram: `post_type`): ask the API
for them with `$nadia->request('GET', "/public/v1/integration-settings/{$channelId}")`.

## One workspace per person you serve (multi-tenant)

A workspace holds channels, posts and a team. If your product connects the
social accounts of your own customers, give each of them a workspace, send
them through a connection link, and read where they come back:

```php
$nadia = new UseNadia\Nadia(getenv('NADIA_API_KEY'));

// 1. The workspace of this customer, created the first time only. A workspace
//    carries no id of yours: its name is the key, so use something stable.
$workspace = $nadia->getOrCreateWorkspace([
    'name' => 'Halden Coffee (tenant_halden_42)',
    'timezone' => 'America/New_York',
    'type' => 'CLIENT',
]);

// 2. The link to send them to: the platform's authorization page. When they are
//    done (success or not), they land on UseNadia's return page, which sends
//    them to `redirectUrl` — no UseNadia account, no sign-in. Your own state
//    goes in its query and comes back as it was.
$link = $nadia->connectLink(
    'instagram-standalone',
    workspace: $workspace['id'],
    redirectUrl: 'https://app.example.com/social/callback?tenant=tenant_halden_42',
);
header('Location: ' . $link['url']);

// 3. On /social/callback:
$back = UseNadia\Nadia::parseConnectReturn($_SERVER['REQUEST_URI']);
// ['added' => 'instagram-standalone', 'integrations' => ['cm4…'], 'refused' => 0,
//  'error' => null, 'query' => ['tenant' => 'tenant_halden_42']]

// 4. Their channels, and only theirs:
$channels = $nadia->integrations($workspace['id']);
```

`error` is one of `cancelled`, `not_in_plan`, `account_in_use`, `waitlist`,
`refused`, `failed`, `page_failed`, `channel_limit`. To let a tool of theirs
post without seeing anyone else's channels, create a key limited to their
workspace (`$nadia->api->createApiKey([...])`, a `nws_…` key).

## Uploading a file

```php
$media = $nadia->upload('reel.mp4');            // a path, or uploadBytes($bytes, 'reel.mp4')
$media['path'];                                  // what a post takes as image[].path
```

An MP4, JPEG, PNG, WebP or GIF goes in parts of 20 MB straight to the
storage: a part cut by the network is sent again, and so are the parts the
server says are missing, before it confirms. Up to 500 MB. A server without the
upload in parts, or another image type (HEIC, which the server converts to
JPEG; AVIF…), gets the whole file in one request: there the server takes an
image up to 10 MB and an MP4 up to 25 MB only (`413 FILE_TOO_LARGE` beyond). A
MOV or an M4V is refused (`415`): convert it to MP4 first
(`ffmpeg -i in.mov -c copy -movflags +faststart out.mp4`).

A file already online goes in by its URL, downloaded by the server:

```php
$media = $nadia->uploadFromUrl('https://cdn.example.com/reel.mp4');
```

A long import (not done within 25 seconds) is answered `202` by the server and
goes on there: `uploadFromUrl` reads it again every 3 seconds until it ends (15
minutes at most: `importPollInterval`, `importTimeout`), and returns the
media all the same. A failed import throws the `NadiaError` the server would
have answered at once.

## Ideas

Every card of Ideas in the app is reachable: create one from anywhere (a voice
note, a Notion page, a DM), move it to its next stage, read its numbers once it
is published.

```php
$card = $nadia->createContent([
    'title' => 'Three mistakes when moving to Malta',
    'hook' => 'Nobody told me about the third one.',
]);

$nadia->moveContent($card['id'], 'SCRIPT');
$nadia->updateContent($card['id'], ['script' => '…']);

// Scheduled with $nadia->post([... 'posts' => [['group' => 'g-42', ...]]]):
$nadia->linkContentPost($card['id'], 'g-42'); // → PUBLISHED when it goes live

$numbers = $nadia->contentsPerformance(); // keyed by card id
```

Stages (`stage`), in order: `IDEA`, `SCRIPT`, `VALIDATED`, `TO_SHOOT`,
`TO_EDIT`, `TO_SCHEDULE`, `PUBLISHED`.

## How it is built

Two layers, and the split is deliberate — the same as the Node and Python SDKs.

- **`src/Api.php`** — the transport. One method per operation of
  the API's specification, named after its `operationId`, generated, never
  edited by hand. Unlike the Node and
  Python clients it is committed: a Composer package is installed from a git
  tag, with no build step.
- **`src/Nadia.php`** — this SDK's own surface: the common calls with the names
  of the other SDKs, typed errors, retries, uploads, the multi-tenant helpers.
  Small, hand-written, reviewed.

Everything the facade does not name is on `$nadia->api`, with the same
guarantees (errors, retries, rate limit):

```php
$nadia->api->getChannelAnalytics($channelId, ['date' => '7']);   // path, then query, then body
$nadia->api->createWebhook(['name' => 'Alerts', 'url' => 'https://example.com/hook', 'events' => ['post.failed']]);
$nadia->request('DELETE', '/public/v1/webhooks/w1');             // or any route by its path
```

## Webhooks

UseNadia signs every webhook it sends the [Standard Webhooks](https://www.standardwebhooks.com)
way: `webhook-signature` is `v1,` + the base64 HMAC-SHA256 of
`<webhook-id>.<webhook-timestamp>.<raw body>`, keyed with the base64 after
`whsec_` of the webhook's secret (returned once, when you create the webhook).
Verify against the **raw** body: decoding then encoding the JSON again breaks the
signature.

```php
use UseNadia\NadiaWebhookError;
use UseNadia\Webhooks;

try {
    $event = Webhooks::parse(getenv('NADIA_WEBHOOK_SECRET'), getallheaders(), file_get_contents('php://input'));
} catch (NadiaWebhookError $error) {
    http_response_code(401); // $error->reason: missing_header, bad_signature, stale, bad_body
    exit;
}

if ($event['type'] === 'post.failed') {
    error_log(json_encode($event['data']));
}
http_response_code(204);
```

`Webhooks::parse` rejects a timestamp more than 5 minutes away (`tolerance: 300`,
`null` to turn it off) and returns the envelope `['type', 'id', 'timestamp',
'workspace_id', 'data']`; `id` (the `webhook-id` header) is the same on every
retry and every resend. For the check alone:
`Webhooks::verifySignature($secret, $id, $timestamp, $signature, $body)` → `bool`.
Headers can be `getallheaders()`, a PSR-7 `getHeaders()` or `$_SERVER`.

## Errors, retries and the rate limit

Every response with a status ≥ 400 throws a `UseNadia\NadiaError` carrying
`status` (0 when the request never completed), `body` and the API's message
(`getMessage()`). `isTransient()` is true for 0, 429 and 5xx — those are retried
automatically (twice by default, `new Nadia($key, retries: 0)` to turn it off),
a 429 after the `Retry-After` it gave. After each call,
`$nadia->lastRateLimit` holds `limit`, `remaining`, `reset` (seconds until the window ends) and `retryAfter`.
`post()` and the uploads send an `Idempotency-Key`, the same on every retry, so
a retry never creates twice; `post($body, idempotencyKey: '…')` gives your own,
to repeat a call safely for 24 hours.
`postDryRun($body)` has the server check a post and write nothing: what would
be created (`['dryRun' => true, 'posts' => [...]]`), or the same `NadiaError`.
`cancelPost($id)` takes a scheduled post off the schedule: back to draft, its
date kept, until a minute before its time.

## Confirmations

None since 2026-12-04: the API does what the key asks, deletions included, on
the first call, so this SDK has nothing to confirm (the Node and Python SDKs
keep `NadiaConfirmationRequired` for a server that would still answer `428`).
To limit what a program can reach, give it a key limited to some workspaces.

## Your own HTTP

cURL is the default. To use something else (a PSR-18 client, a proxy, a test
double), pass a `transport`: `fn (string $method, string $url, array $headers,
?string $body, int $timeout): array` returning `[status, headers (names in lower
case), body]` and throwing `NadiaError` with status 0 when nothing came back.

## This repository

It is a read-only mirror: each release is generated from UseNadia's own
repository, where the client is checked against the API's specification, tested
on PHP 8.1 and 8.4, then run against the real API before it is tagged here. A
bug or an idea: open an issue, or write to support@usenadia.com.
