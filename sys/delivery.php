<?php

namespace SUFI;

/**
 * Outbound federation: signed HTTP requests, the retry queue, and fetching
 * remote actor documents. Shared by index.php and the delivery worker in
 * scripts/ops/deliver.php.
 */

// ── Logging ───────────────────────────────────────────────────────────────────

/**
 * Append to a single rotated log file. Never create a file per request: the
 * inbox is public, so that would let anyone fill sys/logs/.
 */
function save_log($label, $message)
{
    global $directories;

    $file = ($directories['logs'] ?? sys_get_temp_dir()) . '/security.log';
    if (is_file($file) && filesize($file) > 1048576) {
        // Keep the current file plus two rotated generations.
        @unlink($file . '.2');
        @rename($file . '.1', $file . '.2');
        @rename($file, $file . '.1');
    }

    $line = '[' . date('c') . "] {$label}: "
        . str_replace(["\r", "\n"], ' ', (string) $message) . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

// ── Signed requests ───────────────────────────────────────────────────────────

function generate_signed_headers($message, $host, $path, $method)
{
    global $base_url, $key_private;

    $keyId  = "{$base_url}ap/actor#main-key";
    $signer = openssl_get_privatekey($key_private);
    $date   = date("D, d M Y H:i:s \G\M\T");

    if ($method === "POST") {
        $message_json = json_encode($message);
        $digest       = base64_encode(hash("sha256", $message_json, true));
        $stringToSign = "(request-target): post {$path}\nhost: {$host}\ndate: {$date}\ndigest: SHA-256={$digest}";

        openssl_sign($stringToSign, $signature, $signer, OPENSSL_ALGO_SHA256);
        $sig_hdr = "keyId=\"{$keyId}\",algorithm=\"rsa-sha256\",headers=\"(request-target) host date digest\","
            . "signature=\"" . base64_encode($signature) . "\"";

        return [
            "Host: {$host}",
            "Date: {$date}",
            "Digest: SHA-256={$digest}",
            "Signature: {$sig_hdr}",
            "Content-Type: application/activity+json",
            "Accept: application/activity+json",
            "User-Agent: SUFI (+{$base_url})",
        ];
    }

    $stringToSign = "(request-target): get {$path}\nhost: {$host}\ndate: {$date}";
    openssl_sign($stringToSign, $signature, $signer, OPENSSL_ALGO_SHA256);
    $sig_hdr = "keyId=\"{$keyId}\",algorithm=\"rsa-sha256\",headers=\"(request-target) host date\","
        . "signature=\"" . base64_encode($signature) . "\"";

    return [
        "Host: {$host}",
        "Date: {$date}",
        "Signature: {$sig_hdr}",
        "Accept: application/activity+json, application/json",
        "User-Agent: SUFI (+{$base_url})",
    ];
}

/** Deliver one activity now. Returns the HTTP status, or 0 if unreachable. */
function raw_send($inbox, $message)
{
    // An inbox URL comes from a remote actor document. Never let it point the
    // server at plain HTTP, loopback, private or link-local addresses: that is
    // an SSRF primitive, not just a federation quirk.
    $target = fetch_allowed_url($inbox);
    if ($target === null) {
        save_log('Delivery.Blocked', (string) $inbox);
        return 0;
    }

    $parsed = parse_url($target);
    if (empty($parsed['host'])) {
        return false;
    }

    $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
    $path = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');

    $ctx = stream_context_create(['http' => [
        'method'          => 'POST',
        'header'          => implode("\r\n", generate_signed_headers($message, $host, $path, 'POST')),
        'content'         => json_encode($message),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'max_redirects'   => 0,
        'timeout'         => 10,
    ]]);

    $response = @file_get_contents($target, false, $ctx);
    $status   = $http_response_header[0] ?? '';

    if ($response === false || !preg_match('#^HTTP/\S+\s+(\d{3})#', $status, $m)) {
        return 0;
    }

    return (int) $m[1];
}

// ── Delivery queue ────────────────────────────────────────────────────────────

function schedule_drain()
{
    static $scheduled = false;
    if ($scheduled) {
        return;
    }
    $scheduled = true;

    register_shutdown_function(function () {
        // Flush the response first: a slow follower must not delay the request.
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && deliver_pending(10) > 0) {
            // keep draining until the queue is empty or we run out of time
        }
    });
}

