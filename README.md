# SUFI · Single User Fediverse Instance

A minimal ActivityPub server for one person, written in plain PHP with SQLite. It runs on shared hosting alongside an existing site, without Composer, a build step or a database server.

Website: [contraculto.com/sufi](https://contraculto.com/sufi/)

Current version: **1.2.0**. See [CHANGELOG.md](CHANGELOG.md) for what changed.

---

## How the Fediverse works

The fediverse is a network of independent servers that talk to each other using the **ActivityPub** protocol. When you post on Mastodon, your server sends your post as a JSON document to every server that has a follower of yours. Those servers store it and show it to their users. No central platform is involved.

To join the fediverse you need three things:

1. **An identity** · a URL that identifies you as an actor: `https://example.com/ap/actor`
2. **WebFinger** · a discovery endpoint at `/.well-known/webfinger` that lets other servers find your actor from a handle like `@alice@example.com`
3. **An inbox** · a URL that accepts `POST` requests carrying signed JSON activities (Follow, Like, Create, Announce…)

Everything else · your profile, your posts, your follower list · is just JSON served from URLs.

### How HTTP Signatures work

Every message the fediverse sends is signed with the sender's RSA private key. The signature covers the request path, host, date, and a SHA-256 digest of the body. The receiving server verifies the signature against the sender's public key (fetched from their actor profile). This prevents spoofing.

SUFI signs every outgoing request and verifies every incoming one.

---

## How SUFI works

```
Incoming follow from mastodon.social:
  POST /ap/inbox  ← signed JSON: {"type":"Follow","actor":"https://mastodon.social/users/bob"}
  → verify signature
  → save bob to Follower table
  → POST Accept back to bob's inbox (signed)

You post via API:
  POST /ap/post  password=xxx&content=Hello
  → create Note + Create activity
  → save to Post table
  → POST activity to every follower's inbox (signed)

Remote server looks you up:
  GET /.well-known/webfinger?resource=acct:alice@example.com
  → {"subject":"acct:alice@example.com","links":[{"rel":"self","href":"https://example.com/ap/actor"}]}
  GET /ap/actor
  → full actor JSON with public key
```

### Delivery queue

Outgoing activities (posts, Accepts, Blocks, Undos) are written to a `Delivery`
table and sent *after* the response is flushed, so a slow follower never delays
your request. Failures are retried with backoff (1m, 5m, 15m, 1h, then every 6h)
by `scripts/ops/deliver.php`, which should run every minute from cron. The
deploy installs that entry. After 10 failed attempts the activity is
dropped and written to `sys/logs/security.log`.

### File structure

```
index.php          router + all ActivityPub logic (one file)
sys/
  config.example.php  the instance values, as a template (tracked)
  config.php          your instance config (created from the example, never committed)
  bootstrap.php    derived values and defaults; ships with the code
  request.php      request body parsing for the HTTP entry point
  database.php     SQLite CRUD helpers + delivery/block tables
  delivery.php     signed requests, fetch guards, delivery queue
  sufi.sql         schema (auto-applied on first connection)
  sufi.sqlite      the database (created automatically)
  private.pem      RSA private key  ← keep secret, never commit
  public.pem       RSA public key (optional export for reference; SUFI only reads private.pem)
  logs/            security.log (rotated at 1MB)
  cache/           short-lived cache of remote actor documents
  uploads/         uploaded images, served through /ap/media/
  backups/         daily database backups
scripts/
  test.sh          full gate (lint, PHPStan, PHPCS, suite)
  manifest.sh      shipped-file manifest + syntax check, offline
  deploy.sh        standalone rsync-over-SSH deploy (no devkit needed)
  ops/deliver.php  delivery worker, run from cron every minute
  ops/health.php   health check, run from cron every 15 minutes
  ops/backup.sh    daily SQLite backup (keeps the last 14)
  ops/restore.sh   restore a backup (verified, --yes required)
  ops/prune.php    prunes old inbox items and dedupe keys, removes orphaned uploads
  ops/backfill.php fills actor handles on old inbox rows
  ops/backfill-boosts.php fills boosted note content on old Announce rows
  ops/reclassify.php  recompute inbox/timeline scope for stored items
templates/
  actor.php        builds Actor JSON
  webfinger.php    builds WebFinger JSON
  outbox.php       builds Outbox JSON (your posts)
  followers.php    builds Followers collection
  following.php    builds Following collection
  likes.php        builds Likes collection
  _theme.php       shared look and feel for the HTML pages
  home.php         HTML profile page (bio, recent public entries)
  panel.php        Admin dashboard (post, edit, follow/unfollow)
.htaccess          Apache routing
tests/             test runner + fake remote server
fonts/             self-hosted woff2 files (Anton, Space Mono)
deploy/
  apache-coexist.htaccess   rules to add to an existing site's .htaccess
  apache-vhost.conf         full VirtualHost example
  nginx.conf                Nginx coexistence server block example
  nginx-standalone.conf     Nginx server block for SUFI at the domain root
  nginx-sufi-subdomain.conf     panel-on-its-own-host Nginx config
```

### Database tables

| Table | What it stores |
|-------|----------------|
| `Actor` | Your profile: name, bio, domain, public key (created automatically) |
| `Follower` | Everyone following you (actor URI + their inbox URL) |
| `Following` | Everyone you follow |
| `Post` | Your notes/posts |
| `Like` | Incoming likes on your posts |
| `LocalAction` | Outgoing local state: `like`, `boost` and `bookmark` per remote object URI, plus the Like/Announce activity id and target inbox for Undo |
| `Draft` | Composer drafts (`data` JSON with content, visibility, CW, reply target, thread blocks and attachments) |
| `InboxItem` | Received activities. `scope = 'inbox'` means it was aimed at you (mention, reply to your post, like or boost of your post); `scope = 'timeline'` means it came from someone you follow. `parent_uri` holds the `inReplyTo` target |
| `Block` | Actors you blocked (enforced in the inbox) |
| `Mute` | Actors muted locally: their rows stay stored but are hidden from timeline/inbox/threads |
| `DomainRule` | Domain rules (`mute` hides rows, `block` drops inbox traffic and clears follows from that domain) |
| `Delivery` | Queued outgoing activities and retry state |

---

## Setup

### 1. Prerequisites

- PHP 8.1+ with `pdo_sqlite`, `mbstring` and `fileinfo` extensions (`openssl` is built into PHP on Debian/Ubuntu; `gd` is optional for image resizing and thumbnails)
- Apache with `mod_rewrite` enabled, or Nginx with PHP-FPM
- HTTPS (required by ActivityPub · other servers will reject unsigned HTTP requests)

Check extensions:
```bash
php -m | grep -E 'pdo_sqlite|mbstring|openssl'
```

Install on Debian/Ubuntu if missing:
```bash
# Replace 8.4 with your PHP version (8.1 to 8.5 are supported).
# openssl is bundled in PHP core on Debian/Ubuntu (php-common); there is no php-openssl package.
# Optional: php8.4-gd for image downscaling and panel thumbnails.
sudo apt install php8.4-cli php8.4-fpm php8.4-sqlite3 php8.4-mbstring
```

### 2. Place the files

**Option A · alongside an existing site (recommended):**

Copy the `sufi/` directory inside your document root:
```
/var/www/html/          ← existing site
/var/www/html/sufi/     ← SUFI files go here
```

**Option B · at the domain root (SUFI is the whole site):**

Copy files directly into the document root:
```
/var/www/html/index.php
/var/www/html/sys/
/var/www/html/templates/
```

### 3. Generate RSA keys

```bash
cd /path/to/sufi/sys

openssl genrsa -out private.pem 2048
openssl rsa -in private.pem -pubout -out public.pem
chmod 600 private.pem
```

The private key must stay on your server. Never commit it to version control.

### 4. Configure `sys/config.php`

```bash
cp sys/config.example.php sys/config.php
```

`sys/config.php` is gitignored and never deployed: the server keeps its own.
Everything that does not vary per instance lives in `sys/bootstrap.php`, which
does ship, so a fix there reaches the server on the next deploy.

```php
$server    = 'example.com';      // your domain, no https://
$username  = 'alice';            // your fediverse handle
$password  = 'change-this-to-a-long-random-string';

// Leave this empty for the normal setup, where /ap/* and /.well-known/* are
// routed to SUFI at the domain root. Only set a prefix if *all* SUFI URLs live
// under one (e.g. '/instance' for https://example.com/instance/ap/actor).
$base_path = '';
```

`$base_path` is not about where the files sit on disk. In the recommended
setup the files live in `/var/www/html/sufi/` but the activity URLs are still
`https://example.com/ap/actor`, so `$base_path` stays empty.

To put only the web panel on its own subdomain, set
`$panel_url = 'https://sufi.example.com/';` in `sys/config.php` (and see
`deploy/nginx-sufi-subdomain.conf`). Actor and federation URLs stay on
`$base_url`. Fonts are served with CORS headers for cross-origin panels.

Settings with safe defaults that rarely need touching (defaults live in
`sys/bootstrap.php`; set any of them in `config.php` to override):

```php
$allow_private_fetch = false;  // keep false: only https + public IPs are fetched
$outbox_page_size    = 20;     // posts per /ap/outbox page
$max_post_chars      = 500;
$max_upload_bytes    = 5242880;
$max_media_bytes     = 10485760;  // audio/video upload cap
$max_image_pixels    = 40000000;  // reject decompression bombs
$max_image_dimension = 2560;      // downscale larger images (needs GD)
$thumb_max_dimension = 320;       // panel previews (needs GD)
$collection_page_size = 40;       // followers/following per page
$inbox_retention_days = 90;
$session_lifetime     = 43200;  // panel idle logout, seconds
$login_max_attempts   = 5;      // per 15 minutes, per IP
$inbox_rate_limit     = 120;    // inbox requests per minute, per IP (0 = off)
$signature_max_skew   = 300;    // max signature age / clock skew, seconds
$max_activity_bytes   = 1048576; // reject oversized inbox payloads
$max_fetch_bytes     = 2097152; // max remote actor/key JSON body (bytes)
```

`scripts/deploy.sh` installs these four cron jobs in `/etc/cron.d/sufi` (skip with `INSTALL_CRON=0`, or add them manually):

```
*/15 * * * *  health check (failures recorded in security.log)
* * * * *     delivery worker (retries with backoff)
17 4 * * *    backup into sys/backups/, keeping the last 14
27 4 * * *    prune inbox items and orphaned uploads
```

`sys/logs/security.log` rotates at 1 MB and keeps two older generations.

### 5. Initialize the database

Nothing to do. The schema is applied and your Actor row is created on the first
request, from `sys/config.php` and `sys/private.pem`.

Display name, bio and avatar come from `$actor_name`, `$actor_summary` and
`$actor_icon` in the config · but only on that first creation. After that the
database owns those three fields:

```bash
sqlite3 sys/sufi.sqlite "UPDATE Actor SET summary='New bio' WHERE id=1;"
```

Identity (`$username`, `$server`) and the public key are always kept in sync
with the config, so changing your handle or rotating your key needs no SQL.

Test it without a browser:
```bash
php -S 127.0.0.1:8080 index.php &
curl -s http://127.0.0.1:8080/ap/actor | python3 -m json.tool
```

### 6. Configure your web server

#### Apache · shared hosting (`.htaccess`)

**Option A · SUFI alongside existing site:**

Add the following to the top of your existing site's `.htaccess` (the one in the document root), before any existing routing rules:

```apache
RewriteEngine On

# SUFI: block runtime/development directories
RewriteRule ^sufi/(sys|scripts|tests|docs|deploy|templates|\.git)/ - [F,L]

# SUFI: route ActivityPub paths
RewriteRule ^\.well-known/(webfinger|host-meta|nodeinfo)$ /sufi/index.php [QSA,L]
RewriteRule ^ap(/.*)?$ /sufi/index.php [QSA,L]
RewriteRule ^tags(/.*)?$ /sufi/index.php [QSA,L]
RewriteRule ^@([^/]+)/?$ /sufi/index.php [QSA,L]
RewriteRule ^authorize_interaction/?$ /sufi/index.php [QSA,L]

# ... your existing rules follow here ...
```

**Option B · SUFI at domain root:**

SUFI's own `.htaccess` is already configured. Switch it to standalone mode by editing `.htaccess` and uncommenting the three standalone lines.

#### Apache · VirtualHost (VPS)

See `deploy/apache-vhost.conf` for a full example.

#### Nginx

- **Option A (alongside an existing site):** use `deploy/nginx.conf` for a complete
  server block. Route the ActivityPub/discovery regex to SUFI's `index.php` and
  keep `location /` for your existing site.
- **Option B (SUFI at the domain root):** use `deploy/nginx-standalone.conf`.
  Its `root` points at the directory containing SUFI's `index.php` and sends
  all non-file requests through SUFI's router.

Both files block `sys`, `scripts`, `tests`, `docs`, `deploy` and `templates` at
both the domain root and `/sufi/`, so `sys/private.pem` and `sys/sufi.sqlite`
cannot be served by `try_files`. They also block dotfiles (`.git`, `.env`,
`.htaccess`) while leaving `/.well-known/` alone, set `index index.php` and set
`client_max_body_size 12m` (Nginx's default of `1m` rejects image uploads with
413 before PHP sees them). Adjust `php8.4-fpm.sock` to your PHP version: run
`ls /run/php/` on the server to see the actual socket name.

The ActivityPub routing block used in Option A:

```nginx
location ~ ^/(\.well-known/(webfinger|host-meta|nodeinfo)|ap(/|$)|tags(/|$)|@[^/]+/?$|authorize_interaction/?$) {
    fastcgi_pass   unix:/run/php/php8.4-fpm.sock;
    fastcgi_param  SCRIPT_FILENAME /var/www/html/sufi/index.php;
    fastcgi_param  REQUEST_URI     $request_uri;
    include        fastcgi_params;
    fastcgi_param  HTTPS on;
}
```

### 7. Verify it works

```bash
# WebFinger lookup
curl -s "https://example.com/.well-known/webfinger?resource=acct:alice@example.com" | python3 -m json.tool

# Actor profile
curl -s -H "Accept: application/activity+json" https://example.com/ap/actor | python3 -m json.tool
```

Then search for `@alice@example.com` in Mastodon or any other fediverse client. You should be able to follow yourself.

### 8. Updating an existing install

`scripts/deploy.sh` is a self-contained rsync-over-SSH script: it needs only
`php`, `rsync` and `ssh` (plus `phpstan` and `phpcs` for its test step unless you
pass `--quick`). It never uploads or deletes `sys/config.php`, `sys/*.pem`,
`sys/sufi.sqlite*`, `sys/logs/`, `sys/cache/`, `sys/uploads/` or `sys/backups/`
on the server: `sys/` is updated by explicit file list without `--delete`.

Before uploading, existing code is backed up into a fresh `mktemp -d` directory
on the server outside the webroot (`/tmp/sufi-backup-*`), so backups cannot be
downloaded as `.bak` files or deleted by rsync. A concrete rollback command is
printed at the end.

```bash
./scripts/manifest.sh            # offline manifest + PHP syntax check
export DEPLOY_HOST=example.com DEPLOY_USER=root REMOTE_DIR=/var/www/html/sufi
export SUFI_BASE_URL=https://example.com   # public URL of your instance
./scripts/deploy.sh --dry-run    # rsync preview only: no uploads, no live HTTP calls
./scripts/deploy.sh              # tests + backup + upload + lint + health checks
./scripts/deploy.sh --quick      # skip local tests (emergency hotfix)
```

Environment settings:

- `DEPLOY_HOST` (required unless `--check`): server hostname.
- `DEPLOY_USER` (default `root`): SSH user that can write `REMOTE_DIR` and `/etc/cron.d/sufi`.
- `REMOTE_DIR` (default `/var/www/html/sufi`): remote directory containing Sufi's `index.php`.
- `WWW_USER` (default `www-data`): PHP-FPM user used for the health check and cron jobs.
- `SUFI_BASE_URL` (default `https://$DEPLOY_HOST`): public base URL used for HTTP smoke checks. Set `SKIP_HTTP_SMOKE=1` to run only the server-side health check.
- `INSTALL_CRON` (default `1`): set `0` to manage `/etc/cron.d/sufi` yourself.

`REMOTE_DIR` must contain a working `sys/config.php` before deploying: on a
brand-new server run `cp sys/config.example.php sys/config.php` there and edit
it first. If you deploy by copying files by hand instead of using the script,
upload the files listed in `scripts/manifest.sh` (`SYS_FILES` and `OPS_FILES`
plus `index.php`, `.htaccess`, `templates/`, `fonts/`) and leave `sys/config.php`
and `sys/private.pem` alone on the server.

Schema changes (v7–v9 tables and older migrations) run automatically on the
first request after an upgrade.

**Upgrading with `git pull` or `git checkout` from 1.0.x:** in 1.0.x `sys/config.php`
was tracked in git and you edited it in place. In 1.1.0 it is removed from git and
gitignored so it never conflicts or gets committed again. Because git refuses to
check out over local edits to a tracked file, back up your config first, switch
to the release, then put it back (it is now untracked and ignored):

```bash
cp sys/config.php /tmp/sufi-config-backup.php
git checkout v1.2.0   # or git pull for the main branch
cp /tmp/sufi-config-backup.php sys/config.php
rm /tmp/sufi-config-backup.php
```

Keep your existing `sys/config.php` on upgrades; new defaults in
`sys/bootstrap.php` fill in any setting you have not set. Only fresh installs
need `cp sys/config.example.php sys/config.php`

After upgrading past schema v5 (the inbox/timeline split), classify the rows you
already have once:

```bash
php scripts/ops/reclassify.php --dry-run   # report what would move
php scripts/ops/reclassify.php             # apply
```

It is safe to re-run and never deletes history.

---

On the author's instance the panel lives at `/sufi/` while the activity URLs
stay at the domain root.

## API

SUFI has a simple HTTP API for creating content and managing social connections. You can use it from a script, curl, or any HTTP client.

### Authentication

Two methods are supported:

1. **Session cookie**: log in through the panel at `$panel_url` (default `/sufi/`) and use the returned cookie for all requests. This is what the web panel uses.
2. **Password in request body** · include `password=your-secret` in POST form data or JSON for write endpoints.

Read-only panel endpoints (`GET /ap/post`, `GET /ap/inbox`, `GET /ap/timeline`, `GET /ap/people`) accept either method. Public ActivityPub endpoints (`/ap/actor`, `/ap/outbox`, public `/ap/post/{guid}`) need no authentication.

### Create a post

```
POST /ap/post
Content-Type: application/x-www-form-urlencoded

password=your-secret&content=Hello+fediverse!
```

Optional reply: add `in_reply_to=https://mastodon.social/@user/123456`

`visibility` is `public` (default), `unlisted` or `private` (followers only;
Mastodon calls it "followers"). `spoiler_text` sets a content warning, which is
sent as `summary` plus `sensitive: true`.

Only `public` posts are listed on the profile page, in tag pages and in
`/ap/outbox`. `unlisted` posts are delivered to followers and remain readable
at their `/ap/post/{guid}` URL, but they are not enumerated. `private` posts
are delivered to followers and are **not** fetchable anonymously · their URL
returns 404 unless you are signed in to the panel.

Mentions (`@user@server`) and hashtags (`#tag`) are recognised automatically:
they are linkified in the Note's HTML and added to its `tag` array (mentions are
resolved through webfinger so they get a real `href`; unresolvable ones stay as
plain text).

