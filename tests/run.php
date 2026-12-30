<?php

// SUFI test suite. Runs against the sandbox started by scripts/test.sh.
// Plain PHP harness for a single-file app with no Composer/PHPUnit tree.
// No network access beyond localhost.

declare(strict_types=1);

$instance = rtrim((string) getenv('SUFI_URL'), '/');
$prefix   = rtrim((string) getenv('SUFI_PREFIX_URL'), '/');
$remote   = rtrim((string) getenv('SUFI_REMOTE_URL'), '/');
$db_path  = (string) getenv('SUFI_DB');
$pdb_path = (string) getenv('SUFI_PREFIX_DB');
$key      = (string) getenv('SUFI_REMOTE_KEY');
$rlog     = (string) getenv('SUFI_REMOTE_LOG');
$root_dir = dirname(dirname($db_path));

$count    = 0;
$failures = 0;

// ── helpers ───────────────────────────────────────────────────────────────────

function section(string $name): void
{
    echo "\n\033[1m{$name}\033[0m\n";
}

function check(string $label, $expected, $actual): void
{
    global $count, $failures;
    $count++;
    if ($expected === $actual) {
        echo "  \033[32mok\033[0m   {$label}\n";
        return;
    }
    $failures++;
    echo "  \033[31mFAIL\033[0m {$label}\n";
    echo "       expected: " . var_export($expected, true) . "\n";
    echo "       actual:   " . var_export($actual, true) . "\n";
}

function expect(string $label, int $status, array $response): array
{
    check("{$label} → {$status}", $status, $response[0]);
    return $response;
}

/** @return array{0:int,1:array<string,array<int,string>>,2:string} */
function http(string $method, string $url, ?string $body = null, array $headers = [], ?string &$jar = null): array
{
    $headers[] = 'Connection: close';
    if ($jar !== null && $jar !== '') {
        $headers[] = 'Cookie: ' . $jar;
    }
    $options = ['http' => [
        'method'          => $method,
        'header'          => implode("\r\n", $headers),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 10,
    ]];
    if ($body !== null) {
        $options['http']['content'] = $body;
    }

    $response = @file_get_contents($url, false, stream_context_create($options));
    $raw      = $http_response_header ?? [];

    $status = 0;
    $out    = [];
    foreach ($raw as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            $out    = [];
            continue;
        }
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $out[strtolower(trim($name))][] = trim($value);
        }
    }

    if ($jar !== null) {
        foreach ($out['set-cookie'] ?? [] as $cookie) {
            $pair = trim(explode(';', $cookie)[0]);
            if (str_contains($pair, '=')) {
                $jar = $pair;
            }
        }
    }

    return [$status, $out, (string) $response];
}

function post(string $url, array $fields, ?string &$jar = null): array
{
    return http(
        'POST',
        $url,
        http_build_query($fields),
        ['Content-Type: application/x-www-form-urlencoded'],
        $jar
    );
}

function sign_post(
    string $url,
    array $payload,
    string $key_path,
    string $key_id,
    ?string $send_body = null,
    string $digest_algo = 'sha256',
    string $digest_label = 'SHA-256',
    ?string $date_override = null
): array {
    $json   = json_encode($payload);
    $parts  = parse_url($url);
    $host   = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $path   = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $date   = $date_override ?? gmdate('D, d M Y H:i:s \G\M\T');
    $digest = base64_encode(hash($digest_algo, $json, true));

    $string = "(request-target): post {$path}\nhost: {$host}\ndate: {$date}\ndigest: {$digest_label}={$digest}";
    openssl_sign($string, $signature, openssl_get_privatekey(file_get_contents($key_path)), OPENSSL_ALGO_SHA256);

    return http('POST', $url, $send_body ?? $json, [
        'Host: ' . $host,
        'Date: ' . $date,
        'Digest: ' . $digest_label . '=' . $digest,
        'Content-Type: application/activity+json',
        'Signature: keyId="' . $key_id . '",algorithm="rsa-sha256",'
            . 'headers="(request-target) host date digest",signature="' . base64_encode($signature) . '"',
    ]);
}

function rfc9421_post(
    string $url,
    array $payload,
    string $key_path,
    string $key_id,
    array $opts = []
): array {
    $json   = json_encode($payload);
    $parts  = parse_url($url);
    $host   = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $path   = $parts['path'] ?? '/';
    $date   = $opts['date'] ?? gmdate('D, d M Y H:i:s \G\M\T');
    $digest = 'sha-256=:' . base64_encode(hash('sha256', $json, true)) . ':';

    $components = $opts['components'] ?? ['@method', '@path', 'host', 'date', 'content-digest'];
    $params     = '("' . implode('" "', $components) . '")';
    if (!($opts['omit_created'] ?? false)) {
        $params .= ';created=' . ($opts['created'] ?? time());
    }
    if (isset($opts['expires'])) {
        $params .= ';expires=' . $opts['expires'];
    }
    $params .= ';keyid="' . $key_id . '";alg="rsa-v1_5-sha256"';

    $lines = [];
    foreach ($components as $name) {
        $value = match ($name) {
            '@method'        => 'POST',
            '@path'          => $path,
            'host'           => $host,
            'date'           => $date,
            'content-digest' => $digest,
            default          => '',
        };
        $lines[] = '"' . $name . '": ' . $value;
    }
    $lines[] = '"@signature-params": ' . $params;
    $base = implode("\n", $lines);
    openssl_sign($base, $signature, openssl_get_privatekey(file_get_contents($key_path)), OPENSSL_ALGO_SHA256);

    $headers = [
        'Host: ' . $host,
        'Content-Digest: ' . $digest,
        'Content-Type: application/activity+json',
        'Signature-Input: sig1=' . $params,
        'Signature: sig1=:' . base64_encode($signature) . ':',
    ];
    if ($date !== '') {
        $headers[] = 'Date: ' . $date;
    }

    return http('POST', $url, $json, $headers);
}

function json_body(array $response): array
{
    return json_decode($response[2], true) ?: [];
}

function db(string $path, string $sql, array $params = []): array
{
    $stmt = (new PDO('sqlite:' . $path))->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function token(string $html): ?string
{
    return preg_match('/const CSRF_TOKEN = "([^"]+)"/', $html, $m) ? $m[1] : null;
}

function png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function png_bytes(int $width, int $height): string
{
    $raw = str_repeat("\x00" . str_repeat("\x00", $width), $height);
    return "\x89PNG\r\n\x1a\n"
        . png_chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0))
        . png_chunk('IDAT', gzcompress($raw, 9))
        . png_chunk('IEND', '');
}

/** Header-only PNG: enough for getimagesize, no image data. */
function png_header(int $width, int $height): string
{
    return "\x89PNG\r\n\x1a\n"
        . png_chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0))
        . png_chunk('IEND', '');
}

/** Minimal valid 8-bit mono WAV for upload tests. */
function wav_bytes(): string
{
    $data = str_repeat("\x80", 800);
    $fmt = pack('vvVVvv', 1, 1, 8000, 8000, 1, 8);
    return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVE'
        . 'fmt ' . pack('V', 16) . $fmt
        . 'data' . pack('V', strlen($data)) . $data;
}

function multipart(array $fields, string $filename, string $type, string $data): array
{
    $boundary = '----sufi' . bin2hex(random_bytes(8));
    $body     = '';
    foreach ($fields as $key => $value) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
    }
    $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
        . "Content-Type: {$type}\r\n\r\n{$data}\r\n--{$boundary}--\r\n";

    return [$body, 'Content-Type: multipart/form-data; boundary=' . $boundary];
}

function form_token(string $html): ?string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : null;
}

// ── discovery ─────────────────────────────────────────────────────────────────

section('Discovery');

$r = expect('webfinger', 200, http('GET', "{$instance}/.well-known/webfinger?resource=acct:alice@x"));
check('webfinger is JRD', true, str_contains(implode(',', $r[1]['content-type'] ?? []), 'application/jrd+json'));
$jrd = json_body($r);
check('webfinger subject', 'acct:alice@' . parse_url($instance, PHP_URL_HOST) . ':' . parse_url($instance, PHP_URL_PORT), $jrd['subject'] ?? null);
$self = array_values(array_filter($jrd['links'] ?? [], fn($l) => ($l['rel'] ?? '') === 'self'))[0]['href'] ?? null;
check('webfinger self points at actor', "{$instance}/ap/actor", $self);

$r = expect('host-meta', 200, http('GET', "{$instance}/.well-known/host-meta"));
check('host-meta advertises lrdd', true, str_contains($r[2], 'lrdd'));

$r = expect('nodeinfo discovery', 200, http('GET', "{$instance}/.well-known/nodeinfo"));
check('nodeinfo link', "{$instance}/ap/nodeinfo", json_body($r)['links'][0]['href'] ?? null);

$r = expect('nodeinfo document', 200, http('GET', "{$instance}/ap/nodeinfo"));
$nodeinfo = json_body($r);
check('nodeinfo version', '2.1', $nodeinfo['version'] ?? null);
check('nodeinfo software', 'sufi', $nodeinfo['software']['name'] ?? null);
check('nodeinfo protocols', ['activitypub'], $nodeinfo['protocols'] ?? null);
check('nodeinfo closed registrations', false, $nodeinfo['openRegistrations'] ?? null);

$r = expect('actor', 200, http('GET', "{$instance}/ap/actor"));
check('actor is activity+json', true, str_contains(implode(',', $r[1]['content-type'] ?? []), 'application/activity+json'));
$actor = json_body($r);
check('actor id', "{$instance}/ap/actor", $actor['id'] ?? null);
check('actor username', 'alice', $actor['preferredUsername'] ?? null);
check('actor inbox', "{$instance}/ap/inbox", $actor['inbox'] ?? null);
check('actor has public key', true, str_contains((string) ($actor['publicKey']['publicKeyPem'] ?? ''), 'BEGIN PUBLIC KEY'));
check('actor key id', "{$instance}/ap/actor#main-key", $actor['publicKey']['id'] ?? null);
check('actor auto-created from config', 'Alice', $actor['name'] ?? null);
check('one actor row', 1, count(db($db_path, 'SELECT * FROM Actor')));

// ── routing ───────────────────────────────────────────────────────────────────

section('Routing');

$r = expect('profile page', 200, http('GET', "{$instance}/"));
check('profile shows handle', true, str_contains($r[2], 'alice@' . parse_url($instance, PHP_URL_HOST) . ':' . parse_url($instance, PHP_URL_PORT)));
check(
    'profile page sends a CSP',
    true,
    str_contains(implode(',', $r[1]['content-security-policy'] ?? []), "default-src 'none'")
);
check(
    'public CSP allows media attachments',
    true,
    str_contains(implode(',', $r[1]['content-security-policy'] ?? []), "media-src 'self' https:")
);
check('owner login points at the panel', true, str_contains($r[2], 'href="' . "{$instance}/sufi/" . '"'));
expect('@handle page', 200, http('GET', "{$instance}/@alice"));
expect('unknown path', 404, http('GET', "{$instance}/nope"));
expect('fonts served in dev', 200, http('GET', "{$instance}/fonts/anton-latin.woff2"));
expect('sys/ not served in dev', 404, http('GET', "{$instance}/sys/private.pem"));
expect('scripts not served in dev', 404, http('GET', "{$instance}/scripts/ops/backup.sh"));
expect('templates not served in dev', 404, http('GET', "{$instance}/templates/panel.php"));
$r = expect('fonts served via router', 200, http('GET', "{$instance}/ap/fonts/anton-latin.woff2"));
check('font content type', true, str_contains(implode(',', $r[1]['content-type'] ?? []), 'font/woff2'));
expect('font traversal blocked', 404, http('GET', "{$instance}/ap/fonts/..%2Fprivate.pem"));

section('Actor handles');

require_once $root_dir . '/sys/delivery.php';
check('handle from plain path', '@bob@example.com', \SUFI\actor_handle('https://example.com/u/bob'));
check('handle from mastodon path', '@lin@mastodon.social', \SUFI\actor_handle('https://mastodon.social/@lin'));
check('preferred username wins', '@real@example.com', \SUFI\actor_handle('https://example.com/@alias', ['preferredUsername' => 'real']));
check('handle keeps port', '@bob@127.0.0.1:8000', \SUFI\actor_handle('http://127.0.0.1:8000/u/bob'));

// Outbound delivery targets are remote-controlled; the fetch guard applies to
// them too, not just to actor lookups.
$GLOBALS['allow_private_fetch'] = false;
check('fetch guard rejects plain http', null, \SUFI\fetch_allowed_url('http://example.com/ap/actor'));
check('fetch guard rejects private addresses', null, \SUFI\fetch_allowed_url('https://127.0.0.1/ap/actor'));
check('fetch guard rejects metadata addresses', null, \SUFI\fetch_allowed_url('https://169.254.169.254/latest/meta-data'));
$GLOBALS['allow_private_fetch'] = true;

// ── API auth ──────────────────────────────────────────────────────────────────

section('API authentication');

expect('create post without password', 401, post("{$instance}/ap/post", ['content' => 'x']));
expect('create post with wrong password', 401, post("{$instance}/ap/post", ['content' => 'x', 'password' => 'nope']));
expect('inbox listing without auth', 401, http('GET', "{$instance}/ap/inbox"));
expect('follow action without password', 401, post("{$instance}/ap/action", ['user' => '@bob@example.com', 'action' => 'Follow']));

// ── posts ─────────────────────────────────────────────────────────────────────

section('Posts (password API)');

$r = expect('create post', 200, post("{$instance}/ap/post", ['content' => 'first post', 'password' => 'testpass']));
$create = json_body($r);
check('create is a Create activity', 'Create', $create['type'] ?? null);
check('note content is html', '<p>first post</p>', $create['object']['content'] ?? null);
check('note attributed to actor', "{$instance}/ap/actor", $create['object']['attributedTo'] ?? null);
$guid = basename((string) ($create['object']['id'] ?? ''));
check('note id is under /ap/post/', true, str_starts_with((string) ($create['object']['id'] ?? ''), "{$instance}/ap/post/"));

$r = expect('fetch post', 200, http('GET', "{$instance}/ap/post/{$guid}"));
check('post URL serves the Note', 'Note', json_body($r)['type'] ?? null);
check('post URL id is the Note id', $create['object']['id'], json_body($r)['id'] ?? null);

$r = expect('formatting post', 200, post("{$instance}/ap/post", [
    'content' => "hello <script>alert(1)</script>\n\nsecond https://example.com/x",
    'password' => 'testpass',
]));
$html = json_body($r)['object']['content'] ?? '';
check('content is wrapped in paragraphs', true, str_starts_with($html, '<p>'));
check('content escapes html', true, str_contains($html, '&lt;script&gt;'));
check('content has no raw script', false, str_contains($html, '<script>'));
check('content linkifies urls', true, str_contains($html, '<a href="https://example.com/x"'));
check('content splits paragraphs', true, str_contains($html, '</p><p>second'));

$r = post("{$instance}/ap/post", ['content' => str_repeat('a', 501), 'password' => 'testpass']);
check('overlong post rejected', 400, $r[0]);

$r = expect('outbox', 200, http('GET', "{$instance}/ap/outbox"));
check('outbox has two items', 2, json_body($r)['totalItems'] ?? null);

section('Visibility and content warnings');

$r = expect('private post', 200, post("{$instance}/ap/post", [
    'content' => 'followers only', 'visibility' => 'private', 'password' => 'testpass',
]));
$private = json_body($r)['object'];
check('private post audience', ["{$instance}/ap/followers"], $private['to'] ?? null);
check('private post cc empty', [], $private['cc'] ?? null);

$r = expect('outbox after private post', 200, http('GET', "{$instance}/ap/outbox"));
check('private post is not in the outbox', 2, json_body($r)['totalItems'] ?? null);
expect('private post URL is not publicly fetchable', 404, http('GET', (string) $private['id']));