/** Queue an activity for one inbox and try to deliver it after the response. */
function sendMessageToSingle($inbox, $message)
{
    global $db_handler;

    \SUFI\System\Database\enqueue_delivery($db_handler, $inbox, $message);
    schedule_drain();
}

/** Fan-out: queue once per unique inbox, deliver after the response. */
function sendToFollowers($message)
{
    sendToFollowersAndInbox($message);
}

/** Fan-out to followers plus an optional extra inbox (e.g. the boosted author). */
function sendToFollowersAndInbox($message, $inbox = null)
{
    global $db_handler;

    $queued = [];
    foreach (\SUFI\System\Database\get_followers($db_handler) as $follower) {
        $target = (string) $follower['inbox'];
        if ($target !== '') {
            $queued[$target] = true;
        }
    }
    if (is_string($inbox) && $inbox !== '') {
        $queued[$inbox] = true;
    }
    foreach (array_keys($queued) as $target) {
        \SUFI\System\Database\enqueue_delivery($db_handler, $target, $message);
    }

    if ($queued) {
        schedule_drain();
    }
}

// ── Rate limiting ─────────────────────────────────────────────────────────────

function rate_limit_file($key)
{
    global $directories;

    $dir = dirname($directories['logs'] ?? __DIR__) . '/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    return $dir . '/ratelimit-' . sha1($key) . '.json';
}

function rate_limit_events($key, $window)
{
    $hits = json_decode((string) @file_get_contents(rate_limit_file($key)), true);
    if (!is_array($hits)) {
        return [];
    }

    $cutoff = time() - max(1, (int) $window);
    return array_values(array_filter($hits, fn($t) => (int) $t > $cutoff));
}

function rate_limit_count($key, $window)
{
    return count(rate_limit_events($key, $window));
}

function rate_limit_hit($key, $window = 3600)
{
    // Prune to the caller's window, not a day: a long-lived file of every
    // timestamp makes both the file and the next count grow without bound.
    $hits   = rate_limit_events($key, max(60, (int) $window));
    $hits[] = time();
    @file_put_contents(rate_limit_file($key), json_encode($hits), LOCK_EX);
}

function rate_limit_clear($key)
{
    @unlink(rate_limit_file($key));
}

// ── Actor helpers ─────────────────────────────────────────────────────────────

/** "@user@host" from an actor URI, preferring the actor's own username. */
function actor_handle($uri, $doc = [])
{
    $parts = parse_url((string) $uri);
    $host  = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    // Mastodon-style actor paths already start with "@" (/@user); don't double it.
    $user  = ltrim((string) ($doc['preferredUsername'] ?? basename((string) ($parts['path'] ?? ''))), '@');

    return '@' . $user . '@' . $host;
}

/** Backoff schedule, in seconds, indexed by attempt number. */
function next_delivery_time($attempts)
{
    $delays = [60, 300, 900, 3600, 21600];
    $delay  = $delays[min(max((int) $attempts, 1), count($delays)) - 1];
    return gmdate('Y-m-d H:i:s', time() + $delay);
}

/** Try to deliver queued activities. Returns how many succeeded. */
function deliver_pending($limit = 25)
{
    global $db_handler;

    $sent = 0;
    foreach (\SUFI\System\Database\claim_deliveries($db_handler, $limit) as $row) {
        $message = json_decode((string) $row['payload'], true);
        if (!is_array($message)) {
            \SUFI\System\Database\delete_delivery($db_handler, $row['id']);
            continue;
        }

        $status = raw_send($row['inbox'], $message);
        if ($status >= 200 && $status < 300) {
            \SUFI\System\Database\delete_delivery($db_handler, $row['id']);
            $sent++;
            continue;
        }

        $attempts = (int) $row['attempts'] + 1;
        if ($attempts >= 10) {
            \SUFI\System\Database\delete_delivery($db_handler, $row['id']);

            // Only give up on the follower when the server itself is gone or
            // broken; a server 4xx-ing one activity is not a dead inbox.
            $gone    = $status === 0 || $status === 410 || $status >= 500;
            $removed = $gone
                ? \SUFI\System\Database\remove_followers_by_inbox($db_handler, $row['inbox'])
                : 0;

            save_log(
                'Delivery.Dropped',
                "inbox: {$row['inbox']} status: {$status} attempts: {$attempts} followers_removed: {$removed}"
            );
        } else {
            \SUFI\System\Database\retry_delivery(
                $db_handler,
                $row['id'],
                $attempts,
                next_delivery_time($attempts)
            );
        }
    }

    return $sent;
}

