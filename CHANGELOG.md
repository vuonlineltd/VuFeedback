# Changelog

## 2.0.8 — 2026-12-16

- **Fix:** element grabs painted a white backdrop behind a transparent
  section, so dark-mode white text and light-mode page colours lost contrast.
  The grab now paints the backgrounds that sit behind the clicked element.

## 2.0.7 — 2026-12-16

- **Clickable reply links and Loom previews.** URLs in a reply are links.
  A Loom share, embed or `/i/` link also shows the video title and thumbnail
  from Loom. The review page does the same.

## 2.0.6 — 2026-12-16

- **Pin files to the Vu CRM.** Files chosen with a new comment go on
  `amend.created` `data.files`. Files chosen with a reply go on that
  `amend.replied`. Files added later, or files that will not fit beside the
  element screenshot, go on `amend.attached`. The site still stores every
  allowed upload. SVG, Office, zip, video and anything the CRM would reject
  stay on the site and are left off the event. The pin list never returns a
  data URL.

## 2.0.5 — 2026-12-16

- **Fix:** pins stayed in document coordinates on a host that did not scroll with
  the page, so they drifted as you scrolled. They now sit on the clicked spot in
  the viewport and follow the element on scroll.

## 2.0.4 — 2026-12-16

- **Element grab on new pins.** When a reviewer clicks an element, VuFeedback hides
  its chrome, captures the visible part of that element, and (when the hub is on)
  sends it as `data.screenshot` on `amend.created`. JPEG is preferred and compressed
  under the CRM's 400000-byte image limit. If the grab fails or will not fit, the
  pin is still saved and sent with no screenshot. Replies, round-finished events
  and statuses are unchanged. The grab is not stored on the pin list.

## 2.0.3 — 2026-12-14

- **Fix:** activation called `vufb_db_get( 'vufeedback_pins' )` (via file import) which
  unserialized the entire comments option into PHP, and 2.0.2's WP-Cron migrate did
  the same on the next page load — both exhausted 128M. Existence checks no longer
  load the blob; automatic migrate is cancelled; existing sites keep option storage.

## 2.0.2 — 2026-12-14

- **Fix:** activation / admin load no longer migrates comments in-request (that still
  exhausted 128M during block registration on vudigital). Install only creates tables,
  turns off autoload on the comments option, and schedules a background batch migrate.
  Until batches finish the site keeps using the 1.5.0 option storage.

## 2.0.1 — 2026-12-14

- **Fix:** upgrading from 1.5.0 on 128M PHP memory could fatal during `init` while
  WordPress loaded blocks (migrate ran too early and held the whole comments option).
  Install/migrate now runs on activation, `admin_init` and the ajax API only, raises the
  admin memory limit, streams pins out of the option, and keeps serving the option until
  migrate finishes so a half-run cannot hide comments.

## 2.0.0 — 2026-12-14

- **Amend hub (WordPress).** When `VUFEEDBACK_HUB_URL`, `VUFEEDBACK_HUB_KEY` and
  `VUFEEDBACK_HUB_SECRET` are defined in `wp-config.php`, new comments, replies and
  "finished reviewing" go to the Vu CRM over a signed outbox. The CRM owns status; the
  on-page status control is hidden and Slack posting is switched off while the hub is
  connected. Without those defines the plugin works as before (Slack included).
- Comments on WordPress move from the `vufeedback_pins` option into custom tables
  (`wp_vufeedback_pins`, `_replies`, `_outbox`). Existing comments are copied across on
  upgrade with `hub_eligible` off so they are not sent to the CRM. Plain HTML sites are
  unchanged (still files in `data/`).
- Four statuses on WordPress: *with the team*, *needs your answer*, *done (please check)*,
  *won't do*. Reviewers can confirm a "done" pin looks right, and mark a page as finished
  reviewing. Inbound CRM updates arrive on `wp-json/vufeedback/v1/…` for users with the
  `vufeedback_sync` capability.

## 1.5.0 — 2026-10-16

- **New: Slack notifications (WordPress).** Paste a channel's Incoming Webhook URL into
  Settings > VuFeedback and new comments and replies get a nod in that channel. The first
  is posted straight away; anything in the next five minutes is posted as one summary
  ("Hugh added 12 more comments on /services/ and /faqs/"), so a busy review is a couple
  of messages, not thirty. "Save and send a test message" checks the connection.
- The webhook stays on the server: it is never printed on the settings page (only its
  last four characters), sent to the widget, the review page or the CSV. Only
  `https://hooks.slack.com/services/…` addresses are accepted.
