<?php

namespace SUFI;

// Instance values for SUFI. Copy this file and edit it:
//   cp sys/config.example.php sys/config.php
//
// config.php is gitignored and never deployed: every instance keeps its own,
// and scripts/deploy.sh leaves it untouched. This example is the reference for
// what an instance needs.
//
// Derived values ($base_url, $cookie_secure), the key file, the log directory
// and the operational limits live in sys/bootstrap.php. Anything set here wins
// over those defaults.

$server   = 'example.com';   // hostname, no scheme, optional :port
$username = 'alice';
// Plain string, or a bcrypt/argon hash:
//   php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
$password = 'change-this-to-a-long-random-string';

// Web panel defaults to /sufi/. Set false to disable it.
$panel_enabled = true;

// Optional: move just the panel, for example when /sufi/ is a static project
// page or the panel lives on its own host. Actor, webfinger and inbox URLs stay
// on $base_url; only the panel moves.
// $panel_url = 'https://example.com/sufi/panel/';
// $panel_url = 'https://sufi.example.com/';

// Profile shown to other servers. Only used when the Actor row is created for
// the first time; after that the database owns these fields.
$actor_name    = 'Alice';
$actor_summary = '';
$actor_icon    = '';

// URL prefix when the whole instance lives under /something, for example
// '/instance'. At the domain root, where /ap/* and /.well-known/* route here,
// leave it empty.
$base_path = '';

// Fetching remote actors is restricted to https + public IPs. Only turn this on
// for local development or the test suite (http://127.0.0.1).
$allow_private_fetch = false;

// Scheme used when looking up remote handles (webfinger). Real federation is
// https; change it only for a local test setup.
$remote_scheme = 'https';

// Optional overrides. Leave them commented to take the defaults in
// sys/bootstrap.php.
// $cookie_secure       = true;
// $outbox_page_size    = 20;
// $collection_page_size = 40;
// $max_post_chars      = 500;
// $max_upload_bytes    = 5 * 1024 * 1024;
// $max_media_bytes     = 10 * 1024 * 1024;
// $inbox_retention_days = 90;
// $session_lifetime    = 43200;
// $inbox_rate_limit    = 120;
// $signature_max_skew  = 300;
// $max_fetch_bytes     = 2097152;
// $log_dir             = __DIR__ . '/logs';
