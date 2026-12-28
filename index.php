<?php

namespace SUFI;

const VERSION = '1.1.0';

const MEDIA_TYPES = [
    'jpg'  => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
];

require __DIR__ . "/sys/bootstrap.php";
require __DIR__ . "/sys/request.php";
require __DIR__ . "/sys/database.php";
require __DIR__ . "/sys/delivery.php";
require __DIR__ . "/templates/actor.php";
require __DIR__ . "/templates/webfinger.php";

// PHP built-in server (dev/tests): let it serve real static files (fonts/)
// directly. Deliberately stricter than the Apache rules: sys/, dotfiles and
// .php files are never served (the built-in server would execute .php).
if (PHP_SAPI === 'cli-server') {
    $req_path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $bp       = rtrim((string) ($base_path ?? ''), '/');
    if ($bp !== '' && str_starts_with($req_path, $bp . '/')) {
        $req_path = substr($req_path, strlen($bp));
    }
    $static   = realpath(__DIR__ . $req_path);
    if (
        $static !== false && is_file($static)
        && str_starts_with($static, __DIR__ . DIRECTORY_SEPARATOR)
        && !str_starts_with($static, __DIR__ . DIRECTORY_SEPARATOR . 'sys' . DIRECTORY_SEPARATOR)
        && !str_contains($req_path, '/.')
        && !str_contains(substr($static, strlen(__DIR__)), '/.')
        && !preg_match('#^/(sys|scripts|tests|docs|deploy|templates)(/|$)#', $req_path)
        && !str_ends_with($static, '.php')
    ) {
        return false;
    }
}

// ── Bootstrap ─────────────────────────────────────────────────────────────────
// Defaults for config.php files written before these settings existed.
$base_path     = rtrim((string) ($base_path ?? ''), '/');
$base_url      = $base_url ?? "https://{$server}/";
$cookie_secure = $cookie_secure ?? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$allow_private_fetch  = $allow_private_fetch ?? false;
$outbox_page_size     = (int) ($outbox_page_size ?? 20);
$max_post_chars       = (int) ($max_post_chars ?? 500);
$max_upload_bytes     = (int) ($max_upload_bytes ?? 5 * 1024 * 1024);
$max_image_pixels     = (int) ($max_image_pixels ?? 40000000);
$max_image_dimension  = (int) ($max_image_dimension ?? 2560);
$thumb_max_dimension  = (int) ($thumb_max_dimension ?? 320);
$inbox_retention_days = (int) ($inbox_retention_days ?? 90);
$session_lifetime     = (int) ($session_lifetime ?? 43200);
$login_max_attempts   = (int) ($login_max_attempts ?? 5);
$login_window         = (int) ($login_window ?? 900);
$inbox_rate_limit     = (int) ($inbox_rate_limit ?? 120);
$signature_max_skew   = max(30, (int) ($signature_max_skew ?? 300));
$remote_scheme        = $remote_scheme ?? 'https';

security_headers();

if (!is_string($key_private) || trim($key_private) === '') {
    http_response_code(500);
    die('Missing RSA private key. Generate it with: openssl genrsa -out sys/private.pem 2048');
}
if (!@openssl_pkey_get_private($key_private)) {
    http_response_code(500);
    die('Invalid RSA private key in sys/private.pem');
}

$db_handler = System\Database\connect_database();
System\Database\ensure_actor(
    $db_handler,
    $server,
    $username,
    $base_url,
    $key_private,
    $actor_name    ?? $username,
    $actor_summary ?? '',
    $actor_icon    ?? ''
);
$user_data  = System\Database\get_user_data($db_handler);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure'   => $cookie_secure,
    'samesite' => 'Strict',
]);
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
if (!empty($_SESSION['auth']) && time() - (int) ($_SESSION['seen'] ?? 0) > $session_lifetime) {
    unset($_SESSION['auth']);
}
if (!empty($_SESSION['auth'])) {
    $_SESSION['seen'] = time();
}

// ── Router ────────────────────────────────────────────────────────────────────
$request = strtok($_SERVER["REQUEST_URI"], '?');

// Strip subdirectory prefix when SUFI is deployed inside an existing site.
// The boundary check matters: with $base_path = '/sufi', a request for
// '/sufi2/ap/actor' must not be treated as SUFI.
if ($base_path !== '' && ($request === $base_path || str_starts_with($request, $base_path . '/'))) {
    $request = substr($request, strlen($base_path)) ?: '/';
}

// Canonical panel URL, always with a trailing slash, e.g. https://host/sufi/.
// A panel on its own host is set with $panel_url in config.php.
$panel_url = rtrim($panel_url ?? $base_url . 'sufi/', '/') . '/';

// Normalize webfinger — the query string was already removed
if (str_contains($request, "well-known/webfinger")) {
    $request = "/.well-known/webfinger";
}

switch ($request) {
    case "/ap/actor":
        header("Content-Type: application/activity+json; charset=utf-8");
        echo Templates\actor($user_data);
        break;

    case "/.well-known/webfinger":
        header("Content-Type: application/jrd+json; charset=utf-8");
        echo Templates\webfinger($user_data);
        break;

    case "/.well-known/host-meta":
        meta();
        break;

    case "/ap/inbox":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            inbox();
        } else {
            inbox_items();
        }
        break;

    case "/ap/inbox/read":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            mark_inbox_endpoint();
        }
        break;

    case "/ap/inbox/delete":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            delete_inbox_endpoint();
        }
        break;

    case "/ap/timeline":
        timeline_items();
        break;

    case "/ap/outbox":
        require __DIR__ . "/templates/outbox.php";
        header("Content-Type: application/activity+json; charset=utf-8");
        echo Templates\outbox($user_data);
        break;

    case "/ap/followers":
        require __DIR__ . "/templates/followers.php";
        header("Content-Type: application/activity+json; charset=utf-8");
        echo Templates\followers($user_data);
        break;

    case "/ap/following":
        require __DIR__ . "/templates/following.php";
        header("Content-Type: application/activity+json; charset=utf-8");
        echo Templates\following($user_data);
        break;

    case "/ap/likes":
        require __DIR__ . "/templates/likes.php";
        header("Content-Type: application/activity+json; charset=utf-8");
        echo Templates\likes($user_data);
        break;

    case "/.well-known/nodeinfo":
        nodeinfo_discovery();
        break;

    case "/ap/nodeinfo":
        nodeinfo();
        break;

    case "/ap/people":
        people();
        break;

    case "/ap/profile":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            update_profile_endpoint();
        }
        break;

    case "/ap/upload":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            upload_media();
        }
        break;

    case "/ap/action":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            action_users();
        }
        break;

    case "/ap/post":
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            create_post_endpoint();
        } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
            list_posts();
        }
        break;

    case "/ap/follow":
        remote_follow();
        break;

    case "/authorize_interaction":
        authorize_interaction();
        break;

    case "/sufi":
        // Canonical slash so the panel's relative links resolve correctly.
        header('Location: ' . $panel_url);
        die();

    case "/sufi/":
        if (!$panel_enabled) {
            http_response_code(404);
            echo "Not found";
            break;
        }

        // Panel actions post back to this same URL, so no extra web-server
        // rewrite rules are needed for login or logout.
        if (isset($_GET['logout'])) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    $params['secure'],
                    $params['httponly']
                );
            }
            session_destroy();
            header('Location: ' . $panel_url);
            die();
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
            $limit_key = 'login:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

            if (rate_limit_count($limit_key, $login_window) >= $login_max_attempts) {
                http_response_code(429);
                echo 'Too many attempts, try again later';
                die();
            }

            $token = $_POST['csrf_token'] ?? '';
            $csrf  = is_string($token) && !empty($_SESSION['csrf_token'])
                && hash_equals($_SESSION['csrf_token'], $token);
            if ($csrf && password_matches($_POST['password'] ?? '')) {
                rate_limit_clear($limit_key);
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
                $_SESSION['auth'] = true;
                $_SESSION['seen'] = time();
                $return = $_SESSION['interact_return'] ?? null;
                unset($_SESSION['interact_return']);
                $safe_return = is_string($return) && str_starts_with($return, '/')
                    && !str_starts_with($return, '//') ? $return : null;
                header('Location: ' . ($safe_return ?: $panel_url));
            } else {
                rate_limit_hit($limit_key, $login_window);
                header('Location: ' . $panel_url . '?error=1');
            }
            die();
        }

        require __DIR__ . "/templates/panel.php";
        break;

    default:
        if ($request === "/@{$username}" || $request === "/{$username}" || $request === "/") {
            require __DIR__ . "/templates/home.php";
        } elseif (
            preg_match('#^/tags/([^/]{1,255})$#', $request, $m)
            && preg_match('#^[\p{L}\p{N}_-]{1,64}$#u', rawurldecode($m[1]))
        ) {
            tag_page(rawurldecode($m[1]));
        } elseif (preg_match('#^/ap/media/([a-f0-9]{32}(?:\.thumb)?\.(?:jpg|png|gif|webp))$#', $request, $m)) {
            serve_media($m[1]);
        } elseif (preg_match('#^/ap/fonts/([a-z0-9-]+\.woff2)$#', $request, $m)) {
            serve_font($m[1]);
        } elseif (preg_match('#^/ap/post/([a-f0-9-]+)$#', $request, $m)) {
            $guid   = $m[1];
            $action = $_POST['action'] ?? ($body['action'] ?? null);
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
                delete_post_endpoint($guid);
            } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update') {
                update_post_endpoint($guid);
            } else {
                show_post($guid);
            }
        } else {
            http_response_code(404);
            echo "Not found";
        }
        break;
}

// ════════════════════════════════════════════════════════════════════════════════
// Inbox
// ════════════════════════════════════════════════════════════════════════════════

