<?php

namespace SUFI;

// Request body parsing, for the HTTP entry point only.
//
// This is deliberately not part of sys/bootstrap.php: ops scripts require the
// bootstrap from the command line, and reading php://input there would block on
// stdin.

// A general ceiling before php://input is read; uploads get headroom for the
// multipart wrapper, and the inbox has a tighter limit below.
$max_request_bytes = (int) ($max_request_bytes
    ?? max(
        12 * 1024 * 1024,
        (int) ($max_upload_bytes ?? 0) + 1024 * 1024,
        (int) ($max_media_bytes ?? 0) + 1024 * 1024
    ));
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max_request_bytes
) {
    http_response_code(413);
    die('Payload too large');
}
if (
    str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/ap/inbox')
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > (int) ($max_activity_bytes ?? 1048576)
) {
    http_response_code(413);
    die('Payload too large');
}

$input = file_get_contents('php://input');
$body  = json_decode($input, true) ?? [];
