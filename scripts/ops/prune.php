<?php

// Drop inbox items older than $inbox_retention_days. Run daily from cron.
// The inbox is a public endpoint, so without this the table grows forever.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);

require $root . '/sys/bootstrap.php';
require $root . '/sys/database.php';

$db_handler = SUFI\System\Database\connect_database();
$days       = max(1, (int) ($inbox_retention_days ?? 90));
$deleted    = SUFI\System\Database\prune_inbox($db_handler, $days);

// Uploaded images that nothing references and that are older than a day
// (a day of slack so a compose in progress is never cleaned up). "Nothing"
// means no post and not the actor's avatar — an uploaded avatar is stored
// only in Actor.icon, so checking posts alone would delete it.
$orphans = 0;
foreach (glob($root . '/sys/uploads/*') ?: [] as $file) {
    if (!is_file($file) || filemtime($file) > time() - 86400) {
        continue;
    }

    $name = basename($file);
    // Thumbnails are removed together with their original below. They are
    // never referenced in post JSON, so scanning them on their own would
    // delete the thumbnail of every live post once it is a day old.
    if (preg_match('/\.thumb\.[a-z0-9]+$/i', $name)) {
        continue;
    }
    $used = SUFI\System\Database\media_reference_count($db_handler, $name);

    if ($used === 0 && @unlink($file)) {
        @unlink(preg_replace('/\.([a-z]+)$/', '.thumb.$1', $file));
        $orphans++;
    }
}

echo date('c') . " pruned inbox items older than {$days}d: {$deleted}, orphaned uploads: {$orphans}\n";

// Remote actor documents and per-IP rate-limit files share sys/cache/. Their
// useful life is minutes, so anything untouched for a week is dead weight.
$cache_dir = $root . '/sys/cache';
$cached    = 0;
foreach (glob($cache_dir . '/*.json') ?: [] as $file) {
    if (is_file($file) && filemtime($file) < time() - 7 * 86400 && @unlink($file)) {
        $cached++;
    }
}
if ($cached > 0) {
    echo date('c') . " pruned {$cached} stale cache files\n";
}

exit(0);
