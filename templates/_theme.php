<?php

namespace SUFI\Templates;

/**
 * Shared visual language for every human-facing page.
 *
 * One fixed light theme: white cards on a cool blue-grey canvas, deep navy
 * text, cobalt accent and teal details. Anton carries the nameplate, Space Mono
 * labels the interface, and body text uses the system sans so long entries stay
 * easy to read. Fonts are self-hosted woff2 from fonts/ — no third-party requests.
 *
 * Pages call theme_head() instead of repeating <head> boilerplate, and may pass
 * extra CSS that only applies to that page.
 */

/** Little sayings printed under the nameplate. */
function theme_epigraphs(): array
{
    return [
        'Write it down before it evaporates.',
        'One voice, no algorithm, no hurry.',
        'A quiet room with a loud door.',
        'Longhand for the network.',
        'Small, slow, and entirely yours.',
        'Every entry is a letter to someone.',
        'Handmade on the open web.',
        'The porch light is on.',
    ];
}

function theme_epigraph(): string
{
    $lines = theme_epigraphs();
    return $lines[array_rand($lines)];
}

/** "12 Nov 2025" from an ActivityStreams timestamp, or a fallback string. */
function theme_date(?string $iso, string $fallback = ''): string
{
    $ts = $iso ? strtotime($iso) : false;
    return $ts ? date('j M Y', $ts) : $fallback;
}

/** Classify an ActivityStreams attachment for rendering. */
function attachment_kind(array $att): string
{
    $media = strtolower((string) ($att['mediaType'] ?? ''));
    $type  = strtolower((string) ($att['type'] ?? ''));
    $path  = (string) (parse_url((string) ($att['url'] ?? ''), PHP_URL_PATH) ?? '');
    $ext   = strtolower(pathinfo($path, PATHINFO_EXTENSION));

    if (
        str_starts_with($media, 'image/') || $type === 'image'
        || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'], true)
    ) {
        return 'image';
    }
    if (
        str_starts_with($media, 'video/') || $type === 'video'
        || in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'ogv'], true)
    ) {
        return 'video';
    }
    if (
        str_starts_with($media, 'audio/') || $type === 'audio'
        || in_array($ext, ['mp3', 'ogg', 'wav', 'm4a', 'flac', 'aac'], true)
    ) {
        return 'audio';
    }
    return 'file';
}

/** Short label for a non-media attachment link. */
function attachment_label(array $att): string
{
    $media = strtolower((string) ($att['mediaType'] ?? ''));
    if ($media !== '') {
        $slash = strpos($media, '/');
        return substr($slash === false ? $media : substr($media, $slash + 1), 0, 12);
    }
    $path = (string) (parse_url((string) ($att['url'] ?? ''), PHP_URL_PATH) ?? '');
    $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext !== '') {
        return $ext;
    }
    $type = strtolower((string) ($att['type'] ?? ''));
    return $type !== '' ? $type : 'file';
}

/**
 * Render normalized attachments (see activity_attachments() in index.php) as
 * images, video, audio or file links. Returns '' when there is nothing to show.
 */
function render_attachments(array $atts): string
{
    $parts = [];
    foreach ($atts as $att) {
        if (!is_array($att)) {
            continue;
        }
        $url = trim((string) ($att['url'] ?? ''));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            continue;
        }

        $kind  = attachment_kind($att);
        $name  = trim((string) ($att['name'] ?? ''));
        $path  = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $file  = basename($path);
        $alt   = $name !== '' ? $name : ($file !== '' ? $file : 'attachment');
        $label = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');
        $href  = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $cap   = $name !== '' ? '<figcaption>' . $label . '</figcaption>' : '';

        if ($kind === 'image') {
            $parts[] = '<figure class="attachment attachment-image">'
                . '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">'
                . '<img src="' . $href . '" alt="' . $label . '" loading="lazy"></a>'
                . $cap . '</figure>';
        } elseif ($kind === 'video') {
            $parts[] = '<figure class="attachment attachment-video">'
                . '<video controls preload="metadata" playsinline src="' . $href . '"></video>'
                . $cap . '</figure>';
        } elseif ($kind === 'audio') {
            $parts[] = '<figure class="attachment attachment-audio">'
                . '<audio controls preload="metadata" src="' . $href . '"></audio>'
                . $cap . '</figure>';
        } else {
            $tag = htmlspecialchars(strtoupper(attachment_label($att)), ENT_QUOTES, 'UTF-8');
            $parts[] = '<a class="attachment attachment-file" href="' . $href . '"'
                . ' target="_blank" rel="noopener noreferrer">'
                . '<span class="attachment-tag">' . $tag . '</span>'
                . '<span class="attachment-name">' . $label . '</span></a>';
        }
    }

    if (!$parts) {
        return '';
    }
    return '<div class="attachments" data-count="' . count($parts) . '">'
        . implode('', $parts) . '</div>';
}