function inbox()
{
    global $body, $db_handler, $base_url, $inbox_rate_limit;

    // The inbox is public: cap unauthenticated work per source address so a
    // flood of unsigned requests cannot turn into unbounded key fetches.
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($inbox_rate_limit > 0 && $ip !== '') {
        $limit_key = 'inbox:' . $ip;
        if (rate_limit_count($limit_key, 60) >= $inbox_rate_limit) {
            http_response_code(429);
            die();
        }
        rate_limit_hit($limit_key, 60);
    }

    $type      = $body["type"]  ?? null;
    $actor_uri = $body["actor"] ?? null;

    // Blocked actors are dropped before signature verification: no network
    // fetch, no database write, nothing to exploit.
    if (
        is_string($actor_uri) && $actor_uri !== ''
        && System\Database\get_block($db_handler, $actor_uri)
    ) {
        http_response_code(202);
        die();
    }

    // Every activity — Follow, Undo, Create, Like, anything — must be signed by
    // the actor that claims to have sent it. Verify before touching the database:
    // an unauthenticated inbox is a spam and impersonation vector.
    if (!verifyHTTPSignature()) {
        http_response_code(401);
        die();
    }

    if (!is_string($type) || $type === '' || !is_string($actor_uri) || $actor_uri === '') {
        http_response_code(400);
        die();
    }

    // Replay protection, after signature verification: an activity id is
    // acted on once. Duplicates still get 202 so the sender stops retrying,
    // without storing a second row or repeating side effects (Accept, likes).
    $activity_id = $body["id"] ?? null;
    if (
        is_string($activity_id) && $activity_id !== ''
        && !System\Database\mark_activity_seen($db_handler, $activity_id)
    ) {
        http_response_code(202);
        die();
    }

    // Account or object deletions: stop delivering to actors that no longer exist.
    if ($type === "Delete") {
        $object     = $body["object"] ?? null;
        $object_uri = is_array($object) ? ($object["id"] ?? null) : (is_string($object) ? $object : null);

        if (is_string($object_uri) && $object_uri !== '') {
            if ($object_uri === $actor_uri) {
                System\Database\remove_follower($db_handler, $actor_uri);
                System\Database\remove_following($db_handler, $actor_uri);
                // The account is gone: its timeline/inbox rows and likes go too.
                System\Database\run($db_handler, "DELETE FROM InboxItem WHERE actor_uri = ?", [$actor_uri]);
                System\Database\run($db_handler, "DELETE FROM Like WHERE actor_uri = ?", [$actor_uri]);
            }
            // Only delete an object's likes when the signer plausibly owns the
            // object; a stranger's Delete must not clear someone else's likes.
            $owner_prefix = rtrim($actor_uri, '/') . '/';
            if ($object_uri === $actor_uri || str_starts_with($object_uri, $owner_prefix)) {
                System\Database\remove_likes_for_object($db_handler, $object_uri);
            }
        }

        http_response_code(202);
        die();
    }

    // Remote actor profile changes: refresh what we stored about them.
    if ($type === "Update") {
        $object = $body["object"] ?? null;
        if (is_array($object) && ($object["id"] ?? null) === $actor_uri) {
            $inbox = $object["endpoints"]["sharedInbox"] ?? $object["inbox"] ?? null;
            if (is_string($inbox) && preg_match('#^https?://#i', $inbox)) {
                $json = json_encode($object);
                System\Database\refresh_follower($db_handler, $actor_uri, $inbox, $json);
                System\Database\refresh_following($db_handler, $actor_uri, $inbox, $json);
                System\Database\run(
                    $db_handler,
                    "UPDATE InboxItem SET actor_handle = ? WHERE actor_uri = ? AND actor_handle = ''",
                    [actor_handle($actor_uri, $object), $actor_uri]
                );
            }
        }
        http_response_code(202);
        die();
    }

    // Account moved to a new actor: carry followers/following over.
    if ($type === "Move") {
        $target = $body["target"] ?? null;
        $moved  = $body["object"] ?? null;
        $moved  = is_array($moved) ? ($moved["id"] ?? null) : $moved;
        if (
            is_string($target) && $target !== '' && $target !== $actor_uri
            && $moved === $actor_uri
        ) {
            // Only a move of the signing actor itself may carry its follows.
            $doc   = getDataFromURl($target);
            $inbox = is_array($doc) ? ($doc["endpoints"]["sharedInbox"] ?? $doc["inbox"] ?? null) : null;

            if (is_string($inbox) && preg_match('#^https?://#i', $inbox)) {
                $following = System\Database\get_following_actor($db_handler, $actor_uri);
                if ($following) {
                    System\Database\add_following(
                        $db_handler,
                        $target,
                        $inbox,
                        $doc,
                        null,
                        $following["state"] ?? "accepted"
                    );
                    System\Database\remove_following($db_handler, $actor_uri);
                }

                $follower = System\Database\get_follower($db_handler, $actor_uri);
                if ($follower) {
                    System\Database\add_follower($db_handler, $target, $inbox, $doc, null);
                    System\Database\remove_follower($db_handler, $actor_uri);
                }
            }
        }
        http_response_code(202);
        die();
    }

    // Responses to Follows we sent: Accept confirms, Reject removes.
    if ($type === "Accept" || $type === "Reject") {
        $object    = $body["object"] ?? null;
        $follow_id = is_array($object) ? ($object["id"] ?? null) : (is_string($object) ? $object : null);

        $pending = is_string($follow_id) && $follow_id !== ''
            ? System\Database\get_following_by_follow_id($db_handler, $follow_id)
            : null;

        // Only the actor we sent the Follow to may accept or reject it.
        if ($pending && ($pending["actor_uri"] ?? "") === $actor_uri) {
            if ($type === "Accept") {
                System\Database\set_following_state($db_handler, $follow_id, 'accepted');
            } else {
                System\Database\remove_following_by_follow_id($db_handler, $follow_id);
            }
        }

        http_response_code(202);
        die();
    }

    // Store incoming interactions (all verified at this point). What we keep
    // depends on whom it is for: directed traffic goes to the inbox, followed
    // accounts and the threads they start go to the timeline, and anything
    // aimed at neither is acknowledged and dropped.
    if (in_array($type, ["Create", "Announce", "Like"], true)) {
        $obj     = $body["object"] ?? null;
        $obj_uri = is_array($obj) ? ($obj["id"] ?? null) : (is_string($obj) ? $obj : null);

        [$scope, $parent_uri] = System\Database\inbox_classify($db_handler, $body, (string) $base_url);

        if ($scope === 'drop') {
            http_response_code(202);
            die();
        }

        if ($type === "Like" && $scope === 'inbox' && is_string($obj_uri) && $obj_uri !== '') {
            System\Database\add_like($db_handler, $obj_uri, $actor_uri);
        }

        System\Database\add_inbox_item(
            $db_handler,
            $type,
            $actor_uri,
            $obj_uri,
            $body,
            actor_handle($actor_uri, $GLOBALS['sufi_actor'] ?? []),
            $scope,
            $parent_uri
        );

        // Replies that arrived before their parent are still ours when the
        // parent turns out to be directed: pull the whole chain in.
        if ($scope === 'inbox' && is_string($obj_uri) && $obj_uri !== '') {
            System\Database\promote_inbox_thread($db_handler, $obj_uri);
        }

        http_response_code(202);
        die();
    }

    if ($type === "Follow") {
        $actor_data     = getDataFromURl($actor_uri);
        $follower_inbox = $actor_data["endpoints"]["sharedInbox"]
                       ?? $actor_data["inbox"]
                       ?? null;

        if (!is_string($follower_inbox) || !preg_match('#^https?://#i', $follower_inbox)) {
            http_response_code(400);
            die();
        }

        $follow_id = $body["id"] ?? null;
        $follow_id = is_string($follow_id) ? $follow_id : null;

        System\Database\add_follower(
            $db_handler,
            $actor_uri,
            $follower_inbox,
            $actor_data ?? [],
            $follow_id
        );

        $guid    = uuid();
        $message = [
            "@context" => "https://www.w3.org/ns/activitystreams",
            "id"       => "{$base_url}ap/activity/{$guid}",
            "type"     => "Accept",
            "actor"    => "{$base_url}ap/actor",
            "object"   => [
                "@context" => "https://www.w3.org/ns/activitystreams",
                "id"       => $follow_id,
                "type"     => "Follow",
                "actor"    => $actor_uri,
                "object"   => "{$base_url}ap/actor",
            ],
        ];
        sendMessageToSingle($follower_inbox, $message);
        save_log("Follow.Accept", "actor: {$actor_uri}");
        http_response_code(202);
        die();
    }

    if ($type === "Undo") {
        // undo() only touches the signing actor's own records (a Follow it
        // sent, or a Like it made), so a follower check would wrongly ignore
        // Undo(Like) from someone who liked a post without following.
        undo($body);
        http_response_code(202);
        die();
    }

    // Everything else is accepted and ignored — SUFI is a publishing server.
    http_response_code(202);
    die();
}

/**
 * Home timeline: posts and replies from the accounts we follow, newest
 * first. Flat on purpose — a timeline entry carries its own text, unlike an
 * inbox group card that stands in for a thread.
 */
function timeline_items()
{
    global $db_handler, $base_url;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }

    $limit  = min(100, max(1, (int) ($_GET['limit'] ?? 40)));
    $before = isset($_GET['before_id']) ? (int) $_GET['before_id'] : null;

    $rows = System\Database\get_inbox_items($db_handler, $limit + 1, $before, false, 'timeline');
    $more = count($rows) > $limit;
    if ($more) {
        array_pop($rows);
    }

    $entries = [];
    foreach ($rows as $row) {
        $item = inbox_enrich_item($row);
        $item['parent'] = ($item['reply_to'] ?? '') !== ''
            ? inbox_parent_summary($db_handler, (string) $item['reply_to'], $base_url . 'ap/post/')
            : null;
        $entries[] = $item;
    }

    $next = ($more && $entries) ? (int) $entries[count($entries) - 1]['id'] : null;

    header('Content-Type: application/json');
    echo json_encode([
        'entries'        => $entries,
        'next_before_id' => $next,
    ]);
}

function inbox_items()
{
    global $db_handler, $base_url;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }

    $limit  = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
    $before = isset($_GET['before_id']) ? (int) $_GET['before_id'] : null;
    $unread = System\Database\count_unread_inbox($db_handler);

    $rows = System\Database\get_inbox_items(
        $db_handler,
        $limit + 1,
        $before,
        !empty($_GET['unread'])
    );
    $more = count($rows) > $limit;
    if ($more) {
        array_pop($rows);
    }

    $items = [];
    foreach ($rows as $row) {
        $items[] = inbox_enrich_item($row);
    }

    $next = ($more && $items) ? (int) $items[count($items) - 1]['id'] : null;

    // Mark after selecting, so this first response still shows what was new.
    if (!empty($_GET['mark_read'])) {
        System\Database\mark_inbox_read($db_handler);
    }

    header('Content-Type: application/json');
    echo json_encode([
        'entries'        => inbox_group_entries($items, (string) $base_url),
        'next_before_id' => $next,
        'unread'         => $unread,
    ]);
}

/**
 * Fold reply items into groups keyed by the URI they reply to. Everything
 * else stays a top-level item entry. Replies inside a group are oldest
 * first; a group whose parent is itself a reply in this payload nests
 * inside that reply instead of appearing at the top level. When the
 * parent reply sits on an earlier pagination page, its children are
 * picked up from stored inbox rows instead.
 *
 * A group whose parent is a top-level item in this payload (a remote post
 * that mentioned you, say) attaches to that item as `children` instead of
 * appearing on its own — the post card carries its thread.
 */
