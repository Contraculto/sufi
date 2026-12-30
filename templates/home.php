<?php
global $server, $username, $user_data, $base_url, $panel_url, $db_handler;

require_once __DIR__ . '/_theme.php';

$base      = $base_url;
$name      = $user_data['name'] ?? $username;
$summary   = trim((string) ($user_data['summary'] ?? ''));
$handle    = '@' . $username . '@' . $server;
$entry_all = array_values(array_filter(
    \SUFI\System\Database\get_posts($db_handler),
    fn($p) => ($p['visibility'] ?? 'public') === 'public'
));
$recent    = array_slice($entry_all, 0, 8);
$followers = \SUFI\System\Database\count_followers($db_handler);
$following = \SUFI\System\Database\count_following($db_handler);
$oldest    = end($entry_all);
$since     = $oldest ? (int) date('Y', (int) strtotime((string) $oldest['published'])) : (int) date('Y');

$home_css = <<<'CSS'
.stats {
    display: flex;
    gap: 1.8rem;
    flex-wrap: wrap;
    margin: 1.4rem 0 2.2rem;
    padding: .9rem 0;
    border-top: 1px solid var(--line);
    border-bottom: 1px solid var(--line);
}
.stats b {
    display: block;
    font: 400 2rem/1.05 var(--display);
    text-transform: uppercase;
    color: var(--ink);
}
.stats span {
    font: 600 .68rem/1.5 var(--sans);
    text-transform: uppercase;
    letter-spacing: .08em;
    color: var(--ink-soft);
}
.visit {
    margin-top: 2.6rem;
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    padding: 1.1rem 1.2rem;
}
.visit code { font-size: .9rem; overflow-wrap: anywhere; }
.links {
    display: flex;
    gap: 1.1rem;
    flex-wrap: wrap;
    font: .72rem/1.7 var(--mono);
    text-transform: uppercase;
    letter-spacing: .06em;
}
CSS;

header('Content-Type: text/html; charset=utf-8');
\SUFI\Templates\theme_head($name . ' (' . $handle . ')', $home_css);
?><body>
<div id="app">
  <header class="masthead">
    <div class="kicker">
      <span>a personal page on the fediverse</span>
      <span><?= date('j F Y') ?></span>
    </div>
    <div class="masthead-row">
      <div>
        <h1 class="nameplate"><?= htmlspecialchars($name) ?></h1>
        <div class="handle"><?= htmlspecialchars($handle) ?></div>
      </div>
      <a class="btn ghost small" href="<?= htmlspecialchars($panel_url) ?>">owner login</a>
    </div>
    <p class="epigraph"><?= htmlspecialchars(\SUFI\Templates\theme_epigraph()) ?></p>
  </header>

  <main>

  <?php if ($summary !== '') : ?>
  <p class="lede"><?= nl2br(htmlspecialchars($summary)) ?></p>
  <?php else : ?>
  <p class="lede">A quiet corner of the fediverse. One person writes here; anyone is welcome to read.</p>
  <?php endif; ?>

  <div class="stats">
    <span><b><?= count($entry_all) ?></b><?= count($entry_all) === 1 ? 'entry' : 'entries' ?></span>
    <span><b><?= $followers ?></b><?= $followers === 1 ? 'follower' : 'followers' ?></span>
    <span><b><?= $following ?></b>following</span>
    <span><b><?= $since ?></b>writing since</span>
  </div>

  <section>
    <div class="eyebrow">recent entries</div>
    <?php if (!$recent) : ?>
      <div class="empty">Nothing published yet. The notebook is open and waiting.</div>
    <?php else : ?>
    <div class="ledger">
        <?php foreach ($recent as $post) :
            $data = json_decode((string) $post['data'], true) ?: [];
            $atts = \SUFI\activity_attachments($data);
            $cwd  = trim((string) ($post['summary'] ?? ''));
            ?>
      <article class="entry">
        <div class="entry-meta">
          <time datetime="<?= htmlspecialchars((string) $post['published']) ?>"><?= htmlspecialchars(\SUFI\Templates\theme_date((string) $post['published'], '—')) ?></time>
            <?php if ($post['in_reply'] ?? null) :
                ?><span class="kind">↳ reply</span><?php
            endif; ?>
            <?php if ($cwd !== '') :
                ?><span class="kind">cw · <?= htmlspecialchars($cwd) ?></span><?php
            endif; ?>
        </div>
        <div class="entry-body">
            <?php if ($cwd !== '') : ?>
          <details class="cw">
            <summary>reveal entry</summary>
            <?php endif; ?>
            <?= \SUFI\format_content((string) $post['content']) ?>
            <?= \SUFI\Templates\render_attachments($atts) ?>
            <?php if ($cwd !== '') : ?>
          </details>
            <?php endif; ?>
        </div>
      </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>

  <section class="visit">
    <div class="eyebrow plain">read along</div>
    <p>Paste <code><?= htmlspecialchars($handle) ?></code> into the search box of any
      fediverse instance — Mastodon, Misskey, GoToSocial — and press follow.
      New entries land in your timeline like mail.</p>
    <p class="links">
      <a href="<?= htmlspecialchars($base) ?>ap/outbox">full outbox</a>
      <a href="<?= htmlspecialchars($base) ?>ap/actor">actor json</a>
      <a href="<?= htmlspecialchars($base) ?>ap/followers">followers</a>
      <a href="<?= htmlspecialchars($base) ?>ap/following">following</a>
    </p>
  </section>

  </main>

  <footer class="colophon">
    <span>Written by hand. Published over ActivityPub.</span>
    <span>Powered by SUFI</span>
  </footer>
</div>
</body>
</html>