/**
 * Emit the doctype, <head> and shared stylesheet.
 * Callers are expected to open <body> themselves.
 */
function theme_head(string $title, string $extra_css = ''): void
{
    $icon = 'data:image/svg+xml,' . rawurlencode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
        . '<rect width="64" height="64" rx="14" fill="#2563eb"/>'
        . '<text x="32" y="52" font-family="monospace" font-size="52"'
        . ' text-anchor="middle" fill="#ffffff">*</text>'
        . '</svg>'
    );

    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n";
    echo "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n";
    echo "<meta name=\"color-scheme\" content=\"light\">\n";
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES) . "</title>\n";
    echo '<link rel="icon" href="' . htmlspecialchars($icon, ENT_QUOTES) . "\">\n";
    echo "<style>\n" . theme_fonts_css() . "\n" . theme_css();
    if (trim($extra_css) !== '') {
        echo "\n" . $extra_css;
    }
    echo "\n</style>\n</head>\n";
}

/**
 * @font-face rules for the self-hosted fonts. URLs use the /ap/fonts/ router
 * endpoint (see serve_font()), prefixed with the instance base URL, so every
 * deployment layout resolves them identically.
 */
function theme_fonts_css(): string
{
    global $base_url;
    // Inside <style>, HTML entities are not decoded — escape for CSS instead.
    $base = str_replace(['\\', "'"], ['\\\\', "\\'"], (string) ($base_url ?? ''));
    $src  = fn(string $file): string => $base . 'ap/fonts/' . $file;

    return "@font-face {\n"
        . "    font-family: 'Anton';\n"
        . "    font-style: normal;\n"
        . "    font-weight: 400;\n"
        . "    font-display: swap;\n"
        . "    src: url('" . $src('anton-latin.woff2') . "') format('woff2');\n"
        . "}\n"
        . "@font-face {\n"
        . "    font-family: 'Space Mono';\n"
        . "    font-style: normal;\n"
        . "    font-weight: 400;\n"
        . "    font-display: swap;\n"
        . "    src: url('" . $src('space-mono-latin-400.woff2') . "') format('woff2');\n"
        . "}\n"
        . "@font-face {\n"
        . "    font-family: 'Space Mono';\n"
        . "    font-style: normal;\n"
        . "    font-weight: 700;\n"
        . "    font-display: swap;\n"
        . "    src: url('" . $src('space-mono-latin-700.woff2') . "') format('woff2');\n"
        . "}";
}

function theme_css(): string
{
    return <<<'CSS'
:root {
    color-scheme: light;
    --bg:          #eef3fb;
    --paper:       #ffffff;
    --paper-2:     #f6f9fe;
    --ink:         #111a2e;
    --ink-soft:    #5b6880;
    --ink-faint:   #8793a8;
    --accent:      #2563eb;
    --accent-strong: #1d4ed8;
    --accent-soft: #e8f0ff;
    --accent-2:    #0f766e;
    --on-accent:   #ffffff;
    --line:        #dbe4f0;
    --line-strong: #bdcadf;
    --danger:      #dc2626;
    --danger-soft: #fef2f2;
    --display:     'Anton', 'Helvetica Neue', sans-serif;
    --sans:        ui-sans-serif, system-ui, -apple-system, "Helvetica Neue", "Liberation Sans", sans-serif;
    --serif:       var(--sans);
    --mono:        'Space Mono', ui-monospace, "SFMono-Regular", "Cascadia Code", Consolas, monospace;
    --radius:      12px;
    --radius-sm:   8px;
    --shadow:      0 2px 8px rgba(17, 26, 46, .06);
}

*, *::before, *::after { box-sizing: border-box; }
[hidden] { display: none !important; }

html { -webkit-text-size-adjust: 100%; color-scheme: light; }

body {
    margin: 0;
    min-height: 100vh;
    color: var(--ink);
    background: var(--bg);
    font: 16px/1.65 var(--sans);
}

::selection { background: var(--accent); color: var(--on-accent); }

a {
    color: var(--accent);
    text-decoration: underline;
    text-decoration-thickness: 1px;
    text-underline-offset: 2px;
}
a:hover { color: var(--accent-strong); }

p { margin: 0 0 1rem; }
h1, h2, h3 { font-weight: 700; line-height: 1.15; margin: 0; }
hr { border: none; border-top: 1px solid var(--line); margin: 1.75rem 0; }
code, kbd {
    font: .86em/1.4 var(--mono);
    border: 1px solid var(--line);
    background: var(--paper-2);
    padding: .05em .3em;
    border-radius: 5px;
}

/* ── page frame ─────────────────────────────────────────────────────────── */

#app, .wrap { width: 100%; max-width: 52rem; margin: 0 auto; padding: 2rem 1.25rem 5rem; }

/* ── masthead ───────────────────────────────────────────────────────────── */

.masthead {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    padding: 1.15rem 1.35rem 1.05rem;
    margin-bottom: 1.5rem;
}
.kicker {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 1rem;
    font: 600 .7rem/1.5 var(--mono);
    text-transform: uppercase;
    letter-spacing: .12em;
    color: var(--ink-faint);
}
.nameplate {
    font: 400 clamp(2.5rem, 8vw, 4rem)/.9 var(--display);
    text-transform: uppercase;
    letter-spacing: .01em;
    margin: .55rem 0 .3rem;
}
.nameplate a { color: var(--ink); text-decoration: none; }
.nameplate a:hover { color: var(--accent); }
.masthead-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 1rem;
    flex-wrap: wrap;
}
.handle {
    font: .76rem/1.5 var(--mono);
    color: var(--ink-soft);
    overflow-wrap: anywhere;
}
.epigraph {
    font-style: italic;
    color: var(--ink-soft);
    font-size: .92rem;
    margin: .55rem 0 0;
}
.lede { font-size: 1.05rem; line-height: 1.75; }