function inbox_group_entries(array $items, string $base)
{
    global $db_handler;

    $local_prefix = $base . 'ap/post/';

    $by_parent = [];
    $entries   = [];
    foreach ($items as $item) {
        if (($item['kind'] ?? '') === 'reply' && !empty($item['reply_to'])) {
            $by_parent[$item['reply_to']][] = $item;
        } else {
            $entries[] = ['type' => 'item', 'item' => $item];
        }
    }

    // Top-level items a group can attach to, by object URI. Replies and
    // mentions can be parents too; likes and boosts carry someone else's
    // object URI, so they are not.
    $item_index = [];
    foreach ($entries as $i => $entry) {
        $item = $entry['item'];
        if (!in_array($item['kind'] ?? '', ['mention', 'post', 'reply'], true)) {
            continue;
        }
        $uri = (string) ($item['object_uri'] ?? '');
        if ($uri !== '') {
            $item_index[$uri] ??= $i;
        }
    }

    $make_group = function (string $uri, array $list) use ($db_handler, $local_prefix) {
        $list = array_slice(array_reverse($list), 0, 100);  // oldest first, capped
        $read = 1;
        foreach ($list as $r) {
            $read &= (int) $r['is_read'];
        }
        return [
            'type'       => 'group',
            'parent_uri' => $uri,
            'parent'     => inbox_parent_summary($db_handler, $uri, $local_prefix),
            'count'      => count($list),
            'replies'    => $list,
            'is_read'    => $read,
        ];
    };

    // Build groups lazily, bottom-up: a child group is fully built before
    // the parent attaches it, so grandchildren can't be stranded when the
    // middle reply arrived after its child. A reply cycle (a remote actor
    // sending inReplyTo loops) is cut by tracking URIs currently on the
    // build stack — those re-entries return null and stay unattached.
    $nested   = [];
    $built    = [];
    $building = [];
    $build = function (string $uri) use (&$build, $by_parent, &$nested, &$built, &$building, $make_group, $db_handler) {
        if (isset($building[$uri])) {
            return null;
        }
        if (isset($built[$uri])) {
            return $built[$uri];
        }
        $building[$uri] = true;
        $group = $make_group($uri, $by_parent[$uri]);
        foreach ($group['replies'] as $i => $reply) {
            $child_uri = (string) ($reply['object_uri'] ?? '');
            if ($child_uri === '' || $child_uri === $uri) {
                continue;
            }  // a reply can't parent its own group
            if (isset($by_parent[$child_uri])) {
                $child = $build($child_uri);
                if ($child === null) {
                    continue;
                }
            } else {
                $children = inbox_child_replies($db_handler, $child_uri);
                if (!$children) {
                    continue;
                }
                $child = $make_group($child_uri, $children);  // shallow store fallback
            }
            $group['replies'][$i]['has_children'] = true;
            $group['replies'][$i]['children']     = $child;
            $nested[$child_uri] = true;
        }
        unset($building[$uri]);
        return $built[$uri] = $group;
    };

    foreach ($by_parent as $uri => $list) {
        if (isset($nested[$uri])) {
            continue;
        }
        $group = $build($uri);
        if ($group === null) {
            continue;
        }
        if (isset($item_index[$uri])) {
            $entries[$item_index[$uri]]['item']['has_children'] = true;
            $entries[$item_index[$uri]]['item']['children']     = $group;
            continue;
        }
        $entries[] = $group;
    }

    // A group emitted before its parent was built would reappear as a
    // child of that parent below — keep only the nested copy.
    $entries = array_values(array_filter(
        $entries,
        fn($e) => $e['type'] !== 'group' || !isset($nested[$e['parent_uri']])
    ));

    // Newest activity first, same as the flat list it replaces. An item
    // carrying a thread sorts by its newest reply, not its own arrival.
    $newest = function (array $entry) {
        if ($entry['type'] === 'item') {
            $id = (int) $entry['item']['id'];
            $replies = $entry['item']['children']['replies'] ?? [];
            if ($replies) {
                $id = max($id, (int) $replies[count($replies) - 1]['id']);
            }
            return $id;
        }
        $replies = $entry['replies'];
        return (int) $replies[count($replies) - 1]['id'];
    };
    usort($entries, fn($a, $b) => $newest($b) <=> $newest($a));

    return $entries;
}

/**
 * Best-effort summary of what a group of replies is replying to. Local
 * posts resolve from the database; anything remote (or deleted) is just
 * a link — no outbound fetch.
 */
