<?php

namespace SUFI;

// Bootstrap: instance values in, derived values and defaults out.
//
// sys/config.php holds only what varies per instance. Everything that is the
// same for every install lives here, so a fix to it actually reaches the server:
// deploy.sh ships this file and never touches config.php.
//
// Every assignment uses ?? so a value set in config.php (or by the test
// harness) wins.

require __DIR__ . '/config.php';

$base_path = rtrim($base_path ?? '', '/');

// Only send the session cookie over HTTPS. Turned off automatically when the
// request is plain HTTP (local `php -S` development).
$cookie_secure ??= !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

$base_url ??= 'https://' . $server . $base_path . '/';

$panel_enabled ??= true;

// Where the panel lives. Defaults to /sufi/ on the instance host; set it in
// config.php to give the panel its own host (the actor URLs stay on $base_url).
$panel_url ??= $base_url . 'sufi/';

// Posts per page in /ap/outbox, followers/following per page.
$outbox_page_size     ??= 20;
$collection_page_size ??= 40;

// Post limits.
$max_post_chars   ??= 500;
$max_upload_bytes ??= 5 * 1024 * 1024;
$max_media_bytes  ??= 10 * 1024 * 1024;

// Images above this many pixels are rejected; larger dimensions are downscaled
// (requires GD; without it the image is stored as-is).
$max_image_pixels    ??= 40000000;
$max_image_dimension ??= 2560;
$thumb_max_dimension ??= 320;

// Ops: inbox retention (days), panel idle logout (seconds), login rate limit.
$inbox_retention_days ??= 90;
$session_lifetime     ??= 43200;
$login_max_attempts   ??= 5;

// Inbox requests allowed per source IP per minute (0 disables). The inbox is
// public, so this bounds the work an unauthenticated flood can cause.
$inbox_rate_limit ??= 120;

// Allowed clock skew and max signature age (seconds) for signed Date or
// RFC 9421 created/expires freshness checks.
$signature_max_skew ??= 300;

// Inbox payloads larger than this are rejected before they are parsed.
$max_activity_bytes ??= 1048576;

// Maximum remote JSON response size (bytes) read when fetching actor keys or
// actor documents. Default 2 MiB.
$max_fetch_bytes ??= 2097152;

// RSA private key — generate with:
//   openssl genrsa -out sys/private.pem 2048
// Then extract public key:
//   openssl rsa -in sys/private.pem -pubout -out sys/public.pem
$key_private ??= @file_get_contents(__DIR__ . '/private.pem');

// Log directory.
$log_dir ??= __DIR__ . '/logs';
if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0750, true);
}
$directories = ['logs' => $log_dir];
