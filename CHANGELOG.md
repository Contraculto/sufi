# Changelog

All notable changes to SUFI. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [1.2.0] — 2026-12-30

### Added

- Panel social interactions: outgoing like/unlike and boost/unboost (signed
  Like/Announce/Undo through the delivery queue), local bookmark/unbookmark,
  and viewer state (`viewer_liked`, `viewer_boosted`, `viewer_bookmarked`) on
  timeline and inbox entries.
- Thread view: `GET /ap/thread?uri=...` returns focus, ancestors and stored
  replies; the panel opens it in a dialog with reply/reaction actions.
- Live refresh: `GET /ap/status` returns unread count and latest inbox/timeline
  ids; the panel polls every 20 s and shows a `new posts` button plus explicit
  refresh controls.
- Moderation: account mutes, domain mutes and domain blocks
  (`/ap/moderation`), card `more` menu, and a People moderation box. Domain
  blocks drop matching inbox activities before signature verification and clear
  follows from that domain.
- Inbox notification filter (`?kind=mention|reply|like|boost|post`), visible
  reply target chip (`replying to @handle · excerpt`), mention/hashtag
  autocomplete (`GET /ap/suggest`), and a thread composer (`add post`).
- Composer drafts: schema v9 `Draft` table, `GET/POST /ap/drafts`, autosave and
  a drafts dialog to load/delete drafts.
- Audio and video upload: MP3/OGG/WAV/M4A/MP4/WebM with MIME/extension
  validation and `$max_media_bytes` (10 MiB default; no transcoding), plus
  attachment editing (alt text and removal) after publishing via
  `POST /ap/post/{guid}`.
- Media library: `GET /ap/media-library`, panel `media` tab with size/type/refs,
  reuse in composer, and a lightbox dialog.
- Boosts: incoming Announce with a bare object URL resolves and embeds the
  boosted note (content, attachments, author) once; `scripts/ops/backfill-boosts.php`
  backfills older rows.
- Attachments render by kind everywhere: images inline, video/audio native
  players, other files as links. Single fixed light theme replaces the
  light/dark palettes; media-src added to CSP.

### Changed

- Schema v7 `LocalAction`, v8 `Mute`/`DomainRule`, v9 `Draft` migrate
  automatically on the first request.
- `scripts/test.sh` checks PHP files with `find` (works from release archives)
  and PHPStan/PHPCS run in public CI with explicit `fileinfo`.

### Fixed

- Boost cards show the boosted post content and attachments instead of an
  empty shell.
- `scripts/ops/prune.php` and media deletion cover audio/video uploads.

## [1.1.0] — 2026-12-28

### Added

- `sys/config.php` now holds only instance values and is gitignored. Shared
  defaults moved to `sys/bootstrap.php` and HTTP-only body parsing to
  `sys/request.php`, so ops scripts run from cron or the CLI never block on
  `php://input`, and changes to defaults reach servers through normal deploys.
  `sys/config.example.php` is the template to copy on install.
- Optional panel on its own subdomain via `$panel_url` in `sys/config.php`
  (fonts served with `Access-Control-Allow-Origin: *` for cross-origin panels),
  with a sample vhost in `deploy/nginx-sufi-subdomain.conf`.

### Security

- Remote actor and key JSON fetches now cap how many bytes are read into memory
  (`$max_fetch_bytes`, default 2 MiB). Bodies above the limit are discarded,
  negative-cached and logged as `Fetch.TooLarge`. Previously `fetch_json` read
  the whole response with `file_get_contents`, so an unauthenticated inbox
  sender pointing `keyId` or `actor` at its own HTTPS host could stream huge
  bodies into PHP workers before signature verification.
- `deploy/nginx.conf` blocks `sys`, `scripts`, `tests`, `docs`, `deploy` and
  `templates` both at the domain root and under `/sufi/`, and blocks dotfiles
  (except `/.well-known`). Previously only `/sufi/` paths were denied, so a
  domain-root install adapted from that file could serve `sys/private.pem`
  and `sys/sufi.sqlite` through `try_files`.
- New `deploy/nginx-standalone.conf` for domain-root (Option B) installs. Both
  Nginx configs now set `index index.php` and `client_max_body_size 12m`.

### Fixed

- `scripts/deploy.sh` is now a standalone rsync-over-SSH script (no devkit
  checkout needed). It requires `DEPLOY_HOST` explicitly, stores remote code
  backups outside the webroot in a temp directory instead of `*.bak-$STAMP`
  files inside the site root (which rsync `--delete` used to delete), updates
  `sys/` by explicit file list without `--delete` so runtime files are never
  removed, and keeps `--dry-run` free of uploads and live HTTP calls.
- `scripts/test.sh` now runs PHPStan and PHPCS as well as lint, manifest and
  the suite, and CI installs PHPStan and PHPCS via Composer and lists `mbstring`
  explicitly in the PHP extensions matrix.