function inbox_parent_summary($db_handler, string $uri, string $local_prefix)
{
    if (str_starts_with($uri, $local_prefix)) {
        $guid = substr($uri, strlen($local_prefix));
        $post = System\Database\get_post($db_handler, $guid);
        if ($post) {
            return [
                'local' => true,
                'guid'  => $guid,
                // Stored content is entity-encoded HTML; the excerpt
                // pipeline expects plain text (same treatment as previews).
                'content' => html_entity_decode(strip_tags((string) $post['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ];
        }
    }

    // A parent we already hold (a followed account's post, say) gives the
    // panel an excerpt without any outbound fetch.
    $summary = ['local' => false, 'host' => (string) (parse_url($uri, PHP_URL_HOST) ?? '')];
    $row = System\Database\get_inbox_item_by_object($db_handler, $uri);
    if ($row) {
        $data = json_decode((string) $row['data'], true) ?: [];
        $summary['preview'] = inbox_preview($data);
    }
    return $summary;
}

/**
 * Shape a raw InboxItem row for the API: decoded data plus the derived
 * fields the panel renders.
 */
function inbox_enrich_item(array $row)
{
    $data = json_decode((string) $row['data'], true) ?: [];
    $row['data']     = $data;
    $row['actor_handle'] = ($row['actor_handle'] ?? '') !== ''
        ? $row['actor_handle']
        : actor_handle((string) $row['actor_uri'], []);
    $row['kind']     = inbox_kind((string) $row['type'], $data);
    $row['reply_to'] = inbox_reply_to($data);
    $row['preview']  = inbox_preview($data);
    $row['cw']       = inbox_cw($data);
    return $row;
}

/**
 * Stored inbox replies addressed to $uri, newest first. Used to nest a
 * thread continuation under its parent reply even when the continuation
 * fell on a page already consumed by cursor pagination.
 */
function inbox_child_replies($db_handler, string $uri)
{
    $out = [];
    foreach (System\Database\get_inbox_items($db_handler, 100) as $row) {
        if (($row['type'] ?? '') !== 'Create') {
            continue;
        }  // likes/boosts can't be replies
        $data = json_decode((string) $row['data'], true) ?: [];
        if (inbox_reply_to($data) === $uri) {
            $out[] = inbox_enrich_item($row);
        }
    }
    return $out;
}

function mark_inbox_endpoint()
{
    global $db_handler, $body;

    if (!panel_auth()) {
        http_response_code(401);
        echo 'Unauthorized';
        return;
    }
    require_csrf_if_session();

    $id = $_POST['id'] ?? ($body['id'] ?? 'all');
    if ($id === 'all' || $id === null || $id === '') {
        System\Database\mark_inbox_read($db_handler);
    } else {
        System\Database\mark_inbox_read($db_handler, (int) $id);
    }

    header('Content-Type: application/json');
    echo json_encode(['unread' => System\Database\count_unread_inbox($db_handler)]);
}

function delete_inbox_endpoint()
{
    global $db_handler, $body;

    if (!panel_auth()) {
        http_response_code(401);
        echo 'Unauthorized';
        return;
    }
    require_csrf_if_session();

    $id = $_POST['id'] ?? ($body['id'] ?? null);

    if ($id === 'read') {
        System\Database\delete_read_inbox($db_handler);
    } elseif ($id !== null && $id !== '' && $id !== 'all') {
        System\Database\delete_inbox_item($db_handler, (int) $id);
    }

    header('Content-Type: application/json');
    echo json_encode(['unread' => System\Database\count_unread_inbox($db_handler)]);
}

function tag_page($tag)
{
    global $db_handler, $base_url, $username, $server;

    require_once __DIR__ . '/templates/_theme.php';

    // Only public entries belong on a page anyone can open.
    $posts = array_values(array_filter(
        System\Database\posts_with_tag($db_handler, $tag),
        fn($p) => ($p['visibility'] ?? 'public') === 'public'
    ));
    $label = '#' . $tag;
    $count = count($posts);

    header('Content-Type: text/html; charset=utf-8');
    Templates\theme_head($label . ' — @' . $username . '@' . $server);
    ?><body>
<div id="app">
  <header class="masthead">
    <div class="kicker">
      <span>a hashtag on @<?= htmlspecialchars($username . '@' . $server) ?></span>
      <span><?= date('j F Y') ?></span>
    </div>
    <div class="masthead-row">
      <div>
        <h1 class="nameplate"><?= htmlspecialchars($label) ?></h1>
        <div class="handle"><?= (int) $count ?> <?= $count === 1 ? 'entry' : 'entries' ?> tagged</div>
      </div>
      <a class="btn ghost small" href="<?= htmlspecialchars($base_url) ?>">back to the page</a>
    </div>
  </header>

  <main>

    <?php if (!$posts) : ?>
    <div class="empty">Nobody has used this hashtag yet. You could be the first.</div>
    <?php else : ?>
  <div class="ledger">
        <?php foreach ($posts as $post) :
            $cwd = trim((string) ($post['summary'] ?? '')); ?>
    <article class="entry">
      <div class="entry-meta">
        <time datetime="<?= htmlspecialchars((string) $post['published']) ?>"><?= htmlspecialchars(Templates\theme_date((string) $post['published'], '—')) ?></time>
            <?php if ($post['in_reply'] ?? null) :
                ?><span class="kind">↳ reply</span><?php
            endif; ?>
            <?php if ($cwd !== '') :
                ?><span class="kind">cw · <?= htmlspecialchars($cwd) ?></span><?php
            endif; ?>
      </div>
      <div class="entry-body">
            <?php if ($cwd !== '') : ?>
        <details class="cw"><summary>reveal entry</summary>
            <?php endif; ?>
            <?= format_content((string) $post['content']) ?>
            <?php if ($cwd !== '') : ?>
        </details>
            <?php endif; ?>
      </div>
    </article>
        <?php endforeach; ?>
  </div>
    <?php endif; ?>

  </main>

  <footer class="colophon">
    <span>Everything here is public and federated.</span>
    <span><a href="<?= htmlspecialchars($base_url) ?>ap/outbox">full outbox</a></span>
  </footer>
</div>
</body>
</html><?php
}

function inbox_kind($type, array $data)
{
    global $base_url;

    if ($type === 'Like') {
        return 'like';
    }
    if ($type === 'Announce') {
        return 'boost';
    }
    if ($type !== 'Create') {
        return 'other';
    }

    $object = $data['object'] ?? [];
    if (!is_array($object)) {
        return 'other';
    }

    if (is_string($object['inReplyTo'] ?? null) && $object['inReplyTo'] !== '') {
        return 'reply';
    }

    $tags = $object['tag'] ?? [];
    if (is_array($tags)) {
        foreach ($tags as $tag) {
            if (
                is_array($tag) && ($tag['type'] ?? '') === 'Mention'
                && ($tag['href'] ?? '') === "{$base_url}ap/actor"
            ) {
                return 'mention';
            }
        }
    }

    return 'post';
}

function inbox_reply_to(array $data)
{
    $object = $data['object'] ?? null;
    if (!is_array($object)) {
        return null;
    }
    $in_reply_to = $object['inReplyTo'] ?? null;
    if (is_array($in_reply_to)) {
        $in_reply_to = $in_reply_to['id'] ?? null;
    }
    return is_string($in_reply_to) && $in_reply_to !== '' ? $in_reply_to : null;
}

function inbox_preview(array $data)
{
    $object = $data['object'] ?? null;
    $html   = is_array($object) ? ($object['content'] ?? '') : '';
    if (!is_string($html) || $html === '') {
        return '';
    }

    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return mb_substr(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 0, 300);
}

/**
 * Content-warning text for a sensitive remote object, or '' when there is
 * nothing to hide. Local posts use the stored summary column instead.
 */
function inbox_cw(array $data)
{
    $object = $data['object'] ?? null;
    if (!is_array($object) || empty($object['sensitive'])) {
        return '';
    }

    $summary = $object['summary'] ?? '';
    if (!is_string($summary) || $summary === '') {
        return '';
    }

    $text = html_entity_decode(strip_tags($summary), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return mb_substr(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 0, 200);
}

/**
 * Panel view of followers/following: readable handles instead of raw actor URIs.
 */
function people()
{
    global $db_handler;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'followers' => people_list(System\Database\get_followers($db_handler)),
        'following' => people_list(System\Database\get_following($db_handler)),
        'blocked'   => people_list(System\Database\get_blocks($db_handler)),
    ]);
}

function people_list(array $rows)
{
    $people = [];

    foreach ($rows as $row) {
        $data = json_decode($row['data'] ?? '{}', true) ?: [];

        $url = $data['url'] ?? ($data['id'] ?? $row['actor_uri']);
        if (!is_string($url)) {
            $url = $row['actor_uri'];
        }

        $people[] = [
            'uri'    => $row['actor_uri'],
            'handle' => actor_handle($row['actor_uri'], $data),
            'name'   => is_string($data['name'] ?? null) ? $data['name'] : '',
            'url'    => $url,
            'state'  => $row['state'] ?? 'accepted',
        ];
    }

    return $people;
}

// ════════════════════════════════════════════════════════════════════════════════
// Posts
// ════════════════════════════════════════════════════════════════════════════════

function create_post_endpoint()
{
    global $body, $max_post_chars;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }
    require_csrf_if_session();

    $content    = trim((string) ($_POST['content']     ?? ($body['content']     ?? '')));
    $in_reply   = trim((string) ($_POST['in_reply_to'] ?? ($body['in_reply_to'] ?? '')));
    $visibility = (string) ($_POST['visibility'] ?? ($body['visibility'] ?? 'public'));
    $spoiler    = trim((string) ($_POST['spoiler_text'] ?? ($body['spoiler_text'] ?? '')));
    $attachments = requested_attachments();

    if (!in_array($visibility, ['public', 'unlisted', 'private'], true)) {
        http_response_code(400);
        echo "Invalid visibility";
        return;
    }
    if (mb_strlen($spoiler) > 200) {
        http_response_code(400);
        echo "Content warning is too long";
        return;
    }

    if ($attachments === null) {
        http_response_code(400);
        echo "Invalid attachment";
        return;
    }
    if ($content === '' && !$attachments) {
        http_response_code(400);
        echo "Missing content";
        return;
    }
    if (mb_strlen($content) > $max_post_chars) {
        http_response_code(400);
        echo "Post is longer than {$max_post_chars} characters";
        return;
    }
    if ($in_reply !== '' && !preg_match('#^https?://#i', $in_reply)) {
        http_response_code(400);
        echo "Invalid in_reply_to";
        return;
    }

    $activity = create_post($content, $in_reply ?: null, $attachments, $visibility, $spoiler);
    header('Content-Type: application/activity+json; charset=utf-8');
    echo json_encode($activity);
}

function create_post(
    $content,
    $in_reply_to = null,
    array $attachments = [],
    $visibility = 'public',
    $spoiler = ''
) {
    global $base_url, $db_handler;

    $guid      = uuid();
    $base      = $base_url;
    $published = date('c');
    $tags      = post_tags($content);
    $audience  = post_audience($visibility);

    $note = [
        "@context"     => "https://www.w3.org/ns/activitystreams",
        "id"           => "{$base}ap/post/{$guid}",
        "type"         => "Note",
        "published"    => $published,
        "attributedTo" => "{$base}ap/actor",
        "content"      => format_content($content, $tags['mentions']),
        "to"           => $audience['to'],
        "cc"           => $audience['cc'],
    ];
    if ($in_reply_to) {
        $note["inReplyTo"] = $in_reply_to;
    }
    if ($tags['tags']) {
        $note["tag"] = $tags['tags'];
    }
    if ($spoiler !== '') {
        $note['summary']   = format_content($spoiler);
        $note['sensitive'] = true;
    }
    if ($attachments) {
        $note['attachment'] = $attachments;
    }

    $activity = [
        "@context"  => "https://www.w3.org/ns/activitystreams",
        "id"        => "{$base}ap/activity/{$guid}",
        "type"      => "Create",
        "actor"     => "{$base}ap/actor",
        "published" => $published,
        "to"        => $audience['to'],
        "cc"        => $audience['cc'],
        "object"    => $note,
    ];

    System\Database\add_post(
        $db_handler,
        $guid,
        'Note',
        $content,
        $published,
        $in_reply_to,
        $activity,
        $visibility,
        $spoiler
    );
    sendToFollowers($activity);

    return $activity;
}

/** to/cc for a visibility level. Matches Mastodon's conventions. */
function post_audience($visibility)
{
    global $base_url;

    $public    = 'https://www.w3.org/ns/activitystreams#Public';
    $followers = "{$base_url}ap/followers";

    return match ($visibility) {
        'private'  => ['to' => [$followers], 'cc' => []],
        'unlisted' => ['to' => [$followers], 'cc' => [$public]],
        default    => ['to' => [$public], 'cc' => [$followers]],
    };
}

function show_post($guid)
{
    global $db_handler;

    $post = System\Database\get_post($db_handler, $guid);
    // Followers-only posts are not anonymously fetchable, matching the rest
    // of the public surface (profile, tags, outbox). Followers receive the
    // Note through delivery, so they keep their copy.
    if (!$post || (($post['visibility'] ?? 'public') === 'private' && !panel_auth())) {
        http_response_code(404);
        echo "Not found";
        return;
    }

    // A post URL identifies the Note, not the Create/Update wrapper around it.
    $data = json_decode($post['data'], true) ?: [];
    if (in_array($data['type'] ?? null, ['Create', 'Update'], true) && is_array($data['object'] ?? null)) {
        $data = $data['object'];
    }

    header('Content-Type: application/activity+json; charset=utf-8');
    echo json_encode($data);
}

function list_posts()
{
    global $db_handler;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }

    $posts = System\Database\get_posts($db_handler);
    foreach ($posts as &$p) {
        $p['data'] = json_decode($p['data'], true);
    }
    header('Content-Type: application/json');
    echo json_encode($posts);
}

function delete_post_endpoint($guid)
{
    global $base_url, $db_handler;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }
    require_csrf_if_session();

    $post = System\Database\get_post($db_handler, $guid);
    if (!$post) {
        http_response_code(404);
        echo "Not found";
        return;
    }

    $audience = post_audience((string) ($post['visibility'] ?? 'public'));
    $activity = [
        "@context" => "https://www.w3.org/ns/activitystreams",
        "id"       => "{$base_url}ap/activity/" . uuid(),
        "type"     => "Delete",
        "actor"    => "{$base_url}ap/actor",
        "to"       => $audience['to'],
        "cc"       => $audience['cc'],
        "object"   => "{$base_url}ap/post/{$guid}",
    ];
    sendToFollowers($activity);
    System\Database\delete_post($db_handler, $guid);

    // Remove uploaded files this post was the only user of.
    foreach (local_media_files(json_decode((string) $post['data'], true) ?: []) as $file) {
        if (System\Database\media_reference_count($db_handler, $file) === 0) {
            @unlink(__DIR__ . '/sys/uploads/' . $file);
            @unlink(__DIR__ . '/sys/uploads/' . preg_replace('/\.([a-z]+)$/', '.thumb.$1', $file));
        }
    }

    echo "Deleted";
}