$r = expect('unlisted post', 200, post("{$instance}/ap/post", [
    'content' => 'unlisted', 'visibility' => 'unlisted', 'password' => 'testpass',
]));
$unlisted = json_body($r)['object'];
check('unlisted post to followers', ["{$instance}/ap/followers"], $unlisted['to'] ?? null);
check('unlisted post cc public', ['https://www.w3.org/ns/activitystreams#Public'], $unlisted['cc'] ?? null);
expect('unlisted post URL is public', 200, http('GET', (string) $unlisted['id']));

$r = expect('outbox after unlisted post', 200, http('GET', "{$instance}/ap/outbox"));
check('unlisted post is not enumerated in the outbox', 2, json_body($r)['totalItems'] ?? null);

// The public profile page is readable by anyone, so it must not leak these.
$r = expect('profile page after visibility posts', 200, http('GET', "{$instance}/"));
check('profile hides private posts', false, str_contains($r[2], 'followers only'));
check('profile hides unlisted posts', false, str_contains($r[2], '>unlisted<'));

$r = expect('post with content warning', 200, post("{$instance}/ap/post", [
    'content' => 'the spoiler', 'spoiler_text' => 'spoilers ahead', 'password' => 'testpass',
]));
$cw = json_body($r)['object'];
check('content warning summary', true, str_contains((string) ($cw['summary'] ?? ''), 'spoilers ahead'));
check('content warning sensitive', true, $cw['sensitive'] ?? null);

$r = expect('profile page with a content warning', 200, http('GET', "{$instance}/"));
check(
    'content warning is collapsed on the profile',
    true,
    str_contains($r[2], '<details class="cw">') && str_contains($r[2], 'reveal entry')
);

$r = post("{$instance}/ap/post", ['content' => 'x', 'visibility' => 'secret', 'password' => 'testpass']);
check('invalid visibility rejected', 400, $r[0]);

section('Mentions and hashtags');

$remote_host = parse_url($remote, PHP_URL_HOST) . ':' . parse_url($remote, PHP_URL_PORT);
$local_host  = parse_url($instance, PHP_URL_HOST) . ':' . parse_url($instance, PHP_URL_PORT);

$r = expect('post with mentions and hashtag', 200, post("{$instance}/ap/post", [
    'content'  => "hello @bob@{$remote_host} and @alice@{$local_host} #Hola",
    'password' => 'testpass',
]));
$tagged = json_body($r)['object'];
check('mention is linked', true, str_contains($tagged['content'] ?? '', 'class="mention"'));
check('hashtag is linked', true, str_contains($tagged['content'] ?? '', 'class="hashtag"'));

$by_name = [];
foreach ($tagged['tag'] ?? [] as $tag) {
    $by_name[$tag['name']] = $tag;
}
check('remote mention resolved', "{$remote}/u/bob", $by_name["@bob@{$remote_host}"]['href'] ?? null);
check('self mention resolved', "{$instance}/ap/actor", $by_name["@alice@{$local_host}"]['href'] ?? null);
check('hashtag tag href', "{$instance}/tags/hola", $by_name['#Hola']['href'] ?? null);

$r = expect('tag page', 200, http('GET', "{$instance}/tags/hola"));
check('tag page lists the post', true, str_contains($r[2], 'Hola'));

$r = expect('post with unicode hashtag', 200, post("{$instance}/ap/post", [
    'content' => 'accented #café', 'password' => 'testpass',
]));
$r = expect('unicode tag page', 200, http('GET', "{$instance}/tags/caf%C3%A9"));
check('unicode tag page lists the post', true, str_contains($r[2], 'café'));

$r = expect('update post', 200, post("{$instance}/ap/post/{$guid}", ['action' => 'update', 'content' => 'edited', 'password' => 'testpass']));
check('update activity type', 'Update', json_body($r)['type'] ?? null);
$r = expect('fetch updated post', 200, http('GET', "{$instance}/ap/post/{$guid}"));
check('updated content', '<p>edited</p>', json_body($r)['content'] ?? null);

// ── outbox pagination ────────────────────────────────────────────────────────

section('Outbox pagination');

for ($i = 0; $i < 4; $i++) {
    expect("seed post {$i}", 200, post("{$instance}/ap/post", ['content' => "page {$i}", 'password' => 'testpass']));
}

$r = expect('outbox collection', 200, http('GET', "{$instance}/ap/outbox"));
$collection = json_body($r);
$total      = (int) ($collection['totalItems'] ?? 0);
check('collection type', 'OrderedCollection', $collection['type'] ?? null);
check('collection first page', true, str_ends_with((string) ($collection['first'] ?? ''), '?page=true'));
check('collection last page', true, str_contains((string) ($collection['last'] ?? ''), 'max_id='));
check('total counts public posts', count(db($db_path, "SELECT * FROM Post WHERE visibility = 'public'")), $total);

$url   = $collection['first'];
$items = 0;
$pages = 0;
$seen  = [];
while ($url !== null && $pages < 20) {
    $page = json_body(expect('outbox page ' . ($pages + 1), 200, http('GET', $url)));
    check('page type', 'OrderedCollectionPage', $page['type'] ?? null);
    check('page partOf', "{$instance}/ap/outbox", $page['partOf'] ?? null);
    foreach ($page['orderedItems'] ?? [] as $item) {
        $seen[$item['object']['id'] ?? $item['id'] ?? ''] = true;
    }
    $items += count($page['orderedItems'] ?? []);
    $url    = $page['next'] ?? null;
    $pages++;
}
check('pages cover every post', $total, $items);
check('no duplicate posts', $total, count($seen));
check('page size respected', (int) ceil($total / 2), $pages);

// ── panel ─────────────────────────────────────────────────────────────────────

section('Panel');

expect('panel canonical redirect', 302, http('GET', "{$instance}/sufi"));
$jar = '';
$r = expect('login form', 200, http('GET', "{$instance}/sufi/", null, [], $jar));
check('login form has password field', true, str_contains($r[2], 'name="password"'));
check('gate CSP allows self-hosted fonts', true, str_contains(implode(',', $r[1]['content-security-policy'] ?? []), "font-src 'self'"));
check('panel CSP allows media attachments', true, str_contains(implode(',', $r[1]['content-security-policy'] ?? []), "media-src 'self' https:"));
$login_csrf = form_token($r[2]);
check('login form has csrf token', true, $login_csrf !== null);

$r = expect('wrong password redirects', 302, post("{$instance}/sufi/", ['password' => 'wrong', 'csrf_token' => $login_csrf]));
check('wrong password flags error', true, str_contains(implode(',', $r[1]['location'] ?? []), 'error=1'));

$r = expect('login without csrf redirects', 302, post("{$instance}/sufi/", ['password' => 'testpass']));
check('login without csrf is refused', true, str_contains(implode(',', $r[1]['location'] ?? []), 'error=1'));

$r = expect('login', 302, post("{$instance}/sufi/", ['password' => 'testpass', 'csrf_token' => $login_csrf], $jar));
check('login redirects to panel', "{$instance}/sufi/", $r[1]['location'][0] ?? null);
check('session cookie set', true, str_starts_with($jar, 'PHPSESSID='));
check('cookie is httponly', true, str_contains(implode(',', $r[1]['set-cookie'] ?? []), 'HttpOnly'));

$r = expect('panel with session', 200, http('GET', "{$instance}/sufi/", null, [], $jar));
check('panel rendered', true, str_contains($r[2], 'id="compose"'));
check('panel renders attachment cards', true, str_contains($r[2], 'function renderAttachments'));
$r = expect('panel alias /sufi/panel/', 200, http('GET', "{$instance}/sufi/panel/", null, [], $jar));
check('panel alias renders the panel', true, str_contains($r[2], 'id="compose"'));
check('panel BASE is instance root', true, str_contains($r[2], 'const BASE = ' . json_encode($instance)));
$csrf = token($r[2]);
check('panel exposes csrf token', true, $csrf !== null);
$tr = expect('thread part one', 200, post("{$instance}/ap/post", [
    'content' => 'thread part one', 'csrf_token' => $csrf,
], $jar));
$thread_first = json_body($tr);
$tr = expect('thread part two', 200, post("{$instance}/ap/post", [
    'content' => 'thread part two',
    'in_reply_to' => $thread_first['object']['id'],
    'csrf_token' => $csrf,
], $jar));
$thread_second = json_body($tr);
check('thread part two replies to part one', $thread_first['object']['id'], $thread_second['object']['inReplyTo'] ?? null);
$first_guid = basename((string) ($thread_first['object']['id'] ?? ''));
$second_guid = basename((string) ($thread_second['object']['id'] ?? ''));
post("{$instance}/ap/post/{$second_guid}", ['action' => 'delete', 'csrf_token' => $csrf], $jar);
post("{$instance}/ap/post/{$first_guid}", ['action' => 'delete', 'csrf_token' => $csrf], $jar);
expect('private post URL with a session', 200, http('GET', (string) $private['id'], null, [], $jar));
check(
    'every tab button has an id',
    true,
    str_contains($r[2], 'id="tab-posts"') && str_contains($r[2], 'id="tab-timeline"')
    && str_contains($r[2], 'id="tab-inbox"')
    && str_contains($r[2], 'id="tab-people"') && str_contains($r[2], 'id="tab-profile"')
);
check(
    'timeline is the default tab',
    true,
    str_contains($r[2], 'class="tab active" id="tab-timeline"')
    && str_contains($r[2], 'id="panel-posts" style="display:none"')
);
check(
    'avatar upload field present',
    true,
    str_contains($r[2], 'id="avatar-file"') && str_contains($r[2], 'id="avatar-preview"')
);
check(
    'timeline reply filter present',
    true,
    str_contains($r[2], 'id="hide-followed-replies"')
);
check(
    'panel has thread dialog and fresh button',
    true,
    str_contains($r[2], 'id="thread-dialog"') && str_contains($r[2], 'id="timeline-fresh"')
);
check(
    'panel has reaction helpers',
    true,
    str_contains($r[2], 'function reactionButtons') && str_contains($r[2], 'function openThread')
);
check(
    'panel has moderation, reply target, autocomplete and thread UI',
    true,
    str_contains($r[2], 'id="reply-target"')
    && str_contains($r[2], 'id="suggest-box"')
    && str_contains($r[2], 'id="thread-blocks"')
    && str_contains($r[2], 'id="inbox-kind"')
    && str_contains($r[2], 'function addThreadBlock')
    && str_contains($r[2], 'function moderationMenu')
    && str_contains($r[2], 'data-reply-label')
);
check(
    'panel has drafts, media tab and lightbox UI',
    true,
    str_contains($r[2], 'id="drafts-dialog"')
    && str_contains($r[2], 'id="tab-media"')
    && str_contains($r[2], 'id="lightbox-dialog"')
    && str_contains($r[2], 'function queueDraftSave')
    && str_contains($r[2], 'function loadMedia')
    && str_contains($r[2], 'audio/mpeg')
    && str_contains($r[2], 'data-edit-attachment')
);

$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
if ($node !== '' && preg_match('#<script>(.*?)</script>#s', $r[2], $script_match)) {
    $script_file = tempnam(sys_get_temp_dir(), 'sufi-js-');
    file_put_contents($script_file, $script_match[1]);
    $js_output = [];
    $js_code   = 0;
    exec(escapeshellarg($node) . ' --check ' . escapeshellarg($script_file) . ' 2>&1', $js_output, $js_code);
    check('panel javascript parses', 0, $js_code);

    // Hostile-fixture guard: remote actors control handles, urls and text,
    // so the group renderers must escape everything they inject.
    $harness_file = tempnam(sys_get_temp_dir(), 'sufi-js-');
    file_put_contents($harness_file, <<<'JS'
'use strict';
const fs = require('fs');
// Top-level loadTimeline(true) awaits fetch() before touching real DOM: keep
// fetch pending forever so the include neither hits the network nor rejects.
globalThis.fetch = () => new Promise(() => {});
const autoEl = () => ({
    value: '', innerHTML: '', textContent: '', style: {},
    classList: { toggle() {}, add() {}, remove() {} },
    addEventListener() {}, focus() {},
});
const byId = {};
globalThis.document = {
    // Renderers probe for already-shown inbox nodes; a fresh DOM has none.
    getElementById: id => /^inbox-/.test(id) ? null : (byId[id] ??= autoEl()),
    querySelector: () => null,
    querySelectorAll: () => [],
};
globalThis.location = { href: '', origin: 'http://127.0.0.1' };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));

const hostileReply = {
    id: 11,
    actor_uri: 'https://evil.example/users/x',
    actor_handle: '<img src=x onerror=alert(1)>',
    object_uri: 'x" onmouseover="alert(1)',
    preview: '<script>alert(1)</script>',
    created_at: '2026-11-20 10:00:00',
    is_read: 0,
    has_children: true,
    children: { replies: [{
        id: 12, actor_uri: 'https://evil.example/users/y', actor_handle: 'y@evil.example',
        object_uri: 'https://evil.example/note/12', preview: '<script>alert(2)</script>',
        created_at: '2026-11-20 11:00:00', is_read: 0, has_children: false,
    }] },
};
const localGroup = {
    type: 'group',
    parent_uri: 'https://local.test/ap/post/abc',
    parent: { local: true, content: 'Fish & Chips <b>bold</b>' },
    count: 2,
    is_read: 0,
    replies: [hostileReply, {
        id: 13, actor_uri: 'https://ok.example/u', actor_handle: 'ok@ok.example',
        object_uri: '', preview: 'plain', created_at: '2026-11-21 09:00:00',
        is_read: 1, has_children: false,
    }],
};
const remoteGroup = {
    type: 'group',
    parent_uri: 'https://remote.example/note?id=1&x=2',
    parent: { local: false },
    count: 1,
    is_read: 1,
    replies: [{
        id: 21, actor_uri: 'https://remote.example/u', actor_handle: 'r@remote.example',
        object_uri: 'https://remote.example/note/21', preview: 'hello',
        created_at: '2026-11-22 08:00:00', is_read: 1, has_children: false,
    }],
};

const out = renderInboxGroup(localGroup, 0) + renderInboxGroup(remoteGroup, 0);
const failures = [];
const no = (label, bad) => { if (bad) failures.push(label); };

