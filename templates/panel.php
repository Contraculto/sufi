<?php
global $server, $username, $user_data, $panel_url, $base_url, $max_post_chars, $db_handler, $password;
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data: https:; "
    . "media-src 'self' https:; font-src 'self'; "
    . "style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; "
    . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'");

require_once __DIR__ . '/_theme.php';

if (empty($_SESSION['auth'])) :
    \SUFI\Templates\theme_head('sufi — the door');
    ?><body class="gate">
<div class="gate-card" role="main">
  <div class="kicker">
    <span>sufi</span>
    <span><?= date('j M Y') ?></span>
  </div>
  <h1 class="nameplate">sufi</h1>
  <p class="epigraph"><?= htmlspecialchars(\SUFI\Templates\theme_epigraph()) ?></p>
  <form method="post" action="">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <label class="field">
      <span>password</span>
      <input type="password" name="password" autofocus autocomplete="current-password">
    </label>
    <?php if (isset($_GET['error'])) : ?>
    <p class="err" role="alert">that is not the word. try again.</p>
    <?php endif; ?>
    <button class="btn primary" type="submit">knock</button>
  </form>
  <p class="note center" style="margin-top:1.1rem">One person runs this instance.<br>
    If that person is you, you know the word.</p>
</div>
</body>
</html>
    <?php
    return;
endif;

$post_count      = \SUFI\System\Database\count_posts($db_handler);
$follower_count  = \SUFI\System\Database\count_followers($db_handler);
$following_count = \SUFI\System\Database\count_following($db_handler);

\SUFI\Templates\theme_head('@' . $username . '@' . $server);
?><body>
<div id="app">
  <header class="masthead">
    <div class="kicker">
      <span>single-user fediverse</span>
      <span><?= date('l · j F Y') ?></span>
    </div>
    <div class="masthead-row">
      <div>
        <h1 class="nameplate"><a href="<?= htmlspecialchars($base_url) ?>">sufi</a></h1>
        <div class="handle">@<?= htmlspecialchars($username) ?>@<?= htmlspecialchars($server) ?>
          · <?= $post_count ?> <?= $post_count === 1 ? 'entry' : 'entries' ?>
          · <?= $following_count ?> following
          · <?= $follower_count ?> <?= $follower_count === 1 ? 'follower' : 'followers' ?>
        </div>
      </div>
      <a class="btn ghost small" href="?logout=1">logout</a>
    </div>
    <p class="epigraph"><?= htmlspecialchars(\SUFI\Templates\theme_epigraph()) ?></p>
  </header>

  <main>

  <?php if (($password ?? '') === 'change-this-to-a-long-random-string') : ?>
  <p class="note" role="alert" style="color: var(--danger); border: 1px dashed var(--danger); padding: .5rem .7rem;">
    This instance still uses the default password. Edit <code>sys/config.php</code> before exposing it.
  </p>
  <?php endif; ?>

  <section id="compose">
    <div class="eyebrow">new entry</div>
    <div class="sheet">
      <div id="reply-target" class="reply-target" hidden>
        <span>replying to <strong id="reply-target-label"></strong></span>
        <button type="button" class="btn ghost small" onclick="clearReplyTarget()">cancel</button>
      </div>
      <input id="reply" type="hidden">
      <textarea id="content" placeholder="What happened, what are you thinking…"
                oninput="countChars()" aria-label="entry text"></textarea>
      <div id="suggest-box" class="suggest-box" hidden></div>
      <div id="thread-blocks"></div>
      <div class="thread-controls">
        <button type="button" class="btn ghost small" onclick="addThreadBlock()">add post</button>
        <button type="button" class="btn ghost small" onclick="openDrafts()">drafts</button>
      </div>
      <div class="compose-foot">
        <span class="meter" id="meter" aria-hidden="true"></span>
        <span id="charcount"></span>
        <button class="btn primary" id="post-btn" onclick="post()">post</button>
      </div>
      <div class="attach-grid">
        <label class="field">
          <span>visibility</span>
          <select id="visibility">
            <option value="public">public — anyone</option>
            <option value="unlisted">unlisted — quiet public</option>
            <option value="private">followers only</option>
          </select>
        </label>
        <label class="field">
          <span>content warning</span>
          <input type="text" id="cw" placeholder="spoilers, politics, food…">
        </label>
      </div>
      <div class="attach-row">
        <input type="file" id="image" multiple
               accept="image/jpeg,image/png,image/gif,image/webp,audio/mpeg,audio/ogg,audio/wav,audio/mp4,video/mp4,video/webm"
               onchange="attachImages()" aria-label="attach files">
        <span class="kind">up to four files</span>
        <span class="note" style="margin-left:auto">⌘ / ctrl + enter</span>
      </div>
      <div id="attach-preview"></div>
    </div>
    <div id="status" role="status" aria-live="polite"></div>
  </section>

  <nav class="tabs" aria-label="panel sections">
    <button class="tab active" id="tab-timeline" onclick="switchTab('timeline', this)">timeline</button>
    <button class="tab" id="tab-posts" onclick="switchTab('posts', this)">entries</button>
    <button class="tab" id="tab-inbox" onclick="switchTab('inbox', this)">inbox</button>
    <button class="tab" id="tab-media" onclick="switchTab('media', this)">media</button>
    <button class="tab" id="tab-people" onclick="switchTab('people', this)">people</button>
    <button class="tab" id="tab-profile" onclick="switchTab('profile', this)">profile</button>
  </nav>

  <div id="panel-posts" style="display:none">
    <div class="empty">opening the notebook…</div>
  </div>
  <div id="panel-timeline">
    <div class="timeline-toolbar">
      <button id="timeline-fresh" class="btn primary small" hidden onclick="loadTimeline(true)">new posts</button>
      <button class="btn ghost small" onclick="loadTimeline(true)">refresh</button>
      <label class="toggle">
        <input type="checkbox" id="hide-followed-replies" checked>
        <span>hide replies to followed accounts</span>
      </label>
    </div>
    <div id="timeline-list"><div class="empty">opening the timeline…</div></div>
  </div>
  <div id="panel-inbox" style="display:none">
    <div class="inbox-toolbar">
      <select id="inbox-kind" aria-label="notification filter">
        <option value="">all notifications</option>
        <option value="mention">mentions</option>
        <option value="reply">replies</option>
        <option value="like">likes</option>
        <option value="boost">boosts</option>
        <option value="post">posts</option>
      </select>
      <button class="btn ghost small" onclick="loadInbox(true)">refresh</button>
      <button class="btn ghost small" onclick="clearReadInbox()">clear read</button>
      <button class="btn ghost small" id="inbox-mark-all" onclick="markAllRead()" hidden>mark all read</button>
    </div>
    <div id="inbox-list"><div class="empty">opening the notebook…</div></div>
  </div>
  <div id="panel-media" style="display:none"><div id="media-list" class="media-grid"><div class="empty">opening the media library…</div></div></div>
  <div id="panel-people" style="display:none"><div class="empty">opening the notebook…</div></div>
  <div id="panel-profile" style="display:none">
    <div class="eyebrow">the name on the door</div>
    <div class="sheet">
      <div class="stack" style="max-width:26rem">
        <label class="field">
          <span>display name</span>
          <input id="profile-name" value="<?= htmlspecialchars($user_data['name'] ?? $username) ?>">
        </label>
        <label class="field">
          <span>bio</span>
          <textarea id="profile-summary" rows="4"><?= htmlspecialchars($user_data['summary'] ?? '') ?></textarea>
        </label>
        <label class="field">
          <span>avatar</span>
          <span id="avatar-row">
            <?php $avatar = trim((string) ($user_data['icon'] ?? '')); ?>
            <img id="avatar-preview"<?= $avatar !== '' ? ' src="' . htmlspecialchars($avatar) . '"' : '' ?> alt="avatar preview" onerror="this.hidden=true"<?= $avatar === '' ? ' hidden' : '' ?>>
            <input id="profile-icon" type="url" value="<?= htmlspecialchars($avatar) ?>" placeholder="https://…" onchange="avatarPreview()">
          </span>
        </label>
        <label class="field">
          <span>or upload one</span>
          <input type="file" id="avatar-file" accept="image/jpeg,image/png,image/gif,image/webp" onchange="uploadAvatar()">
        </label>
        <div><button class="btn primary" onclick="saveProfile()">save profile</button></div>
      </div>
    </div>
  </div>

  </main>

  <dialog id="thread-dialog" class="thread-dialog">
    <div class="thread-head">
      <strong>thread</strong>
      <button class="btn ghost small" onclick="document.getElementById('thread-dialog').close()">close</button>
    </div>
    <div id="thread-body"><div class="empty">opening thread…</div></div>
  </dialog>

  <dialog id="drafts-dialog" class="thread-dialog">
    <div class="thread-head">
      <strong>drafts</strong>
      <button class="btn ghost small" onclick="document.getElementById('drafts-dialog').close()">close</button>
    </div>
    <div id="drafts-list"><div class="empty">No drafts yet.</div></div>
  </dialog>

  <dialog id="lightbox-dialog" class="thread-dialog">
    <div class="thread-head">
      <strong>media</strong>
      <button class="btn ghost small" onclick="document.getElementById('lightbox-dialog').close()">close</button>
    </div>
    <div id="lightbox-body"></div>
  </dialog>

  <footer class="colophon">
    <span>SUFI — single user fediverse</span>
    <span>no trackers · no build step · no dependencies</span>
  </footer>
</div>

<style>
#compose { margin-bottom: 1.4rem; }

#compose textarea {
    display: block;
    width: 100%;
    min-height: 8.5rem;
    resize: vertical;
    padding: .85rem .95rem;
    border: 1px solid var(--line-strong);
    border-radius: 10px;
    background: var(--paper);
    color: var(--ink);
    font: 1rem/1.65 var(--sans);
    outline: none;
}
#compose textarea:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(37, 99, 235, .16); }
#compose textarea::placeholder { color: var(--ink-faint); }

.compose-foot {
    display: flex;
    align-items: center;
    gap: .65rem;
    flex-wrap: wrap;
    margin-top: .75rem;
}
.compose-foot #reply { flex: 1; min-width: 11rem; }
#post-btn { margin-left: auto; }
.meter { display: inline-flex; gap: 2px; }
.meter i { display: block; width: 3px; height: 12px; border-radius: 2px; background: var(--line); }
.meter i.on { background: var(--accent); }
.meter.over i.on { background: var(--danger); }
#charcount { font: .72rem/1.5 var(--mono); color: var(--ink-faint); }

