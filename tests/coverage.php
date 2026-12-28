<?php

declare(strict_types=1);

// Merge pcov request dumps written by the test gate's auto_prepend hook and
// print one coverage summary line. Nothing printed when no dump exists.

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: coverage.php <dump-dir>\n");
    exit(2);
}

$files = glob($dir . '/req-*.ser') ?: [];
if ($files === []) {
    exit(0);
}

$merged = [];
foreach ($files as $file) {
    $data = @unserialize((string) file_get_contents($file));
    if (!is_array($data)) {
        continue;
    }
    foreach ($data as $path => $lines) {
        if (!is_array($lines)) {
            continue;
        }
        $key = (string) $path;
        foreach ($lines as $line => $hits) {
            $hit = (int) $hits;
            if (!isset($merged[$key][$line]) || $merged[$key][$line] < $hit) {
                $merged[$key][$line] = $hit;
            }
        }
    }
}

$total = 0;
$covered = 0;
foreach ($merged as $lines) {
    foreach ($lines as $hits) {
        $total++;
        if ($hits > 0) {
            $covered++;
        }
    }
}

if ($total === 0) {
    exit(0);
}

printf("coverage: %.2f%% of lines\n", 100 * $covered / $total);