// ── Remote fetches ────────────────────────────────────────────────────────────

/**
 * Only https to public hosts, unless $allow_private_fetch is on (local dev and
 * the test suite use http://127.0.0.1).
 */
function fetch_allowed_url($url)
{
    global $allow_private_fetch;

    // No whitespace or control characters: they have no business in an actor,
    // key or inbox URL and could break out of the signed header block.
    if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return null;
    }

    $parts  = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');

    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    if (!empty($allow_private_fetch)) {
        return $url;
    }
    if ($scheme !== 'https') {
        return null;
    }

    $host = $parts['host'] ?? '';
    return ($host !== '' && host_is_public($host)) ? $url : null;
}

/** Reject loopback, private and link-local addresses (including resolved ones). */
function host_is_public($host)
{
    static $seen = [];
    if (isset($seen[$host])) {
        return $seen[$host];
    }

    // A URL host may be an IPv6 literal in brackets; filter_var wants it bare.
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
        $host = substr($host, 1, -1);
    }

    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
    if (!$ips) {
        foreach (gethostbynamel($host) ?: [] as $ip) {
            $ips[] = $ip;
        }
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
    }

    if (!$ips) {
        return $seen[$host] = false;
    }

    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $seen[$host] = false;
        }
    }

    return $seen[$host] = true;
}

function cache_path($url)
{
    global $directories;

    $dir = dirname($directories['logs'] ?? __DIR__) . '/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    return $dir . '/' . hash('sha256', $url) . '.json';
}

function cache_read($file)
{
    if (!is_file($file)) {
        return [false, null];
    }

    $entry = json_decode((string) @file_get_contents($file), true);
    if (!is_array($entry) || !array_key_exists('data', $entry)) {
        return [false, null];
    }

    $ttl = !empty($entry['ok']) ? 300 : 30;
    if (time() - (int) @filemtime($file) > $ttl) {
        return [false, null];
    }

    return [true, $entry['data']];
}

function cache_write($file, $ok, $data)
{
    @file_put_contents($file, json_encode(['ok' => $ok, 'data' => $data]), LOCK_EX);
}

/**
 * Fetch a JSON document from another server.
 *
 * Bounded timeout, no redirects, public hosts only, and a short-lived disk
 * cache so repeated deliveries from the same server do not refetch its actor
 * document every time.
 */
function fetch_json($url)
{
    $target = fetch_allowed_url($url);
    if ($target === null) {
        save_log('Fetch.Blocked', (string) $url);
        return null;
    }

    $cache = cache_path($target);
    [$hit, $data] = cache_read($cache);
    if ($hit) {
        return $data;
    }

    $parsed = parse_url($target);
    $host   = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
    $path   = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');

    $ctx = stream_context_create(['http' => [
        'method'          => 'GET',
        'header'          => implode("\r\n", generate_signed_headers(null, $host, $path, 'GET')),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'max_redirects'   => 0,
        'timeout'         => 4,
    ]]);

    // Cap how much of a remote response we read into memory: key and actor
    // URLs come from untrusted inbox payloads, and an unbounded GET lets a
    // hostile host stream hundreds of MB into a PHP worker before auth.
    global $max_fetch_bytes;
    $max_bytes = max(65536, (int) ($max_fetch_bytes ?? 2097152));
    $fp        = @fopen($target, 'rb', false, $ctx);
    $body      = '';
    if ($fp !== false) {
        $read = stream_get_contents($fp, $max_bytes + 1);
        fclose($fp);
        if ($read !== false) {
            $body = $read;
        }
    }
    $status = $http_response_header[0] ?? '';

    if (strlen($body) > $max_bytes) {
        save_log('Fetch.TooLarge', "{$target} exceeds {$max_bytes} bytes");
        cache_write($cache, false, null);
        return null;
    }

    $ok     = $body !== '' && preg_match('#^HTTP/\S+\s+2\d\d#', $status);

    $data = $ok ? json_decode($body, true) : null;
    $ok   = is_array($data);

    cache_write($cache, $ok, $ok ? $data : null);

    if (!$ok) {
        save_log('Fetch.Failed', "{$target} {$status}");
        return null;
    }

    return $data;
}