// No raw markup or attribute breakout from hostile remote values.
no('raw <img from handle', out.includes('<img'));
no('raw <script from preview', /<script/i.test(out));
no('onmouseover breakout', out.includes('onmouseover="'));
// The escaped forms must be present instead.
no('handle not escaped', !out.includes('&lt;img src=x onerror=alert(1)&gt;'));
no('preview not escaped', !out.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
// Local parent: tags stripped, ampersand escaped exactly once (the API
// sends decoded plain text; the renderer escapes it for HTML).
no('parent entity double-escaped', out.includes('Fish &amp;amp; Chips'));
no('parent ampersand missing', !out.includes('Fish &amp; Chips'));
no('parent tag leaked', out.includes('<b>'));
// Remote parent: host text linking to the full escaped uri.
no('remote parent not linked', !out.includes('href="https://remote.example/note?id=1&amp;x=2"'));
no('remote link text is host', !out.includes('>remote.example</a>'));
// Rendered at all, dedup probe honoured.
no('group card missing', !out.includes('id="inbox-g13"'));
no('nested reply missing', !out.includes('id="inbox-12"'));

// An item carrying its own thread renders a toggle and the replies,
// escaped like any other remote content.
const mentionedItem = {
    id: 31, kind: 'mention', actor_uri: 'https://evil.example/users/x',
    actor_handle: '<img src=x onerror=alert(1)>', object_uri: 'https://evil.example/note/31',
    preview: 'hello there', created_at: '2026-11-23 10:00:00', is_read: 0,
    has_children: true,
    children: { type: 'group', parent_uri: 'https://evil.example/note/31', count: 1, is_read: 0,
        replies: [{ id: 32, actor_uri: 'https://evil.example/users/y', actor_handle: 'y@evil.example',
            object_uri: 'https://evil.example/note/32', preview: '<script>alert(3)</script>',
            created_at: '2026-11-23 11:00:00', is_read: 0, has_children: false }] },
};
const itemOut = renderInboxItem(mentionedItem);
no('item thread toggle missing', !itemOut.includes('data-group-toggle="replies-0-31"'));
no('item thread box missing', !itemOut.includes('id="replies-0-31"'));
no('item thread reply missing', !itemOut.includes('id="inbox-32"'));
no('item thread reply unescaped', /<script/i.test(itemOut));
no('item handle not escaped', itemOut.includes('<img'));

// Timeline cards are flat and must escape the same hostile remote input.
const timelineItem = {
    id: 41, kind: 'reply', actor_uri: 'https://evil.example/users/z',
    actor_handle: '<script>alert(9)</script>', object_uri: 'x" onmouseover="alert(1)',
    preview: '<img src=x onerror=alert(8)>', reply_to: 'https://remote.example/n?id=1&x=2',
    created_at: '2026-11-24 08:00:00',
    parent: { local: false, host: 'remote.example', preview: 'salt & <b>pepper</b>' },
};
const tlOut = renderTimelineItem(timelineItem);
no('timeline handle unescaped', /<script/i.test(tlOut));
no('timeline preview unescaped', tlOut.includes('<img'));
no('timeline parent tag leaked', tlOut.includes('<b>'));
no('timeline parent double escaped', tlOut.includes('&amp;lt;'));
no('timeline reply context missing', !tlOut.includes('replying to'));
no('timeline parent excerpt missing', !tlOut.includes('salt &amp; pepper'));

// Escaping alone does not neutralise a javascript: URI; hrefs must be http(s).
const jsItem = {
    id: 51, kind: 'reply', actor_uri: 'javascript:alert(1)', actor_handle: 'js@evil.example',
    object_uri: 'javascript:alert(2)', reply_to: 'javascript:alert(3)',
    preview: 'hello', created_at: '2026-11-24 09:00:00', is_read: 1, has_children: false,
};
const jsOut = renderInboxItem(jsItem) + renderTimelineItem(jsItem) + renderInboxReply(jsItem, 0);
no('javascript href survived', /href="javascript:/i.test(jsOut));

if (failures.length) {
    console.error('fixture failures: ' + failures.join('; '));
    process.exit(1);
}
JS);
    $fixture_output = [];
    $fixture_code   = 0;
    exec(escapeshellarg($node) . ' ' . escapeshellarg($harness_file) . ' ' . escapeshellarg($script_file) . ' 2>&1', $fixture_output, $fixture_code);
    check('group renderers escape hostile fixtures', 0, $fixture_code);
    unlink($harness_file);
    unlink($script_file);
}

$r = expect('people endpoint', 200, http('GET', "{$instance}/ap/people", null, [], $jar));
check('no followers yet', [], json_body($r)['followers'] ?? null);
check('not following anyone yet', [], json_body($r)['following'] ?? null);

$r = post("{$instance}/ap/profile", ['name' => 'Alice Updated', 'summary' => 'new bio', 'icon' => '', 'csrf_token' => $csrf], $jar);
check('profile update', 200, $r[0]);
$r = expect('actor after profile update', 200, http('GET', "{$instance}/ap/actor"));
check('actor name updated', 'Alice Updated', json_body($r)['name'] ?? null);
check('actor summary updated', 'new bio', json_body($r)['summary'] ?? null);

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
[$body, $type] = multipart([], 'pixel.png', 'image/png', $png);
$r = expect('image upload', 200, http(
    'POST',
    "{$instance}/ap/upload",
    $body,
    [$type, 'X-CSRF-Token: ' . $csrf],
    $jar
));
$media = json_body($r);
check('upload returns local url', true, str_starts_with((string) ($media['url'] ?? ''), "{$instance}/ap/media/"));
check('upload media type', 'image/png', $media['mediaType'] ?? null);

$r = post("{$instance}/ap/profile", ['name' => 'Alice Updated', 'summary' => 'new bio', 'icon' => $media['url'], 'csrf_token' => $csrf], $jar);
check('profile update with uploaded avatar', 200, $r[0]);
$r = expect('actor after avatar update', 200, http('GET', "{$instance}/ap/actor"));
check('actor icon is the uploaded url', $media['url'], json_body($r)['icon']['url'] ?? null);

[$body, $type] = multipart([], 'notes.txt', 'text/plain', 'not an image');
$r = http('POST', "{$instance}/ap/upload", $body, [$type, 'X-CSRF-Token: ' . $csrf], $jar);
check('non-image upload rejected', 400, $r[0]);

expect('session post without csrf', 403, post("{$instance}/ap/post", ['content' => 'nope'], $jar));
$r = expect('session post with csrf', 200, post("{$instance}/ap/post", [
    'content' => 'from panel #foto',
    'attachment' => $media['url'],
    'attachment_description' => 'a pixel',
    'csrf_token' => $csrf,
], $jar));
$second = json_body($r);
check('panel post created', true, str_contains((string) ($second['object']['content'] ?? ''), 'from panel'));
check('post has attachment', $media['url'], $second['object']['attachment'][0]['url'] ?? null);
check('attachment has alt text', 'a pixel', $second['object']['attachment'][0]['name'] ?? null);
check('attachment media type', 'image/png', $second['object']['attachment'][0]['mediaType'] ?? null);

$r = expect('tag page with attachment', 200, http('GET', "{$instance}/tags/foto"));
check('tag page renders image attachment', true, str_contains($r[2], 'class="attachment attachment-image"'));
check('tag page keeps attachment alt text', true, str_contains($r[2], 'alt="a pixel"'));

$r = http('GET', $media['url']);
check('media served', 200, $r[0]);
check('media content type', true, str_contains(implode(',', $r[1]['content-type'] ?? []), 'image/png'));
check('media bytes round-trip', $png, $r[2]);

[$body, $type] = multipart([], 'pixel2.png', 'image/png', $png);
$r = expect('second image upload', 200, http(
    'POST',
    "{$instance}/ap/upload",
    $body,
    [$type, 'X-CSRF-Token: ' . $csrf],
    $jar
));
$media2 = json_body($r);

$r = expect('post with two attachments', 200, post("{$instance}/ap/post", [
    'content'     => 'two pictures',
    'attachments' => json_encode([
        ['url' => $media2['url'], 'description' => 'first alt'],
        ['url' => $media2['url'], 'description' => 'second alt'],
    ]),
    'csrf_token'  => $csrf,
], $jar));
$multi = json_body($r);
check('two attachments stored', 2, count($multi['object']['attachment'] ?? []));
$r = expect('panel post list', 200, http('GET', "{$instance}/ap/post", null, [], $jar));
$listed = null;
foreach (json_body($r) as $row) {
    if (($row['guid'] ?? null) === basename((string) ($multi['object']['id'] ?? ''))) {
        $listed = $row;
    }
}
check('panel list exposes normalized attachments', 2, count($listed['attachments'] ?? []));
check('panel list attachment name', 'first alt', $listed['attachments'][0]['name'] ?? null);
check('panel list attachment media type', 'image/png', $listed['attachments'][0]['mediaType'] ?? null);
check('first alt text', 'first alt', $multi['object']['attachment'][0]['name'] ?? null);
check('second alt text', 'second alt', $multi['object']['attachment'][1]['name'] ?? null);

$r = post("{$instance}/ap/post", [
    'content'     => 'too many',
    'attachments' => json_encode(array_fill(0, 5, ['url' => $media2['url']])),
    'csrf_token'  => $csrf,
], $jar);
check('more than four attachments rejected', 400, $r[0]);

// Deleting the post cleans up its files.
$multi_guid = basename((string) ($multi['object']['id'] ?? ''));
$media2_file = $root_dir . '/sys/uploads/' . basename((string) parse_url($media2['url'], PHP_URL_PATH));
check('upload exists before delete', true, is_file($media2_file));
expect('delete multi-attachment post', 200, post("{$instance}/ap/post/{$multi_guid}", ['action' => 'delete', 'password' => 'testpass']));
clearstatcache();
check('attachment removed with post', false, is_file($media2_file));

// A post file that is also the current avatar must survive the post's deletion.
[$body, $type] = multipart([], 'avatar2.png', 'image/png', $png);
$r = expect('avatar-shared upload', 200, http(
    'POST',
    "{$instance}/ap/upload",
    $body,
    [$type, 'X-CSRF-Token: ' . $csrf],
    $jar
));
$shared = json_body($r);
$r = expect('post sharing the avatar file', 200, post("{$instance}/ap/post", [
    'content' => 'post using the avatar file', 'attachment' => $shared['url'], 'csrf_token' => $csrf,
], $jar));
$shared_post = json_body($r);
$shared_guid = basename((string) ($shared_post['object']['id'] ?? ''));
$r = post("{$instance}/ap/profile", ['name' => 'Alice Updated', 'summary' => 'new bio', 'icon' => $shared['url'], 'csrf_token' => $csrf], $jar);
check('avatar set to shared file', 200, $r[0]);
$shared_file = $root_dir . '/sys/uploads/' . basename((string) parse_url($shared['url'], PHP_URL_PATH));
expect('delete post sharing avatar file', 200, post("{$instance}/ap/post/{$shared_guid}", ['action' => 'delete', 'password' => 'testpass']));
clearstatcache();
check('avatar file survives post deletion', true, is_file($shared_file));

// Dimension limits: large images are downscaled when GD is available, and
// decompression bombs are rejected before decoding.
[$body, $type] = multipart([], 'wide.png', 'image/png', png_bytes(3000, 100));
$r = expect('wide image upload', 200, http(
    'POST',
    "{$instance}/ap/upload",
    $body,
    [$type, 'X-CSRF-Token: ' . $csrf],
    $jar
));
$wide = json_body($r);
$wide_file = $root_dir . '/sys/uploads/' . basename((string) parse_url($wide['url'], PHP_URL_PATH));
$wide_dim  = getimagesize($wide_file);
check('upload reports a thumbnail', true, !empty($wide['thumb']));
$thumb_file = $root_dir . '/sys/uploads/' . basename((string) parse_url($wide['thumb'], PHP_URL_PATH));

if (function_exists('imagecreatetruecolor')) {
    check('wide image downscaled', 2560, $wide_dim[0] ?? null);
    $thumb_dim = getimagesize($thumb_file);
    check('thumbnail generated', true, is_file($thumb_file));
    check('thumbnail is small', true, max($thumb_dim[0] ?? 9999, $thumb_dim[1] ?? 9999) <= 320);
} else {
    check('wide image kept without gd', 3000, $wide_dim[0] ?? null);
}

// A post that used the image takes both files with it when deleted.
$r = expect('post with wide image', 200, post("{$instance}/ap/post", [
    'content'     => 'wide picture',
    'attachments' => json_encode([['url' => $wide['url']]]),
    'password'    => 'testpass',
]));
$wide_guid = basename((string) (json_body($r)['object']['id'] ?? ''));
expect('delete wide post', 200, post("{$instance}/ap/post/{$wide_guid}", ['action' => 'delete', 'password' => 'testpass']));
clearstatcache();
check('wide image removed', false, is_file($wide_file));
if (function_exists('imagecreatetruecolor')) {
    check('wide thumbnail removed', false, is_file($thumb_file));
}

[$body, $type] = multipart([], 'huge.png', 'image/png', png_header(8000, 8000));
$r = http('POST', "{$instance}/ap/upload", $body, [$type, 'X-CSRF-Token: ' . $csrf], $jar);
check('decompression bomb rejected', 413, $r[0]);

expect('delete post', 200, post("{$instance}/ap/post/{$guid}", ['action' => 'delete', 'password' => 'testpass']));
expect('deleted post is gone', 404, http('GET', "{$instance}/ap/post/{$guid}"));

expect('logout', 302, http('GET', "{$instance}/sufi/?logout=1", null, [], $jar));
$r = expect('panel after logout', 200, http('GET', "{$instance}/sufi/", null, [], $jar));
check('login form again', true, str_contains($r[2], 'name="password"'));

// ── drafts, media upload, attachment edit and media library ──────────────────

section('Drafts, audio/video upload, attachment editing and media library');

$draftData = [
    'content' => 'draft body',
    'visibility' => 'unlisted',
    'cw' => 'cw text',
    'reply_to' => 'https://example.social/notes/1',
    'blocks' => ['second part'],
    'attachments' => [['url' => 'https://example.social/media/x.png', 'description' => 'alt', 'mediaType' => 'image/png']],
];
$r = expect('saving draft', 200, post("{$instance}/ap/drafts", [
    'password' => 'testpass', 'data' => json_encode($draftData),
]));
$draft = json_body($r);
check('draft id returned', true, (int) ($draft['id'] ?? 0) > 0);
$draftId = (int) ($draft['id'] ?? 0);
$r = expect('drafts list', 200, http(
    'GET',
    "{$instance}/ap/drafts",
    json_encode(['password' => 'testpass']),
    ['Content-Type: application/json']
));
$draftList = json_body($r)['drafts'] ?? [];
check('draft listed', 'draft body', $draftList[0]['preview'] ?? null);
check('draft blocks counted', 1, (int) ($draftList[0]['blocks'] ?? 0));
$draftData['content'] = 'draft updated';
$r = expect('updating draft', 200, post("{$instance}/ap/drafts", [
    'password' => 'testpass', 'id' => $draftId, 'data' => json_encode($draftData),
]));
$r = expect('draft update list', 200, http('GET', "{$instance}/ap/drafts", json_encode(['password' => 'testpass']), ['Content-Type: application/json']));
check('draft content updated', 'draft updated', json_body($r)['drafts'][0]['preview'] ?? null);
expect('invalid draft rejected', 400, post("{$instance}/ap/drafts", ['password' => 'testpass', 'data' => 'not-json']));
expect('delete draft', 200, post("{$instance}/ap/drafts", ['password' => 'testpass', 'action' => 'delete', 'id' => $draftId]));
$r = expect('minimal draft save', 200, post("{$instance}/ap/drafts", ['password' => 'testpass', 'data' => json_encode(['content' => 'minimal']) ]));
$minId = (int) (json_body($r)['id'] ?? 0);
$r = expect('minimal draft list', 200, http('GET', "{$instance}/ap/drafts", json_encode(['password' => 'testpass']), ['Content-Type: application/json']));
check('draft defaults visibility public', 'public', json_body($r)['drafts'][0]['data']['visibility'] ?? null);
post("{$instance}/ap/drafts", ['password' => 'testpass', 'action' => 'delete', 'id' => $minId]);
expect('drafts unauth', 401, http('GET', "{$instance}/ap/drafts"));

$png = png_bytes(2, 2);
[$body, $type] = multipart(['password' => 'testpass'], 'pixel.png', 'image/png', $png);
$r = expect('image upload for media tests', 200, http('POST', "{$instance}/ap/upload", $body, [$type]));
$imgMedia = json_body($r);
[$body, $type] = multipart(['password' => 'testpass'], 'tone.wav', 'audio/wav', wav_bytes());
$r = expect('wav upload', 200, http('POST', "{$instance}/ap/upload", $body, [$type]));
$wavMedia = json_body($r);
check('wav upload media type', 'audio/wav', $wavMedia['mediaType'] ?? null);
check('wav upload has no thumb', true, array_key_exists('thumb', $wavMedia) && $wavMedia['thumb'] === null);
$r = http('GET', (string) $wavMedia['url']);
check('wav served', 200, $r[0]);
check('wav content type', true, str_contains(implode(',', $r[1]['content-type'] ?? []), 'audio/wav'));
[$body, $type] = multipart(['password' => 'testpass'], 'bad.mp3', 'audio/mpeg', 'not audio');
$r = http('POST', "{$instance}/ap/upload", $body, [$type]);
check('fake mp3 rejected', 400, $r[0]);