Returns the ActivityPub `Create` activity JSON.

```bash
curl -X POST https://example.com/ap/post \
  -d "password=your-secret" \
  -d "content=Hello fediverse!"
```

Or with JSON body:
```bash
curl -X POST https://example.com/ap/post \
  -H "Content-Type: application/json" \
  -d '{"password":"your-secret","content":"Hello fediverse!"}'
```

### Follow / Unfollow / Block / Unblock

```
POST /ap/action
Content-Type: application/x-www-form-urlencoded

password=your-secret&user=@bob@mastodon.social&action=Follow
```

`action` values: `Follow` `Unfollow` `Block` `Unblock`

Blocking is real: the actor is stored in the `Block` table, removed from your
followers/following, and anything they send afterwards is discarded before
signature verification (no fetch, no write). For `Follow`, `user` must be a
handle (`@bob@domain`); `Unfollow`, `Block` and `Unblock` also accept an actor
URI, which is what the panel sends.

```bash
curl -X POST https://example.com/ap/action \
  -d "password=your-secret" \
  -d "user=@bob@mastodon.social" \
  -d "action=Follow"
```

### List your posts

```
GET /ap/post
Cookie: PHPSESSID=...
```

Returns a JSON array of all posts from the database. Use a cookie jar to preserve the session:

```bash
curl -c sufi.cookies -b sufi.cookies https://example.com/ap/post
```

(First log in to obtain the cookie, see example below.)

### View inbox items

```
GET /ap/inbox
Cookie: PHPSESSID=...
```

Returns the 50 most recent items received by the inbox.

### Profile

```
POST /ap/profile
Cookie: PHPSESSID=...    (panel session, or password in the body)
name=Rodrigo&summary=mostly+humano&icon=https://example.com/me.jpg
```

Name, bio and avatar are stored in the `Actor` row. Config only seeds them on
first creation, so the panel (or this endpoint) is the way to change them later.

### Uploading images, audio and video

```
POST /ap/upload
Cookie: PHPSESSID=...
Content-Type: multipart/form-data

file=@photo.jpg
```

Returns `{"url": "https://example.com/ap/media/<hash>.jpg", "mediaType": ..., "name": ...}`.
Attach up to four images by sending an `attachments` field on `POST /ap/post`
with a JSON list; `description` becomes the alt text:

```bash
curl -X POST https://example.com/ap/post \
  -d "password=your-secret" \
  -d "content=two pictures" \
  --data-urlencode 'attachments=[{"url":"https://example.com/ap/media/<hash>.jpg","description":"a pixel"}]'
```

The older single `attachment` + `attachment_description` fields still work.
Images are JPEG/PNG/GIF/WebP, limited by `$max_upload_bytes` (5 MiB default);
audio/video is MP3/OGG/WAV/M4A/MP4/WebM, limited by `$max_media_bytes` (10 MiB
default, adjust `client_max_body_size` in nginx if you raise it). Audio/video is
validated by MIME and extension and stored as-is, with no ffmpeg or transcoding.
Images above `$max_image_pixels` are rejected before decoding; longer sides
above `$max_image_dimension` are downscaled when the GD extension is available
(GIFs are left alone so animation survives), EXIF orientation is applied to
JPEGs, and a `$thumb_max_dimension` preview is generated for the panel (the
upload response returns it as `thumb`; audio/video return `null`). Uploaded
files are deleted when the post that used them is deleted; files that never made
it into a post are removed by the daily prune once they are a day old. The panel
and public pages display attachments by kind: images inline, video and audio in
native players, and any other file as an open link.