/* ── small labels and section heads ─────────────────────────────────────── */

.eyebrow {
    display: flex;
    align-items: center;
    gap: .65rem;
    font: 600 .7rem/1.5 var(--sans);
    text-transform: uppercase;
    letter-spacing: .1em;
    color: var(--ink-faint);
    margin: 0 0 .7rem;
}
.eyebrow::after { content: ""; flex: 1; height: 1px; background: var(--line); }
.eyebrow.plain::after { display: none; }
.kind {
    font: 600 .64rem/1.6 var(--mono);
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--ink-faint);
}
.note { font-size: .86rem; color: var(--ink-soft); }

/* ── forms ──────────────────────────────────────────────────────────────── */

.sheet {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    padding: 1.1rem 1.15rem 1.15rem;
}

.field { display: flex; flex-direction: column; gap: .35rem; min-width: 0; }
.field > span, label.cap {
    font: 600 .68rem/1.5 var(--sans);
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--ink-soft);
}
input[type="text"], input[type="url"], input[type="password"], input[type="email"], select, textarea {
    font: .9rem/1.5 var(--sans);
    color: var(--ink);
    background: var(--paper);
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    padding: .5rem .6rem;
    min-width: 0;
}
textarea { resize: vertical; }
input::placeholder, textarea::placeholder { color: var(--ink-faint); }
input:focus, select:focus, textarea:focus {
    outline: none;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .16);
}
button:focus-visible, a:focus-visible, summary:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 2px;
}
.stack { display: flex; flex-direction: column; gap: .9rem; }
.row { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }

/* ── buttons ────────────────────────────────────────────────────────────── */

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
    cursor: pointer;
    font: 600 .8rem/1.2 var(--sans);
    color: var(--ink);
    background: var(--paper);
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    padding: .45rem .8rem;
    text-decoration: none;
    transition: background .12s ease, color .12s ease, border-color .12s ease;
}
.btn:hover { background: var(--accent-soft); border-color: var(--accent); color: var(--accent-strong); }
.btn[disabled] { opacity: .45; cursor: default; }
.btn[disabled]:hover { background: var(--paper); border-color: var(--line-strong); color: var(--ink); }
.btn.primary { background: var(--accent); border-color: var(--accent); color: var(--on-accent); }
.btn.primary:hover { background: var(--accent-strong); border-color: var(--accent-strong); color: #ffffff; }
.btn.ghost { border-color: transparent; background: transparent; color: var(--ink-soft); padding: .32rem .55rem; }
.btn.ghost:hover { background: var(--accent-soft); border-color: transparent; color: var(--accent-strong); text-decoration: none; }
.btn.danger { border-color: #fecaca; color: var(--danger); background: var(--danger-soft); }
.btn.danger:hover { background: var(--danger); border-color: var(--danger); color: #ffffff; }
.btn.small { font-size: .74rem; padding: .28rem .55rem; }

/* ── section nav ────────────────────────────────────────────────────────── */

.tabs {
    display: flex;
    gap: .2rem;
    margin: 1.6rem 0 1.4rem;
    padding: 4px;
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    overflow-x: auto;
}
.tab {
    cursor: pointer;
    background: transparent;
    border: none;
    border-radius: var(--radius-sm);
    padding: .5rem .85rem;
    font: 600 .76rem/1.3 var(--sans);
    color: var(--ink-soft);
    white-space: nowrap;
}
.tab:hover { color: var(--accent-strong); background: var(--accent-soft); }
.tab.active { color: var(--on-accent); background: var(--accent); }

/* ── entries (posts, tag pages, archives) ───────────────────────────────── */

.ledger { list-style: none; margin: 0; padding: 0; display: grid; gap: .75rem; }
.entry {
    display: grid;
    grid-template-columns: 5.25rem 1fr;
    gap: 1rem;
    padding: 1rem 1.1rem;
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
}
.entry-meta {
    font: .68rem/1.65 var(--mono);
    color: var(--ink-faint);
    text-align: right;
}
.entry-meta .kind { display: block; margin-top: .15rem; }
.entry-body { font-size: .98rem; line-height: 1.7; overflow-wrap: anywhere; min-width: 0; }
.entry-body p { margin: 0 0 .65rem; }
.entry-body p:last-child { margin-bottom: 0; }
.entry-actions {
    display: flex;
    align-items: center;
    gap: .35rem;
    flex-wrap: wrap;
    margin-top: .65rem;
}

/* ── attachments ────────────────────────────────────────────────────────── */

.attachments {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    align-items: start;
    gap: .65rem;
    margin-top: .8rem;
}
.attachments[data-count="1"] { grid-template-columns: minmax(0, 1fr); }
.attachment {
    margin: 0;
    min-width: 0;
    background: var(--paper-2);
    border: 1px solid var(--line);
    border-radius: 10px;
    overflow: hidden;
}
.attachment-image a { display: block; }
.attachment img, .attachment video {
    display: block;
    width: 100%;
    height: auto;
    max-height: 430px;
    object-fit: contain;
    background: #eaf0f9;
}
.attachment video { background: #0f172a; }
.attachment audio { display: block; width: 100%; padding: .7rem; }
.attachment figcaption {
    padding: .5rem .7rem .55rem;
    font-size: .78rem;
    line-height: 1.45;
    color: var(--ink-soft);
}
.attachment-file {
    display: flex;
    align-items: center;
    gap: .6rem;
    padding: .75rem .85rem;
    text-decoration: none;
    color: var(--ink);
}
.attachment-file:hover { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-strong); }
.attachment-tag {
    flex: none;
    font: 700 .62rem/1 var(--mono);
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--accent);
    background: var(--accent-soft);
    border-radius: 6px;
    padding: .35rem .4rem;
}
.attachment-file:hover .attachment-tag { background: #ffffff; }
.attachment-name { font-size: .86rem; overflow-wrap: anywhere; }

@media (max-width: 640px) {
    .entry { grid-template-columns: 1fr; gap: .35rem; padding: .9rem .95rem; }
    .entry-meta {
        display: flex;
        align-items: baseline;
        gap: .6rem;
        flex-wrap: wrap;
        text-align: left;
    }
    .entry-meta .kind { display: inline; }
}

/* ── empty states, misc ─────────────────────────────────────────────────── */

.empty { color: var(--ink-faint); font-style: italic; padding: 1.25rem 0; }
.muted { color: var(--ink-soft); }
.center { text-align: center; }

/* Content warnings: hidden until the reader asks for them. */
.cw summary {
    cursor: pointer;
    display: inline-block;
    list-style: none;
    font: 600 .68rem/1.5 var(--sans);
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--accent);
    background: var(--accent-soft);
    border-radius: 6px;
    padding: .2rem .45rem;
    margin-bottom: .25rem;
}
.cw summary::-webkit-details-marker { display: none; }
.cw summary:hover { color: var(--accent-strong); }
.cw[open] summary { margin-bottom: .5rem; }

@media (max-width: 560px) {
    .tabs { gap: .15rem; }
    .tab { font-size: .72rem; padding: .45rem .65rem; }
}

.colophon {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    margin-top: 3rem;
    padding-top: 1rem;
    border-top: 1px solid var(--line);
    font: .68rem/1.7 var(--mono);
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--ink-faint);
}
.colophon > * { flex: 1; }

/* ── login gate ─────────────────────────────────────────────────────────── */

body.gate {
    display: grid;
    place-content: center;
    padding: 2rem 1.25rem;
}
.gate-card {
    width: min(25rem, 100%);
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    padding: 1.8rem 1.6rem 1.5rem;
}
.gate .nameplate { text-align: center; font-size: clamp(3rem, 12vw, 4.4rem); margin: .25rem 0 .45rem; }
.gate .kicker { border-bottom: 1px solid var(--line); padding-bottom: .55rem; }
.gate .epigraph { text-align: center; margin-bottom: 1.2rem; }
.gate form { display: flex; flex-direction: column; gap: .8rem; }
.gate input[type="password"] { width: 100%; padding: .65rem .75rem; }
.gate .btn { width: 100%; padding: .65rem 1rem; }
.gate .err {
    font: .78rem/1.5 var(--mono);
    color: var(--danger);
    background: var(--danger-soft);
    border: 1px solid #fecaca;
    border-radius: var(--radius-sm);
    padding: .45rem .55rem;
    margin: 0;
}
CSS;
}