$r = expect('post with image and audio attachments', 200, post("{$instance}/ap/post", [
    'password' => 'testpass',
    'content' => 'media post',
    'attachments' => json_encode([
        ['url' => $imgMedia['url'], 'description' => 'old alt'],
        ['url' => $wavMedia['url'], 'description' => 'tone'],
    ]),
]));
$mediaPost = json_body($r);
$mediaGuid = basename((string) ($mediaPost['object']['id'] ?? ''));
$r = expect('edit attachment alt and remove audio', 200, post("{$instance}/ap/post/{$mediaGuid}", [
    'password' => 'testpass',
    'action' => 'update',
    'content' => 'media post edited',
    'attachments' => json_encode([['url' => $imgMedia['url'], 'description' => 'new alt']]),
]));
$edited = json_body($r);
check('edited attachment alt', 'new alt', $edited['object']['attachment'][0]['name'] ?? null);
check('edited attachment count', 1, count($edited['object']['attachment'] ?? []));
expect('edit unknown attachment rejected', 400, post("{$instance}/ap/post/{$mediaGuid}", [
    'password' => 'testpass', 'action' => 'update', 'content' => 'nope',
    'attachments' => json_encode([['url' => 'https://example.social/none.png', 'description' => 'x']]),
]));
$r = expect('media library', 200, http(
    'GET',
    "{$instance}/ap/media-library",
    json_encode(['password' => 'testpass']),
    ['Content-Type: application/json']
));
$lib = json_body($r)['items'] ?? [];
$libNames = array_column($lib, 'name');
check('media library lists image', true, in_array(basename((string) parse_url((string) $imgMedia['url'], PHP_URL_PATH)), $libNames, true));
check('media library lists audio', true, in_array(basename((string) parse_url((string) $wavMedia['url'], PHP_URL_PATH)), $libNames, true));
$imgRow = null;
foreach ($lib as $item) {
    if (($item['url'] ?? '') === $imgMedia['url']) {
        $imgRow = $item;
    }
}
check('media library reference count', true, (int) ($imgRow['refs'] ?? 0) >= 1);
expect('media library unauth', 401, http('GET', "{$instance}/ap/media-library"));
$r = expect('remove all attachments', 200, post("{$instance}/ap/post/{$mediaGuid}", [
    'password' => 'testpass', 'action' => 'update', 'content' => 'media post no attachment', 'attachments' => '[]',
]));
check('attachments removed from note', false, isset(json_body($r)['object']['attachment']));
post("{$instance}/ap/post/{$mediaGuid}", ['password' => 'testpass', 'action' => 'delete']);

// ── inbox: forged activities ──────────────────────────────────────────────────

section('Inbox: unsigned and forged activities');

$inbox  = "{$instance}/ap/inbox";
$actorU = "{$remote}/u/bob";
$keyId  = "{$actorU}#main-key";
$follow = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#follows/1",
    'type'     => 'Follow',
    'actor'    => $actorU,
    'object'   => "{$instance}/ap/actor",
];

expect('unsigned activity', 401, http('POST', $inbox, json_encode($follow), ['Content-Type: application/activity+json']));
expect('garbage signature', 401, http('POST', $inbox, json_encode($follow), [
    'Content-Type: application/activity+json',
    'Signature: keyId="x",algorithm="rsa-sha256",headers="(request-target)",signature="AAAA"',
]));

// A digest algorithm we do not implement must be a clean 401, not a 500.
expect('unsupported digest algorithm', 401, sign_post($inbox, $follow, $key, $keyId, null, 'md5', 'MD5'));

// Signed over the original body, but a different body is sent: digest must fail.
expect('tampered body', 401, sign_post(
    $inbox,
    $follow,
    $key,
    $keyId,
    json_encode(['type' => 'Like', 'actor' => $actorU, 'object' => "{$instance}/ap/actor"])
));

// Signature made with a key the actor does not publish.
$evil_key = dirname($key) . '/evil.pem';
$evil_res = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($evil_res, $evil_pem);
file_put_contents($evil_key, $evil_pem);
expect('wrong signing key', 401, sign_post($inbox, $follow, $evil_key, $keyId));

check('nothing stored from forged requests', 0, count(db($db_path, 'SELECT * FROM Follower')));

// ── inbox: valid activities ───────────────────────────────────────────────────

section('Inbox: signed Follow, Like, Create, Undo');

expect('signed Follow', 202, sign_post($inbox, $follow, $key, $keyId));
check('follower stored', 1, count(db($db_path, 'SELECT * FROM Follower')));
check('Accept delivered to follower', true, str_contains((string) file_get_contents($rlog), '"type":"Accept"'));

// A different actor must not be able to accept a Follow sent to someone else.
db(
    $db_path,
    "INSERT INTO Following (actor_uri, inbox, data, follow_id, state) VALUES (?, ?, ?, ?, 'pending')",
    ["{$remote}/u/carol", "{$remote}/inbox", '{}', 'carol-follow-1']
);
expect('Accept from the wrong actor is ignored', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#accepts/foreign",
    'type'     => 'Accept',
    'actor'    => $actorU,
    'object'   => ['id' => 'carol-follow-1', 'type' => 'Follow', 'actor' => "{$remote}/u/carol", 'object' => "{$instance}/ap/actor"],
], $key, $keyId));
check(
    'foreign follow stays pending',
    'pending',
    db($db_path, 'SELECT state FROM Following WHERE actor_uri = ?', ["{$remote}/u/carol"])[0]['state'] ?? null
);
db($db_path, 'DELETE FROM Following WHERE actor_uri = ?', ["{$remote}/u/carol"]);

// The panel should show a readable handle, not the raw actor URI.
$r = expect('people after follow', 200, http(
    'GET',
    "{$instance}/ap/people",
    json_encode(['password' => 'testpass']),
    ['Content-Type: application/json']
));
$people = json_body($r);
check('follower handle', '@bob@' . parse_url($remote, PHP_URL_HOST) . ':' . parse_url($remote, PHP_URL_PORT), $people['followers'][0]['handle'] ?? null);
check('follower name', 'Bob', $people['followers'][0]['name'] ?? null);
check('follower profile url', "{$remote}/u/bob", $people['followers'][0]['url'] ?? null);

// Remote profile changes must refresh what we stored.
expect('signed Update actor', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#updates/1",
    'type'     => 'Update',
    'actor'    => $actorU,
    'object'   => [
        'id'                => $actorU,
        'type'              => 'Person',
        'preferredUsername' => 'bob',
        'name'              => 'Bob Renamed',
        'inbox'             => "{$remote}/inbox",
        'endpoints'         => ['sharedInbox' => "{$remote}/inbox"],
    ],
], $key, $keyId));
check(
    'follower data refreshed',
    true,
    str_contains((string) (db($db_path, 'SELECT data FROM Follower WHERE actor_uri = ?', [$actorU])[0]['data'] ?? ''), 'Bob Renamed')
);

$note_uri = "{$instance}/ap/post/abc123";
$like = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#likes/1",
    'type'     => 'Like',
    'actor'    => $actorU,
    'object'   => $second['object']['id'],
];
expect('signed Like', 202, sign_post($inbox, $like, $key, $keyId));
$r = expect('likes collection', 200, http('GET', "{$instance}/ap/likes"));
check('like recorded', true, in_array($second['object']['id'], json_body($r)['orderedItems'] ?? [], true));

$create_remote = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#creates/1",
    'type'     => 'Create',
    'actor'    => $actorU,
    'object'   => ['id' => $note_uri, 'type' => 'Note', 'content' => 'hello from bob'],
];
expect('signed Create', 202, sign_post($inbox, $create_remote, $key, $keyId));
// Not a mention, not a reply, and bob is not followed (yet): nothing to keep.
check('unaddressed create is dropped', 0, count(db($db_path, "SELECT * FROM InboxItem WHERE type = 'Create'")));

$hostport = parse_url($remote, PHP_URL_HOST) . ':' . parse_url($remote, PHP_URL_PORT);
$auth_header = ['Content-Type: application/json'];
$auth_body   = json_encode(['password' => 'testpass']);

$r = expect('empty inbox listing', 200, http('GET', "{$instance}/ap/inbox", $auth_body, $auth_header));
check('inbox response has entries and unread', true, isset(json_body($r)['entries'], json_body($r)['unread']));
check('inbox response exposes latest_id', true, is_int(json_body($r)['latest_id'] ?? null));
check(
    'dropped create is not in the inbox',
    false,
    str_contains(json_encode(json_body($r)['entries']), 'hello from bob')
);

// Follow bob: now what he posts belongs in the timeline, not the inbox.
db(
    $db_path,
    "INSERT OR REPLACE INTO Following (actor_uri, inbox, data) VALUES (?, ?, ?)",
    [$actorU, "{$remote}/inbox", json_encode(['preferredUsername' => 'bob', 'name' => 'Bob'])]
);

$create_timeline = $create_remote;
$create_timeline['id'] = "{$actorU}#creates/2";
$create_timeline['object']['id'] = "{$remote}/notes/timeline-1";
$create_timeline['object']['attachment'] = [
    ['type' => 'Image', 'mediaType' => 'image/png', 'url' => "{$remote}/media/pic.png", 'name' => 'pic'],
    ['type' => 'Video', 'mediaType' => 'video/mp4', 'url' => ['href' => "{$remote}/media/clip.mp4"], 'name' => 'clip'],
    ['type' => 'Document', 'mediaType' => 'audio/mpeg', 'url' => "{$remote}/media/song.mp3", 'name' => 'song'],
    ['type' => 'Document', 'mediaType' => 'application/pdf', 'url' => "{$remote}/media/doc.pdf", 'name' => 'doc'],
];
expect('followed create', 202, sign_post($inbox, $create_timeline, $key, $keyId));

$r = expect('timeline listing', 200, http('GET', "{$instance}/ap/timeline", $auth_body, $auth_header));
$timeline_page = json_body($r);
check('timeline response has entries', true, isset($timeline_page['entries']));
check('timeline response exposes latest_id', true, is_int($timeline_page['latest_id'] ?? null));
$r = expect('status endpoint', 200, http('GET', "{$instance}/ap/status", $auth_body, $auth_header));
$status_page = json_body($r);
check('status exposes unread count', true, is_int($status_page['unread'] ?? null));
check('status exposes timeline max id', true, is_int($status_page['timeline_max_id'] ?? null));
check('status exposes inbox max id', true, is_int($status_page['inbox_max_id'] ?? null));
expect('status without auth', 401, http('GET', "{$instance}/ap/status"));
$first = $timeline_page['entries'][0] ?? [];
check('timeline item has readable handle', '@bob@' . $hostport, $first['actor_handle'] ?? null);
check('timeline item kind is post', 'post', $first['kind'] ?? null);
check('timeline item has preview', true, str_contains((string) ($first['preview'] ?? ''), 'hello from bob'));
check('timeline item exposes attachments', 4, count($first['attachments'] ?? []));
check('timeline image attachment', 'image/png', $first['attachments'][0]['mediaType'] ?? null);
check('timeline video attachment nested url', "{$remote}/media/clip.mp4", $first['attachments'][1]['url'] ?? null);
check('timeline audio attachment', 'audio/mpeg', $first['attachments'][2]['mediaType'] ?? null);
check('timeline document attachment', 'application/pdf', $first['attachments'][3]['mediaType'] ?? null);
$r = expect('inbox after timeline', 200, http('GET', "{$instance}/ap/inbox", $auth_body, $auth_header));
check(
    'timeline post stays out of the inbox',
    false,
    str_contains(json_encode(json_body($r)['entries']), 'hello from bob')
);
expect('timeline without auth', 401, http('GET', "{$instance}/ap/timeline"));

// A reply inside a thread we carry (bob answers his own post) is timeline
// traffic, and the parent we already hold supplies an excerpt.
expect('reply in followed thread', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#creates/tl-reply-1",
    'type'     => 'Create',
    'actor'    => $actorU,
    'object'   => [
        'id'        => "{$remote}/notes/tl-reply-1",
        'type'      => 'Note',
        'content'   => '<p>answering my own post</p>',
        'inReplyTo' => "{$remote}/notes/timeline-1",
    ],
], $key, $keyId));

$r = expect('timeline after thread reply', 200, http('GET', "{$instance}/ap/timeline?limit=5", $auth_body, $auth_header));
$tl_thread = null;
foreach (json_body($r)['entries'] as $e) {
    if (str_contains((string) ($e['preview'] ?? ''), 'answering my own post')) {
        $tl_thread = $e;
    }
}
check('thread reply listed in timeline', true, $tl_thread !== null);
check('timeline reply is a reply kind', 'reply', $tl_thread['kind'] ?? null);
check(
    'timeline parent resolves to stored post',
    true,
    str_contains((string) ($tl_thread['parent']['preview'] ?? ''), 'hello from bob')
);
check(
    'thread reply stays out of the inbox',
    0,
    count(db($db_path, "SELECT * FROM InboxItem WHERE scope = 'inbox' AND object_uri = ?", ["{$remote}/notes/tl-reply-1"]))
);

// A stranger replying to someone we follow (the @mastodon pattern): kept in
// the timeline, but the optional filter hides it along with other replies
// aimed at followed accounts.
$carolU = "{$remote}/u/carol";
expect('stranger reply mentioning followed actor', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$carolU}#creates/tl-followed-reply",
    'type'     => 'Create',
    'actor'    => $carolU,
    'object'   => [
        'id'        => "{$remote}/notes/carol-followed-reply",
        'type'      => 'Note',
        'content'   => '<p>reply to a followed account</p>',
        'inReplyTo' => "{$remote}/notes/unknown-parent",
        'tag'       => [['type' => 'Mention', 'href' => $actorU, 'name' => 'bob']],
    ],
], $key, "{$carolU}#main-key"));

$r = expect('timeline with all replies', 200, http('GET', "{$instance}/ap/timeline?limit=10", $auth_body, $auth_header));
$allText = json_encode(json_body($r)['entries']);
check('followed-target reply listed by default', true, str_contains($allText, 'reply to a followed account'));
$r = expect(
    'timeline hiding followed replies',
    200,
    http('GET', "{$instance}/ap/timeline?hide_replies_to_followed=1&limit=10", $auth_body, $auth_header)
);
$hidden = json_body($r)['entries'] ?? [];
$hiddenText = json_encode($hidden);
check('filter hides followed-target reply', false, str_contains($hiddenText, 'reply to a followed account'));
check('filter hides thread reply', false, str_contains($hiddenText, 'answering my own post'));
check('filter keeps ordinary posts', true, str_contains($hiddenText, 'hello from bob'));