function update_post_endpoint($guid)
{
    global $body, $base_url, $db_handler, $max_post_chars;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }
    require_csrf_if_session();

    $content = trim((string) ($_POST['content'] ?? ($body['content'] ?? '')));
    if ($content === '') {
        http_response_code(400);
        echo "Missing content";
        return;
    }
    if (mb_strlen($content) > $max_post_chars) {
        http_response_code(400);
        echo "Post is longer than {$max_post_chars} characters";
        return;
    }

    $post = System\Database\get_post($db_handler, $guid);
    if (!$post) {
        http_response_code(404);
        echo "Not found";
        return;
    }

    $visibility = (string) ($_POST['visibility'] ?? ($body['visibility'] ?? ($post['visibility'] ?? 'public')));
    $spoiler    = trim((string) ($_POST['spoiler_text'] ?? ($body['spoiler_text'] ?? ($post['summary'] ?? ''))));
    if (!in_array($visibility, ['public', 'unlisted', 'private'], true)) {
        http_response_code(400);
        echo "Invalid visibility";
        return;
    }
    if (mb_strlen($spoiler) > 200) {
        http_response_code(400);
        echo "Content warning is too long";
        return;
    }

    $updated   = date('c');
    $base      = $base_url;
    $actor_url = "{$base}ap/actor";

    $previous = json_decode((string) $post['data'], true) ?: [];
    $previous = $previous['object'] ?? $previous;
    $media    = $previous['attachment'] ?? null;
    $tags     = post_tags($content);
    $audience = post_audience($visibility);

    $note = [
        "@context"     => "https://www.w3.org/ns/activitystreams",
        "id"           => "{$base}ap/post/{$guid}",
        "type"         => "Note",
        "published"    => $post['published'],
        "updated"      => $updated,
        "attributedTo" => $actor_url,
        "content"      => format_content($content, $tags['mentions']),
        "to"           => $audience['to'],
        "cc"           => $audience['cc'],
    ];
    if (!empty($previous['inReplyTo'])) {
        $note['inReplyTo'] = $previous['inReplyTo'];
    }
    if ($tags['tags']) {
        $note['tag'] = $tags['tags'];
    }
    if (is_array($media)) {
        $note['attachment'] = $media;
    }
    if ($spoiler !== '') {
        $note['summary']   = format_content($spoiler);
        $note['sensitive'] = true;
    }
    $activity = [
        "@context"  => "https://www.w3.org/ns/activitystreams",
        "id"        => "{$base}ap/activity/" . uuid(),
        "type"      => "Update",
        "actor"     => $actor_url,
        "published" => $updated,
        "to"        => $audience['to'],
        "cc"        => $audience['cc'],
        "object"    => $note,
    ];

    System\Database\update_post($db_handler, $guid, $content, $activity, $visibility, $spoiler);
    sendToFollowers($activity);
    header('Content-Type: application/activity+json; charset=utf-8');
    echo json_encode($activity);
}

// ════════════════════════════════════════════════════════════════════════════════
// Social actions — follow / unfollow / block / unblock
// ════════════════════════════════════════════════════════════════════════════════

// Send a signed Follow to a resolved actor and record it as pending.
function deliver_follow(string $profileUrl, string $profileInbox, array $profileData): void
{
    global $base_url, $db_handler;

    $message = [
        "@context" => "https://www.w3.org/ns/activitystreams",
        "id"       => "{$base_url}ap/activity/" . uuid(),
        "type"     => "Follow",
        "actor"    => "{$base_url}ap/actor",
        "object"   => $profileUrl,
    ];

    sendMessageToSingle($profileInbox, $message);
    System\Database\add_following($db_handler, $profileUrl, $profileInbox, $profileData, $message['id'], 'pending');
}

function action_users()
{
    global $base_url, $db_handler;

    if (!panel_auth()) {
        http_response_code(401);
        echo "Unauthorized";
        return;
    }
    require_csrf_if_session();

    $user   = $_POST["user"]   ?? null;
    $action = $_POST["action"] ?? null;

    if (!is_string($user) || $user === '') {
        http_response_code(400);
        echo "Missing user";
        return;
    }

    if (!in_array($action, ["Follow", "Unfollow", "Block", "Unblock"], true)) {
        http_response_code(400);
        echo "Unsupported action";
        return;
    }

    if (preg_match('#^https?://#i', $user)) {
        // Panel actions by actor URI. Only actors we already know about are
        // accepted, so the panel cannot be used to send signed activities to
        // arbitrary inboxes.
        $known = System\Database\get_following_actor($db_handler, $user)
            ?? System\Database\get_follower($db_handler, $user)
            ?? System\Database\get_block($db_handler, $user);

        if (!$known || $action === "Follow" || empty($known["inbox"])) {
            http_response_code(400);
            echo "Unknown actor";
            return;
        }
        $profileUrl    = $user;
        $profileInbox  = $known["inbox"];
        $profile_data  = json_decode($known["data"] ?? '{}', true) ?: [];
    } else {
        $details      = getUserDetails($user);
        $profileInbox = $details["inbox"] ?? null;
        $profileUrl   = $details["profile"] ?? null;
    }

    if (!$profileUrl || !$profileInbox) {
        http_response_code(400);
        echo "Could not resolve that handle";
        return;
    }

    if ($action === "Follow") {
        deliver_follow($profileUrl, $profileInbox, getDataFromURl($profileUrl) ?? []);
        echo htmlspecialchars("{$action} sent to {$user}");
        return;
    }

    $guid      = uuid();
    $actor_url = "{$base_url}ap/actor";

    if ($action === "Unfollow") {
        $message = [
            "@context" => "https://www.w3.org/ns/activitystreams",
            "id"       => "{$base_url}ap/activity/{$guid}",
            "type"     => "Undo",
            "actor"    => $actor_url,
            "object"   => ["type" => "Follow", "actor" => $actor_url, "object" => $profileUrl],
        ];
    } elseif ($action === "Block") {
        $message = [
            "@context" => "https://www.w3.org/ns/activitystreams",
            "id"       => "{$base_url}ap/activity/{$guid}",
            "type"     => "Block",
            "actor"    => $actor_url,
            "object"   => $profileUrl,
            "to"       => $profileUrl,
        ];
    } else {
        $message = [
            "@context" => "https://www.w3.org/ns/activitystreams",
            "id"       => "{$base_url}ap/activity/{$guid}",
            "type"     => "Undo",
            "actor"    => $actor_url,
            "object"   => ["type" => "Block", "actor" => $actor_url, "object" => $profileUrl],
        ];
    }

    sendMessageToSingle($profileInbox, $message);

    if ($action === "Unfollow") {
        System\Database\remove_following($db_handler, $profileUrl);
    } elseif ($action === "Block") {
        System\Database\add_block($db_handler, $profileUrl, $profileInbox, $profile_data ?? []);
        System\Database\remove_following($db_handler, $profileUrl);
        System\Database\remove_follower($db_handler, $profileUrl);
    } elseif ($action === "Unblock") {
        System\Database\remove_block($db_handler, $profileUrl);
    }

    echo htmlspecialchars("{$action} sent to {$user}");
}

// ════════════════════════════════════════════════════════════════════════════════
// Remote follow redirect (subscribe template)
// ════════════════════════════════════════════════════════════════════════════════

function remote_follow()
{
    global $base_url;

    $uri = $_GET['uri'] ?? null;
    if (!is_string($uri) || trim($uri) === '') {
        http_response_code(400);
        echo "Missing uri parameter";
        return;
    }

    $parts = explode('@', ltrim(trim($uri), '@'));
    $host  = $parts[1] ?? '';

    // The host becomes a redirect target: keep it to a bare hostname or IP
    // (with an optional port), never a path, query or protocol-relative URL.
    if (
        count($parts) === 2 && $parts[0] !== ''
        && preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/', $host)
    ) {
        $actor_url = rawurlencode("{$base_url}ap/actor");
        header("Location: https://{$host}/authorize_interaction?uri={$actor_url}");
        die();
    }

    http_response_code(400);
    echo "Invalid uri";
}

// ════════════════════════════════════════════════════════════════════════════════
// Remote follow handoff (Mastodon-compatible authorize_interaction)
// ════════════════════════════════════════════════════════════════════════════════

/**
 * Turn an authorize_interaction target into a display handle. Accepts
 * acct:user@host, @user@host, or an actor/profile URL (fetched once with
 * the guarded fetcher — only when $fetch_remote is true, i.e. once the
 * visitor is authenticated). Returns [ok, handle, error].
 */
function interact_handle(string $uri, bool $fetch_remote = true)
{
    $uri = trim($uri);
    if (str_starts_with($uri, 'acct:')) {
        $uri = substr($uri, 5);
    }

    if (preg_match('#^https?://#i', $uri)) {
        if (!$fetch_remote) {
            return [true, $uri, null];
        }
        $doc  = getDataFromURl($uri);
        $name = is_array($doc) ? ($doc['preferredUsername'] ?? null) : null;
        $host = parse_url($uri, PHP_URL_HOST);
        $port = parse_url($uri, PHP_URL_PORT);
        if (!is_string($name) || $name === '' || !is_string($host) || $host === '') {
            return [false, null, 'Could not resolve that profile.'];
        }
        return [true, "@{$name}@{$host}" . ($port ? ":{$port}" : ''), null];
    }

    if (preg_match('/^@?([^@\s]+)@([^@\s]+)$/', $uri, $m)) {
        return [true, "@{$m[1]}@{$m[2]}", null];
    }

    return [false, null, 'Invalid uri.'];
}

function authorize_interaction()
{
    global $username, $server, $panel_url;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        interact_follow();
        return;
    }

    $uri = $_GET['uri'] ?? null;
    if (!is_string($uri) || trim($uri) === '') {
        interact_error(400, 'Missing uri.');
        return;
    }

    // Format check before auth: reject garbage without making the visitor
    // log in, and never fetch remote URLs for anonymous requests.
    [$ok, , $error] = interact_handle($uri, false);
    if (!$ok) {
        interact_error(400, $error);
        return;
    }

    if (!panel_auth()) {
        $_SESSION['interact_return'] = $_SERVER['REQUEST_URI'];
        header('Location: ' . $panel_url);
        die();
    }
    unset($_SESSION['interact_return']);

    [$ok, $handle, $error] = interact_handle($uri);
    if (!$ok) {
        interact_error(400, $error);
        return;
    }

    require_once __DIR__ . '/templates/_theme.php';
    header('Content-Type: text/html; charset=utf-8');
    Templates\theme_head("follow {$handle} — @{$username}@{$server}");
    ?><body>
<div id="app">
  <header class="masthead">
    <div class="kicker">
      <span>a follow request</span>
      <span><?= date('j F Y') ?></span>
    </div>
    <div class="masthead-row">
      <div>
        <h1 class="nameplate">Follow <?= htmlspecialchars($handle) ?>?</h1>
        <div class="handle">they are asked to approve it</div>
      </div>
      <a class="btn ghost small" href="<?= htmlspecialchars($panel_url) ?>">not now</a>
    </div>
  </header>

  <main>

  <div class="ledger">
    <form method="post" action="">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($_SESSION['csrf_token'] ?? '')) ?>">
      <input type="hidden" name="handle" value="<?= htmlspecialchars($handle) ?>">
      <button class="btn primary" type="submit">send follow</button>
    </form>
  </div>

  </main>

  <footer class="colophon">
    <span>Everything here is public and federated.</span>
    <span><a href="<?= htmlspecialchars($panel_url) ?>">the notebook</a></span>
  </footer>
</div>
</body>
</html><?php
}