- `prune.php` no longer deletes the `.thumb.*` files of live posts after 24
  hours. Posts reference original filenames only, so thumbnails looked
  unreferenced when scanned on their own. Thumbnails of removed uploads are
  still deleted together with their original.
- README prerequisites now list `mbstring` and drop the nonexistent Debian
  package `php8.4-openssl`. Fixed the cookie-jar scripting example to include
  and rotate CSRF tokens, corrected `/ap/action` handle vs URI rules for
  `Follow`, and clarified that SUFI never reads `sys/public.pem`.

## [1.0.1] — 2026-12-28

### Security

- RFC 9421 signature verification now enforces freshness. It accepts a signed
  `date` header or `created`/`expires` parameters within `$signature_max_skew`
  (default 300s), and rejects signatures that carry neither or whose timestamps
  are stale or expired. Previously `date` was not required in the signed
  components and `created`/`expires` were ignored, so a captured signature
  whose components omitted `date` could be replayed indefinitely with a fresh
  `Date` header.
- Legacy draft-cavage signature clock-skew window tightened from 1 hour to
  `$signature_max_skew` (default 300s, override in `sys/config.php`).
- Verified inbox activities with an `id` are deduplicated atomically
  (`InboxSeen` table, schema version 6). Replays are acknowledged with HTTP 202
  so remote servers stop retrying, but no longer insert duplicate `InboxItem`
  rows, duplicate likes, or re-send `Accept` for an already-processed `Follow`.
  `prune.php` prunes old dedupe keys on the same retention schedule.

### Fixed

- Removed the `PublishedSkew` check that rejected requests with HTTP 401 when
  an activity's `published` timestamp differed from the signed `Date` by more
  than 120 seconds. Freshness is enforced on the signed timestamps; delayed
  retries, shared-inbox forwarding and backfilled posts now arrive normally.

## [1.0.0] — 2026-11-28

First release: a single-user ActivityPub server with no dependencies beyond PHP.

### Added

- ActivityPub actor, WebFinger, host-meta, NodeInfo, outbox, followers,
  following and likes collections.
- Signing and verification for both draft-cavage HTTP Signatures and RFC 9421
  message signatures.
- Composer with visibility (`public`, `unlisted`, `private`), content warnings,
  up to four image attachments, alt text, EXIF orientation and thumbnails.
- Home timeline and directed inbox with reply folding, read state and
  thread promotion for out-of-order delivery.
- Follow, unfollow, block and unblock; remote follow via
  `authorize_interaction`; Mastodon-compatible `Move` handling.
- Delivery queue with exponential backoff, a cron worker and dead-inbox cleanup.
- Panel with login, CSRF protection, rate limiting, profile editing and avatar
  upload.
- Self-hosted fonts and a flat fanzine theme with light/dark color schemes.
- Content warnings are collapsed behind a “reveal entry” control on the profile,
  tag pages, panel entries, and remote timeline/inbox cards.
- Accessible page landmarks, a single top-level heading per page, visible focus
  styles, and pending-follow labels in the people tab.
- Ops scripts: health check, backups, verified restore, inbox pruning, orphaned
  upload cleanup, handle backfill and inbox/timeline reclassification.
- Test suite and CI across PHP 8.1–8.5, plus deployment manifest and smoke
  checks.

### Security

- Private posts are no longer fetchable anonymously, and the public outbox
  lists only public posts.
- Outbound deliveries use the same HTTPS/public-IP guard as remote fetches,
  closing an SSRF path through remote-controlled inbox URLs.
- Signature checks require coverage of the request target and body digest
  (plus signed `date` for legacy signatures), and restrict digest algorithms
  to SHA-256/SHA-512 instead of passing unknown names to `hash()` (which raised
  a 500).
- Panel links only render `http(s)` hrefs, so a remote actor cannot smuggle a
  `javascript:` URL into the inbox, timeline or people list.
- Accept/Reject must come from the actor the Follow was sent to; `Move` must
  move the signing actor itself, and `Undo` can only touch the signer's own
  records.
- Session strict mode, CSRF token rotation on login, and per-IP throttling for
  password-authenticated API calls as well as the login form.
- Inbox requests and payload sizes are bounded per IP.
- Security headers now include a CSP and Permissions-Policy on public pages.
- Remote-follow redirects validate the target host; WebFinger resources are
  URL-encoded.
- Database failures log details server-side and return a generic error.
- Restore keeps a consistent pre-restore snapshot via `VACUUM INTO`.

### Changed

- Profile edits are federated to followers as an `Update` of the actor.
- Fonts are served through `/ap/fonts/`, independent of the deployment layout.
- Unicode hashtags are decoded correctly, so `/tags/caf%C3%A9` works.
- `sys/`, `scripts/`, `tests/`, `docs/`, `deploy/`, `templates/` and `.git/`
  are denied by the bundled Apache/Nginx rules and the dev static server.