// Local reactions: outgoing like/boost/bookmark state on a remote object.
$react_uri = "{$remote}/notes/timeline-1";
$react_base = ['password' => 'testpass', 'uri' => $react_uri];
$r = expect('like remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'like']));
check('like state returned', true, json_body($r)['viewer_liked'] ?? null);
check('like stored locally', 1, count(db($db_path, "SELECT * FROM LocalAction WHERE kind = 'like' AND object_uri = ?", [$react_uri])));
check('like has activity id', true, str_contains((string) (db($db_path, "SELECT activity_id FROM LocalAction WHERE kind = 'like' AND object_uri = ?", [$react_uri])[0]['activity_id'] ?? ''), '/ap/activity/'));
$r = expect('unlike remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'unlike']));
check('unlike state returned', false, json_body($r)['viewer_liked'] ?? true);
check('like removed locally', 0, count(db($db_path, "SELECT * FROM LocalAction WHERE kind = 'like' AND object_uri = ?", [$react_uri])));
$r = expect('boost remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'boost']));
check('boost state returned', true, json_body($r)['viewer_boosted'] ?? null);
check('boost stored locally', 1, count(db($db_path, "SELECT * FROM LocalAction WHERE kind = 'boost' AND object_uri = ?", [$react_uri])));
$r = expect('unboost remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'unboost']));
check('unboost state returned', false, json_body($r)['viewer_boosted'] ?? true);
$r = expect('bookmark remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'bookmark']));
check('bookmark state returned', true, json_body($r)['viewer_bookmarked'] ?? null);
$r = expect('unbookmark remote object', 200, post("{$instance}/ap/react", $react_base + ['action' => 'unbookmark']));
check('unbookmark state returned', false, json_body($r)['viewer_bookmarked'] ?? true);
expect('reaction on local object rejected', 400, post("{$instance}/ap/react", [
    'password' => 'testpass', 'uri' => $second['object']['id'], 'action' => 'like',
]));
expect('unsupported reaction rejected', 400, post("{$instance}/ap/react", $react_base + ['action' => 'dance']));
$r = expect('timeline with bookmark state', 200, post("{$instance}/ap/react", $react_base + ['action' => 'bookmark']));
$r = expect('timeline viewer state', 200, http('GET', "{$instance}/ap/timeline?limit=20", $auth_body, $auth_header));
$seeded = null;
foreach (json_body($r)['entries'] ?? [] as $e) {
    if (($e['object_uri'] ?? '') === $react_uri) {
        $seeded = $e;
    }
}
check('timeline exposes viewer bookmark', true, $seeded['viewer_bookmarked'] ?? null);
check('timeline exposes viewer like false', false, $seeded['viewer_liked'] ?? true);
expect('bookmark cleanup', 200, post("{$instance}/ap/react", $react_base + ['action' => 'unbookmark']));

// Suggest endpoint for mentions and hashtags.
$r = expect('suggest accounts', 200, http('GET', "{$instance}/ap/suggest?q=" . urlencode('@bob'), $auth_body, $auth_header));
$suggested = json_body($r);
check('suggest finds bob', '@bob@' . $hostport, $suggested['accounts'][0]['handle'] ?? null);
$r = expect('suggest tags', 200, http('GET', "{$instance}/ap/suggest?q=" . urlencode('#fot'), $auth_body, $auth_header));
check('suggest finds posted tag', true, in_array('#foto', json_body($r)['tags'] ?? [], true));
expect('suggest without auth', 401, http('GET', "{$instance}/ap/suggest?q=" . urlencode('@bob')));

// Classification: reply, mention, boost, like.
$reply_create = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#creates/reply-1",
    'type'     => 'Create',
    'actor'    => $actorU,
    'object'   => [
        'id'        => "{$remote}/notes/reply-1",
        'type'      => 'Note',
        'content'   => '<p>nice post</p>',
        'inReplyTo' => $second['object']['id'],
    ],
];
expect('signed reply', 202, sign_post($inbox, $reply_create, $key, $keyId));

// Thread view: remote focus with its ancestor, and a local post with a reply.
$r = expect(
    'remote thread endpoint',
    200,
    http('GET', "{$instance}/ap/thread?uri=" . urlencode("{$remote}/notes/tl-reply-1"), $auth_body, $auth_header)
);
$thread = json_body($r);
check('thread focus is the reply', "{$remote}/notes/tl-reply-1", $thread['focus']['object_uri'] ?? null);
check('thread exposes ancestor', true, str_contains((string) ($thread['ancestors'][0]['preview'] ?? ''), 'hello from bob'));
check('thread reply has no children', 0, count($thread['replies'] ?? []));
$r = expect(
    'local thread endpoint',
    200,
    http('GET', "{$instance}/ap/thread?uri=" . urlencode($second['object']['id']), $auth_body, $auth_header)
);
$localThread = json_body($r);
check('local thread focus is the post', $second['object']['id'], $localThread['focus']['object_uri'] ?? null);
check('local thread shows the reply', true, str_contains(json_encode($localThread['replies'] ?? []), 'nice post'));
expect('thread without auth', 401, http('GET', "{$instance}/ap/thread?uri=" . urlencode($second['object']['id'])));
expect('thread with bad uri', 400, http('GET', "{$instance}/ap/thread?uri=nope", $auth_body, $auth_header));

$mention_create = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#creates/mention-1",
    'type'     => 'Create',
    'actor'    => $actorU,
    'object'   => [
        'id'      => "{$remote}/notes/mention-1",
        'type'    => 'Note',
        'content' => '<p>hey <span class="h-card"><a href="' . $instance . '/ap/actor">@alice</a></span></p>',
        'tag'     => [['type' => 'Mention', 'href' => "{$instance}/ap/actor", 'name' => '@alice']],
    ],
];
expect('signed mention', 202, sign_post($inbox, $mention_create, $key, $keyId));

$announce = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#announces/1",
    'type'     => 'Announce',
    'actor'    => $actorU,
    'object'   => $second['object']['id'],
];
expect('signed Announce', 202, sign_post($inbox, $announce, $key, $keyId));

// A remote Announce with a bare object URL fetches and embeds the boosted note.
expect('remote Announce', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#announces/boosted-1",
    'type'     => 'Announce',
    'actor'    => $actorU,
    'object'   => "{$remote}/notes/boosted-1",
], $key, $keyId));
$r = expect('timeline with resolved boost', 200, http('GET', "{$instance}/ap/timeline?limit=20", $auth_body, $auth_header));
$boost_entry = null;
foreach (json_body($r)['entries'] ?? [] as $e) {
    if (($e['kind'] ?? '') === 'boost' && str_contains((string) ($e['preview'] ?? ''), 'boosted post body')) {
        $boost_entry = $e;
    }
}
check('boost shows boosted content', true, $boost_entry !== null);
check('boost exposes boosted author', '@bob@' . $hostport, $boost_entry['boosted_author'] ?? null);
check('boost exposes boosted attachments', 1, count($boost_entry['attachments'] ?? []));
check('boost attachment name', 'boosted pic', $boost_entry['attachments'][0]['name'] ?? null);

// First installs stored Announce URLs; the backfill script resolves them.
$backfill_data = json_encode([
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#announces/backfill-1",
    'type'     => 'Announce',
    'actor'    => $actorU,
    'object'   => "{$remote}/notes/backfill-1",
]);
db($db_path, "INSERT INTO InboxItem (type, actor_uri, actor_handle, object_uri, data, scope) VALUES ('Announce', ?, ?, ?, ?, 'timeline')", [
    $actorU, '@bob@' . $hostport, "{$remote}/notes/backfill-1", $backfill_data,
]);
$backfill_out = [];
$backfill_code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/backfill-boosts.php') . ' 2>&1', $backfill_out, $backfill_code);
check('boost backfill exits cleanly', 0, $backfill_code);
$backfill_row = db($db_path, "SELECT data FROM InboxItem WHERE object_uri = ?", ["{$remote}/notes/backfill-1"])[0]['data'] ?? '';
check('boost backfill embeds content', true, str_contains((string) $backfill_row, 'backfilled post body'));
check('boost backfill keeps attachments', true, str_contains((string) $backfill_row, 'backfilled pic'));

$r = expect('inbox after interactions', 200, http('GET', "{$instance}/ap/inbox?limit=10", $auth_body, $auth_header));
$r_like = expect('inbox filter likes', 200, http('GET', "{$instance}/ap/inbox?limit=20&kind=like", $auth_body, $auth_header));
$likeKinds = [];
foreach (json_body($r_like)['entries'] as $entry) {
    if ($entry['type'] === 'item') {
        $likeKinds[] = $entry['item']['kind'];
    }
}
check('kind filter keeps only likes', ['like'], array_values(array_unique($likeKinds)));
$r_mention = expect('inbox filter mentions', 200, http('GET', "{$instance}/ap/inbox?limit=20&kind=mention", $auth_body, $auth_header));
check('kind filter mention present', true, str_contains(json_encode(json_body($r_mention)['entries']), '"kind":"mention"'));
check('kind filter hides other kinds', false, str_contains(json_encode(json_body($r_mention)['entries']), '"kind":"like"'));
$kinds = [];
$folded = null;
foreach (json_body($r)['entries'] as $entry) {
    if ($entry['type'] === 'item') {
        $kinds[$entry['item']['kind']] = true;
    } elseif (($entry['parent_uri'] ?? '') === $second['object']['id']) {
        $folded = $entry;
    }
}
check('mention classified', true, isset($kinds['mention']));
check('boost classified', true, isset($kinds['boost']));
check('like classified', true, isset($kinds['like']));
check('no top-level reply items', true, !isset($kinds['reply']));
check('reply folded into group', true, $folded !== null);
check('group exposes parent url', $second['object']['id'], $folded['parent_uri'] ?? null);
check('group parent resolved locally', true, (bool) ($folded['parent']['local'] ?? false));
check('group parent guid', basename((string) $second['object']['id']), $folded['parent']['guid'] ?? null);
check('group parent has post content', true, str_contains((string) ($folded['parent']['content'] ?? ''), 'from panel'));
check('group count', 1, (int) ($folded['count'] ?? 0));

$unread_before = (int) json_body($r)['unread'];
check('unread count matches', true, $unread_before >= 4);

// Pagination: walk one entry at a time.
$r = expect('inbox page 1', 200, http('GET', "{$instance}/ap/inbox?limit=1", $auth_body, $auth_header));
$p1 = json_body($r);
check('page holds one entry', 1, count($p1['entries']));
check('page exposes cursor', true, !empty($p1['next_before_id']));
$r = http('GET', "{$instance}/ap/inbox?limit=1&before_id=" . $p1['next_before_id'], $auth_body, $auth_header);
$p2 = json_body($r);
$entry_key = fn(array $e) => $e['type'] === 'item'
    ? 'i' . $e['item']['id']
    : 'g' . $e['replies'][count($e['replies']) - 1]['id'];
check('cursor returns next entry', true, $entry_key($p2['entries'][0]) !== $entry_key($p1['entries'][0]));

// Per-item read, then mark all.
$target_id = (int) $p1['entries'][0]['item']['id'];
$r = post("{$instance}/ap/inbox/read", ['id' => $target_id, 'password' => 'testpass']);
$after_one = json_body($r)['unread'] ?? null;
check('per-item read lowers unread', true, $after_one === $unread_before - 1);

$r = expect('inbox mark all read', 200, http('GET', "{$instance}/ap/inbox?mark_read=1", $auth_body, $auth_header));
$pre_mark = [];
foreach (json_body($r)['entries'] as $e) {
    $pre_mark[] = (int) ($e['type'] === 'item' ? $e['item']['is_read'] : $e['is_read']);
}
check('mark_read returns pre-mark state', true, in_array(0, $pre_mark, true));
check('mark_read response keeps unread count', true, (int) json_body($r)['unread'] >= 0);

$r = http('GET', "{$instance}/ap/inbox", $auth_body, $auth_header);
check('inbox entries read afterwards', 1, (int) (json_body($r)['entries'][0]['item']['is_read'] ?? 0));
check('unread is zero', 0, (int) json_body($r)['unread']);

expect('delete inbox item', 200, post("{$instance}/ap/inbox/delete", ['id' => $target_id, 'password' => 'testpass']));
check('inbox item deleted', 0, count(db($db_path, 'SELECT * FROM InboxItem WHERE id = ?', [$target_id])));

post("{$instance}/ap/inbox/delete", ['id' => 'read', 'password' => 'testpass']);
check('read inbox cleared', 0, count(db($db_path, 'SELECT * FROM InboxItem WHERE is_read = 1')));

// ── inbox: reply folding ─────────────────────────────────────────────────────

section('Inbox: reply folding');

// Fresh parent post, then four replies: two to the post, one to the first
// reply, one to a remote note that was never in this inbox.
$r = expect('folding parent post', 200, post("{$instance}/ap/post", ['content' => 'parent letter', 'password' => 'testpass']));
$parent_uri = (string) (json_body($r)['object']['id'] ?? '');
$parent_guid = basename($parent_uri);

$mk_reply = function (string $note, string $text, string $in_reply_to) use ($actorU, $remote) {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => "{$actorU}#creates/{$note}",
        'type'     => 'Create',
        'actor'    => $actorU,
        'object'   => [
            'id'        => "{$remote}/notes/{$note}",
            'type'      => 'Note',
            'content'   => "<p>{$text}</p>",
            'inReplyTo' => $in_reply_to,
        ],
    ];
};

expect('reply fold one', 202, sign_post($inbox, $mk_reply('fold-1', 'first fold', $parent_uri), $key, $keyId));
expect('reply fold two', 202, sign_post($inbox, $mk_reply('fold-2', 'second fold', $parent_uri), $key, $keyId));
expect('reply fold nested', 202, sign_post($inbox, $mk_reply('fold-3', 'nested fold', "{$remote}/notes/fold-1"), $key, $keyId));
expect('reply fold orphan', 202, sign_post($inbox, $mk_reply('fold-4', 'orphan fold', "{$remote}/notes/never-seen"), $key, $keyId));

$r = expect('folded inbox', 200, http('GET', "{$instance}/ap/inbox?limit=20", $auth_body, $auth_header));
$entries = json_body($r)['entries'];
check('a page of only replies folds to one group', 1, count($entries));
check('no standalone items on reply page', 0, count(array_filter($entries, fn($e) => $e['type'] === 'item')));

$thread = null;
foreach ($entries as $e) {
    if ($e['type'] !== 'group') {
        continue;
    }
    if ($e['parent_uri'] === $parent_uri) {
        $thread = $e;
    }
}
check('thread group found', true, $thread !== null);
check('thread group count', 2, (int) ($thread['count'] ?? 0));
check('thread replies oldest first', true, str_contains((string) ($thread['replies'][0]['preview'] ?? ''), 'first fold'));
check('thread replies newest last', true, str_contains((string) ($thread['replies'][1]['preview'] ?? ''), 'second fold'));
check('thread parent guid', $parent_guid, $thread['parent']['guid'] ?? null);
check('thread parent content', true, str_contains((string) ($thread['parent']['content'] ?? ''), 'parent letter'));
check('thread group unread', 0, (int) ($thread['is_read'] ?? 1));
check('first reply has children', true, (bool) ($thread['replies'][0]['has_children'] ?? false));
check('nested group reply count', 1, (int) ($thread['replies'][0]['children']['count'] ?? 0));
check('nested reply preview', true, str_contains((string) ($thread['replies'][0]['children']['replies'][0]['preview'] ?? ''), 'nested fold'));
check('second reply has no children', true, empty($thread['replies'][1]['has_children']));

// A reply to a note we never saw is not ours: it waits in the timeline.
$r = expect('orphan in timeline', 200, http('GET', "{$instance}/ap/timeline?limit=20", $auth_body, $auth_header));
$orphan_timeline = null;
foreach (json_body($r)['entries'] as $e) {
    if (str_contains((string) ($e['preview'] ?? ''), 'orphan fold')) {
        $orphan_timeline = $e;
    }
}
check('orphan reply kept in timeline', true, $orphan_timeline !== null);
check('orphan timeline parent is remote', false, (bool) ($orphan_timeline['parent']['local'] ?? true));
check(
    'orphan reply not in the inbox',
    0,
    count(db($db_path, "SELECT * FROM InboxItem WHERE scope = 'inbox' AND object_uri = ?", ["{$remote}/notes/fold-4"]))
);

// Timeline pagination walks the same cursor contract as the inbox.
$r = expect('timeline page one', 200, http('GET', "{$instance}/ap/timeline?limit=1", $auth_body, $auth_header));
$tl_page1 = json_body($r);
check('timeline page holds one', 1, count($tl_page1['entries']));
check('timeline exposes cursor', true, !empty($tl_page1['next_before_id']));
$r = expect(
    'timeline page two',
    200,
    http('GET', "{$instance}/ap/timeline?limit=1&before_id=" . $tl_page1['next_before_id'], $auth_body, $auth_header)
);
$tl_page2 = json_body($r);
check(
    'timeline cursor returns the next entry',
    true,
    (int) ($tl_page2['entries'][0]['id'] ?? 0) < (int) ($tl_page1['entries'][0]['id'] ?? 0)
);

// Pagination consumes folded rows: limit=2 over four replies gives one page
// of two groups, and the cursor lands on the oldest consumed reply.
$r = expect('fold page one', 200, http('GET', "{$instance}/ap/inbox?unread=1&limit=2", $auth_body, $auth_header));
$page1 = json_body($r);
check('fold page one has two groups', 2, count($page1['entries']));
check('fold page one continues', true, !empty($page1['next_before_id']));
check(
    'cursor is oldest consumed reply',
    (int) $page1['next_before_id'],
    (int) $page1['entries'][1]['replies'][0]['id']
);

$r = expect('fold page two', 200, http('GET', "{$instance}/ap/inbox?unread=1&limit=2&before_id=" . $page1['next_before_id'], $auth_body, $auth_header));
$page2 = json_body($r);
check('fold page two has one group', 1, count($page2['entries']));
check('page two group count', 1, (int) ($page2['entries'][0]['count'] ?? 0));
check('page two carries nested reply', 1, (int) ($page2['entries'][0]['replies'][0]['children']['count'] ?? 0));
check('fold pages exhausted', true, empty($page2['next_before_id']));