function interact_follow()
{
    global $panel_url;

    if (!panel_auth()) {
        $_SESSION['interact_return'] = $_SERVER['REQUEST_URI'];
        header('Location: ' . $panel_url);
        die();
    }

    $token = $_POST['csrf_token'] ?? '';
    if (
        !is_string($token) || $token === ''
        || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token)
    ) {
        http_response_code(403);
        echo 'Bad token';
        return;
    }

    $handle = trim((string) ($_POST['handle'] ?? ''));
    if (!preg_match('/^@?[^@\s]+@[^@\s]+$/', $handle)) {
        interact_error(400, 'Invalid handle.');
        return;
    }

    $details      = getUserDetails($handle);
    $profileInbox = $details['inbox'] ?? null;
    $profileUrl   = $details['profile'] ?? null;
    if (!$profileUrl || !$profileInbox) {
        interact_error(400, 'Could not resolve that handle.');
        return;
    }

    deliver_follow($profileUrl, $profileInbox, getDataFromURl($profileUrl) ?? []);
    unset($_SESSION['interact_return']);
    header('Location: ' . $panel_url . '?tab=people');
    die();
}

function interact_error(int $status, string $message)
{
    global $panel_url;

    require_once __DIR__ . '/templates/_theme.php';
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    Templates\theme_head('follow request');
    ?><body>
<div id="app">
  <header class="masthead">
    <div class="kicker"><span>a follow request</span></div>
    <div class="masthead-row">
      <div>
        <h1 class="nameplate"><?= htmlspecialchars($message) ?></h1>
      </div>
      <a class="btn ghost small" href="<?= htmlspecialchars($panel_url) ?>">back to the notebook</a>
    </div>
  </header>

  <main>
    <div class="ledger"><p class="note">Nothing was sent.</p></div>
  </main>
</div>
</body>
</html><?php
}

// ════════════════════════════════════════════════════════════════════════════════
// Undo helper
// ════════════════════════════════════════════════════════════════════════════════

function undo($message)
{
    global $db_handler;

    $object      = $message["object"] ?? null;
    $object_type = is_array($object) ? ($object["type"] ?? null) : null;

    // The verified signer owns the records an Undo may touch. Never trust the
    // embedded object's actor field: otherwise one actor could undo another's
    // Follow or Like by quoting its id.
    $actor = $message["actor"] ?? null;
    if (!is_string($actor) || $actor === '') {
        return;
    }

    // Servers may send the Follow/Block activity id instead of the object.
    if (is_string($object) && $object !== '') {
        $follower = System\Database\get_follower_by_follow_id($db_handler, $object);
        if ($follower && ($follower['actor_uri'] ?? '') === $actor) {
            System\Database\remove_follower($db_handler, $actor);
        }
        $following = System\Database\get_following_by_follow_id($db_handler, $object);
        if ($following && ($following['actor_uri'] ?? '') === $actor) {
            System\Database\remove_following_by_follow_id($db_handler, $object);
        }
        return;
    }

    if ($object_type === "Follow") {
        System\Database\remove_follower($db_handler, $actor);
    } elseif ($object_type === "Like") {
        $liked = $object["object"] ?? null;
        $liked = is_array($liked) ? ($liked["id"] ?? null) : $liked;
        if (is_string($liked) && $liked !== '') {
            System\Database\remove_like($db_handler, $liked, $actor);
        }
    }
}

// ════════════════════════════════════════════════════════════════════════════════
// HTTP Signature verification
// ════════════════════════════════════════════════════════════════════════════════

function verifyHTTPSignature()
{
    global $input, $body, $signature_max_skew;

    $type      = urlencode($body["type"] ?? "unknown");
    $headers   = array_change_key_case(get_request_headers(), CASE_LOWER);
    $actor_uri = $body["actor"] ?? null;

    $fail = function (string $reason, string $detail = "") use ($type) {
        save_log("{$type}.Signature.{$reason}", $detail);
        return false;
    };

    if (!is_string($actor_uri) || $actor_uri === "") {
        return $fail("NoActor");
    }

    // RFC 9421 message signatures (Mastodon 4.3+, some others). Freshness comes
    // from a signed date header or from the signature's created/expires params.
    if (!empty($headers["signature-input"]) && !empty($headers["signature"])) {
        return verify_rfc9421($headers, $actor_uri, $signature_max_skew, $fail);
    }

    // Legacy draft-cavage signature (still the most widely deployed).
    if (!isset($headers["date"])) {
        return $fail("NoDate", print_r($headers, true));
    }

    $header_datetime = \DateTime::createFromFormat('D, d M Y H:i:s T', $headers["date"]);
    if (!$header_datetime) {
        return $fail("BadDate", $headers["date"]);
    }
    if (abs(time() - $header_datetime->getTimestamp()) > $signature_max_skew) {
        return $fail("DateDrift", $headers["date"]);
    }

    $sig_header = $headers["signature"] ?? null;
    if (!$sig_header) {
        return $fail("NoSignature");
    }

    preg_match_all('/(\w+)="([^"]*)"/', $sig_header, $m);
    $parts = array_combine($m[1], $m[2]) ?: [];

    if (empty($parts["keyId"]) || empty($parts["signature"]) || empty($parts["headers"])) {
        return $fail("Malformed", $sig_header);
    }

    $signed_headers = preg_split('/\s+/', strtolower(trim($parts["headers"])));

    // The date must be covered by the signature, otherwise an old signature
    // can be replayed with a fresh Date header and pass the drift check.
    foreach (["(request-target)", "host", "date"] as $required) {
        if (!in_array($required, $signed_headers, true)) {
            return $fail("UnsignedHeader", $required);
        }
    }

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        if (!isset($headers["digest"])) {
            return $fail("NoDigest");
        }
        if (!in_array("digest", $signed_headers, true)) {
            return $fail("DigestUnsigned", $parts["headers"]);
        }
        [$digest_algorithm, $digest_hash] = array_pad(explode("=", $headers["digest"], 2), 2, "");
        $algo = match (strtoupper($digest_algorithm)) {
            "SHA-256", "HS2019" => "sha256",
            "SHA-512"           => "sha512",
            default             => null,
        };
        // Never hand an attacker-chosen name to hash(): unknown algorithms
        // throw a ValueError and turn a bad request into a 500.
        if ($algo === null) {
            return $fail("DigestAlgo", $digest_algorithm);
        }
        if (!hash_equals(base64_encode(hash($algo, $input, true)), $digest_hash)) {
            return $fail("DigestFail");
        }
    }

    $signed = "";
    foreach ($signed_headers as $h) {
        if ($h === "(request-target)") {
            $signed .= "(request-target): " . strtolower($_SERVER["REQUEST_METHOD"] ?? "get")
                . " " . $_SERVER["REQUEST_URI"] . "\n";
        } elseif ($h === "host") {
            $signed .= "host: " . strtolower($_SERVER["HTTP_HOST"] ?? "") . "\n";
        } else {
            $signed .= "{$h}: " . ($headers[$h] ?? "") . "\n";
        }
    }

    return verify_with_key(
        rtrim($signed),
        $parts["signature"],
        $parts["keyId"],
        $actor_uri,
        strtolower($parts["algorithm"] ?? "rsa-sha256"),
        $fail
    );
}

/** RFC 9421: Signature-Input + Signature: label=:base64: */
function verify_rfc9421($headers, $actor_uri, $max_skew, callable $fail)
{
    global $input;

    $input_hdr = trim((string) $headers["signature-input"]);
    $sig_hdr   = trim((string) $headers["signature"]);

    if (!preg_match('/^([A-Za-z0-9_-]+)=\(([^)]*)\)(.*)$/s', $input_hdr, $m)) {
        return $fail("MalformedInput", $input_hdr);
    }

    $label      = $m[1];
    $params     = substr($input_hdr, strlen($label) + 1);
    $rest       = $m[3];
    $components = array_values(array_filter(array_map(
        fn($c) => trim($c, ' "'),
        preg_split('/\s+/', trim($m[2])) ?: []
    )));

    $key_id = preg_match('/keyid="([^"]+)"/', $rest, $km) ? $km[1] : '';
    $alg    = preg_match('/alg="([^"]+)"/', $rest, $am) ? $am[1] : 'rsa-v1_5-sha256';
    if ($key_id === '') {
        return $fail("NoKeyId", $input_hdr);
    }

    // Require the signature to cover the request target and the body digest;
    // otherwise a valid signature can be replayed against another endpoint or
    // with different content.
    if (
        !in_array("@method", $components, true)
        || (!in_array("@path", $components, true) && !in_array("@target-uri", $components, true))
        || (!in_array("host", $components, true) && !in_array("@authority", $components, true)
            && !in_array("@target-uri", $components, true))
    ) {
        return $fail("UnsignedTarget", $input_hdr);
    }
    if (
        ($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST"
        && !in_array("content-digest", $components, true)
    ) {
        return $fail("NoContentDigest", $input_hdr);
    }

    // Freshness: Mastodon 4.3+ signs (created/expires) and may omit date from
    // the signed components. Either a signed date header within the skew
    // window or a created timestamp within the window is required; an
    // attacker must not be able to pair an old signature with a fresh Date.
    $now      = time();
    $max_skew = max(30, (int) $max_skew);
    $created = preg_match('/(?:^|;)\s*created=([0-9]+)/', $rest, $cm) ? (int) $cm[1] : null;
    $expires = preg_match('/(?:^|;)\s*expires=([0-9]+)/', $rest, $em) ? (int) $em[1] : null;

    if ($expires !== null && ($now > $expires + 60 || ($created !== null && $expires < $created))) {
        return $fail("SignatureExpired", (string) $expires);
    }
    if ($created !== null && abs($now - $created) > $max_skew) {
        return $fail("CreatedDrift", (string) $created);
    }

    if (in_array("date", $components, true)) {
        if (!isset($headers["date"])) {
            return $fail("NoDate", "signed date header missing");
        }
        $header_datetime = \DateTime::createFromFormat('D, d M Y H:i:s T', $headers["date"]);
        if (!$header_datetime) {
            return $fail("BadDate", $headers["date"]);
        }
        if (abs($now - $header_datetime->getTimestamp()) > $max_skew) {
            return $fail("DateDrift", $headers["date"]);
        }
    } elseif ($created === null) {
        return $fail("UnsignedDate", $input_hdr);
    }

    if (!preg_match('/' . preg_quote($label, '/') . '=:([^:]+):/', $sig_hdr, $sm)) {
        return $fail("MalformedSignature", $sig_hdr);
    }

    if (in_array("content-digest", $components, true)) {
        $digest = (string) ($headers["content-digest"] ?? "");
        if (!preg_match('/sha-256=:([^:]+):/', $digest, $dm)) {
            return $fail("NoContentDigest", $digest);
        }
        if (!hash_equals($dm[1], base64_encode(hash('sha256', $input, true)))) {
            return $fail("ContentDigestFail");
        }
    }

    $lines = [];
    foreach ($components as $name) {
        $value = match ($name) {
            "@method"     => strtoupper($_SERVER["REQUEST_METHOD"] ?? "POST"),
            "@path"       => (string) parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH),
            "@query"      => "?" . (parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_QUERY) ?? ""),
            "@authority"  => (string) ($_SERVER["HTTP_HOST"] ?? ""),
            "@target-uri" => "https://" . ($_SERVER["HTTP_HOST"] ?? "") . ($_SERVER["REQUEST_URI"] ?? "/"),
            "host"        => (string) ($_SERVER["HTTP_HOST"] ?? ""),
            default       => (string) ($headers[$name] ?? ""),
        };
        $lines[] = "\"{$name}\": {$value}";
    }
    $lines[] = "\"@signature-params\": {$params}";

    return verify_with_key(implode("\n", $lines), $sm[1], $key_id, $actor_uri, $alg, $fail);
}

