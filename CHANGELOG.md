# Changelog

All notable changes to SUFI. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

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