// Out-of-order delivery: strand-d arrives first, then strand-c (replying
// to strand-b before strand-b exists), then strand-b. The middle reply is
// newer than its child, so a top-down snapshot of the outer group would
// freeze strand-c before strand-d attaches — strand-d would vanish.
$r = expect('strand parent post', 200, post("{$instance}/ap/post", ['content' => 'strand parent', 'password' => 'testpass']));
$strand_uri = (string) (json_body($r)['object']['id'] ?? '');

expect('strand deep reply', 202, sign_post($inbox, $mk_reply('strand-d', 'deepest fold', "{$remote}/notes/strand-c"), $key, $keyId));
expect('strand middle reply', 202, sign_post($inbox, $mk_reply('strand-c', 'middle fold', "{$remote}/notes/strand-b"), $key, $keyId));
expect('strand outer reply', 202, sign_post($inbox, $mk_reply('strand-b', 'outer fold', $strand_uri), $key, $keyId));

$r = expect('strand inbox', 200, http('GET', "{$instance}/ap/inbox?limit=30", $auth_body, $auth_header));
$strand_group = null;
foreach (json_body($r)['entries'] as $e) {
    if (($e['parent_uri'] ?? '') === $strand_uri) {
        $strand_group = $e;
    }
}
check('strand group found', true, $strand_group !== null);
check('strand group count', 1, (int) ($strand_group['count'] ?? 0));
check('strand outer has children', true, (bool) ($strand_group['replies'][0]['has_children'] ?? false));
check('strand middle carried', 1, (int) ($strand_group['replies'][0]['children']['count'] ?? 0));
check('strand middle preview', true, str_contains((string) ($strand_group['replies'][0]['children']['replies'][0]['preview'] ?? ''), 'middle fold'));
check('strand deepest survives', 1, (int) ($strand_group['replies'][0]['children']['replies'][0]['children']['count'] ?? 0));
check('strand deepest preview', true, str_contains((string) ($strand_group['replies'][0]['children']['replies'][0]['children']['replies'][0]['preview'] ?? ''), 'deepest fold'));

// Group absorption: mid-a answers the note mid-b created, and mid-a is
// newer, so mid-b's group is emitted top-level before the thread build
// absorbs it as children — it must appear nested, not duplicated.
$r = expect('mid parent post', 200, post("{$instance}/ap/post", ['content' => 'mid parent', 'password' => 'testpass']));
$mid_uri = (string) (json_body($r)['object']['id'] ?? '');

expect('mid note creator', 202, sign_post($inbox, $mk_reply('mid-b', 'note from mid', $mid_uri), $key, $keyId));
expect('mid note reply', 202, sign_post($inbox, $mk_reply('mid-a', 'answer to mid', "{$remote}/notes/mid-b"), $key, $keyId));

$r = expect('mid inbox', 200, http('GET', "{$instance}/ap/inbox?limit=30", $auth_body, $auth_header));
$mid_group = null;
$top_level_mids = 0;
foreach (json_body($r)['entries'] as $e) {
    if ($e['type'] !== 'group') {
        continue;
    }
    if ($e['parent_uri'] === $mid_uri) {
        $mid_group = $e;
    }
    if ($e['parent_uri'] === "{$remote}/notes/mid-b") {
        $top_level_mids++;
    }
}
check('mid thread group found', true, $mid_group !== null);
check('mid thread count', 1, (int) ($mid_group['count'] ?? 0));
check('mid note reply nested', 1, (int) ($mid_group['replies'][0]['children']['count'] ?? 0));
check('mid nested preview', true, str_contains((string) ($mid_group['replies'][0]['children']['replies'][0]['preview'] ?? ''), 'answer to mid'));
check('mid group not duplicated at top level', 0, $top_level_mids);

// Self-reference: an object whose inReplyTo is its own id must not end up
// nested inside its own group.
$self_uri = "{$remote}/notes/self-ref";
$self_ref = $mk_reply('self-ref', 'self referential', $self_uri);
$self_ref['object']['id'] = $self_uri;
expect('self-referential reply', 202, sign_post($inbox, $self_ref, $key, $keyId));
// It is timeline traffic (a self-loop answers nobody); put it in the inbox
// by hand so the cycle guard is exercised regardless of delivery rules.
db($db_path, "UPDATE InboxItem SET scope = 'inbox' WHERE object_uri = ?", [$self_uri]);

$count_note = function (array $group) use (&$count_note, $self_uri) {
    $n = 0;
    foreach ($group['replies'] as $r) {
        if (($r['object_uri'] ?? '') === $self_uri) {
            $n++;
        }
        if (!empty($r['children'])) {
            $n += $count_note($r['children']);
        }
    }
    return $n;
};

$r = expect('self-ref inbox', 200, http('GET', "{$instance}/ap/inbox?limit=30", $auth_body, $auth_header));
$self_group = null;
$self_count = 0;
foreach (json_body($r)['entries'] as $e) {
    if ($e['type'] !== 'group') {
        continue;
    }
    $self_count += $count_note($e);
    if (($e['parent_uri'] ?? '') === $self_uri) {
        $self_group = $e;
    }
}
check('self-ref group found', true, $self_group !== null);
check('self-ref note appears once', 1, $self_count);
check('self-ref has no children', true, empty($self_group['replies'][0]['has_children']));

// Read aggregation: a group mixing read and unread replies stays unread
// until every reply in it is read.
$r = expect('readmix parent post', 200, post("{$instance}/ap/post", ['content' => 'readmix parent', 'password' => 'testpass']));
$readmix_uri = (string) (json_body($r)['object']['id'] ?? '');
expect('readmix one', 202, sign_post($inbox, $mk_reply('readmix-1', 'first readmix', $readmix_uri), $key, $keyId));
expect('readmix two', 202, sign_post($inbox, $mk_reply('readmix-2', 'second readmix', $readmix_uri), $key, $keyId));

$find_group = function (string $uri) use ($instance, $auth_body, $auth_header) {
    $r = http('GET', "{$instance}/ap/inbox?limit=30", $auth_body, $auth_header);
    foreach (json_body($r)['entries'] as $e) {
        if (($e['parent_uri'] ?? '') === $uri) {
            return $e;
        }
    }
    return null;
};

$readmix_group = $find_group($readmix_uri);
check('readmix group found', true, $readmix_group !== null);
check('readmix group count', 2, (int) ($readmix_group['count'] ?? 0));
$first_reply_id = (int) ($readmix_group['replies'][0]['id'] ?? 0);
post("{$instance}/ap/inbox/read", ['id' => $first_reply_id, 'password' => 'testpass']);

$readmix_group = $find_group($readmix_uri);
check('mixed group stays unread', 0, (int) ($readmix_group['is_read'] ?? 1));

http('GET', "{$instance}/ap/inbox?mark_read=1", $auth_body, $auth_header);
$readmix_group = $find_group($readmix_uri);
check('read group is read', 1, (int) ($readmix_group['is_read'] ?? 0));

// Group parent summaries carry plain text: entity-encoded stored HTML is
// decoded and tags are stripped (same treatment as previews).
$r = expect('entity parent post', 200, post("{$instance}/ap/post", ['content' => 'salt & pepper', 'password' => 'testpass']));
$entity_uri = (string) (json_body($r)['object']['id'] ?? '');
expect('reply to entity parent', 202, sign_post($inbox, $mk_reply('fold-5', 'tasty', $entity_uri), $key, $keyId));
$r = expect('entity parent group', 200, http('GET', "{$instance}/ap/inbox?unread=1&limit=20", $auth_body, $auth_header));
$entity_group = null;
foreach (json_body($r)['entries'] as $e) {
    if (($e['parent_uri'] ?? '') === $entity_uri) {
        $entity_group = $e;
    }
}
check('entity parent group found', true, $entity_group !== null);
check('entity parent is plain text', 'salt & pepper', trim((string) ($entity_group['parent']['content'] ?? '')));

// A remote post that is itself in the inbox (a mention) absorbs its
// replies: one item entry carrying the thread, no standalone group card.
$mention_uri = "{$remote}/notes/mentioned-1";
expect('signed mentioned post', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#creates/mentioned-1",
    'type'     => 'Create',
    'actor'    => $actorU,
    'object'   => [
        'id'      => $mention_uri,
        'type'    => 'Note',
        'content' => '<p>hey <a href="' . $instance . '/ap/actor">@alice</a></p>',
        'tag'     => [['type' => 'Mention', 'href' => "{$instance}/ap/actor", 'name' => '@alice']],
    ],
], $key, $keyId));
expect('reply to mention one', 202, sign_post($inbox, $mk_reply('mention-r1', 'mention reply one', $mention_uri), $key, $keyId));
expect('reply to mention two', 202, sign_post($inbox, $mk_reply('mention-r2', 'mention reply two', $mention_uri), $key, $keyId));

$r = expect('mention thread inbox', 200, http('GET', "{$instance}/ap/inbox?limit=20", $auth_body, $auth_header));
$mention_item  = null;
$mention_group = null;
foreach (json_body($r)['entries'] as $e) {
    if ($e['type'] === 'item' && ($e['item']['object_uri'] ?? '') === $mention_uri) {
        $mention_item = $e['item'];
    }
    if ($e['type'] === 'group' && ($e['parent_uri'] ?? '') === $mention_uri) {
        $mention_group = $e;
    }
}
check('mentioned post listed as item', true, $mention_item !== null);
check('mention has no standalone group', true, $mention_group === null);
check('item flags the thread', true, (bool) ($mention_item['has_children'] ?? false));
check('item carries both replies', 2, (int) ($mention_item['children']['count'] ?? 0));
check('item thread oldest first', true, str_contains((string) ($mention_item['children']['replies'][0]['preview'] ?? ''), 'mention reply one'));

expect('signed Undo Like', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#undos/1",
    'type'     => 'Undo',
    'actor'    => $actorU,
    'object'   => $like,
], $key, $keyId));
$r = expect('likes after undo', 200, http('GET', "{$instance}/ap/likes"));
check('like removed', 0, json_body($r)['totalItems'] ?? null);

// Delivery to followers on a new post.
$r = expect('post to followers', 200, post("{$instance}/ap/post", ['content' => 'delivery-marker', 'password' => 'testpass']));
check('new post delivered to follower inbox', true, str_contains((string) file_get_contents($rlog), 'delivery-marker'));

// Mastodon 4.3+ uses RFC 9421 message signatures instead of the legacy scheme.
$rfc_follow = $follow;
$rfc_follow['id'] = "{$actorU}#follows/rfc";
expect('rfc9421 signed Follow', 202, rfc9421_post($inbox, $rfc_follow, $key, $keyId));
check(
    'rfc9421 follow stored',
    1,
    count(db($db_path, 'SELECT * FROM Follower WHERE follow_id = ?', [$rfc_follow['id']]))
);

expect('signed Undo Follow', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#undos/2",
    'type'     => 'Undo',
    'actor'    => $actorU,
    'object'   => $follow,
], $key, $keyId));
check('follower removed', 0, count(db($db_path, 'SELECT * FROM Follower')));

// Unfollowing from the panel works by actor URI: no webfinger round-trip.
db(
    $db_path,
    "INSERT OR REPLACE INTO Following (actor_uri, inbox, data) VALUES (?, ?, ?)",
    [$actorU, "{$remote}/inbox", json_encode(['preferredUsername' => 'bob', 'name' => 'Bob'])]
);

$r = expect('people lists following', 200, http(
    'GET',
    "{$instance}/ap/people",
    json_encode(['password' => 'testpass']),
    ['Content-Type: application/json']
));
check('following handle', '@bob@' . parse_url($remote, PHP_URL_HOST) . ':' . parse_url($remote, PHP_URL_PORT), json_body($r)['following'][0]['handle'] ?? null);

expect('unfollow by uri', 200, post("{$instance}/ap/action", ['user' => $actorU, 'action' => 'Unfollow', 'password' => 'testpass']));
check('following row removed', 0, count(db($db_path, 'SELECT * FROM Following')));
check('Undo delivered', true, str_contains((string) file_get_contents($rlog), '"type":"Undo"'));

expect('unfollow unknown uri rejected', 400, post("{$instance}/ap/action", ['user' => 'https://evil.example/u/x', 'action' => 'Unfollow', 'password' => 'testpass']));

section('Inbox: freshness and replay protection');

$clean_uris = [];
$track_uri = function (string $uri) use (&$clean_uris): void {
    $clean_uris[] = $uri;
};

$stale_like = $like;
$stale_like['id'] = "{$actorU}#likes/stale-date";
$stale_like['object'] = "{$instance}/ap/post/stale-date";
$track_uri($stale_like['object']);
$stale_date = gmdate('D, d M Y H:i:s \G\M\T', time() - 600);
expect('legacy date 10 min old rejected', 401, sign_post($inbox, $stale_like, $key, $keyId, null, 'sha256', 'SHA-256', $stale_date));

$late_like = $like;
$late_like['id'] = "{$actorU}#likes/late-published";
$late_like['object'] = "{$instance}/ap/post/late-published";
$track_uri($late_like['object']);
$late_like['published'] = gmdate('c', time() - 1800);
expect('late published timestamp accepted', 202, sign_post($inbox, $late_like, $key, $keyId));
check('late published like stored once', 1, count(db($db_path, 'SELECT * FROM InboxItem WHERE object_uri = ?', [$late_like['object']])));

$replay_like = $like;
$replay_like['id'] = "{$actorU}#likes/replay-legacy";
$replay_like['object'] = "{$instance}/ap/post/replay-legacy";
$track_uri($replay_like['object']);
$fixed_date = gmdate('D, d M Y H:i:s \G\M\T');
expect('legacy like first send', 202, sign_post($inbox, $replay_like, $key, $keyId, null, 'sha256', 'SHA-256', $fixed_date));
expect('legacy like byte-identical replay', 202, sign_post($inbox, $replay_like, $key, $keyId, null, 'sha256', 'SHA-256', $fixed_date));
check('legacy replay stored once', 1, count(db($db_path, 'SELECT * FROM InboxItem WHERE object_uri = ?', [$replay_like['object']])));

$replay_follow = $follow;
$replay_follow['id'] = "{$actorU}#follows/replay-accept";
$accepts_before = substr_count((string) file_get_contents($rlog), '"type":"Accept"');
expect('replay follow first send', 202, sign_post($inbox, $replay_follow, $key, $keyId, null, 'sha256', 'SHA-256', $fixed_date));
expect('replay follow second send', 202, sign_post($inbox, $replay_follow, $key, $keyId, null, 'sha256', 'SHA-256', $fixed_date));
$accepts_after = substr_count((string) file_get_contents($rlog), '"type":"Accept"');
check('replay follow sends one Accept', 1, $accepts_after - $accepts_before);
check('replay follow keeps one follower row', 1, count(db($db_path, 'SELECT * FROM Follower WHERE actor_uri = ?', [$actorU])));

$masto_components = ['@method', '@path', 'host', 'content-digest'];
$rfc_masto_like = $like;
$rfc_masto_like['id'] = "{$actorU}#likes/rfc-masto";
$rfc_masto_like['object'] = "{$instance}/ap/post/rfc-masto";
$track_uri($rfc_masto_like['object']);
expect('rfc9421 created/expires without signed date accepted', 202, rfc9421_post($inbox, $rfc_masto_like, $key, $keyId, [
    'components' => $masto_components,
    'expires'    => time() + 120,
]));
expect('rfc9421 without signed date or created rejected', 401, rfc9421_post($inbox, $rfc_masto_like, $key, $keyId, [
    'components'   => $masto_components,
    'omit_created' => true,
]));
expect('rfc9421 stale created and expired expires with fresh Date rejected', 401, rfc9421_post($inbox, $rfc_masto_like, $key, $keyId, [
    'components' => $masto_components,
    'created'    => time() - 18000,
    'expires'    => time() - 17000,
]));
expect('rfc9421 expired expires with fresh created rejected', 401, rfc9421_post($inbox, $rfc_masto_like, $key, $keyId, [
    'created' => time() - 60,
    'expires' => time() - 120,
]));
check('rejected rfc9421 requests stored nothing new', 1, count(db($db_path, 'SELECT * FROM InboxItem WHERE object_uri = ?', [$rfc_masto_like['object']])));