- Reviewer text is posted as plain text: `<`, `>` and `&` are escaped, so a comment can't
  @channel, mention people or disguise a link. Links point at the page only, never a key;
  link previews are off. Comments made with the admin key are not posted (switchable).
- Posting never holds up or loses a comment: it happens after the save, without waiting
  for Slack. Summaries go out from WP-Cron, and from the next VuFeedback request if cron
  runs late.

## 1.4.1 — 2026-10-16

- **Fix:** CSV export wrote attachment links with the review page's folder in front of
  an already-complete address (`…/plugins/vufeedback/https://…`).
- **Security:** CSV attachment links no longer include the key. A CSV gets forwarded,
  and the admin key went with it. Open attachments from the review page, or add
  `&key=…` to a link.

## 1.4.0 — 2026-10-15

- **Fix:** on WP Engine, no comment could be saved by a reviewer: PHP requested
  directly from a plugin folder cannot write files there, logged in or not
  ("Failed: storage not writable"). On WordPress, settings and comments now live in
  the database (options `vufeedback_config`, `vufeedback_pins`), and the widget talks
  to WordPress through `admin-ajax.php?action=vufeedback&op=…` instead of
  `feedback.php`. File data from 1.2–1.3.2 is imported automatically, keys included.
  Plain HTML sites are unchanged (files in `./data`).
- **Security:** WP Engine was caching `feedback.php` responses for logged-out visitors
  for 10 minutes, overriding `Cache-Control: no-store` and ignoring the key, so a
  request with no key could be served the comment list. Every read now carries a unique
  value so no cache can reuse a response, and the WordPress route (admin-ajax) is never
  cached by hosts. `feedback.php` still works on WordPress for pages cached before 1.4:
  it loads WordPress and uses the same database storage.
- The save lock on WordPress is a database row, which holds across every server a host
  routes requests to.
- Attachments stay in `wp-content/uploads/vufeedback-<random>/files/`; the settings
  page warns separately if that folder can't be written.
- Deleting the plugin now removes its database options and attachment folder
  (`uninstall.php`), as the README always said it would.
- Review page accepts `?api=` (same site only) so it uses the WordPress route.

## 1.3.2 — 2026-10-15

- **Fix:** "Failed: storage not writable" on WP Engine, which makes plugin folders
  read-only to PHP. On WordPress, settings, comments and attachments now live in
  `wp-content/uploads/vufeedback-<random>/` (uploads is writable on every host). The
  folder name is random so it cannot be guessed, and it carries an Apache deny rule
  and an `index.php` on top of the guarded `.php` data files. Plain HTML sites keep
  using `./data`.
- Data in the plugin's own `data/` folder (1.3.0/1.3.1, or 1.2 `.json`) is copied
  across automatically on first use, keys included.
- The settings page shows where comments are kept.
- No database changes: VuFeedback has never used the database.

## 1.3.1 — 2026-10-15

- **Fix:** "Failed: lock" when saving a comment on hosts with network storage
  (WP Engine and other managed hosts). Saving no longer uses PHP's `flock()`, which
  fails on NFS: the lock is now a directory (atomic on any filesystem), and every save
  writes a temporary file and renames it into place, so files are never half-written.
- Errors now say what went wrong ("storage not writable", "busy, please try again")
  instead of "lock".
- Settings > VuFeedback runs a storage check on load and says plainly whether
  comments can be saved, and if not, why.

## 1.3.0 — 2026-10-15

Renamed from **Site Feedback** to **VuFeedback**; now its own repository.

- **Security:** settings and comments are now stored as `data/config.php` and
  `data/pins.php`, which return a blank page if requested directly. 1.2 stored them
  as `.json` and relied on `.htaccess`, which nginx ignores (Herd, WP Engine), so the
  admin key, every comment and the attachment names were publicly readable. Existing
  `.json` data is converted automatically on first use and the old files deleted.
- **Security:** removed the built-in fallback keys (the same two keys shipped with
  every copy). The endpoint now refuses all requests until keys are configured, and
  never accepts an empty key.
- `data/files/` gets an `index.php` so the folder can't be listed.
- WordPress: `Update URI: false`, so a wordpress.org plugin with the same slug can
  never be offered as an "update".
- WordPress: settings page is now Settings > VuFeedback.

## 1.2.0 — 2026-09-18

Attachments on comments and replies (images, PDFs, Office documents and more).

## 1.1.0

WordPress plugin wrapper and settings page.