.attach-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .7rem;
    margin-top: .85rem;
}
@media (max-width: 560px) { .attach-grid { grid-template-columns: 1fr; } }

.attach-row {
    display: flex;
    align-items: center;
    gap: .6rem;
    flex-wrap: wrap;
    margin-top: .85rem;
    padding-top: .85rem;
    border-top: 1px solid var(--line);
    font-size: .82rem;
    color: var(--ink-soft);
}
.attach-row input[type=file],
#avatar-file {
    font: .74rem/1.5 var(--sans);
    color: var(--ink-soft);
    max-width: 100%;
}
.attach-row input[type=file]::file-selector-button,
#avatar-file::file-selector-button {
    font: 600 .76rem/1.2 var(--sans);
    color: var(--accent);
    background: var(--accent-soft);
    border: 1px solid transparent;
    border-radius: 7px;
    padding: .35rem .6rem;
    margin-right: .5rem;
    cursor: pointer;
}
.attach-row input[type=file]::file-selector-button:hover,
#avatar-file::file-selector-button:hover {
    background: var(--accent);
    color: #ffffff;
}

#attach-preview { display: grid; gap: .5rem; margin-top: .6rem; }
.attach-item {
    display: flex;
    align-items: center;
    gap: .6rem;
    padding: .45rem .5rem;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: var(--paper-2);
}
.attach-item img,
.attach-item video {
    width: 3.4rem;
    height: 3.4rem;
    object-fit: cover;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: #eaf0f9;
    display: block;
}
.attach-item audio { flex: none; width: 10rem; max-width: 45vw; height: 2.2rem; }
.attach-item input[type=text] { flex: 1; min-width: 0; }

#status { font: .8rem/1.5 var(--sans); color: var(--ink-soft); min-height: 1.3rem; margin-top: .5rem; }

#panel-posts .entry-body .post-text { white-space: pre-wrap; }
.entry-edit { margin-top: .75rem; }
.entry-edit textarea {
    width: 100%;
    padding: .6rem .7rem;
    border: 1px solid var(--line-strong);
    border-radius: 8px;
    background: var(--paper);
    color: var(--ink);
    font: .95rem/1.65 var(--sans);
    resize: vertical;
}
.entry-edit textarea:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px rgba(37, 99, 235, .16); }

.timeline-toolbar {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: .5rem;
    flex-wrap: wrap;
    margin-bottom: .8rem;
}
.btn.active,
.btn.ghost.active {
    background: var(--accent-soft);
    border-color: var(--accent);
    color: var(--accent-strong);
}
.thread-dialog {
    width: min(48rem, calc(100vw - 2rem));
    max-height: 86vh;
    overflow: auto;
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--paper);
    color: var(--ink);
    padding: 1rem 1.1rem 1.2rem;
    box-shadow: 0 12px 40px rgba(17, 26, 46, .2);
}
.thread-dialog::backdrop { background: rgba(17, 26, 46, .35); }
.thread-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
    padding-bottom: .75rem;
    margin-bottom: .85rem;
    border-bottom: 1px solid var(--line);
    font: 600 .7rem/1.4 var(--mono);
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--ink-soft);
}
.thread-dialog .letter { margin-bottom: .7rem; }
.letter.focus { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); }
.thread-entry { margin-left: 0; }
.toggle {
    display: inline-flex;
    align-items: center;
    gap: .45rem;
    cursor: pointer;
    user-select: none;
    font: 600 .74rem/1.5 var(--sans);
    color: var(--ink-soft);
}
.toggle input { width: 1rem; height: 1rem; margin: 0; accent-color: var(--accent); }
.toggle:hover { color: var(--ink); }
.inbox-toolbar { display: flex; justify-content: flex-end; gap: .4rem; margin-bottom: .8rem; }
.letter {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    padding: 1rem 1.1rem .85rem;
    margin-bottom: .8rem;
}
.letter.unread { border-left: 3px solid var(--accent); }
.letter-head {
    display: flex;
    align-items: center;
    gap: .6rem;
    flex-wrap: wrap;
    font: .72rem/1.5 var(--mono);
    color: var(--ink-soft);
}
.stamp {
    font: 700 .62rem/1.5 var(--mono);
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--accent);
    background: var(--accent-soft);
    border-radius: 6px;
    padding: .18rem .45rem;
}
.who { font-family: var(--sans); font-weight: 600; color: var(--ink); text-decoration: none; }
.who:hover { text-decoration: underline; color: var(--accent); }
.letter-body {
    font-size: .94rem;
    line-height: 1.65;
    margin-top: .5rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.letter-body.muted { font-style: italic; }
.letter-actions { display: flex; gap: .35rem; flex-wrap: wrap; margin-top: .65rem; }
.dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--accent); }
.thread { margin-top: .75rem; padding-left: .85rem; border-left: 2px solid var(--line); }
.letter.group { border-left: 3px solid var(--line-strong); }
.letter.group.unread { border-left-color: var(--accent); }
.group-parent { color: var(--ink-soft); font-size: .88rem; }
.group-thread { margin-top: .55rem; }
.letter.reply {
    background: transparent;
    border: none;
    border-top: 1px solid var(--line);
    border-radius: 0;
    box-shadow: none;
    padding: .65rem 0 .5rem;
    margin-bottom: 0;
}
.letter.reply .letter-actions { margin-top: .3rem; }

.follow-form { margin-bottom: .4rem; }
.directory { margin-bottom: 1.5rem; }
.person {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
    flex-wrap: wrap;
    padding: .65rem 0;
    border-bottom: 1px solid var(--line);
    font: .8rem/1.6 var(--mono);
}
.person .pname { font-family: var(--sans); font-size: .88rem; font-weight: 600; color: var(--ink-soft); margin-left: .5rem; }
.person .kind { margin-left: .5rem; }
.person .actions { display: flex; gap: .3rem; flex-wrap: wrap; }

#panel-profile textarea {
    padding: .55rem .65rem;
    border: 1px solid var(--line-strong);
    border-radius: 8px;
    background: var(--paper);
    color: var(--ink);
    font: .92rem/1.6 var(--sans);
    resize: vertical;
}
#avatar-row { display: flex; align-items: center; gap: .6rem; }
#avatar-row input[type=url] { flex: 1; }
#avatar-preview {
    width: 3.4rem;
    height: 3.4rem;
    object-fit: cover;
    border: 1px solid var(--line);
    border-radius: 8px;
    flex: none;
    background: var(--paper-2);
}
.reply-target,
.suggest-box,
.thread-block {
    border: 1px solid var(--line);
    border-radius: 8px;
    background: var(--paper-2);
}
.reply-target {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .65rem;
    flex-wrap: wrap;
    padding: .45rem .6rem;
    margin-bottom: .55rem;
    font-size: .8rem;
    color: var(--ink-soft);
}
.reply-target strong { color: var(--ink); font-weight: 600; }
.thread-block {
    display: flex;
    align-items: flex-start;
    gap: .55rem;
    padding: .55rem;
    margin-top: .55rem;
}
.thread-block textarea { flex: 1; min-height: 4.5rem; }
.thread-controls { display: flex; gap: .4rem; margin-top: .55rem; }
.suggest-box {
    position: relative;
    display: grid;
    gap: .15rem;
    margin-top: .35rem;
    padding: .3rem;
}
.suggest-item {
    display: block;
    width: 100%;
    text-align: left;
    border: none;
    border-radius: 6px;
    background: transparent;
    color: var(--ink);
    font: .85rem/1.4 var(--sans);
    padding: .4rem .5rem;
    cursor: pointer;
}
.suggest-item:hover,
.suggest-item:focus { background: var(--accent-soft); color: var(--accent-strong); outline: none; }
.card-menu { position: relative; display: inline-block; }
.card-menu summary { list-style: none; cursor: pointer; }
.card-menu summary::-webkit-details-marker { display: none; }
.card-menu-list {
    display: grid;
    gap: .2rem;
    margin-top: .3rem;
    padding: .35rem;
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: 8px;
    box-shadow: var(--shadow);
    min-width: 10rem;
}
.card-menu-list .btn { justify-content: flex-start; }
.inbox-toolbar select {
    font: .78rem/1.3 var(--sans);
    color: var(--ink);
    background: var(--paper);
    border: 1px solid var(--line-strong);
    border-radius: 8px;
    padding: .32rem .45rem;
}
.moderation-box {
    margin-top: 2rem;
    padding: 1rem 1.1rem;
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
}
.moderation-box h2 {
    margin: 0 0 .55rem;
    font: 600 .78rem/1.5 var(--sans);
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--ink-soft);
}
.moderation-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
    flex-wrap: wrap;
    padding: .45rem 0;
    border-bottom: 1px solid var(--line);
    font: .78rem/1.5 var(--mono);
}
.moderation-row:last-child { border-bottom: none; }
.moderation-add { display: flex; gap: .4rem; flex-wrap: wrap; margin-top: .65rem; }
.moderation-add select, .moderation-add input { flex: 1; min-width: 9rem; }
.media-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
    gap: .7rem;
}
.media-card {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: 10px;
    box-shadow: var(--shadow);
    padding: .55rem;
    display: grid;
    gap: .45rem;
}
.media-card img,
.media-card video {
    width: 100%;
    height: 120px;
    object-fit: cover;
    border-radius: 7px;
    background: #eaf0f9;
    display: block;
}
.media-card audio { width: 100%; height: 2.2rem; }
.media-card .media-meta { font: .68rem/1.4 var(--mono); color: var(--ink-faint); overflow-wrap: anywhere; }
.media-open { display: block; width: 100%; padding: 0; border: none; background: none; cursor: zoom-in; }
.media-card .entry-actions { margin-top: 0; }
.edit-attachments { display: grid; gap: .45rem; margin-top: .55rem; }
.attach-item .toggle { font-size: .72rem; }
#lightbox-body img, #lightbox-body video { width: 100%; max-height: 70vh; object-fit: contain; border-radius: 8px; background: #eaf0f9; display: block; }
#lightbox-body audio { width: 100%; }
</style>