$rfc_replay_like = $like;
$rfc_replay_like['id'] = "{$actorU}#likes/rfc-replay";
$rfc_replay_like['object'] = "{$instance}/ap/post/rfc-replay";
$track_uri($rfc_replay_like['object']);
$rfc_replay_opts = [
    'components' => $masto_components,
    'created'    => time(),
    'expires'    => time() + 60,
];
expect('rfc9421 replay first send', 202, rfc9421_post($inbox, $rfc_replay_like, $key, $keyId, $rfc_replay_opts));
expect('rfc9421 byte-identical replay', 202, rfc9421_post($inbox, $rfc_replay_like, $key, $keyId, $rfc_replay_opts));
check('rfc9421 replay stored once', 1, count(db($db_path, 'SELECT * FROM InboxItem WHERE object_uri = ?', [$rfc_replay_like['object']])));

db($db_path, "DELETE FROM Follower WHERE actor_uri = ?", [$actorU]);
foreach ($clean_uris as $uri) {
    db($db_path, "DELETE FROM InboxItem WHERE object_uri = ?", [$uri]);
    db($db_path, "DELETE FROM Like WHERE object_uri = ?", [$uri]);
}

section('Blocks');

$follow2 = $follow;
$follow2['id'] = "{$actorU}#follows/2";
$hostport = parse_url($remote, PHP_URL_HOST) . ':' . parse_url($remote, PHP_URL_PORT);

expect('follower before block', 202, sign_post($inbox, $follow2, $key, $keyId));
check('follower stored again', 1, count(db($db_path, 'SELECT * FROM Follower')));

expect('block actor', 200, post("{$instance}/ap/action", ['user' => $actorU, 'action' => 'Block', 'password' => 'testpass']));
check('block stored', 1, count(db($db_path, 'SELECT * FROM Block')));
check('blocking drops the follower', 0, count(db($db_path, 'SELECT * FROM Follower')));
check('Block activity delivered', true, str_contains((string) file_get_contents($rlog), '"type":"Block"'));

$r = expect('people lists blocked', 200, http(
    'GET',
    "{$instance}/ap/people",
    json_encode(['password' => 'testpass']),
    ['Content-Type: application/json']
));
check('blocked handle', '@bob@' . $hostport, json_body($r)['blocked'][0]['handle'] ?? null);

// Dropped before signature verification: no fetch, no write.
expect('blocked actor ignored', 202, http('POST', $inbox, json_encode($follow2), ['Content-Type: application/activity+json']));
check('blocked actor cannot follow', 0, count(db($db_path, 'SELECT * FROM Follower')));

expect('unblock actor', 200, post("{$instance}/ap/action", ['user' => $actorU, 'action' => 'Unblock', 'password' => 'testpass']));
check('block removed', 0, count(db($db_path, 'SELECT * FROM Block')));
check('Undo(Block) delivered', true, str_contains((string) file_get_contents($rlog), '"object":{"type":"Block"'));

section('Moderation');

$modUri = 'https://muted.example/u/x';
$modObject = 'https://muted.example/notes/1';
$modData = json_encode([
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => "{$modUri}#creates/1",
    'type' => 'Create',
    'actor' => $modUri,
    'object' => [
        'id' => $modObject, 'type' => 'Note', 'attributedTo' => $modUri,
        'content' => '<p>muted post content</p>',
    ],
]);
db($db_path, "INSERT INTO InboxItem (type, actor_uri, actor_handle, object_uri, data, scope) VALUES ('Create', ?, '@x@muted.example', ?, ?, 'timeline')", [
    $modUri, $modObject, $modData,
]);
$r = expect('timeline before mute', 200, http('GET', "{$instance}/ap/timeline?limit=100", $auth_body, $auth_header));
check('muted post visible before mute', true, str_contains($r[2], 'muted post content'));
$r = expect('mute actor', 200, post("{$instance}/ap/moderation", [
    'password' => 'testpass', 'action' => 'mute', 'actor_uri' => $modUri, 'actor_handle' => '@x@muted.example',
]));
$r = expect('timeline after mute', 200, http('GET', "{$instance}/ap/timeline?limit=100", $auth_body, $auth_header));
check('muted post hidden', false, str_contains($r[2], 'muted post content'));
$r = expect('moderation listing', 200, http('GET', "{$instance}/ap/moderation", $auth_body, $auth_header));
check('muted actor listed', $modUri, json_body($r)['mutes'][0]['actor_uri'] ?? null);
post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'unmute', 'actor_uri' => $modUri]);
$r = expect('timeline after unmute', 200, http('GET', "{$instance}/ap/timeline?limit=100", $auth_body, $auth_header));
check('unmuted post visible again', true, str_contains($r[2], 'muted post content'));

post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'domain_mute', 'domain' => 'muted.example']);
$r = expect('timeline after domain mute', 200, http('GET', "{$instance}/ap/timeline?limit=100", $auth_body, $auth_header));
check('domain-muted post hidden', false, str_contains($r[2], 'muted post content'));
post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'domain_unmute', 'domain' => 'muted.example']);

$badActor = 'https://bad.example/u/y';
$badObject = 'https://bad.example/notes/9';
db($db_path, "INSERT INTO Following (actor_uri, inbox, data) VALUES (?, ?, '{}')", [$badActor, 'https://bad.example/inbox']);
post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'domain_block', 'domain' => 'bad.example']);
check('domain block clears follows', 0, count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', [$badActor])));
$badCreate = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => "{$badActor}#creates/1",
    'type' => 'Create',
    'actor' => $badActor,
    'object' => ['id' => $badObject, 'type' => 'Note', 'content' => '<p>blocked domain</p>'],
];
expect('blocked domain dropped before verification', 202, sign_post($inbox, $badCreate, $key, $keyId));
check('blocked domain activity not stored', 0, count(db($db_path, 'SELECT * FROM InboxItem WHERE object_uri = ?', [$badObject])));
post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'domain_unblock', 'domain' => 'bad.example']);

$modActor = "{$remote}/u/modtest";
db($db_path, "INSERT INTO Following (actor_uri, inbox, data) VALUES (?, ?, '{}')", [$modActor, "{$remote}/inbox"]);
expect('moderation block actor', 200, post("{$instance}/ap/moderation", [
    'password' => 'testpass', 'action' => 'block', 'actor_uri' => $modActor,
]));
check('moderation block stored', 1, count(db($db_path, 'SELECT * FROM Block WHERE actor_uri = ?', [$modActor])));
check('moderation block clears following', 0, count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', [$modActor])));
post("{$instance}/ap/moderation", ['password' => 'testpass', 'action' => 'unblock', 'actor_uri' => $modActor]);
check('moderation unblock removes block', 0, count(db($db_path, 'SELECT * FROM Block WHERE actor_uri = ?', [$modActor])));
db($db_path, "DELETE FROM InboxItem WHERE object_uri = ?", [$modObject]);
expect('moderation without auth', 401, http('GET', "{$instance}/ap/moderation"));

section('Account deletion');

$follow3 = $follow;
$follow3['id'] = "{$actorU}#follows/3";
expect('follower before delete', 202, sign_post($inbox, $follow3, $key, $keyId));
check('follower stored before delete', 1, count(db($db_path, 'SELECT * FROM Follower')));

expect('signed Delete', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#deletes/1",
    'type'     => 'Delete',
    'actor'    => $actorU,
    'object'   => $actorU,
], $key, $keyId));
check('deleted account dropped as follower', 0, count(db($db_path, 'SELECT * FROM Follower')));

section('Follow state');

$accept_id = "{$actorU}#follows/accept-1";
db(
    $db_path,
    "INSERT INTO Following (actor_uri, inbox, data, follow_id, state) VALUES (?, ?, ?, ?, 'pending')",
    [$actorU, "{$remote}/inbox", '{"preferredUsername":"bob"}', $accept_id]
);

expect('signed Accept', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#accepts/1",
    'type'     => 'Accept',
    'actor'    => $actorU,
    'object'   => ['id' => $accept_id, 'type' => 'Follow', 'actor' => "{$instance}/ap/actor", 'object' => $actorU],
], $key, $keyId));
check(
    'follow marked accepted',
    'accepted',
    db($db_path, 'SELECT state FROM Following WHERE follow_id = ?', [$accept_id])[0]['state'] ?? null
);

$reject_id = "{$actorU}#follows/reject-1";
db(
    $db_path,
    "INSERT OR REPLACE INTO Following (actor_uri, inbox, data, follow_id, state) VALUES (?, ?, ?, ?, 'pending')",
    [$actorU, "{$remote}/inbox", '{}', $reject_id]
);

expect('signed Reject', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#rejects/1",
    'type'     => 'Reject',
    'actor'    => $actorU,
    'object'   => ['id' => $reject_id, 'type' => 'Follow', 'actor' => "{$instance}/ap/actor", 'object' => $actorU],
], $key, $keyId));
check('rejected follow removed', 0, count(db($db_path, 'SELECT * FROM Following WHERE follow_id = ?', [$reject_id])));

// Undo that references the Follow activity id instead of the inline object.
$undo_follow_id = "{$actorU}#follows/undo-id";
expect('follow with tracked id', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => $undo_follow_id,
    'type'     => 'Follow',
    'actor'    => $actorU,
    'object'   => "{$instance}/ap/actor",
], $key, $keyId));
check(
    'follower stored with follow id',
    true,
    (bool) db($db_path, 'SELECT * FROM Follower WHERE follow_id = ?', [$undo_follow_id])
);

expect('undo by activity id', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#undos/by-id",
    'type'     => 'Undo',
    'actor'    => $actorU,
    'object'   => $undo_follow_id,
], $key, $keyId));
check('undo-by-id removed follower', 0, count(db($db_path, 'SELECT * FROM Follower')));

// An actor must not be able to undo someone else's Follow by quoting its id.
db(
    $db_path,
    "INSERT OR REPLACE INTO Following (actor_uri, inbox, data, follow_id, state) VALUES (?, ?, '{}', ?, 'pending')",
    ["{$remote}/u/carol", "{$remote}/inbox", 'carol-follow-foreign']
);
expect('foreign undo-by-id', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#undos/foreign",
    'type'     => 'Undo',
    'actor'    => $actorU,
    'object'   => 'carol-follow-foreign',
], $key, $keyId));
check(
    'foreign following preserved',
    1,
    count(db($db_path, 'SELECT * FROM Following WHERE follow_id = ?', ['carol-follow-foreign']))
);
db($db_path, 'DELETE FROM Following WHERE follow_id = ?', ['carol-follow-foreign']);

section('Account moves');

db($db_path, "INSERT OR REPLACE INTO Follower (actor_uri, inbox, data) VALUES (?, ?, '{}')", [$actorU, "{$remote}/inbox"]);
db($db_path, "INSERT OR REPLACE INTO Following (actor_uri, inbox, data, state) VALUES (?, ?, '{}', 'accepted')", [$actorU, "{$remote}/inbox"]);

expect('signed Move', 202, sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#moves/1",
    'type'     => 'Move',
    'actor'    => $actorU,
    'object'   => $actorU,
    'target'   => "{$remote}/u/carol",
], $key, $keyId));

