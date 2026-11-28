<?php
namespace SUFI;

// ── Edit these for your instance ─────────────────────────────────────────────
$server    = 'example.com';
$username  = 'alice';
// Plain string, or a bcrypt/argon hash:
//   php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
$password  = 'change-this-to-a-long-random-string';

// Set to false to disable the web panel at /sufi/
$panel_enabled = true;

// Profile shown to other servers. Only used when the Actor row is created for
// the first time; after that the database owns these fields.
$actor_name    = 'Alice';
$actor_summary = '';
$actor_icon    = '';

// Only send the session cookie over HTTPS. Turned off automatically when the
// request is plain HTTP (local `php -S` development).
$cookie_secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

// If all SUFI URLs live under a prefix (e.g. https://example.com/instance/ap/actor),
// set this to '/instance'. If activity URLs are at the domain root — the usual
// setup, where /ap/* and /.well-known/* are routed here — leave it empty.
$base_path = '';
$base_path = rtrim($base_path, '/');
$base_url  = 'https://' . $server . $base_path . '/';

// Fetching remote actors is restricted to https + public IPs. Only turn this on
// for local development or the test suite (http://127.0.0.1).
$allow_private_fetch = false;

// Scheme used when looking up remote handles (webfinger). Only change this for
// local test setups; real federation is https.
$remote_scheme = 'https';

// Posts per page in /ap/outbox, followers/following per page.
$outbox_page_size     = 20;
$collection_page_size = 40;

// Post limits.
$max_post_chars   = 500;
$max_upload_bytes = 5 * 1024 * 1024;

// Images above this many pixels are rejected; larger dimensions are downscaled
// (requires GD; without it the image is stored as-is).
$max_image_pixels    = 40000000;
$max_image_dimension = 2560;
$thumb_max_dimension = 320;

// Ops: inbox retention (days), panel idle logout (seconds), login rate limit.
$inbox_retention_days = 90;
$session_lifetime     = 43200;
$login_max_attempts   = 5;

// Inbox requests allowed per source IP per minute (0 disables). The inbox is
// public, so this bounds the work an unauthenticated flood can cause.
$inbox_rate_limit = 120;

// Inbox payloads larger than this are rejected before they are parsed.
$max_activity_bytes = 1048576;

// RSA private key — generate with:
//   openssl genrsa -out sys/private.pem 2048
// Then extract public key:
//   openssl rsa -in sys/private.pem -pubout -out sys/public.pem
$key_private = @file_get_contents(__DIR__ . '/private.pem');

// ── Log directory ─────────────────────────────────────────────────────────────
$log_dir = __DIR__ . '/logs';
if (!is_dir($log_dir)) { @mkdir($log_dir, 0750, true); }
$directories = ['logs' => $log_dir];

// ── Parse incoming request body ───────────────────────────────────────────────
// A general ceiling before php://input is read; uploads get headroom for the
// multipart wrapper, and the inbox has a tighter limit below.
$max_request_bytes = (int) ($max_request_bytes
    ?? max(12 * 1024 * 1024, (int) ($max_upload_bytes ?? 0) + 1024 * 1024));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max_request_bytes) {
    http_response_code(413);
    die('Payload too large');
}
if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/ap/inbox')
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > (int) ($max_activity_bytes ?? 1048576)) {
    http_response_code(413);
    die('Payload too large');
}

$input = file_get_contents('php://input');
$body  = json_decode($input, true) ?? [];
