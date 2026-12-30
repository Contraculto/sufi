<?php

// Resolve Announce rows stored before boosts carried the boosted note inline.
// Fetches each unresolved boosted object once (with the normal fetch guards
// and cache) and stores the resolved object in the row's data JSON.
// Safe to re-run; unresolved or blocked URLs are skipped.
//
//   php scripts/ops/backfill-boosts.php        # up to 200 rows
//   php scripts/ops/backfill-boosts.php 1000   # more per run

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);

require $root . '/sys/bootstrap.php';
require $root . '/sys/database.php';
require $root . '/sys/delivery.php';

$db_handler = SUFI\System\Database\connect_database();
$limit      = max(1, (int) ($argv[1] ?? 200));

$rows = SUFI\System\Database\get(
    $db_handler,
    "SELECT id, data FROM InboxItem WHERE type = 'Announce' ORDER BY id DESC LIMIT ?",
    [$limit]
);

$updated   = 0;
$skipped   = 0;
$remaining = 0;

foreach ($rows as $row) {
    $data = json_decode((string) $row['data'], true) ?: [];
    $url  = $data['object'] ?? null;
    if (!is_string($url) || !preg_match('#^https?://#i', $url)) {
        continue;
    }
    if (str_starts_with($url, (string) $base_url)) {
        $skipped++;
        continue;
    }

    $boosted = SUFI\resolve_boosted_object($url);
    if ($boosted === null) {
        $skipped++;
        $remaining++;
        continue;
    }
    $data['object'] = $boosted;
    SUFI\System\Database\run(
        $db_handler,
        "UPDATE InboxItem SET data = ? WHERE id = ?",
        [json_encode($data), (int) $row['id']]
    );
    $updated++;
    usleep(250000);
}

$left = 0;
foreach (SUFI\System\Database\get($db_handler, "SELECT data FROM InboxItem WHERE type = 'Announce'") as $row) {
    $data = json_decode((string) $row['data'], true) ?: [];
    if (is_string($data['object'] ?? null)) {
        $left++;
    }
}

echo date('c') . " boosts updated={$updated} skipped={$skipped} remaining={$left}\n";
exit(0);