`POST /ap/post/{guid}` with `action=update` accepts an optional `attachments`
JSON list of `{url, description}` to change alt text and remove/reorder existing
attachments (or include a new local upload URL).

### Drafts and media library

```
GET  /ap/drafts
POST /ap/drafts            action=save&id=0&data=<json> | action=delete&id=1
GET  /ap/media-library
```

Drafts hold compose text, visibility, CW, reply target, thread blocks and
attachments; the panel autosaves after edits and lists/loads/deletes them from
the `drafts` button. `GET /ap/media-library` lists uploaded files with
`mediaType`, `size`, `mtime` and reference count; the panel `media` tab shows
them, lets you reuse a file in the composer and opens a lightbox dialog.

### Inbox

The inbox holds interactions aimed at you: mentions, replies to your posts,
replies further down a thread you started, and likes or boosts of your notes.
Posts from accounts you follow go to the [timeline](#timeline) instead, and
activities aimed at neither are acknowledged with `202` and not stored.

```
GET /ap/inbox?limit=50&before_id=<id>
Cookie: PHPSESSID=...
```

Returns a page of inbox entries plus the cursor and unread count. A
top-level entry is either a plain item or a group of replies folded under
the post they answer. When that post is itself an inbox item (a mention,
say), the group rides on the item as `children` instead of appearing as a
separate entry:

```json
{
  "entries": [
    {
      "type": "item",
      "item": {
        "id": 42,
        "type": "Create",
        "kind": "mention",
        "actor_uri": "https://mastodon.social/users/alice",
        "actor_handle": "@alice@mastodon.social",
        "object_uri": "https://mastodon.social/@alice/123",
        "reply_to": null,
        "preview": "hey @alice",
        "is_read": 0,
        "has_children": true,
        "children": { "...": "group of replies, when the post itself got answers" },
        "data": { "...": "raw activity" }
      }
    },
    {
      "type": "group",
      "parent_uri": "https://example.com/ap/post/<guid>",
      "parent": { "local": true, "guid": "<guid>", "content": "the post they answered" },
      "count": 1,
      "replies": [{
        "id": 43,
        "type": "Create",
        "kind": "reply",
        "actor_uri": "https://mastodon.social/users/bob",
        "actor_handle": "@bob@mastodon.social",
        "object_uri": "https://mastodon.social/@bob/456",
        "reply_to": "https://example.com/ap/post/<guid>",
        "preview": "nice post",
        "is_read": 1,
        "has_children": true,
        "children": { "...": "nested group, when other replies answered this one" },
        "data": { "...": "raw activity" }
      }],
      "is_read": 1
    }
  ],
  "next_before_id": 42,
  "unread": 3
}
```

Replies to the same parent fold into a single group; `replies` are oldest
first, and a reply that got answers of its own carries them in `children`.
An item that is the parent of a group carries that group in `children`
(with `has_children: true`) and sorts by its newest reply.
`parent` resolves to the local post when the thread started here and is
`{ "local": false }` for remote or unknown parents. A group's `is_read` is
1 only once every reply in it has been read.

When a reply's own answers were consumed by an earlier page, the group is
completed from stored inbox rows so the thread stays readable across pages;
those re-attached children are one level deep. A note can then appear on two
pages (nested under its parent and on its own page), so clients should skip
ids they have already rendered.

`kind` is one of `like`, `boost`, `reply`, `mention`, `post`, `other`.
`limit` defaults to 50 (max 100), `next_before_id` is null on the last page.
`?unread=1` filters to unread items, `?mark_read=1` marks everything read
(the response still shows the pre-mark state, so the panel can render a
badge).

Mark single items read:

```
POST /ap/inbox/read
id=42            # or id=all
```

Delete items (they are local copies; this does not touch the remote activity):

```
POST /ap/inbox/delete
id=42            # or id=read to drop everything already read
```

Older rows may have an empty `actor_handle`. Fill them in once after upgrading:

```bash
php scripts/ops/backfill.php        # 200 actors per run, safe to re-run
```

### Timeline

```
GET /ap/timeline?limit=40&before_id=<id>
Cookie: PHPSESSID=...
```

The home timeline: posts, replies and boosts from the accounts you follow,
newest first. Entries are flat · each one carries its own `preview` · and a
reply also carries `parent` with whatever context is local. Pass
`hide_replies_to_followed=1` to drop replies aimed at followed accounts before
pagination; the panel's timeline enables that filter by default and remembers
the checkbox:

```json
{
  "entries": [
    {
      "id": 477,
      "kind": "reply",
      "actor_handle": "@someone@mastodon.social",
      "object_uri": "https://mastodon.social/users/someone/statuses/1",
      "preview": "a reply in a thread you follow",
      "reply_to": "https://mastodon.social/users/Mastodon/statuses/2",
      "parent": { "local": false, "host": "mastodon.social", "preview": "the post being answered" }
    }
  ],
  "next_before_id": 471
}
```

`parent` resolves to `{ "local": true, "content": ... }` when the parent is one
of your posts, to `{ "local": false, "host": ..., "preview": ... }` when the
post being answered is one we already hold, and to just the host otherwise.
No outbound fetch happens to build it.

Announce entries resolve their bare object URL once on arrival with the normal
fetch guard and store the boosted note inline, so `preview`,
`attachments`, and `boosted_author` describe the boosted post instead of an
empty shell. For older rows run `php scripts/ops/backfill-boosts.php` once;
unreachable objects are skipped and left for a later retry.

Rows in the timeline are not unread and are not counted by the inbox badge.
`POST /ap/inbox/delete` with an item id hides a timeline entry as well.

The timeline response also includes `latest_id` (newest stored timeline row) for
the panel poller.

### Reactions, threads and live status

```
POST /ap/react
uri=https://remote.example/notes/1&action=like|unlike|boost|unboost|bookmark|unbookmark
Cookie: PHPSESSID=...

GET /ap/thread?uri=https://remote.example/notes/1
GET /ap/status
```

`/ap/react` stores local `LocalAction` state for a remote object. `like` and
`boost` send signed Like/Announce activities through the normal delivery queue
(Undo removes them); `bookmark` stays local. The response rounds-trip the three
state flags (`viewer_liked`, `viewer_boosted`, `viewer_bookmarked`), which are
also attached to every timeline/inbox item.

`/ap/thread` returns `{ focus, ancestors, replies }` built from stored local
posts and inbox rows; missing remote ancestors are fetched once with the normal
SSRF guard and cache. `/ap/status` returns `{ unread, timeline_max_id,
inbox_max_id }` for the panel's 20-second poll and refresh indicator.

The panel timeline and inbox expose reply, like, boost, save (bookmark), thread,
hide and open on remote cards. Thread opens a native dialog with ancestors,
focus and stored replies, where the same reactions work.

### Moderation, inbox filters and composer help

`POST /ap/moderation` accepts `mute` / `unmute` (`actor_uri`,
`actor_handle`), `block` / `unblock` (`actor_uri`), and `domain_mute` /
`domain_unmute` / `domain_block` / `domain_unblock` (`domain`). Muted accounts
and domain mutes are filtered server-side before pagination; domain blocks
also drop matching inbox activities before signature verification and remove
follows from that domain. The panel keeps the same actions in a `more` menu on
each card and in the People tab moderation box.

`GET /ap/inbox?kind=mention|reply|like|boost|post|other` filters notifications
before grouping; the inbox toolbar exposes the same filter plus refresh.

The composer shows a visible reply target chip with a cancel button, suggests
handles and stored hashtags as you type (`GET /ap/suggest?q=@...|#...`) and
builds a thread with `add post`: each block is posted in sequence with
`in_reply_to` set to the previous Note id, sharing visibility and content
warning. Images attach to the first block.

### Followers and following

```
GET /ap/people
Cookie: PHPSESSID=...
```

Panel-oriented version of the two collections: readable handles resolved from
the stored actor documents instead of raw actor URIs. The matching `uri` is
what `POST /ap/action` accepts for `Unfollow`/`Block`, so no webfinger lookup is
needed.

```json
{
  "followers": [
    {
      "uri": "https://mastodon.social/ap/users/116530059523052419",
      "handle": "@ahmedhijazi@mastodon.social",
      "name": "Ahmed hijazi",
      "url": "https://mastodon.social/@ahmedhijazi"
    }
  ],
  "following": []
}
```

### Scripting example (cookie jar)

Session-authenticated requests need both the session cookie and a CSRF token.
Logging in rotates the CSRF token, so read it again after login (the panel page
exposes it as `const CSRF_TOKEN = "..."`). Send it in the `X-CSRF-Token` header
or as a `csrf_token` field.

```bash
BASE="https://example.com"
JAR="$(mktemp)"
HTML="$(mktemp)"

# 1. Get the login form and extract its CSRF token
curl -s -c "$JAR" -b "$JAR" "$BASE/sufi/" > "$HTML"
CSRF=$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$HTML" | head -n 1)

# 2. Log in (POSTs back to /sufi/ and rotates the CSRF token)
curl -fsS -o /dev/null -c "$JAR" -b "$JAR" \
  --data-urlencode "password=your-secret" \
  --data-urlencode "csrf_token=$CSRF" \
  "$BASE/sufi/"

# 3. Read the rotated CSRF token from the logged-in panel
curl -s -c "$JAR" -b "$JAR" "$BASE/sufi/" > "$HTML"
CSRF=$(sed -n 's/.*CSRF_TOKEN = "\([^"]*\)".*/\1/p' "$HTML" | head -n 1)

# 4. Create a post using the session cookie + CSRF header
curl -fsS -b "$JAR" -H "X-CSRF-Token: $CSRF" \
  --data-urlencode "content=Hello from a script" \
  "$BASE/ap/post"

rm -f "$JAR" "$HTML"
```

## ActivityPub endpoints (for remote servers)

These are called automatically by other fediverse servers. You don't call them directly.

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/.well-known/webfinger` | Discovery: maps `@alice@example.com` to actor URL |
| `GET` | `/.well-known/host-meta` | Discovery: XML pointer to WebFinger |
| `GET` | `/ap/actor` | Your ActivityPub profile + public key |
| `POST` | `/ap/inbox` | Receives Follow, Undo, and other activities |
| `GET` | `/ap/outbox` | Paginated `OrderedCollection` of public posts; pages via `?page=true&max_id=` |
| `GET` | `/ap/followers` | Paginated collection of actor URIs following you |
| `GET` | `/ap/following` | Paginated collection of actor URIs you follow |
| `GET` | `/ap/likes` | Objects you have liked |
| `GET` | `/ap/thread?uri=...` | Panel thread payload: focus, ancestors and stored replies |
| `GET` | `/ap/status` | Panel unread count and newest inbox/timeline ids for polling |
| `POST` | `/ap/react` | Panel like/unlike, boost/unboost and bookmark/unbookmark on a remote object |
| `GET` | `/ap/post/{guid}` | A single Note object (public/unlisted; `private` requires a panel session) |
| `/ap/moderation` | `GET` lists account mutes and domain rules; `POST` mutes/blocks actors or domains |
| `/ap/suggest?q=...` | Panel autocomplete for account handles and stored hashtags |
| `/ap/drafts` | `GET` lists drafts; `POST` saves (`action=save`) or deletes (`action=delete`) composer drafts |
| `/ap/media-library` | `GET` lists uploaded images/audio/video with size, date and reference count |
| `GET` | `/ap/media/{file}` | Uploaded images referenced by posts |
| `GET` | `/ap/nodeinfo` | NodeInfo 2.1 document (software, post count) |
| `GET` | `/.well-known/nodeinfo` | Discovery link for the NodeInfo document |
| `GET` | `/tags/{tag}` | Simple HTML page listing your posts that use a hashtag |
| `GET` | `/ap/follow?uri={uri}` | Remote follow redirect for Mastodon's subscribe flow |
| `GET` | `/authorize_interaction?uri={target}` | Mastodon-compatible follow handoff: confirm page for the target (profile URL or `@user@host`); the POST sends a signed Follow and lands on the people tab. Unauthenticated visitors log in first and return here |
| `GET` | `/@alice` | HTML profile page |

---

## Troubleshooting

**WebFinger returns 404**

The rewrite rules aren't reaching SUFI. Check that `mod_rewrite` is enabled and that the rules in `.htaccess` or the VirtualHost are in effect. On Apache, `AllowOverride All` must be set for the document root directory.

**"Actor not found" in Mastodon when searching `@alice@example.com`**

1. Confirm WebFinger returns valid JSON:
   ```bash
   curl "https://example.com/.well-known/webfinger?resource=acct:alice@example.com"
   ```
2. Confirm the `self` link in WebFinger matches the actor's `id`:
   - WebFinger `links[rel=self].href` must equal Actor `id`
   - Both should be `https://example.com/ap/actor`

**Follow requests arrive but SUFI doesn't Accept**

Check `sys/logs/` for signature verification failures. Common causes:
- Clock skew beyond `$signature_max_skew` (default 300s) between servers (fix with NTP)
- RFC 9421 request has neither a signed `date` component nor `created`/`expires` params, or its `created`/`expires` are stale (security log reason `UnsignedDate`, `CreatedDrift` or `SignatureExpired`)
- Wrong private key (public key in DB doesn't match private key in `sys/private.pem`)
- SUFI can't reach the remote server (outbound HTTP blocked)

**Verify key pair matches:**
```bash
# These two fingerprints must match
openssl rsa -in sys/private.pem -pubout | openssl pkey -pubin -outform DER | openssl dgst -sha256
sqlite3 sys/sufi.sqlite "SELECT public_key FROM Actor LIMIT 1" | openssl pkey -pubin -outform DER | openssl dgst -sha256
```

**Posts aren't appearing on Mastodon**

1. Check you have followers: `sqlite3 sys/sufi.sqlite "SELECT actor_uri FROM Follower;"`
2. Outbound HTTP must work from your server · some shared hosts block it. Test:
   ```bash
   php -r "echo file_get_contents('https://mastodon.social/.well-known/nodeinfo');"
   ```

**Reset the database**

```bash
rm sys/sufi.sqlite
# Re-insert Actor row (step 5 above)
```

---

## Security notes

- `sys/` is blocked from direct web access via `.htaccess` and the Nginx/Apache configs
- `scripts/`, `tests/`, `docs/`, `deploy/` and `templates/` are blocked as well; only `fonts/` is served as a static directory
- The private key (`sys/private.pem`) and database (`sys/sufi.sqlite`) are inside `sys/` and therefore protected
- Never commit `sys/private.pem` or `sys/sufi.sqlite` to version control · add them to `.gitignore`
- The `password` in `config.php` is compared in constant time. Use a long random value, or better a bcrypt/argon hash · an empty password is rejected. Panel login and password-authenticated API calls share a per-IP attempt limit, and the public inbox is rate-limited per IP as well
- Browser-based requests use a session cookie protected by a CSRF token; script/API clients authenticate with the password in the request body
- Every activity posted to the inbox is signature-checked before it is stored or acted on: unsigned, tampered, or wrong-key deliveries get HTTP 401. Legacy signatures must cover the request target, host, date and body digest; RFC 9421 signatures must cover request target, host/authority and body digest and carry freshness via a signed `date` or `created`/`expires` params. Both enforce `$signature_max_skew` (default 300s), so an old signature cannot be replayed with a new date or endpoint. Verified activities with an `id` are deduplicated (`InboxSeen` table): a replay still gets HTTP 202 but is not stored again and does not repeat side effects. An activity's `published` date is never used to reject delayed delivery
- Incoming `Create` and `Announce` activities are stored as inbox items, `Like`s also land in the likes collection, `Follow`/`Undo` update followers. Everything else is accepted and ignored · SUFI is a publishing server, not a reader
- The panel logs in by posting back to `/sufi/` itself, so it works without extra rewrite rules for `/sufi/login` or `/sufi/logout`
- Remote fetches are limited to HTTPS and public IPs with a 4s timeout, no redirects, and a short-lived cache. Outbound deliveries go through the same host guard with a 10s timeout. Inbox and key URLs come from remote actor documents, so this guard is what stops SUFI from being used as an SSRF proxy
- Failed signature checks and delivery failures append to a single rotated `sys/logs/security.log`, never one file per request
- Inbound `Update` of an actor refreshes its stored profile; `Move` transfers
  the follower/following entries to the new account
- After 10 failed deliveries the activity is dropped; if the inbox was
  unreachable or returned 410/5xx, the follower is removed as well (4xx on one
  activity is not treated as a dead server)
- Blocked actors are dropped before signature verification
- Panel login requires a CSRF token and is rate-limited per IP; sessions expire
  after `$session_lifetime` of inactivity; the panel sends CSP / nosniff /
  frame-deny headers
- Uploads are validated with `getimagesize()`, stored under `sys/uploads/` and
  served through `/ap/media/` · the directory itself is not web-accessible.
  Media URLs are protected by an unguessable random name, not by authentication:
  a private post's image is still readable by anyone who obtains its URL
- Public pages send a strict Content-Security-Policy (no scripts, same-origin
  fonts/images plus HTTPS media); the panel adds the inline script and
  same-origin `connect-src` it needs
- Profile edits are federated as an `Update` of the actor document, so
  followers see a new name, bio or avatar without waiting for a cache refresh
- Posts are stored as plain text and rendered to safe HTML (escaped, URL
  linkified, mentions/hashtags tagged, paragraphs preserved) when they go out
- The panel CSP allows same-origin and HTTPS images and media (an avatar or
  attachment may be hosted elsewhere), no scripts beyond its own inline panel
  code, and no framing; uploads are removed with their post and orphans are
  pruned after a day
- `$password` accepts a plain string or a bcrypt/argon hash; a hash is
  recommended (it survives a config leak)

---

## Updating your public key

Replace `sys/private.pem` with the new key. SUFI reads only `private.pem`; `sys/public.pem` is just an exported copy you can keep for reference and is never read.
The Actor row picks the new public key up on the next request; no SQL needed.
Followers get it the next time their server fetches your actor profile.

---

## Health check

```bash
php scripts/ops/health.php
```

Reports database integrity and schema version, delivery queue depth and stuck
items, post/follower counts, upload directory writability, free disk space and
recent `Delivery.Dropped` entries. Exits non-zero on problems and writes a
`Health.Failed` line to `sys/logs/security.log`, which is what the cron job
(and the deploy smoke check) rely on.

---

## Backups and restore

`scripts/ops/backup.sh` uses SQLite's `VACUUM INTO`, so it is safe to run while
the instance is live. Backups land in `sys/backups/` and the newest 14 are kept.

```bash
./scripts/ops/backup.sh                      # manual backup
SUFI_BACKUP_KEEP=30 ./scripts/ops/backup.sh  # keep more
```

Every backup is verified with `PRAGMA integrity_check` before it is kept.
The database is the only thing `backup.sh` copies · uploaded images in
`sys/uploads/` are not included, so archive that directory separately if you
care about keeping them.

Restore (refuses to run without `--yes`, verifies the backup first, keeps the
current database as `sys/sufi.sqlite.pre-restore-<stamp>`):

```bash
sudo systemctl stop php8.4-fpm
./scripts/ops/restore.sh sys/backups/sufi-<stamp>.sqlite --yes
sudo systemctl start php8.4-fpm
```

---

## Testing

The whole suite runs locally with PHP, OpenSSL, PHPStan and PHPCS on `PATH`:

```bash
./scripts/test.sh
```

The gate lints every source PHP file (`php -l`), runs PHPStan level 0 over `sys`,
`templates`, `scripts` and `index.php`, and runs PHPCS PSR-12 with `-n` over the
tracked PHP files (only long-line warnings remain). A missing PHPStan or PHPCS
exits 2 with the install hint and `gate: unverified`.

It builds two throwaway instances in a temp directory (one at the domain root,
one under `/sufi`), starts a fake remote server, exercises discovery, posting,
panel login/CSRF, inbox signature checks and federation delivery, then deletes
everything. Your real `sys/` directory is never touched.

To watch the sandbox instead of deleting it: `SUFI_TEST_KEEP=1 ./scripts/test.sh`.
It prints the directory path; start the instances with `php -S` if you want to
poke at them by hand.

---

## License

MIT