/** Shared key lookup and openssl verification for both signature schemes. */
function verify_with_key($signed, $signature_b64, $key_id, $actor_uri, $algorithm, callable $fail)
{
    $key_data   = getDataFromURl(strtok($key_id, '#'));
    $public_key = $key_data["publicKey"]["publicKeyPem"] ?? null;
    if (!$public_key) {
        return $fail("NoPublicKey", $key_id);
    }

    $actor_data = getDataFromURl($actor_uri) ?: [];
    $GLOBALS['sufi_actor'] = $actor_data;
    $actor_pub_key = $actor_data["publicKey"]["publicKeyPem"] ?? null;
    if (!$actor_pub_key || !hash_equals($public_key, $actor_pub_key)) {
        return $fail("KeyMismatch", $key_id);
    }

    $key_host   = strtolower((string) parse_url($key_id, PHP_URL_HOST));
    $actor_host = strtolower((string) parse_url($actor_uri, PHP_URL_HOST));
    if ($key_host === "" || $key_host !== $actor_host) {
        return $fail("HostMismatch", "keyId: {$key_id} actor: {$actor_uri}");
    }

    $openssl_alg = match (strtolower($algorithm)) {
        "rsa-sha512", "rsa-v1_5-sha512", "rsa-pss-sha512" => OPENSSL_ALGO_SHA512,
        default => OPENSSL_ALGO_SHA256,
    };

    $result = openssl_verify($signed, base64_decode($signature_b64), $public_key, $openssl_alg);
    if ($result !== 1) {
        return $fail("Invalid", "openssl: {$result}");
    }

    return true;
}

// ════════════════════════════════════════════════════════════════════════════════
// NodeInfo
// ════════════════════════════════════════════════════════════════════════════════

function nodeinfo_discovery()
{
    global $base_url;

    header('Content-Type: application/jrd+json; charset=utf-8');
    echo json_encode(['links' => [[
        'rel'  => 'http://nodeinfo.diaspora.software/ns/schema/2.1',
        'href' => "{$base_url}ap/nodeinfo",
    ]]]);
}

function nodeinfo()
{
    global $db_handler, $user_data;

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'version'           => '2.1',
        'software'          => ['name' => 'sufi', 'version' => VERSION],
        'protocols'         => ['activitypub'],
        'services'          => ['inbound' => [], 'outbound' => []],
        'openRegistrations' => false,
        'usage'             => [
            'users'      => ['total' => 1, 'activeMonth' => 1, 'activeHalfyear' => 1],
            'localPosts' => System\Database\count_public_posts($db_handler),
        ],
        'metadata'          => ['nodeName' => $user_data['name'] ?? ''],
    ]);
}

// ════════════════════════════════════════════════════════════════════════════════
// Media
// ════════════════════════════════════════════════════════════════════════════════

function serve_media($name)
{
    $path = __DIR__ . '/sys/uploads/' . $name;
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));

    if (!isset(MEDIA_TYPES[$ext]) || !is_file($path)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }

    header('Content-Type: ' . MEDIA_TYPES[$ext]);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($path);
}

/**
 * Fonts go through the router, not static file serving, because reachability
 * of /fonts/ depends on the deployment layout: in domain-root coexistence the
 * app dir is only exposed at /sufi/, while /ap/* is always routed here.
 */
function serve_font($name)
{
    $path = __DIR__ . '/fonts/' . $name;

    if (!is_file($path)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }

    // Public asset: the panel can live on its own host (see $panel_url) and
    // still load the instance's self-hosted fonts.
    header('Access-Control-Allow-Origin: *');
    header('Content-Type: font/woff2');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($path);
}

function upload_media()
{
    global $base_url, $max_upload_bytes, $max_image_pixels, $max_image_dimension, $thumb_max_dimension;

    if (!panel_auth()) {
        http_response_code(401);
        echo 'Unauthorized';
        return;
    }
    require_csrf_if_session();

    $file = $_FILES['file'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo 'No file uploaded';
        return;
    }
    if ((int) $file['size'] > $max_upload_bytes) {
        http_response_code(413);
        echo 'File too large';
        return;
    }

    $info = @getimagesize($file['tmp_name']);
    $ext  = match ($info[2] ?? null) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
        default        => null,
    };
    if ($ext === null) {
        http_response_code(400);
        echo 'Only JPEG, PNG, GIF or WebP images are allowed';
        return;
    }

    [$width, $height] = $info;
    if ($width * $height > $max_image_pixels) {
        http_response_code(413);
        echo 'Image dimensions are too large';
        return;
    }

    $dir = __DIR__ . '/sys/uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "{$dir}/{$name}")) {
        http_response_code(500);
        echo 'Could not store the file';
        return;
    }

    $max = $max_image_dimension;
    if (function_exists('imagecreatetruecolor')) {
        fix_orientation("{$dir}/{$name}", $ext);
        if ($max > 0 && ($width > $max || $height > $max)) {
            resize_image("{$dir}/{$name}", $ext, $max);
        }
    }

    $base      = pathinfo($name, PATHINFO_FILENAME);
    $thumb_url = null;
    if (
        function_exists('imagecreatetruecolor')
        && make_thumbnail("{$dir}/{$name}", "{$dir}/{$base}.thumb.{$ext}", $ext, $thumb_max_dimension)
    ) {
        $thumb_url = "{$base_url}ap/media/{$base}.thumb.{$ext}";
    }

    header('Content-Type: application/json');
    echo json_encode([
        'url'       => "{$base_url}ap/media/{$name}",
        'thumb'     => $thumb_url ?: "{$base_url}ap/media/{$name}",
        'mediaType' => MEDIA_TYPES[$ext],
        'name'      => (string) ($file['name'] ?? ''),
    ]);
}

/**
 * Attachments for a new post: `attachments` as a JSON list of {url, description},
 * or the legacy single `attachment` + `attachment_description`. Null = invalid.
 */
function requested_attachments(): ?array
{
    global $body;

    $raw  = $_POST['attachments'] ?? ($body['attachments'] ?? null);
    $list = [];

    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        foreach ($decoded as $item) {
            $url   = is_array($item) ? ($item['url'] ?? null) : (is_string($item) ? $item : null);
            $media = attachment_from_url($url);
            if (!$media) {
                return null;
            }

            $description = is_array($item) ? ($item['description'] ?? '') : '';
            if (is_string($description) && trim($description) !== '') {
                $media['name'] = mb_substr(trim($description), 0, 1500);
            }
            $list[] = $media;
        }
    } else {
        $url         = trim((string) ($_POST['attachment'] ?? ($body['attachment'] ?? '')));
        $description = trim((string) ($_POST['attachment_description'] ?? ($body['attachment_description'] ?? '')));

        if ($url !== '') {
            $media = attachment_from_url($url);
            if (!$media) {
                return null;
            }
            if ($description !== '') {
                $media['name'] = mb_substr($description, 0, 1500);
            }
            $list[] = $media;
        }
    }

    return count($list) > 4 ? null : $list;
}

/**
 * Downscale an image in place so its longest side is at most $max pixels.
 * Skipped for GIF (would drop animation) and when GD is not installed.
 */
function resize_image($path, $ext, $max)
{
    if ($ext === 'gif' || !function_exists('imagecreatetruecolor')) {
        return;
    }

    $source = match ($ext) {
        'jpg'  => @imagecreatefromjpeg($path),
        'png'  => @imagecreatefrompng($path),
        'webp' => @imagecreatefromwebp($path),
        default => null,
    };
    if (!$source) {
        return;
    }

    $width  = imagesx($source);
    $height = imagesy($source);
    $scale  = $max / max($width, $height);
    $new_w  = max(1, (int) round($width * $scale));
    $new_h  = max(1, (int) round($height * $scale));

    $target = imagecreatetruecolor($new_w, $new_h);
    if ($ext === 'png' || $ext === 'webp') {
        imagealphablending($target, false);
        imagesavealpha($target, true);
    }
    imagecopyresampled($target, $source, 0, 0, 0, 0, $new_w, $new_h, $width, $height);

    match ($ext) {
        'jpg'  => imagejpeg($target, $path, 85),
        'png'  => imagepng($target, $path, 6),
        'webp' => imagewebp($target, $path, 85),
        default => null,
    };

    imagedestroy($source);
    imagedestroy($target);
}

/** Rotate JPEGs according to their EXIF orientation (no-op without exif/GD). */
function fix_orientation($path, $ext)
{
    if ($ext !== 'jpg' || !function_exists('exif_read_data')) {
        return;
    }

    $exif = @exif_read_data($path);
    $orientation = (int) ($exif['Orientation'] ?? 1);
    if ($orientation < 2 || $orientation > 8) {
        return;
    }

    $image = @imagecreatefromjpeg($path);
    if (!$image) {
        return;
    }

    $rotated = match ($orientation) {
        3 => imagerotate($image, 180, 0),
        6 => imagerotate($image, -90, 0),
        8 => imagerotate($image, 90, 0),
        default => $image, // mirrored orientations are rare; leave them alone
    };

    if ($rotated) {
        imagejpeg($rotated, $path, 92);
        if ($rotated !== $image) {
            imagedestroy($rotated);
        }
    }
    imagedestroy($image);
}