function getDataFromURl($url)
{
    static $cache = [];

    $url = (string) $url;
    if (array_key_exists($url, $cache)) {
        return $cache[$url];
    }

    return $cache[$url] = fetch_json(strtok($url, '#'));
}

/**
 * Resolve the object URL of an Announce into the actual ActivityStreams
 * document so the panel can show the boosted content instead of just a link.
 * Returns null when the URL is blocked, unreachable or not a JSON object.
 */
function resolve_boosted_object($uri): ?array
{
    $uri = trim((string) $uri);
    if ($uri === '' || !preg_match('#^https?://#i', $uri)) {
        return null;
    }
    $doc = getDataFromURl($uri);
    if (!is_array($doc)) {
        return null;
    }
    if (in_array($doc['type'] ?? null, ['Create', 'Update'], true) && is_array($doc['object'] ?? null)) {
        $doc = $doc['object'];
    }
    if (!is_string($doc['id'] ?? null) || $doc['id'] === '') {
        $doc['id'] = $uri;
    }
    return $doc;
}

function getUserDetails($handle)
{
    global $remote_scheme;

    $parts = explode("@", ltrim((string) $handle, "@"));
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return ["profile" => null, "inbox" => null];
    }
    [$follow_name, $follow_server] = $parts;

    // A handle becomes part of a URL: reject names/hosts that could smuggle a
    // path, query or different host into the WebFinger request.
    if (
        !preg_match('/^[\p{L}\p{N}_.-]{1,64}$/u', $follow_name)
        || !preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/', $follow_server)
    ) {
        return ["profile" => null, "inbox" => null];
    }

    $scheme = $remote_scheme ?? 'https';
    $resource = rawurlencode("acct:{$follow_name}@{$follow_server}");

    $webfinger     = getDataFromURl("{$scheme}://{$follow_server}/.well-known/webfinger?resource={$resource}");
    $profile_url   = null;
    $profile_inbox = null;

    $links = is_array($webfinger["links"] ?? null) ? $webfinger["links"] : [];
    foreach ($links as $link) {
        if (!is_array($link)) {
            continue;
        }
        if (($link["rel"] ?? '') === "self") {
            $profile_url = $link["href"] ?? null;
        }
        if (($link["rel"] ?? '') === "inbox") {
            $profile_inbox = $link["href"] ?? null;
        }
        if (($link["rel"] ?? '') === "sharedInbox") {
            $profile_inbox = $link["href"] ?? null;
        }
    }

    // A WebFinger document is remote-controlled: never keep a non-HTTP URL as
    // a profile or inbox, or it ends up in links and delivery targets.
    $http = fn($url): bool => is_string($url) && preg_match('#^https?://#i', $url);
    $profile_url   = $http($profile_url) ? $profile_url : null;
    $profile_inbox = $http($profile_inbox) ? $profile_inbox : null;

    if (!$profile_inbox && $profile_url) {
        $profile       = getDataFromURl($profile_url);
        $profile_inbox = $profile["endpoints"]["sharedInbox"] ?? $profile["inbox"] ?? null;
        $profile_inbox = $http($profile_inbox) ? $profile_inbox : null;
    }

    return ["profile" => $profile_url, "inbox" => $profile_inbox];
}