<script>
const BASE = <?= json_encode(rtrim($base_url, '/')) ?>;
const CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
const MAX_CHARS = <?= (int) ($max_post_chars ?? 500) ?>;
let attachments = [];

// Remote actors control their own names and URLs: always escape before injecting.
const esc = s => String(s ?? '').replace(/[&<>"']/g,
    c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

// Only ever put http(s) URLs in href. Escaping does not stop a javascript: URI.
const safeHref = value => /^https?:\/\//i.test(String(value ?? '')) ? String(value) : '';

function attachmentKind(a) {
    const media = String(a?.mediaType || '').toLowerCase();
    const type = String(a?.type || '').toLowerCase();
    const path = String(a?.url || '').split(/[?#]/)[0];
    const ext = (path.match(/\.([a-z0-9]+)$/i) || ['', ''])[1].toLowerCase();
    if (media.startsWith('image/') || type === 'image'
        || ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'].includes(ext)) return 'image';
    if (media.startsWith('video/') || type === 'video'
        || ['mp4', 'webm', 'mov', 'm4v', 'ogv'].includes(ext)) return 'video';
    if (media.startsWith('audio/') || type === 'audio'
        || ['mp3', 'ogg', 'wav', 'm4a', 'flac', 'aac'].includes(ext)) return 'audio';
    return 'file';
}

function attachmentTag(a, url) {
    const media = String(a?.mediaType || '').toLowerCase();
    if (media) return (media.includes('/') ? media.split('/').pop() : media).slice(0, 12);
    const path = String(url || '').split(/[?#]/)[0];
    const ext = (path.match(/\.([a-z0-9]+)$/i) || ['', ''])[1];
    return (ext || String(a?.type || 'file')).slice(0, 12);
}

function renderAttachments(atts) {
    if (!Array.isArray(atts)) return '';
    const parts = [];
    for (const a of atts) {
        if (!a || typeof a !== 'object') continue;
        const rawUrl = safeHref(a.url);
        if (!rawUrl) continue;
        const url = esc(rawUrl);
        const kind = attachmentKind(a);
        const name = String(a.name || '').trim();
        const path = rawUrl.split(/[?#]/)[0];
        const file = path.slice(path.lastIndexOf('/') + 1);
        const label = name || file || 'attachment';
        const caption = name ? `<figcaption>${esc(name)}</figcaption>` : '';
        if (kind === 'image') {
            parts.push(`<figure class="attachment attachment-image"><a href="${url}" target="_blank" rel="noopener noreferrer"><img src="${url}" alt="${esc(name || file)}" loading="lazy"></a>${caption}</figure>`);
        } else if (kind === 'video') {
            parts.push(`<figure class="attachment attachment-video"><video controls preload="metadata" playsinline src="${url}"></video>${caption}</figure>`);
        } else if (kind === 'audio') {
            parts.push(`<figure class="attachment attachment-audio"><audio controls preload="metadata" src="${url}"></audio>${caption}</figure>`);
        } else {
            parts.push(`<a class="attachment attachment-file" href="${url}" target="_blank" rel="noopener noreferrer"><span class="attachment-tag">${esc(attachmentTag(a, rawUrl))}</span><span class="attachment-name">${esc(label)}</span></a>`);
        }
    }
    return parts.length ? `<div class="attachments" data-count="${parts.length}">${parts.join('')}</div>` : '';
}

function reactionButtons(item) {
    const uri = safeHref(item.object_uri);
    if (!uri || item.local_object) return '';
    const btn = (kind, on, onLabel, offLabel) =>
        `<button class="btn ghost small${on ? ' active' : ''}" data-react="${kind}" data-react-uri="${esc(uri)}" data-react-on="${on ? '1' : '0'}" aria-pressed="${on ? 'true' : 'false'}">${on ? onLabel : offLabel}</button>`;
    return btn('like', !!item.viewer_liked, 'liked', 'like')
        + btn('boost', !!item.viewer_boosted, 'boosted', 'boost')
        + btn('bookmark', !!item.viewer_bookmarked, 'saved', 'save');
}

function threadButton(item) {
    const uri = safeHref(item.object_uri);
    if (!uri || item.local_object) return '';
    return `<button class="btn ghost small" data-thread="${esc(uri)}">thread</button>`;
}

function replyTargetLabel(item) {
    const actor = item.actor_uri || '';
    const handle = item.actor_handle || actor.replace(/^https?:\/\//, '') || item.object_uri || '';
    const preview = String(item.preview || '').replace(/\s+/g, ' ').trim().slice(0, 60);
    return preview ? `${handle} · ${preview}` : handle;
}

function moderationMenu(item) {
    const actor = safeHref(item.actor_uri);
    if (!actor) return '';
    let host = '';
    try { host = new URL(actor).hostname; } catch (e) { host = ''; }
    const handle = item.actor_handle || actor;
    const buttons = [
        `<button class="btn ghost small" data-mod="mute" data-actor-uri="${esc(actor)}" data-actor-handle="${esc(handle)}">mute actor</button>`,
        `<button class="btn ghost small" data-mod="block" data-actor-uri="${esc(actor)}">block actor</button>`,
    ];
    if (host) {
        buttons.push(`<button class="btn ghost small" data-mod="domain_mute" data-domain="${esc(host)}">mute ${esc(host)}</button>`);
        buttons.push(`<button class="btn ghost small" data-mod="domain_block" data-domain="${esc(host)}">block ${esc(host)}</button>`);
    }
    return `<details class="card-menu"><summary class="btn ghost small">more</summary><div class="card-menu-list">${buttons.join('')}</div></details>`;
}

async function moderationAction(btn) {
    const action = btn.dataset.mod;
    if (!action) return;
    if ((action === 'block' || action === 'domain_block')
        && !confirm(`Apply ${action.replace('_', ' ')}?`)) return;
    const payload = { action };
    if (btn.dataset.actorUri) payload.actor_uri = btn.dataset.actorUri;
    if (btn.dataset.actorHandle) payload.actor_handle = btn.dataset.actorHandle;
    if (btn.dataset.domain) payload.domain = btn.dataset.domain;
    const r = await api('/ap/moderation', payload);
    if (!r.ok) { setStatus('could not update moderation', false); return; }
    btn.closest('details')?.removeAttribute('open');
    setStatus(action.replace('_', ' ') + ' saved');
    refreshActiveList();
}

function wireModeration(root) {
    root.querySelectorAll('[data-mod]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => moderationAction(b));
    });
}

function refreshActiveList() {
    if (document.getElementById('panel-timeline').style.display !== 'none') {
        loadTimeline(true);
    } else if (document.getElementById('panel-inbox').style.display !== 'none') {
        loadInbox(true);
    } else if (document.getElementById('panel-people').style.display !== 'none') {
        loadPeople();
    }
}

function setReplyTarget(uri, label) {
    const input = document.getElementById('reply');
    const box = document.getElementById('reply-target');
    const text = document.getElementById('reply-target-label');
    if (!input || !box || !text) return;
    input.value = uri || '';
    text.textContent = label || uri || '';
    box.hidden = !uri;
}

function clearReplyTarget() {
    setReplyTarget('', '');
}

function addThreadBlock() {
    const wrap = document.getElementById('thread-blocks');
    if (!wrap) return;
    if (wrap.querySelectorAll('.thread-block').length >= 7) {
        setStatus('thread limit reached', false);
        return;
    }
    const block = document.createElement('div');
    block.className = 'thread-block';
    block.innerHTML = `<textarea class="thread-text" placeholder="Continue the thread…" aria-label="thread post"></textarea><button type="button" class="btn ghost small" onclick="removeThreadBlock(this)">remove</button>`;
    wrap.appendChild(block);
    block.querySelector('textarea')?.addEventListener('input', queueDraftSave);
    block.querySelector('textarea')?.focus();
}

function removeThreadBlock(btn) {
    btn.closest('.thread-block')?.remove();
}

async function react(uri, kind) {
    const pairs = {
        like: ['like', 'unlike'],
        boost: ['boost', 'unboost'],
        bookmark: ['bookmark', 'unbookmark'],
    };
    if (!pairs[kind]) return;
    const escapedUri = CSS.escape(uri);
    const current = document.querySelector(`[data-react="${kind}"][data-react-uri="${escapedUri}"]`)?.dataset.reactOn === '1';
    const r = await api('/ap/react', { uri, action: current ? pairs[kind][1] : pairs[kind][0] });
    if (!r.ok) { setStatus('could not update reaction', false); return; }
    const state = await r.json();
    const labels = { like: ['liked', 'like'], boost: ['boosted', 'boost'], bookmark: ['saved', 'save'] };
    document.querySelectorAll(`[data-react-uri="${escapedUri}"]`).forEach(btn => {
        const k = btn.dataset.react;
        const on = k === 'like' ? state.viewer_liked
            : k === 'boost' ? state.viewer_boosted : state.viewer_bookmarked;
        btn.classList.toggle('active', !!on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.dataset.reactOn = on ? '1' : '0';
        btn.textContent = on ? labels[k][0] : labels[k][1];
    });
}

function wireReactions(root) {
    root.querySelectorAll('[data-react]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => react(b.dataset.reactUri, b.dataset.react));
    });
    root.querySelectorAll('[data-thread]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => openThread(b.dataset.thread));
    });
}

function renderThreadEntry(item, opts = {}) {
    const depth = Math.max(0, Math.min(6, Number(opts.depth || 0)));
    const actor = item.actor_uri || '';
    const handle = esc(item.actor_handle || actor.replace(/^https?:\/\//, ''));
    const actorHref = safeHref(actor);
    const who = actorHref
        ? `<a class="who" href="${esc(actorHref)}" target="_blank" rel="noopener noreferrer">${handle}</a>`
        : `<span class="who">${handle}</span>`;
    const icon = inboxIcons[item.kind] || '•';
    const label = inboxLabels[item.kind] || 'post';
    const uri = safeHref(item.object_uri);
    const buttons = [];
    if (uri && !item.local_object) {
        buttons.push(`<button class="btn ghost small" data-reply="${esc(uri)}" data-reply-label="${esc(replyTargetLabel(item))}">reply</button>`);
        buttons.push(reactionButtons(item));
        buttons.push(moderationMenu(item));
        buttons.push(`<a class="btn ghost small" href="${esc(uri)}" target="_blank" rel="noopener noreferrer">open</a>`);
    }
    let inner = item.preview ? `<div class="letter-body">${rich(item.preview)}</div>` : '';
    inner += renderAttachments(item.attachments);
    const body = inner
        ? (item.cw
            ? `<details class="cw"><summary>cw · ${esc(item.cw)}</summary>${inner}</details>`
            : inner)
        : '';
    return `<article class="letter timeline thread-entry${opts.focus ? ' focus' : ''}" style="margin-left:${depth * 16}px">
        <div class="letter-head">
            <span class="stamp" aria-hidden="true">${icon} ${esc(label)}</span>
            ${who}
            <time datetime="${esc(item.created_at || '')}" title="${esc(fullDate(item.created_at))}">${esc(ago(item.created_at))}</time>
        </div>
        ${body}
        ${buttons.length ? `<div class="letter-actions">${buttons.join(' ')}</div>` : ''}
    </article>`;
}

async function openThread(uri) {
    const dialog = document.getElementById('thread-dialog');
    const body = document.getElementById('thread-body');
    if (!dialog || !body) return;
    body.innerHTML = '<div class="empty">opening thread…</div>';
    if (typeof dialog.showModal === 'function') {
        dialog.showModal();
    } else {
        dialog.setAttribute('open', '');
    }
    const data = await get('/ap/thread?uri=' + encodeURIComponent(uri));
    if (!data || !data.focus) {
        body.innerHTML = '<div class="empty">Could not load this thread.</div>';
        return;
    }
    body.innerHTML = (data.ancestors || []).map(a => renderThreadEntry(a, {})).join('')
        + renderThreadEntry(data.focus, { focus: true })
        + (data.replies || []).map(r => renderThreadEntry(r, { depth: Number(r.thread_depth || 1) })).join('');
    wireReactions(body);
    wireModeration(body);
    body.querySelectorAll('[data-reply]').forEach(b => {
        b.addEventListener('click', () => replyTo(b.dataset.reply, b.dataset.replyLabel));
    });
}

// Escape first, then decorate the resulting safe text.
function rich(text) {
    let out = esc(text);
    out = out.replace(/(https?:\/\/[^\s<]+)/g,
        url => `<a href="${url}" target="_blank" rel="noopener noreferrer nofollow">${url}</a>`);
    out = out.replace(/(^|[\s(])(#[\p{L}\p{N}_]{1,64})/gu, (m, pre, tag) =>
        `${pre}<a class="hashtag" href="${BASE}/tags/${encodeURIComponent(tag.slice(1).toLowerCase())}">${tag}</a>`);
    return out;
}

function ago(value) {
    const then = parseWhen(value);
    if (Number.isNaN(then)) return String(value || '').slice(0, 10);
    const secs = Math.max(0, (Date.now() - then) / 1000);
    if (secs < 90) return 'just now';
    const mins = Math.round(secs / 60);
    if (mins < 60) return `${mins} min ago`;
    const hours = Math.round(mins / 60);
    if (hours < 24) return `${hours} ${hours === 1 ? 'hour' : 'hours'} ago`;
    const days = Math.round(hours / 24);
    if (days < 30) return `${days} ${days === 1 ? 'day' : 'days'} ago`;
    return new Date(then).toLocaleDateString(undefined,
        { day: 'numeric', month: 'short', year: 'numeric' });
}

// SQLite datetimes are UTC but carry no suffix; ActivityStreams ones do.
function parseWhen(value) {
    let text = String(value || '').trim();
    if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/.test(text) && !/(Z|[+-]\d{2}:?\d{2})$/.test(text)) {
        text = text.replace(' ', 'T') + 'Z';
    }
    return Date.parse(text);
}

function fullDate(value) {
    const then = parseWhen(value);
    return Number.isNaN(then) ? '' : new Date(then).toLocaleString();
}

function setStatus(msg, ok = true) {
    const el = document.getElementById('status');
    el.textContent = msg;
    el.style.color = ok ? '' : 'var(--danger)';
    if (msg) setTimeout(() => el.textContent = '', 3000);
}

async function get(path) {
    const r = await fetch(`${BASE}${path}`, { credentials: 'same-origin' });
    if (r.status === 401) { location.href = <?= json_encode($panel_url) ?>; return null; }
    return r.json();
}

async function api(path, data) {
    const r = await fetch(`${BASE}${path}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-CSRF-Token': CSRF_TOKEN
        },
        body: new URLSearchParams(data)
    });
    if (r.status === 401) { location.href = <?= json_encode($panel_url) ?>; }
    return r;
}

const METER_BLOCKS = 25;

// Server limits are counted in code points (mb_strlen); `.length` counts UTF-16
// units, so an emoji would look like two characters here.
const charCount = text => Array.from(String(text ?? '')).length;

function countChars() {
    const n = charCount(document.getElementById('content').value);
    const meter = document.getElementById('meter');
    const filled = Math.min(METER_BLOCKS, Math.ceil(n / MAX_CHARS * METER_BLOCKS));
    meter.innerHTML = Array.from({ length: METER_BLOCKS },
        (_, i) => `<i class="${i < filled ? 'on' : ''}"></i>`).join('');
    meter.classList.toggle('over', n > MAX_CHARS);
    const el = document.getElementById('charcount');
    el.textContent = n > 0 ? `${n}/${MAX_CHARS}` : '';
    el.style.color = n > MAX_CHARS ? 'var(--danger)' : '';
}

async function attachImages() {
    const input = document.getElementById('image');

    for (const file of input.files) {
        if (attachments.length >= 4) { setStatus('four files is the limit', false); break; }

        const form = new FormData();
        form.append('file', file);
        setStatus('uploading…');

        const r = await fetch(`${BASE}/ap/upload`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': CSRF_TOKEN },
            body: form
        });
        if (!r.ok) { setStatus('upload failed: ' + await r.text(), false); continue; }

        const media = await r.json();
        attachments.push({
            url: media.url,
            thumb: media.thumb || media.url,
            description: '',
            mediaType: media.mediaType || ''
        });
    }

    input.value = '';
    renderComposeAttachments();
    queueDraftSave();
    setStatus('');
}

function renderComposeAttachments() {
    const box = document.getElementById('attach-preview');
    box.innerHTML = attachments.map((a, i) => {
        const kind = attachmentKind(a);
        const thumb = kind === 'video'
            ? `<video src="${esc(a.url)}" muted preload="metadata"></video>`
            : kind === 'audio'
                ? `<audio controls preload="metadata" src="${esc(a.url)}"></audio>`
                : kind === 'image'
                    ? `<img src="${esc(a.thumb || a.url)}" alt="">`
                    : `<span class="attachment-tag">${esc(attachmentTag(a, a.url))}</span>`;
        return `
        <div class="attach-item">
            ${thumb}
            <input type="text" placeholder="alt text" value="${esc(a.description)}"
                   aria-label="alt text" oninput="attachments[${i}].description=this.value; queueDraftSave()">
            <button class="btn ghost small" onclick="removeAttachment(${i})">remove</button>
        </div>`;
    }).join('');
}

function removeAttachment(index) {
    attachments.splice(index, 1);
    renderComposeAttachments();
    queueDraftSave();
}

function clearAttachments() {
    attachments = [];
    document.getElementById('image').value = '';
    document.getElementById('attach-preview').innerHTML = '';
}

let suggestState = null;
let suggestTimer = null;

function hideSuggest() {
    const box = document.getElementById('suggest-box');
    if (!box) return;
    box.hidden = true;
    box.innerHTML = '';
    suggestState = null;
}

function detectSuggestToken() {
    const ta = document.getElementById('content');
    if (!ta || typeof ta.selectionStart !== 'number') return null;
    const pos = ta.selectionStart;
    const before = ta.value.slice(0, pos);
    const m = before.match(/(?:^|\s)([@#][^\s@#]*)$/);
    if (!m) return null;
    const token = m[1];
    return { token, start: pos - token.length, end: pos };
}

function showSuggest(items, state) {
    const box = document.getElementById('suggest-box');
    if (!box) return;
    if (!items.length) { hideSuggest(); return; }
    suggestState = state;
    box.innerHTML = items.map((item, i) =>
        `<button type="button" class="suggest-item" data-index="${i}">${esc(item.label)}</button>`
    ).join('');
    box.hidden = false;
    box.querySelectorAll('.suggest-item').forEach(btn => {
        btn.addEventListener('mousedown', e => e.preventDefault());
        btn.addEventListener('click', () => insertSuggestion(items[Number(btn.dataset.index)], state));
    });
}

function insertSuggestion(item, state) {
    const ta = document.getElementById('content');
    if (!ta || !item || !state) return;
    const text = ta.value;
    ta.value = text.slice(0, state.start) + item.value + ' ' + text.slice(state.end);
    const pos = state.start + item.value.length + 1;
    if (typeof ta.setSelectionRange === 'function') ta.setSelectionRange(pos, pos);
    ta.focus();
    hideSuggest();
    countChars();
}

function onComposeInput() {
    if (suggestTimer) clearTimeout(suggestTimer);
    const state = detectSuggestToken();
    if (!state || state.token.length < 2) { hideSuggest(); return; }
    suggestTimer = setTimeout(async () => {
        const data = await get('/ap/suggest?q=' + encodeURIComponent(state.token));
        if (!data) return;
        const items = state.token.startsWith('@')
            ? (data.accounts || []).map(a => ({ value: a.handle, label: a.handle }))
            : (data.tags || []).map(t => ({ value: t, label: t }));
        showSuggest(items, state);
    }, 180);
}

let draftId = 0;
let draftTimer = null;
let draftDirty = false;

function draftPayload() {
    return {
        content: document.getElementById('content').value,
        visibility: document.getElementById('visibility').value,
        cw: document.getElementById('cw').value,
        reply_to: document.getElementById('reply').value,
        blocks: [...document.querySelectorAll('#thread-blocks .thread-text')].map(t => t.value),
        attachments: attachments.map(a => ({
            url: a.url, thumb: a.thumb, description: a.description, mediaType: a.mediaType
        })),
    };
}

function queueDraftSave() {
    draftDirty = true;
    if (draftTimer) clearTimeout(draftTimer);
    draftTimer = setTimeout(saveDraft, 1200);
}

async function saveDraft() {
    if (!draftDirty) return;
    const payload = draftPayload();
    if (!payload.content.trim() && !payload.blocks.some(b => b.trim()) && !payload.attachments.length) return;
    draftDirty = false;
    const r = await api('/ap/drafts', {
        action: 'save',
        id: draftId,
        data: JSON.stringify(payload)
    });
    if (!r.ok) return;
    const saved = await r.json();
    if (saved.id) draftId = Number(saved.id);
}

function loadDraftIntoComposer(draft) {
    const data = draft.data || {};
    draftId = Number(draft.id || 0);
    document.getElementById('content').value = data.content || '';
    document.getElementById('visibility').value = data.visibility || 'public';
    document.getElementById('cw').value = data.cw || '';
    setReplyTarget(data.reply_to || '', data.reply_to || '');
    document.querySelectorAll('#thread-blocks .thread-block').forEach(n => n.remove());
    (data.blocks || []).forEach(text => {
        addThreadBlock();
        const blocks = document.querySelectorAll('#thread-blocks .thread-text');
        if (blocks.length) blocks[blocks.length - 1].value = text;
    });
    attachments = Array.isArray(data.attachments) ? data.attachments : [];
    renderComposeAttachments();
    countChars();
    setStatus('draft loaded');
    document.getElementById('content').focus();
}

async function openDrafts() {
    const dialog = document.getElementById('drafts-dialog');
    const list = document.getElementById('drafts-list');
    if (!dialog || !list) return;
    list.innerHTML = '<div class="empty">loading drafts…</div>';
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
    const data = await get('/ap/drafts');
    if (!data) return;
    const items = data.drafts || [];
    if (!items.length) {
        list.innerHTML = '<div class="empty">No drafts yet.</div>';
        return;
    }
    list.innerHTML = items.map(d => `
        <article class="moderation-row">
            <div>
                <strong>${esc((d.data && d.data.content) ? (d.data.content.slice(0, 60) || 'thread') : 'draft')}</strong>
                <div class="kind">${esc(d.updated_at || '')}${d.blocks ? ` · ${d.blocks} thread posts` : ''}</div>
            </div>
            <div class="actions">
                <button class="btn ghost small" data-load-draft="${Number(d.id)}">load</button>
                <button class="btn ghost small" data-delete-draft="${Number(d.id)}">delete</button>
            </div>
        </article>`).join('');
    list.querySelectorAll('[data-load-draft]').forEach(btn => btn.addEventListener('click', () => {
        const d = items.find(x => Number(x.id) === Number(btn.dataset.loadDraft));
        if (d) { loadDraftIntoComposer(d); dialog.close(); }
    }));
    list.querySelectorAll('[data-delete-draft]').forEach(btn => btn.addEventListener('click', async () => {
        const id = Number(btn.dataset.deleteDraft);
        const r = await api('/ap/drafts', { action: 'delete', id });
        if (r.ok) {
            if (id === draftId) draftId = 0;
            openDrafts();
        }
    }));
}

async function post() {
    const contentEl = document.getElementById('content');
    const firstText = contentEl.value.trim();
    const blockTexts = [...document.querySelectorAll('#thread-blocks .thread-text')]
        .map(t => t.value.trim())
        .filter(Boolean);
    const texts = [firstText, ...blockTexts];
    if (!firstText && !attachments.length && !blockTexts.length) return;
    if (!firstText && !attachments.length) { setStatus('write the first post', false); return; }

    const parts = texts.filter(t => t !== '');
    if (parts.some(t => charCount(t) > MAX_CHARS)) {
        setStatus('too long, trim it down', false);
        return;
    }
    const btn = document.getElementById('post-btn');
    btn.disabled = true;
    setStatus(texts.length > 1 ? `posting thread (${texts.length})…` : 'posting…');
    const visibility = document.getElementById('visibility').value;
    const spoiler    = document.getElementById('cw').value.trim();
    let parent = document.getElementById('reply').value.trim();
    let posted = 0;

    for (let i = 0; i < texts.length; i++) {
        if (i > 0 && texts[i] === '') continue;
        const data = { content: texts[i], visibility };
        if (parent) data.in_reply_to = parent;
        if (spoiler) data.spoiler_text = spoiler;
        if (i === 0 && attachments.length) {
            data.attachments = JSON.stringify(attachments.map(a => ({
                url: a.url, description: a.description
            })));
        }
        const r = await api('/ap/post', data);
        if (!r.ok) {
            btn.disabled = false;
            setStatus(texts.length > 1 ? `could not post part ${i + 1}` : 'could not post that', false);
            return;
        }
        const activity = await r.json();
        posted++;
        parent = (activity && activity.object && activity.object.id) ? activity.object.id : parent;
    }

    btn.disabled = false;
    if (draftId) { api('/ap/drafts', { action: 'delete', id: draftId }); draftId = 0; }
    draftDirty = false;
    contentEl.value = '';
    document.getElementById('cw').value = '';
    document.getElementById('visibility').value = 'public';
    document.querySelectorAll('#thread-blocks .thread-block').forEach(n => n.remove());
    clearAttachments();
    clearReplyTarget();
    countChars();
    hideSuggest();
    setStatus(posted > 1 ? 'thread posted' : 'posted');
    loadPosts();
}

async function loadPosts() {
    const panel = document.getElementById('panel-posts');
    const posts = await get('/ap/post');
    if (!posts || !posts.length) {
        panel.innerHTML = '<div class="empty">The notebook is empty. Write the first entry.</div>';
        return;
    }
    panel.innerHTML = posts.map(p => {
        const guid  = p.guid;
        const vis   = p.visibility && p.visibility !== 'public'
            ? `<span class="kind">${esc(p.visibility)}</span>` : '';
        const cw    = p.summary ? `<span class="kind">cw · ${esc(p.summary)}</span>` : '';
        const reply = p.in_reply ? '<span class="kind">↳ reply</span>' : '';
        const content = `<div class="post-text">${rich(p.content)}</div>` + renderAttachments(p.attachments);
        const body  = p.summary
            ? `<details class="cw"><summary>reveal entry</summary>${content}</details>`
            : content;
        const editAtts = (p.attachments || []).map(a => {
            const kind = attachmentKind(a);
            const thumb = kind === 'video'
                ? `<video src="${esc(a.url)}" muted preload="metadata"></video>`
                : kind === 'image'
                    ? `<img src="${esc(a.thumb || a.url)}" alt="">`
                    : `<span class="attachment-tag">${esc(attachmentTag(a, a.url))}</span>`;
            return `<div class="attach-item" data-edit-attachment="${esc(a.url)}">
                ${thumb}
                <input type="text" class="edit-alt" aria-label="alt text" value="${esc(a.name || '')}">
                <label class="toggle"><input type="checkbox" class="edit-remove"> remove</label>
            </div>`;
        }).join('');
        const editAttsHtml = editAtts ? `<div class="edit-attachments">${editAtts}</div>` : '';
        return `<article class="entry" id="post-${guid}">
            <div class="entry-meta">
                <time datetime="${esc(p.published || '')}" title="${esc(fullDate(p.published))}">${esc(ago(p.published))}</time>
                ${vis}${cw}${reply}
            </div>
            <div class="entry-body">
                ${body}
                <div class="entry-actions">
                    <button class="btn ghost small" onclick="startEdit('${guid}')">edit</button>
                    <button class="btn danger small" onclick="deletePost('${guid}')">delete</button>
                </div>
                <div class="entry-edit" id="edit-${guid}" style="display:none">
                    <textarea rows="3" aria-label="edit entry text">${esc(p.content)}</textarea>
                    ${editAttsHtml}
                    <div class="entry-actions">
                        <button class="btn primary small" onclick="saveEdit('${guid}')">save</button>
                        <button class="btn ghost small" onclick="cancelEdit('${guid}')">cancel</button>
                    </div>
                </div>
            </div>
        </article>`;
    }).join('');
}

function startEdit(guid) {
    document.getElementById(`edit-${guid}`).style.display = '';
}
function cancelEdit(guid) {
    document.getElementById(`edit-${guid}`).style.display = 'none';
}
async function saveEdit(guid) {
    const content = document.querySelector(`#edit-${guid} textarea`).value.trim();
    if (!content) return;
    const rows = [...document.querySelectorAll(`#edit-${guid} [data-edit-attachment]`)];
    const atts = rows
        .filter(row => !row.querySelector('.edit-remove').checked)
        .map(row => ({
            url: row.dataset.editAttachment,
            description: row.querySelector('.edit-alt').value.trim(),
        }));
    const payload = { action: 'update', content };
    if (rows.length) payload.attachments = JSON.stringify(atts);
    const r = await api(`/ap/post/${guid}`, payload);
    if (r.ok) { setStatus('updated'); loadPosts(); }
    else { setStatus('could not save that', false); }
}
async function deletePost(guid) {
    if (!confirm('Delete this entry? It disappears from other servers too.')) return;
    const r = await api(`/ap/post/${guid}`, { action: 'delete' });
    if (r.ok) { document.getElementById(`post-${guid}`)?.remove(); setStatus('deleted'); }
    else { setStatus('could not delete that', false); }
}

const inboxById = new Map();
let inboxCursor = null;
let inboxUnread = 0;
let timelineCursor = null;
let timelineSeenId = 0;
let inboxSeenId = 0;

const inboxLabels = { like: 'like', boost: 'boost', reply: 'reply', mention: 'mention', post: 'post', other: 'activity' };
const inboxIcons  = { like: '♥', boost: '↻', reply: '✎', mention: '@', post: '•', other: '•' };

function updateInboxBadge() {
    document.getElementById('tab-inbox').textContent = inboxUnread ? `inbox (${inboxUnread})` : 'inbox';
}

function renderInboxItem(item) {
    const icon   = inboxIcons[item.kind] || '•';
    const label  = inboxLabels[item.kind] || 'activity';
    const actor  = item.actor_uri || '';
    const handle = esc(item.actor_handle || actor.replace(/^https?:\/\//, ''));
    const actorHref = safeHref(actor);
    const who = actorHref
        ? `<a class="who" href="${esc(actorHref)}" target="_blank" rel="noopener noreferrer">${handle}</a>`
        : `<span class="who">${handle}</span>`;
    const unread = item.is_read ? '' : `<span class="dot" data-dot="${item.id}" title="unread"></span>`;

    // A post in the inbox can carry its own thread of replies.
    const canNest = item.has_children && item.children;
    const boxId   = `replies-0-${item.id}`;

    const buttons = [];
    if (
        item.object_uri && !item.local_object
        && ['mention', 'reply', 'post'].includes(item.kind)
    ) {
        buttons.push(`<button class="btn ghost small" data-reply="${esc(item.object_uri)}" data-reply-label="${esc(replyTargetLabel(item))}">reply</button>`);
        buttons.push(reactionButtons(item));
        buttons.push(threadButton(item));
    }
    const modMenu = moderationMenu(item);
    if (modMenu) buttons.push(modMenu);
    if (!item.is_read) buttons.push(`<button class="btn ghost small" data-read="${item.id}">mark read</button>`);
    buttons.push(`<button class="btn ghost small" data-delete="${item.id}">delete</button>`);
    if (item.object_uri) {
        const openHref = safeHref(item.object_uri);
        if (openHref) buttons.push(`<a class="btn ghost small" href="${esc(openHref)}" target="_blank" rel="noopener noreferrer">open</a>`);
    }
    if (canNest) {
        buttons.push(`<button class="btn ghost small" data-group-toggle="${boxId}">replies (${item.children.count})</button>`);
    }

    // Likes and boosts carry no text of their own; say what happened.
    const quiet = { like: 'liked one of your entries.', boost: 'boosted one of your entries.' };
    let body = item.preview
        ? `<div class="letter-body">${rich(item.preview)}</div>`
        : (quiet[item.kind] ? `<div class="letter-body muted">${esc(quiet[item.kind])}</div>` : '');
    body += renderAttachments(item.attachments);
    if (item.cw && body) {
        body = `<details class="cw"><summary>cw · ${esc(item.cw)}</summary>${body}</details>`;
    }

    const nested = canNest
        ? `<div class="thread group-thread" id="${boxId}" style="display:none">`
            + item.children.replies.map(r => renderInboxReply(r, 0)).join('')
        + `</div>`
        : '';
    const threadUnread = canNest && !item.children.is_read
        ? `<span class="dot" title="unread replies"></span>`
        : '';

    return `<article class="letter${item.is_read ? '' : ' unread'}" id="inbox-${item.id}">
        <div class="letter-head">
            <span class="stamp" aria-hidden="true">${icon} ${esc(label)}</span>
            ${who}
            <time datetime="${esc(item.created_at || '')}" title="${esc(fullDate(item.created_at))}">${esc(ago(item.created_at))}</time>
            ${unread}${threadUnread}
        </div>
        ${body}
        <div class="letter-actions">${buttons.join(' ')}</div>
        ${nested}
    </article>`;
}

function renderInboxEntry(entry) {
    return entry.type === 'group'
        ? renderInboxGroup(entry)
        : renderInboxItem(entry.item);
}

// One line of context for a timeline entry: what it answers or boosts.
function timelineContext(item) {
    const host = uri => esc(String(uri || '').replace(/^https?:\/\//, '').split('/')[0]);
    const parent = item.parent;

    if (item.kind === 'reply' && item.reply_to) {
        const excerpt = parent && parent.local ? parent.content : (parent && parent.preview);
        const replyHref = safeHref(item.reply_to);
        const target = excerpt
            ? `<span class="group-parent">${groupParentExcerpt(excerpt)}</span>`
            : (replyHref
                ? `<a href="${esc(replyHref)}" target="_blank" rel="noopener noreferrer">${host(replyHref)}</a>`
                : host(item.reply_to));
        return `<div class="letter-body muted">↳ replying to ${target}</div>`;
    }
    if (item.kind === 'boost' && item.object_uri) {
        const boostHref = safeHref(item.boosted_actor_uri) || safeHref(item.object_uri);
        const author = item.boosted_author
            ? esc(item.boosted_author)
            : host(item.object_uri);
        const target = boostHref
            ? `<a href="${esc(boostHref)}" target="_blank" rel="noopener noreferrer">${author}</a>`
            : author;
        return `<div class="letter-body muted">↻ boosted a post from ${target}</div>`;
    }
    return '';
}

// Timeline cards are flat: every post and reply keeps its own text.
function renderTimelineItem(item) {
    const actor   = item.actor_uri || '';
    const handle  = esc(item.actor_handle || actor.replace(/^https?:\/\//, ''));
    const actorHref = safeHref(actor);
    const who = actorHref
        ? `<a class="who" href="${esc(actorHref)}" target="_blank" rel="noopener noreferrer">${handle}</a>`
        : `<span class="who">${handle}</span>`;
    const icon    = inboxIcons[item.kind] || '•';
    const label   = inboxLabels[item.kind] || 'post';

    const buttons = [];
    if (item.object_uri && !item.local_object) {
        buttons.push(`<button class="btn ghost small" data-reply="${esc(item.object_uri)}" data-reply-label="${esc(replyTargetLabel(item))}">reply</button>`);
        buttons.push(reactionButtons(item));
        buttons.push(threadButton(item));
    }
    const itemMod = moderationMenu(item);
    if (itemMod) buttons.push(itemMod);
    buttons.push(`<button class="btn ghost small" data-delete="${item.id}">hide</button>`);
    if (item.object_uri) {
        const openHref = safeHref(item.object_uri);
        if (openHref) buttons.push(`<a class="btn ghost small" href="${esc(openHref)}" target="_blank" rel="noopener noreferrer">open</a>`);
    }

    let inner = item.preview ? `<div class="letter-body">${rich(item.preview)}</div>` : '';
    inner += renderAttachments(item.attachments);
    const preview = inner
        ? (item.cw
            ? `<details class="cw"><summary>cw · ${esc(item.cw)}</summary>${inner}</details>`
            : inner)
        : '';

    return `<article class="letter timeline" id="inbox-${item.id}">
        <div class="letter-head">
            <span class="stamp" aria-hidden="true">${icon} ${esc(label)}</span>
            ${who}
            <time datetime="${esc(item.created_at || '')}" title="${esc(fullDate(item.created_at))}">${esc(ago(item.created_at))}</time>
        </div>
        ${timelineContext(item)}
        ${preview}
        <div class="letter-actions">${buttons.join(' ')}</div>
    </article>`;
}

// A folded set of replies to one parent. All nesting ships inside the
// payload: expanding is pure show/hide, no fetching.
function renderInboxGroup(group, depth = 0) {
    const newest = group.replies[group.replies.length - 1];
    // Skip replies already rendered on a previous page of this view.
    if (document.getElementById('inbox-g' + newest.id)) return '';
    const unread = group.is_read ? '' : `<span class="dot" title="unread"></span>`;
    const boxId  = `replies-${depth}-${newest.id}`;
    const host   = esc(String(group.parent_uri).replace(/^https?:\/\//, '').split('/')[0]);
    const parentHref = safeHref(group.parent_uri);

    const parent = group.parent && group.parent.local
        ? `<div class="letter-body group-parent">${groupParentExcerpt(group.parent.content)}</div>`
        : `<div class="letter-body muted">replying to ${parentHref
            ? `<a href="${esc(parentHref)}" target="_blank" rel="noopener noreferrer">${host}</a>`
            : host}</div>`;

    return `<article class="letter group${group.is_read ? '' : ' unread'}" id="inbox-g${newest.id}">
        <div class="letter-head">
            <span class="stamp" aria-hidden="true">✎ ${group.count} ${group.count === 1 ? 'reply' : 'replies'}</span>
            <time datetime="${esc(newest.created_at || '')}" title="${esc(fullDate(newest.created_at))}">${esc(ago(newest.created_at))}</time>
            ${unread}
        </div>
        ${parent}
        <div class="letter-actions"><button class="btn ghost small" data-group-toggle="${boxId}">replies</button></div>
        <div class="thread group-thread" id="${boxId}" style="display:none">`
            + group.replies.map(r => renderInboxReply(r, depth)).join('')
        + `</div>
    </article>`;
}

function renderInboxReply(reply, depth) {
    // Skip replies already rendered on a previous page of this view.
    if (document.getElementById('inbox-' + reply.id)) return '';
    const handle = esc(reply.actor_handle || (reply.actor_uri || '').replace(/^https?:\/\//, ''));
    const actorHref = safeHref(reply.actor_uri);
    const who = actorHref
        ? `<a class="who" href="${esc(actorHref)}" target="_blank" rel="noopener noreferrer">${handle}</a>`
        : `<span class="who">${handle}</span>`;
    const unread = reply.is_read ? '' : `<span class="dot" data-dot="${reply.id}" title="unread"></span>`;
    const canNest = reply.has_children && depth < 3;
    const boxId    = `replies-${depth + 1}-${reply.id}`;

    const buttons = [
        `<button class="btn ghost small" data-reply="${esc(reply.object_uri || '')}" data-reply-label="${esc(replyTargetLabel(reply))}">reply</button>`,
    ];
    if (reply.object_uri && !reply.local_object) {
        buttons.push(reactionButtons(reply));
        buttons.push(threadButton(reply));
    }
    const replyMod = moderationMenu(reply);
    if (replyMod) buttons.push(replyMod);
    buttons.push(`<button class="btn ghost small" data-delete="${reply.id}">delete</button>`);
    if (reply.object_uri) {
        const openHref = safeHref(reply.object_uri);
        if (openHref) buttons.push(`<a class="btn ghost small" href="${esc(openHref)}" target="_blank" rel="noopener noreferrer">open</a>`);
    }
    if (canNest) {
        buttons.push(`<button class="btn ghost small" data-group-toggle="${boxId}">replies</button>`);
    }

    const nested = canNest
        ? `<div class="thread group-thread" id="${boxId}" style="display:none">`
            + reply.children.replies.map(r => renderInboxReply(r, depth + 1)).join('')
        + `</div>`
        : '';

    let inner = reply.preview ? `<div class="letter-body">${rich(reply.preview)}</div>` : '';
    inner += renderAttachments(reply.attachments);
    const body = inner
        ? (reply.cw
            ? `<details class="cw"><summary>cw · ${esc(reply.cw)}</summary>${inner}</details>`
            : inner)
        : '';

    return `<div class="letter reply${reply.is_read ? '' : ' unread'}" id="inbox-${reply.id}">
        <div class="letter-head">
            ${who}
            <time datetime="${esc(reply.created_at || '')}" title="${esc(fullDate(reply.created_at))}">${esc(ago(reply.created_at))}</time>
            ${unread}
        </div>
        ${body}
        <div class="letter-actions">${buttons.join(' ')}</div>
        ${nested}
    </div>`;
}

function indexReplyTree(reply) {
    inboxById.set(reply.id, reply);
    if (reply.children) {
        for (const child of reply.children.replies) indexReplyTree(child);
    }
}

function dropEmptyGroups() {
    document.querySelectorAll('.letter.group').forEach(g => {
        if (!g.querySelector('.letter.reply')) g.remove();
    });
    // A thread attached to an item card leaves only its toggle behind.
    document.querySelectorAll('.letter:not(.group) > .group-thread').forEach(t => {
        if (t.querySelector('.letter.reply')) return;
        document.querySelector(`[data-group-toggle="${t.id}"]`)?.remove();
        t.remove();
    });
}

async function loadInbox(reset = true) {
    const panel = document.getElementById('inbox-list');
    const kindSel = document.getElementById('inbox-kind');
    const kind = kindSel ? kindSel.value : '';

    if (reset) {
        inboxById.clear();
        inboxCursor = null;
        panel.innerHTML = '<div class="empty">opening the notebook…</div>';
    }

    let url = '/ap/inbox?limit=20';
    if (reset) url += '&mark_read=1';
    if (kind) url += '&kind=' + encodeURIComponent(kind);
    if (inboxCursor) url += '&before_id=' + inboxCursor;

    const page = await get(url);
    if (!page) return;

    inboxUnread = page.unread;
    inboxSeenId = Math.max(inboxSeenId, Number(page.latest_id || 0));
    updateInboxBadge();
    const markAll = document.getElementById('inbox-mark-all');
    if (markAll) markAll.hidden = inboxUnread === 0;

    for (const entry of page.entries) {
        if (entry.type === 'item') {
            inboxById.set(entry.item.id, entry.item);
            if (entry.item.children) {
                for (const reply of entry.item.children.replies) indexReplyTree(reply);
            }
            continue;
        }
        for (const reply of entry.replies) indexReplyTree(reply);
    }

    const html = page.entries.map(renderInboxEntry).join('');

    if (reset) {
        const empty = kind
            ? `No ${esc(kind)} notifications right now.`
            : 'Nothing addressed to you yet. Mentions and replies to your posts land here.';
        panel.innerHTML = (page.entries.length ? '' : `<div class="empty">${empty}</div>`) + html;
    } else {
        document.getElementById('inbox-more')?.remove();
        panel.insertAdjacentHTML('beforeend', html);
        dropEmptyGroups();
    }

    inboxCursor = page.next_before_id;
    if (inboxCursor) {
        panel.insertAdjacentHTML('beforeend',
            '<button id="inbox-more" class="btn ghost small" style="margin-top:.75rem">load more</button>');
    }

    panel.querySelectorAll('[data-reply]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => replyTo(b.dataset.reply, b.dataset.replyLabel));
    });
    panel.querySelectorAll('[data-group-toggle]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => {
            const box = document.getElementById(b.dataset.groupToggle);
            if (box) box.style.display = box.style.display === 'none' ? '' : 'none';
        });
    });
    panel.querySelectorAll('[data-read]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => markRead(Number(b.dataset.read)));
    });
    panel.querySelectorAll('[data-delete]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => deleteInboxItem(Number(b.dataset.delete)));
    });
    wireReactions(panel);
    wireModeration(panel);

    document.getElementById('inbox-more')?.addEventListener('click', () => loadInbox(false));
}

async function loadTimeline(reset = true) {
    const panel = document.getElementById('timeline-list');
    const hideFollowed = document.getElementById('hide-followed-replies')?.checked;

    if (reset) {
        timelineCursor = null;
        panel.innerHTML = '<div class="empty">opening the timeline…</div>';
    }

    let url = '/ap/timeline?limit=40';
    if (hideFollowed) url += '&hide_replies_to_followed=1';
    if (timelineCursor) url += '&before_id=' + timelineCursor;

    const page = await get(url);
    if (!page) return;

    timelineSeenId = Math.max(timelineSeenId, Number(page.latest_id || 0));
    const fresh = document.getElementById('timeline-fresh');
    if (fresh) fresh.hidden = true;
    const html = page.entries.map(renderTimelineItem).join('');

    if (reset) {
        const empty = hideFollowed
            ? 'No posts right now. Replies to followed accounts are hidden.'
            : 'Nothing here yet. Follow people in the people tab and what they post will collect here.';
        panel.innerHTML = (page.entries.length ? '' : `<div class="empty">${empty}</div>`) + html;
    } else {
        document.getElementById('timeline-more')?.remove();
        panel.insertAdjacentHTML('beforeend', html);
    }

    timelineCursor = page.next_before_id;
    if (timelineCursor) {
        panel.insertAdjacentHTML('beforeend',
            '<button id="timeline-more" class="btn ghost small" style="margin-top:.75rem">load more</button>');
    }

    panel.querySelectorAll('[data-reply]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => replyTo(b.dataset.reply, b.dataset.replyLabel));
    });
    panel.querySelectorAll('[data-delete]').forEach(b => {
        if (b.dataset.wired) return;
        b.dataset.wired = '1';
        b.addEventListener('click', () => deleteInboxItem(Number(b.dataset.delete)));
    });
    wireReactions(panel);
    wireModeration(panel);

    document.getElementById('timeline-more')?.addEventListener('click', () => loadTimeline(false));
}

async function markRead(id) {
    const r = await api('/ap/inbox/read', { id });
    if (!r.ok) return;
    const body = await r.json();
    inboxUnread = body.unread;
    updateInboxBadge();
    inboxById.get(id).is_read = 1;
    document.querySelector(`[data-dot="${id}"]`)?.remove();
    document.querySelector(`[data-read="${id}"]`)?.remove();
    document.getElementById(`inbox-${id}`)?.classList.remove('unread');
}

async function deleteInboxItem(id) {
    const r = await api('/ap/inbox/delete', { id });
    if (!r.ok) return;
    const body = await r.json();
    inboxUnread = body.unread;
    updateInboxBadge();
    inboxById.delete(id);
    const node  = document.getElementById(`inbox-${id}`);
    const group = node?.closest('.letter.group');
    node?.remove();
    if (group && !group.querySelector('.unread')) {
        group.classList.remove('unread');
        group.querySelector('.dot')?.remove();
    }
    dropEmptyGroups();
    setStatus('deleted');
}

async function clearReadInbox() {
    if (!confirm('Delete every inbox item you have already read?')) return;
    const r = await api('/ap/inbox/delete', { id: 'read' });
    if (!r.ok) return;
    const body = await r.json();
    inboxUnread = body.unread;
    updateInboxBadge();
    inboxById.forEach((item, id) => {
        if (item.is_read) {
            inboxById.delete(id);
            document.getElementById(`inbox-${id}`)?.remove();
        }
    });
    dropEmptyGroups();
    setStatus('cleared read items');
}

async function markAllRead() {
    const r = await api('/ap/inbox/read', { id: 'all' });
    if (!r.ok) return;
    inboxUnread = 0;
    updateInboxBadge();
    inboxById.forEach(i => { i.is_read = 1; });
    document.querySelectorAll('.dot, [data-read]').forEach(el => el.remove());
    const markAll = document.getElementById('inbox-mark-all');
    if (markAll) markAll.hidden = true;
    document.querySelectorAll('.letter.unread').forEach(el => el.classList.remove('unread'));
    setStatus('inbox marked read');
}

// Plain-text excerpt of a local parent post: strip tags, squeeze space,
// cut, then escape — order matters so entities are never split.
function groupParentExcerpt(html) {
    const text = String(html || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
    return esc(text.slice(0, 300));
}

function replyTo(uri, label = '') {
    const dialog = document.getElementById('thread-dialog');
    if (dialog && dialog.open && typeof dialog.close === 'function') dialog.close();
    setReplyTarget(uri, label);
    switchTab('posts', document.getElementById('tab-posts'));
    document.getElementById('content').focus();
    setStatus('replying — write your reply');
}

function avatarPreview(previewSrc) {
    const url = document.getElementById('profile-icon').value.trim();
    const img = document.getElementById('avatar-preview');
    img.hidden = url === '';
    if (url !== '') { img.src = previewSrc || url; }
}

async function uploadAvatar() {
    const input = document.getElementById('avatar-file');
    const file = input.files[0];
    input.value = '';
    if (!file) { return; }

    const form = new FormData();
    form.append('file', file);
    setStatus('uploading avatar…');

    const r = await fetch(`${BASE}/ap/upload`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': CSRF_TOKEN },
        body: form
    });
    if (!r.ok) { setStatus('avatar upload failed: ' + await r.text(), false); return; }

    const media = await r.json();
    document.getElementById('profile-icon').value = media.url;
    avatarPreview(media.thumb || media.url);
    setStatus('avatar uploaded — save the profile to apply it');
}

async function saveProfile() {
    const r = await api('/ap/profile', {
        name: document.getElementById('profile-name').value,
        summary: document.getElementById('profile-summary').value,
        icon: document.getElementById('profile-icon').value
    });
    setStatus(r.ok ? 'profile saved' : 'could not save the profile', r.ok);
}

async function loadPeople() {
    const panel = document.getElementById('panel-people');
    const people = await get('/ap/people');
    if (!people) return;

    const renderList = (items, actions) => {
        if (!items.length) return '<div class="empty">Nobody here yet.</div>';
        return items.map(p => {
            const name = p.name ? `<span class="pname">${esc(p.name)}</span>` : '';
            const state = p.state === 'pending' ? '<span class="kind">pending</span>' : '';
            const personHref = safeHref(p.url) || safeHref(p.uri);
            const who = personHref
                ? `<a class="who" href="${esc(personHref)}" target="_blank" rel="noopener noreferrer">${esc(p.handle)}</a>`
                : `<span class="who">${esc(p.handle)}</span>`;
            const btns = (actions || []).map(([label, attr, cls]) =>
                `<button class="btn ${cls} small" data-${attr}="${esc(p.uri)}">${label}</button>`).join('');
            return `<div class="person">
                <span class="person-id">${who}${name}${state}</span>
                <span class="actions">${btns}</span>
            </div>`;
        }).join('');
    };

    panel.innerHTML = `
        <div class="eyebrow">follow someone</div>
        <div class="row follow-form">
            <input id="follow-input" type="text" placeholder="@user@server.social"
                   style="flex:1;min-width:12rem" aria-label="handle to follow">
            <button class="btn primary" onclick="followUser()">follow</button>
        </div>
        <div class="eyebrow" style="margin-top:1.8rem">following · ${people.following.length}</div>
        <div class="directory">
        ${renderList(people.following, [['unfollow', 'unfollow', 'ghost'], ['block', 'block', 'danger']])}
        </div>
        <div class="eyebrow">followers · ${people.followers.length}</div>
        <div class="directory">
        ${renderList(people.followers, [['block', 'block', 'danger']])}
        </div>
        <div class="eyebrow">blocked · ${people.blocked.length}</div>
        <div class="directory">
        ${renderList(people.blocked, [['unblock', 'unblock', 'ghost']])}
        </div>
    `;

    // URIs live in data attributes, not inline JS, so remote values cannot break out.
    const wire = (attr, fn) => panel.querySelectorAll(`[data-${attr}]`).forEach(btn =>
        btn.addEventListener('click', () => fn(btn.dataset[attr])));
    wire('unfollow', unfollowUser);
    wire('block', blockUser);
    wire('unblock', unblockUser);
    panel.insertAdjacentHTML('beforeend', '<div id="moderation-box" class="moderation-box"><div class="empty">loading moderation…</div></div>');
    loadModeration();
}

let mediaLibrary = [];

async function loadMedia() {
    const panel = document.getElementById('media-list');
    if (!panel) return;
    const data = await get('/ap/media-library');
    if (!data) return;
    mediaLibrary = Array.isArray(data.items) ? data.items : [];
    if (!mediaLibrary.length) {
        panel.innerHTML = '<div class="empty">No uploads yet.</div>';
        return;
    }
    const cards = mediaLibrary.map((m, i) => {
        const kind = attachmentKind(m);
        const preview = kind === 'image'
            ? `<img src="${esc(m.thumb || m.url)}" alt="">`
            : kind === 'video'
                ? `<video src="${esc(m.url)}" muted preload="metadata"></video>`
                : kind === 'audio'
                    ? `<audio controls preload="metadata" src="${esc(m.url)}"></audio>`
                    : `<span class="attachment-tag">${esc(attachmentTag(m, m.url))}</span>`;
        const kb = Math.max(1, Math.round(Number(m.size || 0) / 1024));
        return `<article class="media-card">
            <button type="button" class="media-open" data-media-open="${i}" aria-label="open media">${preview}</button>
            <div class="media-meta">${esc(attachmentTag(m, m.url))} · ${kb} kB · ${Number(m.refs || 0)} refs</div>
            <div class="entry-actions">
                <button class="btn ghost small" data-media-use="${i}">use</button>
                <button class="btn ghost small" data-media-open="${i}">open</button>
            </div>
        </article>`;
    }).join('');
    panel.innerHTML = `<div class="media-grid">${cards}</div>`;
    panel.querySelectorAll('[data-media-use]').forEach(btn => btn.addEventListener('click', () => {
        const item = mediaLibrary[Number(btn.dataset.mediaUse)];
        if (!item) return;
        if (attachments.length >= 4) { setStatus('four files is the limit', false); return; }
        attachments.push({
            url: item.url,
            thumb: item.thumb || item.url,
            description: '',
            mediaType: item.mediaType || ''
        });
        renderComposeAttachments();
        queueDraftSave();
        switchTab('posts', document.getElementById('tab-posts'));
        setStatus('added from library');
    }));
    panel.querySelectorAll('[data-media-open]').forEach(btn => btn.addEventListener('click', () => {
        const item = mediaLibrary[Number(btn.dataset.mediaOpen)];
        if (item) openLightbox(item);
    }));
}

function openLightbox(item) {
    const dialog = document.getElementById('lightbox-dialog');
    const body = document.getElementById('lightbox-body');
    if (!dialog || !body) return;
    const kind = attachmentKind(item);
    const url = esc(item.url);
    let html = '';
    if (kind === 'image') html = `<img src="${url}" alt="${esc(item.name || '')}">`;
    else if (kind === 'video') html = `<video controls playsinline preload="metadata" src="${url}"></video>`;
    else if (kind === 'audio') html = `<audio controls preload="metadata" src="${url}"></audio>`;
    else html = `<a href="${url}" target="_blank" rel="noopener noreferrer">open ${esc(item.name || url)}</a>`;
    body.innerHTML = html + `<p class="note">${esc(attachmentTag(item, item.url))} · ${esc(item.name || '')}</p>`;
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
}

async function loadModeration() {
    const box = document.getElementById('moderation-box');
    if (!box) return;
    const data = await get('/ap/moderation');
    if (!data) return;
    const mutes = (data.mutes || []).map(m => `
        <div class="moderation-row">
            <span>${esc(m.actor_handle || m.actor_uri)}</span>
            <button class="btn ghost small" data-mod="unmute" data-actor-uri="${esc(m.actor_uri)}">unmute</button>
        </div>`).join('');
    const domains = (data.domains || []).map(d => `
        <div class="moderation-row">
            <span>${esc(d.domain)} · ${esc(d.kind)}</span>
            <button class="btn ghost small" data-mod="${d.kind === 'block' ? 'domain_unblock' : 'domain_unmute'}" data-domain="${esc(d.domain)}">remove</button>
        </div>`).join('');
    box.innerHTML = `<h2>muted accounts</h2>${mutes || '<div class="note">No muted accounts.</div>'}
        <h2 style="margin-top:1rem">domain rules</h2>${domains || '<div class="note">No domain rules.</div>'}
        <div class="moderation-add">
            <input id="domain-input" type="text" placeholder="example.com" aria-label="domain">
            <select id="domain-kind" aria-label="domain rule kind">
                <option value="mute">mute domain</option>
                <option value="block">block domain</option>
            </select>
            <button class="btn primary small" onclick="addDomainRule()">add rule</button>
        </div>`;
    wireModeration(box);
}

async function addDomainRule() {
    const input = document.getElementById('domain-input');
    const kind = document.getElementById('domain-kind');
    const domain = input ? input.value.trim() : '';
    if (!domain) return;
    const r = await api('/ap/moderation', { action: `domain_${kind.value}`, domain });
    if (!r.ok) { setStatus('could not save domain rule', false); return; }
    setStatus('domain rule saved');
    loadModeration();
}

async function followUser() {
    const user = document.getElementById('follow-input').value.trim();
    if (!user) return;
    const r = await api('/ap/action', { user, action: 'Follow' });
    const msg = await r.text();
    setStatus(msg, r.ok);
    if (r.ok) { document.getElementById('follow-input').value = ''; loadPeople(); }
}

async function unfollowUser(uri) {
    const r = await api('/ap/action', { user: uri, action: 'Unfollow' });
    const msg = await r.text();
    setStatus(msg, r.ok);
    if (r.ok) loadPeople();
}

async function blockUser(uri) {
    if (!confirm('Block this actor? Their posts stop arriving and they are removed from your followers.')) return;
    const r = await api('/ap/action', { user: uri, action: 'Block' });
    const msg = await r.text();
    setStatus(msg, r.ok);
    if (r.ok) loadPeople();
}

async function unblockUser(uri) {
    const r = await api('/ap/action', { user: uri, action: 'Unblock' });
    const msg = await r.text();
    setStatus(msg, r.ok);
    if (r.ok) loadPeople();
}

const loaders = { posts: loadPosts, timeline: () => loadTimeline(true), inbox: () => loadInbox(true), media: loadMedia, people: loadPeople, profile: () => {} };

function switchTab(name, btn) {
    document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
    btn.classList.add('active');
    ['posts','timeline','inbox','media','people','profile'].forEach(t => {
        document.getElementById(`panel-${t}`).style.display = t === name ? '' : 'none';
    });
    loaders[name]();
}

document.getElementById('content').addEventListener('keydown', event => {
    if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
        event.preventDefault();
        post();
    }
    if (event.key === 'Escape') hideSuggest();
});
document.getElementById('content').addEventListener('input', onComposeInput);

['content', 'cw'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', queueDraftSave);
});
const visibilityBox = document.getElementById('visibility');
if (visibilityBox) visibilityBox.addEventListener('change', queueDraftSave);
const inboxKindBox = document.getElementById('inbox-kind');
try {
    const savedKind = localStorage.getItem('sufi.inboxKind');
    if (savedKind !== null && inboxKindBox) inboxKindBox.value = savedKind;
} catch (e) { /* storage unavailable */ }
if (inboxKindBox) {
    inboxKindBox.addEventListener('change', () => {
        try { localStorage.setItem('sufi.inboxKind', inboxKindBox.value); } catch (e) { /* storage unavailable */ }
        if (document.getElementById('panel-inbox').style.display !== 'none') loadInbox(true);
    });
}

const hideFollowedBox = document.getElementById('hide-followed-replies');
try {
    const saved = localStorage.getItem('sufi.hideFollowedReplies');
    if (saved === '0' || saved === '1') hideFollowedBox.checked = saved === '1';
} catch (e) { /* storage unavailable: keep the default */ }
hideFollowedBox.addEventListener('change', () => {
    try {
        localStorage.setItem('sufi.hideFollowedReplies', hideFollowedBox.checked ? '1' : '0');
    } catch (e) { /* storage unavailable */ }
    if (document.getElementById('panel-timeline').style.display !== 'none') loadTimeline(true);
});

async function pollStatus() {
    const status = await get('/ap/status');
    if (!status) return;
    inboxUnread = Number(status.unread || 0);
    updateInboxBadge();
    const fresh = document.getElementById('timeline-fresh');
    if (fresh) {
        const active = document.getElementById('panel-timeline').style.display !== 'none';
        fresh.hidden = !(active && Number(status.timeline_max_id || 0) > timelineSeenId);
    }
}
if (typeof window !== 'undefined' && typeof window.setInterval === 'function') {
    window.setInterval(pollStatus, 20000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) pollStatus();
    });
}

countChars();
const initialTab = new URLSearchParams(location.search).get('tab');
if (initialTab && loaders[initialTab]) {
    switchTab(initialTab, document.getElementById(`tab-${initialTab}`));
} else {
    loadTimeline(true);
}
</script>
</body>
</html>