/** Write a small preview next to the original. Returns false when unnecessary. */
function make_thumbnail($path, $thumb_path, $ext, $max)
{
    if ($max <= 0) {
        return false;
    }

    $source = match ($ext) {
        'jpg'  => @imagecreatefromjpeg($path),
        'png'  => @imagecreatefrompng($path),
        'gif'  => @imagecreatefromgif($path),
        'webp' => @imagecreatefromwebp($path),
        default => null,
    };
    if (!$source) {
        return false;
    }

    $width  = imagesx($source);
    $height = imagesy($source);
    $scale  = min(1, $max / max($width, $height));
    if ($scale >= 1) {
        imagedestroy($source);
        return false;
    }

    $new_w  = max(1, (int) round($width * $scale));
    $new_h  = max(1, (int) round($height * $scale));
    $target = imagecreatetruecolor($new_w, $new_h);

    if ($ext === 'png' || $ext === 'webp') {
        imagealphablending($target, false);
        imagesavealpha($target, true);
    }
    imagecopyresampled($target, $source, 0, 0, 0, 0, $new_w, $new_h, $width, $height);

    $ok = match ($ext) {
        'jpg'  => imagejpeg($target, $thumb_path, 80),
        'png'  => imagepng($target, $thumb_path, 6),
        'gif'  => imagegif($target, $thumb_path),
        'webp' => imagewebp($target, $thumb_path, 80),
        default => false,
    };

    imagedestroy($source);
    imagedestroy($target);
    return (bool) $ok;
}

/** Local upload filenames referenced by a stored activity. */
function local_media_files(array $data): array
{
    $note  = $data['object'] ?? $data;
    $files = [];

    foreach ((array) ($note['attachment'] ?? []) as $attachment) {
        $url = is_array($attachment) ? ($attachment['url'] ?? null) : null;
        if (is_string($url) && preg_match('#/ap/media/([a-f0-9]{32}\.(?:jpg|png|gif|webp))$#', $url, $m)) {
            $files[] = $m[1];
        }
    }

    return array_values(array_unique($files));
}

/** Resolve a local /ap/media/ URL into an ActivityStreams attachment, or null. */
function attachment_from_url($url)
{
    global $base_url;

    $prefix = "{$base_url}ap/media/";
    if (!is_string($url) || !str_starts_with($url, $prefix)) {
        return null;
    }

    $name = substr($url, strlen($prefix));
    if (!preg_match('#^[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $name)) {
        return null;
    }
    if (!is_file(__DIR__ . '/sys/uploads/' . $name)) {
        return null;
    }

    return [
        'type'      => 'Document',
        'mediaType' => MEDIA_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))],
        'url'       => $url,
    ];
}

// ════════════════════════════════════════════════════════════════════════════════
// Profile
// ════════════════════════════════════════════════════════════════════════════════

function update_profile_endpoint()
{
    global $db_handler, $base_url;

    if (!panel_auth()) {
        http_response_code(401);
        echo 'Unauthorized';
        return;
    }
    require_csrf_if_session();

    $name    = trim((string) ($_POST['name'] ?? ''));
    $summary = trim((string) ($_POST['summary'] ?? ''));
    $icon    = trim((string) ($_POST['icon'] ?? ''));

    if ($name === '' || mb_strlen($name) > 100) {
        http_response_code(400);
        echo 'Invalid name';
        return;
    }
    if (mb_strlen($summary) > 2000) {
        http_response_code(400);
        echo 'Summary too long';
        return;
    }
    if ($icon !== '' && !preg_match('#^https?://#i', $icon)) {
        http_response_code(400);
        echo 'Invalid avatar URL';
        return;
    }

    System\Database\update_actor_profile($db_handler, $name, $summary, $icon);

    // Tell followers about the new name/bio/avatar; remote servers otherwise
    // keep their cached copy of the actor document until it expires.
    $actor = json_decode(Templates\actor(System\Database\get_user_data($db_handler)), true);
    if (is_array($actor)) {
        unset($actor['@context']);  // outer activity owns the context
        $followers = "{$base_url}ap/followers";
        sendToFollowers([
            "@context" => "https://www.w3.org/ns/activitystreams",
            "id"       => "{$base_url}ap/activity/" . uuid(),
            "type"     => "Update",
            "actor"    => "{$base_url}ap/actor",
            "to"       => ["https://www.w3.org/ns/activitystreams#Public"],
            "cc"       => [$followers],
            "object"   => $actor,
        ]);
    }

    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
}

// ════════════════════════════════════════════════════════════════════════════════
// Utilities
// ════════════════════════════════════════════════════════════════════════════════

/**
 * Request headers as a lower-case-friendly associative array. Works on Apache
 * (getallheaders) and on PHP-FPM/Nginx by normalising $_SERVER entries.
 */
function get_request_headers(): array
{
    if (function_exists('getallheaders')) {
        return getallheaders();
    }
    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_')) {
            $headers[str_replace('_', '-', substr($key, 5))] = $value;
        } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
            $headers[str_replace('_', '-', $key)] = $value;
        }
    }
    return $headers;
}

/** Password supplied by a script/API client, from POST form data or a JSON body. */
function request_password(): ?string
{
    global $body;
    return $_POST['password'] ?? ($body['password'] ?? null);
}

/** Accepts a bcrypt/argon hash from config, or the legacy plain string. */
function password_matches($given)
{
    global $password;

    if (!is_string($given)) {
        return false;
    }

    $stored = (string) $password;

    // An empty configured password would otherwise authenticate every request.
    if ($stored === '') {
        return false;
    }

    if (preg_match('/^\$(2[aby]|argon2(id|i))\$/', $stored)) {
        return password_verify($given, $stored);
    }

    return hash_equals($stored, $given);
}

function security_headers()
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    // The panel sends its own, slightly looser policy (inline script).
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data: https:; "
        . "font-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; "
        . "form-action 'self'; frame-ancestors 'none'");
}

/**
 * Turn plain text from the composer into the HTML that ActivityStreams expects:
 * escaped, URLs linked, paragraphs and line breaks preserved.
 */
function format_content($text, array $mentions = [])
{
    global $base_url;

    $html = htmlspecialchars(trim((string) $text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = preg_replace_callback('~https?://[^\s<]+~i', function ($m) {
        $url    = rtrim($m[0], '.,;:!?)');
        $suffix = substr($m[0], strlen($url));
        return '<a href="' . $url . '" rel="nofollow noopener noreferrer" target="_blank">'
            . $url . '</a>' . $suffix;
    }, $html);

    $html = preg_replace_callback(
        '/(?<![\w@])@([\w.-]+)@([\w-]+(?:\.[\w-]+)+(?::\d+)?)/u',
        function ($m) use ($mentions) {
            $handle = '@' . $m[1] . '@' . $m[2];
            $href   = $mentions[$handle] ?? null;
            if (is_string($href) && !preg_match('#^https?://#i', $href)) {
                $href = null;
            }
            return $href
                ? '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '" class="mention">' . $handle . '</a>'
                : $handle;
        },
        $html
    );

    $html = preg_replace_callback(
        '/(?<![\w&#])#([\p{L}\p{N}_]{1,64})/u',
        function ($m) use ($base_url) {
            $slug = mb_strtolower($m[1]);
            return '<a href="' . htmlspecialchars("{$base_url}tags/" . rawurlencode($slug), ENT_QUOTES)
                . '" class="hashtag" rel="tag">#' . $m[1] . '</a>';
        },
        $html
    );

    $paragraphs = preg_split('/\n{2,}/', $html) ?: [$html];
    $paragraphs = array_map(
        fn($p) => '<p>' . str_replace("\n", '<br>', trim($p)) . '</p>',
        array_filter($paragraphs, fn($p) => trim($p) !== '')
    );

    return implode('', $paragraphs);
}

/**
 * Collect mentions and hashtags for a post: resolves handles to actor URLs and
 * builds the ActivityStreams tag list. Unresolvable mentions stay as text.
 */
function post_tags($text)
{
    global $base_url, $server;

    $mentions = [];
    $tags     = [];

    if (preg_match_all('/(?<![\w@])@([\w.-]+)@([\w-]+(?:\.[\w-]+)+(?::\d+)?)/u', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $handle = '@' . $match[1] . '@' . $match[2];
            if (isset($mentions[$handle])) {
                continue;
            }

            $href = null;
            if (strcasecmp($match[2], $server) === 0) {
                $href = "{$base_url}ap/actor";
            } else {
                $details = getUserDetails($handle);
                $href    = $details['profile'] ?? null;
            }

            if (is_string($href) && preg_match('#^https?://#i', $href)) {
                $mentions[$handle] = $href;
                $tags[$handle] = ['type' => 'Mention', 'href' => $href, 'name' => $handle];
            }
        }
    }

    if (preg_match_all('/(?<![\w&#])#([\p{L}\p{N}_]{1,64})/u', $text, $hm)) {
        foreach ($hm[1] as $tag) {
            $slug = mb_strtolower($tag);
            $tags['#' . $slug] = [
                'type' => 'Hashtag',
                'href' => "{$base_url}tags/" . rawurlencode($slug),
                'name' => '#' . $tag,
            ];
        }
    }

    return ['mentions' => $mentions, 'tags' => array_values($tags)];
}

function panel_auth()
{
    global $login_max_attempts, $login_window;

    if (!empty($_SESSION['auth'])) {
        return true;
    }

    // API/script access: allow a valid password in the request body. Wrong
    // guesses count against the same per-IP budget as the login form, so the
    // API cannot be used to brute-force around the panel rate limit.
    $given = request_password();
    if ($given === null) {
        return false;
    }

    $key = 'auth:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (rate_limit_count($key, $login_window) >= $login_max_attempts) {
        return false;
    }

    if (password_matches($given)) {
        rate_limit_clear($key);
        return true;
    }

    rate_limit_hit($key, $login_window);
    return false;
}

/**
 * When the caller is authenticated via session (browser panel), require a
 * valid CSRF token. Password-authenticated API clients are not subject to
 * CSRF because they prove possession of the secret directly.
 */
function require_csrf_if_session()
{
    global $body;
    if (empty($_SESSION['auth'])) {
        return;
    }
    $token = $_POST['csrf_token'] ?? ($body['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (
        !is_string($token) || empty($_SESSION['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        http_response_code(403);
        echo "Invalid CSRF token";
        exit;
    }
}

function uuid($message = null)
{
    if (is_null($message)) {
        return sprintf(
            "%08x-%04x-%04x-%04x-%012x",
            time(),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffffffffffff)
        );
    }
    $id = $message["object"]["id"] ?? $message["id"] ?? "";
    return sprintf("%08x", time()) . "-" . hash("sha256", $id);
}

function meta()
{
    global $server;
    header('Content-Type: application/xrd+xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0">' . "\n";
    echo '<Link rel="lrdd" template="https://' . $server . '/.well-known/webfinger?resource={uri}"/>' . "\n";
    echo '</XRD>';
    die();
}

