<?php

// A throwaway "other server" for the test suite. It serves one actor (bob) and
// records every activity delivered to its inbox. Started by scripts/test.sh:
//
//   SUFI_REMOTE_KEY=/path/to/bob.pem SUFI_REMOTE_LOG=/path/to/inbox.log \
//     php -S 127.0.0.1:PORT tests/remote.php

$key_path = getenv('SUFI_REMOTE_KEY');
$log_path = getenv('SUFI_REMOTE_LOG');
$host     = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
$uri      = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');

header('Content-Type: application/activity+json');

if ($uri === '/.well-known/webfinger') {
    $name = 'bob';
    if (preg_match('/acct:([^@]+)@/', (string) ($_GET['resource'] ?? ''), $m)) {
        $name = $m[1];
    }
    echo json_encode([
        'subject' => "acct:{$name}@{$host}",
        'links'   => [[
            'rel'  => 'self',
            'type' => 'application/activity+json',
            'href' => "http://{$host}/u/{$name}",
        ]],
    ]);
    exit;
}

if ($uri === '/u/bob' || $uri === '/u/carol') {
    $name = $uri === '/u/carol' ? 'carol' : 'bob';
    $id   = "http://{$host}/u/{$name}";
    $details = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($key_path)));
    echo json_encode([
        '@context'          => ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1'],
        'id'                => $id,
        'type'              => 'Person',
        'preferredUsername' => $name,
        'name'              => ucfirst($name),
        'inbox'             => "http://{$host}/inbox",
        'endpoints'         => ['sharedInbox' => "http://{$host}/inbox"],
        'publicKey'         => [
            'id'           => "{$id}#main-key",
            'owner'        => $id,
            'publicKeyPem' => $details['key'],
        ],
    ]);
    exit;
}

if ($uri === '/big-actor.json') {
    echo json_encode(['type' => 'Person', 'id' => "http://{$host}/big-actor.json", 'pad' => str_repeat('x', 3 * 1024 * 1024)]);
    exit;
}

if ($uri === '/notes/boosted-1' || $uri === '/notes/backfill-1') {
    $suffix = $uri === '/notes/boosted-1' ? 'boosted' : 'backfilled';
    echo json_encode([
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id'       => "http://{$host}{$uri}",
        'type'     => 'Note',
        'attributedTo' => "http://{$host}/u/bob",
        'content'  => "<p>the {$suffix} post body from the remote fixture</p>",
        'attachment' => [[
            'type' => 'Image',
            'mediaType' => 'image/png',
            'url' => "http://{$host}/media/{$suffix}.png",
            'name' => "{$suffix} pic",
        ]],
    ]);
    exit;
}

if ($uri === '/inbox' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (is_file($log_path . '.fail')) {
        http_response_code(500);
        echo '{"error":"temporarily unavailable"}';
        exit;
    }
    file_put_contents($log_path, file_get_contents('php://input') . "\n", FILE_APPEND | LOCK_EX);
    http_response_code(202);
    exit;
}

http_response_code(404);
echo '{"error":"not found"}';