check('following moved', 1, count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', ["{$remote}/u/carol"])));
check('old following removed', 0, count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', [$actorU])));
check('follower moved', 1, count(db($db_path, 'SELECT * FROM Follower WHERE actor_uri = ?', ["{$remote}/u/carol"])));
check('old follower removed', 0, count(db($db_path, 'SELECT * FROM Follower WHERE actor_uri = ?', [$actorU])));

section('Delivery retries');

$fail_flag = $rlog . '.fail';
file_put_contents($fail_flag, '1');
db($db_path, "INSERT INTO Follower (actor_uri, inbox, data) VALUES (?, ?, '{}')", ["{$actorU}#retry", "{$remote}/inbox"]);

expect('post while follower fails', 200, post("{$instance}/ap/post", ['content' => 'retry-marker', 'password' => 'testpass']));
$queue = db($db_path, 'SELECT * FROM Delivery');
check('delivery left in queue', 1, count($queue));
check('attempt recorded', true, (int) ($queue[0]['attempts'] ?? 0) >= 1);
check('failed delivery not marked sent', false, str_contains((string) file_get_contents($rlog), 'retry-marker'));

unlink($fail_flag);
db($db_path, "UPDATE Delivery SET next_try = datetime('now', '-1 minute')");

$worker = dirname(dirname($db_path)) . '/scripts/ops/deliver.php';
$out    = [];
$code   = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' 2>&1', $out, $code);
check('worker exits cleanly', 0, $code);
check('worker reports a delivery', true, str_contains(implode("\n", $out), 'delivered=1'));
check('queue drained', 0, count(db($db_path, 'SELECT * FROM Delivery')));
check('retry reached the inbox', true, str_contains((string) file_get_contents($rlog), 'retry-marker'));
db($db_path, 'DELETE FROM Follower WHERE actor_uri = ?', ["{$actorU}#retry"]);

section('Dead follower cleanup');

$root_dir = dirname(dirname($db_path));
$sec_log  = $root_dir . '/sys/logs/security.log';
@unlink($sec_log);

file_put_contents($rlog . '.fail', '1');
db(
    $db_path,
    "INSERT OR REPLACE INTO Follower (actor_uri, inbox, data) VALUES (?, ?, '{}')",
    ["{$actorU}#dead", "{$remote}/inbox"]
);
db(
    $db_path,
    "INSERT INTO Delivery (inbox, payload, attempts, next_try) VALUES (?, ?, 9, datetime('now', '-1 minute'))",
    ["{$remote}/inbox", json_encode(['type' => 'Create', 'actor' => "{$actorU}#dead"])]
);

$out  = [];
$code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/deliver.php') . ' 2>&1', $out, $code);
check('worker survives a dead inbox', 0, $code);
check('dead follower removed', 0, count(db($db_path, 'SELECT * FROM Follower WHERE actor_uri = ?', ["{$actorU}#dead"])));
check('dead delivery dropped', 0, count(db($db_path, 'SELECT * FROM Delivery')));
check('drop logged', true, str_contains((string) @file_get_contents($sec_log), 'Delivery.Dropped'));
unlink($rlog . '.fail');

// ── authorize interaction ────────────────────────────────────────────────────

section('Authorize interaction');

$interact = "{$instance}/authorize_interaction";

expect('interaction without uri', 400, http('GET', $interact));
expect('interaction garbage uri', 400, http('GET', "{$interact}?uri=hello"));

// Unauthenticated arrivals go to the panel login and come back after it.
$ijar = '';
$r = expect(
    'interaction login redirect',
    302,
    http('GET', "{$interact}?uri=" . urlencode('@bob@' . $hostport), null, [], $ijar)
);
check('interaction redirects to panel', true, str_contains(implode(',', $r[1]['location'] ?? []), '/sufi/'));

$r = expect('interaction login form', 200, http('GET', "{$instance}/sufi/", null, [], $ijar));
$icsrf = form_token($r[2]);
$r = expect(
    'interaction login',
    302,
    post("{$instance}/sufi/", ['password' => 'testpass', 'csrf_token' => $icsrf], $ijar)
);
check('login returns to interaction', true, str_contains(implode(',', $r[1]['location'] ?? []), '/authorize_interaction?uri='));

// Authenticated arrivals get a confirm page naming the target.
$r = expect(
    'interaction confirm by handle',
    200,
    http('GET', "{$interact}?uri=" . urlencode('@bob@' . $hostport), null, [], $ijar)
);
check('confirm shows handle', true, str_contains($r[2], '@bob@' . $hostport));
check(
    'confirm has follow form',
    true,
    str_contains($r[2], 'name="csrf_token"') && str_contains($r[2], 'name="handle"')
);
$icsrf = form_token($r[2]);

$r = expect(
    'interaction confirm by url',
    200,
    http('GET', "{$interact}?uri=" . urlencode("{$remote}/u/carol"), null, [], $ijar)
);
check('confirm resolves url to handle', true, str_contains($r[2], '@carol@' . $hostport));

expect(
    'interaction unresolvable url',
    400,
    http('GET', "{$interact}?uri=" . urlencode("{$remote}/u/nobody"), null, [], $ijar)
);

// The follow itself requires the session token and a well-formed handle.
$r = http(
    'POST',
    $interact,
    http_build_query(['handle' => '@bob@' . $hostport]),
    ['Content-Type: application/x-www-form-urlencoded'],
    $ijar
);
check('interaction post without csrf refused', 403, $r[0]);
expect(
    'interaction malformed handle',
    400,
    post($interact, ['csrf_token' => $icsrf, 'handle' => 'not-a-handle'], $ijar)
);

$log_before   = (string) file_get_contents($rlog);
$follow_count = count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', ["{$remote}/u/bob"]));
$r = expect(
    'interaction follow',
    302,
    post($interact, ['csrf_token' => $icsrf, 'handle' => '@bob@' . $hostport], $ijar)
);
check('follow lands on people tab', true, str_contains(implode(',', $r[1]['location'] ?? []), 'tab=people'));
check(
    'follow delivered to remote',
    true,
    str_contains(substr((string) file_get_contents($rlog), strlen($log_before)), '"type":"Follow"')
);
check(
    'follow recorded',
    $follow_count + 1,
    count(db($db_path, 'SELECT * FROM Following WHERE actor_uri = ?', ["{$remote}/u/bob"]))
);

// ── subdirectory deployment ───────────────────────────────────────────────────

section('Subdirectory deployment (/sufi prefix)');

$r = expect('prefixed actor', 200, http('GET', "{$prefix}/sufi/ap/actor"));
expect('prefixed font via router', 200, http('GET', "{$prefix}/sufi/ap/fonts/anton-latin.woff2"));
$actor = json_body($r);
check('prefixed actor id', "{$prefix}/sufi/ap/actor", $actor['id'] ?? null);
check('prefixed inbox', "{$prefix}/sufi/ap/inbox", $actor['inbox'] ?? null);
check('prefixed outbox link', "{$prefix}/sufi/ap/outbox", $actor['outbox'] ?? null);

$r = expect('prefixed webfinger', 200, http('GET', "{$prefix}/sufi/.well-known/webfinger?resource=acct:alice@x"));
check('prefixed webfinger aliases', ["{$prefix}/sufi/ap/actor"], json_body($r)['aliases'] ?? null);

expect('prefix boundary', 404, http('GET', "{$prefix}/sufi2/ap/actor"));

$r = expect('prefixed profile', 200, http('GET', "{$prefix}/sufi/@alice"));
check(
    'prefixed owner login uses panel_url',
    true,
    str_contains($r[2], 'href="' . "{$prefix}/sufi/sufi/panel/" . '"')
);
$jar = '';
$r = expect('prefixed panel', 200, http('GET', "{$prefix}/sufi/sufi/panel/", null, [], $jar));
check('prefixed login form', true, str_contains($r[2], 'name="password"'));
$login_csrf = form_token($r[2]);

$r = expect('prefixed login', 302, post("{$prefix}/sufi/sufi/panel/", ['password' => 'testpass', 'csrf_token' => $login_csrf], $jar));
check('prefixed login redirect', "{$prefix}/sufi/sufi/panel/", $r[1]['location'][0] ?? null);

$r = expect('prefixed panel with session', 200, http('GET', "{$prefix}/sufi/sufi/panel/", null, [], $jar));
check('prefixed panel BASE', true, str_contains($r[2], 'const BASE = ' . json_encode($prefix . '/sufi')));
$csrf = token($r[2]);
$r = expect('prefixed post', 200, post("{$prefix}/sufi/ap/post", ['content' => 'prefixed', 'csrf_token' => $csrf], $jar));
check('prefixed post id', true, str_starts_with((string) (json_body($r)['object']['id'] ?? ''), "{$prefix}/sufi/ap/post/"));
check('prefixed post stored', 1, count(db($pdb_path, 'SELECT * FROM Post')));

// This instance refuses plain-http/private fetches, so the remote key cannot be
// loaded and the activity must be rejected.
$prefix_root = dirname(dirname($pdb_path));
expect('private actor rejected', 401, sign_post("{$prefix}/sufi/ap/inbox", $follow, $key, $keyId));
check(
    'blocked fetch logged',
    true,
    str_contains((string) @file_get_contents($prefix_root . '/sys/logs/security.log'), 'Fetch.Blocked')
);

// Rotating sys/private.pem must update the served public key by itself.
$new_res = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($new_res, $new_priv);
file_put_contents((string) getenv('SUFI_PREFIX_KEY'), $new_priv);
$r = expect('actor after key rotation', 200, http('GET', "{$prefix}/sufi/ap/actor"));
check('rotated key is served', trim(openssl_pkey_get_details($new_res)['key']), trim(json_body($r)['publicKey']['publicKeyPem'] ?? ''));
check('actor not duplicated', 1, count(db($pdb_path, 'SELECT * FROM Actor')));

// ── follower collection pagination ────────────────────────────────────────────

section('Follower collection pagination');

for ($i = 1; $i <= 3; $i++) {
    db(
        $db_path,
        "INSERT OR REPLACE INTO Follower (actor_uri, inbox, data) VALUES (?, ?, '{}')",
        ["https://paginated.example/u/{$i}", 'https://paginated.example/inbox']
    );
}

$r = expect('followers collection', 200, http('GET', "{$instance}/ap/followers"));
$collection = json_body($r);
$total      = (int) ($collection['totalItems'] ?? 0);
check('collection type', 'OrderedCollection', $collection['type'] ?? null);
check('collection counts rows', true, $total >= 3);
check('collection has last page', true, str_contains((string) ($collection['last'] ?? ''), 'max_id='));

$url        = $collection['first'];
$item_count = 0;
$pages      = 0;
$seen       = [];
while ($url !== null && $pages < 20) {
    $page = json_body(expect('followers page ' . ($pages + 1), 200, http('GET', $url)));
    check('followers page type', 'OrderedCollectionPage', $page['type'] ?? null);
    foreach ($page['orderedItems'] ?? [] as $uri) {
        $seen[$uri] = true;
        $item_count++;
    }
    $url = $page['next'] ?? null;
    $pages++;
}
check('pages cover all followers', $total, $item_count);
check('no duplicate followers', $total, count($seen));
check('follower page size respected', (int) ceil($total / 2), $pages);

// ── maintenance scripts ───────────────────────────────────────────────────────

section('Maintenance');

$schema = db($db_path, 'PRAGMA user_version');
check('schema version', 9, (int) ($schema[0]['user_version'] ?? 0));
$columns = array_column(db($db_path, 'PRAGMA table_info(InboxItem)'), 'name');
check('inbox read column exists', true, in_array('is_read', $columns, true));
check(
    'inbox scope columns exist',
    true,
    in_array('scope', $columns, true) && in_array('parent_uri', $columns, true)
);

// Reclassification puts a directed activity back in the inbox even if it was
// stored before the split (or under older rules).
$reclass_uri = "{$remote}/notes/reclass-1";
db(
    $db_path,
    "INSERT INTO InboxItem (type, actor_uri, object_uri, data, scope, parent_uri)
        VALUES ('Create', ?, ?, ?, 'timeline', '')",
    [$actorU, $reclass_uri, json_encode([
        'type'   => 'Create',
        'actor'  => $actorU,
        'object' => [
            'id'      => $reclass_uri,
            'type'    => 'Note',
            'content' => '<p>directed after all</p>',
            'tag'     => [['type' => 'Mention', 'href' => "{$instance}/ap/actor", 'name' => '@alice']],
        ],
    ])]
);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/reclassify.php') . ' 2>&1', $out, $code);
check('reclassify exits cleanly', 0, $code);
$reclass = db($db_path, 'SELECT scope FROM InboxItem WHERE object_uri = ?', [$reclass_uri]);
check('reclassify restores directed scope', 'inbox', $reclass[0]['scope'] ?? null);

// Regression: a parent still carrying the migration default must not drag
// its reply into the inbox. Both are timeline traffic from a stranger.
$pending_parent = "{$remote}/notes/pending-parent";
$pending_child  = "{$remote}/notes/pending-child";
$stranger_data  = fn(string $id, string $content, string $parent = '') => json_encode(array_filter([
    'type'   => 'Create',
    'actor'  => 'https://stranger.example/u/x',
    'object' => array_filter([
        'id'        => $id,
        'type'      => 'Note',
        'content'   => $content,
        'inReplyTo' => $parent,
    ]),
]));
db(
    $db_path,
    "INSERT INTO InboxItem (type, actor_uri, object_uri, data, scope, parent_uri)
        VALUES ('Create', 'https://stranger.example/u/x', ?, ?, 'inbox', '')",
    [$pending_parent, $stranger_data($pending_parent, 'pending parent')]
);
db(
    $db_path,
    "INSERT INTO InboxItem (type, actor_uri, object_uri, data, scope, parent_uri)
        VALUES ('Create', 'https://stranger.example/u/x', ?, ?, 'inbox', '')",
    [$pending_child, $stranger_data($pending_child, 'pending child', $pending_parent)]
);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/reclassify.php') . ' 2>&1', $out, $code);
$pending = array_column(
    db(
        $db_path,
        'SELECT scope FROM InboxItem WHERE object_uri IN (?, ?) ORDER BY id',
        [$pending_parent, $pending_child]
    ),
    'scope'
);
check('reclassify demotes stranger thread to timeline', ['timeline', 'timeline'], $pending);

$root_dir = dirname(dirname($db_path));
db($db_path, "INSERT INTO InboxSeen (activity_id, created_at) VALUES ('prune-old-seen', datetime('now', '-200 days')), ('prune-fresh-seen', datetime('now'))");
db($db_path, "INSERT INTO InboxItem (type, actor_uri, data, created_at) VALUES ('Create', 'https://old.example/u/x', '{}', datetime('now', '-200 days'))");
$old_count = count(db($db_path, 'SELECT * FROM InboxItem'));

$out  = [];
$code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/prune.php') . ' 2>&1', $out, $code);
check('prune exits cleanly', 0, $code);
check('old inbox items pruned', $old_count - 1, count(db($db_path, 'SELECT * FROM InboxItem')));
check('prune drops old dedupe keys and keeps fresh ones', ['prune-fresh-seen'], array_column(db($db_path, "SELECT activity_id FROM InboxSeen WHERE activity_id LIKE 'prune-%'"), 'activity_id'));

// Backfill of actor handles for items stored before handles existed.
db($db_path, "INSERT INTO InboxItem (type, actor_uri, data) VALUES ('Create', ?, '{}')", [$actorU]);
db($db_path, "UPDATE InboxItem SET actor_handle = '' WHERE actor_uri = ?", [$actorU]);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/backfill.php') . ' 2>&1', $out, $code);
check('backfill exits cleanly', 0, $code);
$backfilled = db($db_path, 'SELECT actor_handle FROM InboxItem WHERE actor_uri = ? AND actor_handle <> ? LIMIT 1', [$actorU, '']);
check('backfill filled the handle', '@bob@' . $hostport, $backfilled[0]['actor_handle'] ?? null);

putenv('PHP=' . PHP_BINARY);
exec('bash ' . escapeshellarg($root_dir . '/scripts/ops/backup.sh') . ' 2>&1', $out, $code);
check('backup exits cleanly', 0, $code);
$orphan = $root_dir . '/sys/uploads/' . str_repeat('b', 32) . '.png';
file_put_contents($orphan, 'x');
touch($orphan, time() - 2 * 86400);

// An uploaded avatar is referenced only by Actor.icon, never by a post —
// prune must not treat it as an orphan.
[$body, $type] = multipart([], 'avatar.png', 'image/png', $png);
$r = expect('prune-test avatar upload', 200, http(
    'POST',
    "{$instance}/ap/upload",
    $body,
    [$type, 'X-CSRF-Token: ' . $csrf],
    $jar
));
$avatar_media = json_body($r);
$r = post("{$instance}/ap/profile", ['name' => 'Alice Updated', 'summary' => 'new bio', 'icon' => $avatar_media['url'], 'csrf_token' => $csrf], $jar);
check('prune-test avatar saved to profile', 200, $r[0]);
$avatar_file = $root_dir . '/sys/uploads/' . basename((string) parse_url($avatar_media['url'], PHP_URL_PATH));
touch($avatar_file, time() - 2 * 86400);

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/prune.php') . ' 2>&1', $out, $code);
check('orphaned upload removed', false, is_file($orphan));
check('avatar survives prune', true, is_file($avatar_file));

$thumb_base = str_repeat('c', 32) . '.png';
$thumb_orig = $root_dir . '/sys/uploads/' . $thumb_base;
$thumb_file = $root_dir . '/sys/uploads/' . str_repeat('c', 32) . '.thumb.png';
file_put_contents($thumb_orig, $png);
file_put_contents($thumb_file, $png);
touch($thumb_orig, time() - 2 * 86400);
touch($thumb_file, time() - 2 * 86400);
db(
    $db_path,
    "INSERT INTO Post (guid, type, content, published, data) VALUES ('prune-thumb-test', 'Note', 'x', datetime('now'), ?)",
    [json_encode(['attachment' => [['url' => $instance . '/ap/media/' . $thumb_base]]])]
);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/prune.php') . ' 2>&1', $out, $code);
check('referenced original survives prune', true, is_file($thumb_orig));
check('thumbnail of live post survives prune', true, is_file($thumb_file));
db($db_path, "DELETE FROM Post WHERE guid = 'prune-thumb-test'");

$out  = [];
$code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root_dir . '/scripts/ops/health.php') . ' 2>&1', $out, $code);
check('health script exits cleanly', 0, $code);
check('health reports integrity', true, str_contains(implode("\n", $out), 'integrity'));

$posts_before = count(db($db_path, 'SELECT * FROM Post'));
db($db_path, 'DELETE FROM Post');

$backups = glob($root_dir . '/sys/backups/sufi-*.sqlite') ?: [];
check('backup file created', 1, count($backups));
check('backup is a sqlite database', true, $backups && (new PDO('sqlite:' . $backups[0]))->query('PRAGMA user_version')->fetchColumn() !== false);

exec('bash ' . escapeshellarg($root_dir . '/scripts/ops/restore.sh') . ' ' . escapeshellarg($backups[0]) . ' --yes 2>&1', $out, $code);
check('restore exits cleanly', 0, $code);
check('restore brought posts back', $posts_before, count(db($db_path, 'SELECT * FROM Post')));

// ── API password rate limiting ────────────────────────────────────────────────

section('API password rate limiting');

for ($i = 0; $i < 5; $i++) {
    post("{$instance}/ap/post", ['content' => 'x', 'password' => 'wrong-' . $i]);
}
$r = post("{$instance}/ap/post", ['content' => 'x', 'password' => 'testpass']);
check('password API is throttled too', 401, $r[0]);

// ── login rate limiting (last: it locks the IP out for a while) ───────────────

section('Login rate limiting');

for ($i = 0; $i < 5; $i++) {
    http(
        'POST',
        "{$instance}/sufi/",
        http_build_query(['password' => 'wrong-' . $i]),
        ['Content-Type: application/x-www-form-urlencoded']
    );
}
$r = http(
    'POST',
    "{$instance}/sufi/",
    http_build_query(['password' => 'wrong-again']),
    ['Content-Type: application/x-www-form-urlencoded']
);
check('blocked after 5 failures', 429, $r[0]);

section('Remote fetch size limit');

$big_actor = "{$remote}/big-actor.json";
$r = sign_post($inbox, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id'       => "{$actorU}#likes/oversized-key",
    'type'     => 'Like',
    'actor'    => $big_actor,
    'object'   => "{$instance}/ap/actor",
], $key, $big_actor . '#main-key');
expect('oversized remote key document rejected cleanly', 401, $r);
check(
    'oversized fetch logged Fetch.TooLarge',
    true,
    str_contains((string) @file_get_contents($root_dir . '/sys/logs/security.log'), 'Fetch.TooLarge')
);

// ── summary ───────────────────────────────────────────────────────────────────

echo "\n";
if ($failures === 0) {
    echo "\033[32m{$count} checks passed\033[0m\n";
    exit(0);
}
echo "\033[31m{$failures} of {$count} checks failed\033[0m\n";
exit(1);
