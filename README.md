# Post Mirror

A WordPress plugin that takes LinkedIn post batches from Make and imports them
as Pending Review posts, with no separate server. It imports complete posts in
small saved steps: download one image, resolve one link, or create the post.

## Requirements

- WordPress 6.9 or newer, with PHP 8.1 or newer.
- Single-site WordPress installations. Multisite is not supported.
- No extra PHP extensions or Composer dependencies beyond WordPress's own
  requirements.

## Install and connect Make

1. Copy `plugin/post-mirror/` into `wp-content/plugins/post-mirror/` and
   activate **Post Mirror** in Plugins. No WP-CLI is needed.
2. Open **Settings > Post Mirror** and fill in:
   - **Organisation**: the LinkedIn organisation number, or the full
     `urn:li:organization:<number>` URN.
   - **Author**: the WordPress user that imported posts belong to.
   - **Category** and **Tag**: optional terms applied to every imported post.
   - **Trailing people**: whether to keep trailing paragraphs that only tag
     people. Off by default.

   Until a valid organisation and an existing author are saved, **Prepare**
   answers HTTP 503 with an error naming what is missing and saves nothing.
   The **Settings** tab and the administrator notice show the same message.
3. In **Make token**, press **Create a new token** and copy the value shown.
   It is displayed once, uncached, in the response to that button press. Only
   a one-way hash of the token is stored (`wp_fast_hash()`), and reloading the
   page does not create another token. Creating a new token stops the old token
   from working immediately.
4. Copy the **Prepare** and **Images** addresses into Make. Send the token as
   `Authorization: Bearer <token>`. Some hosts drop the `Authorization` header
   before PHP sees it, so the same token is also accepted in
   `X-Post-Mirror-Token`.
   The two Make scenarios are in [`make/`](make/) and
   [docs/make.md](docs/make.md) explains how to import and connect them.
5. Open **Tools > Site Health** and check that **Your site can perform
   loopback requests** passes. The plugin starts work through WP-Cron's
   loopback request to `wp-cron.php`, which tests the same thing.

The plugin schedules its next step as a single WP-Cron event (`pmir_worker`)
and calls WordPress's `spawn_cron()` to start a non-blocking loopback request
to `wp-cron.php`. When any WP-Cron run ends and `pmir_worker` is due, the plugin
sends one non-blocking request to `wp-cron.php` on `shutdown`, after the cron
lock is released. The next round then starts without a visitor, also when
another plugin's job was running; this works with `DISABLE_WP_CRON` too. Each Prepare or Images request from Make also runs one
bounded round inline after saving its data, within the same round limit,
so sites that cannot reach themselves still finish. Retry, Retry all and bulk
Retry in wp-admin only schedule the work and return without waiting. A
`pmir_tick` WP-Cron event runs every minute as a final safety net, and with
`DISABLE_WP_CRON` a system cron can run `wp-cron.php` instead. An administrator
notice appears in wp-admin when posts are ready for more than 15 minutes with no
worker run, when a post has failed or is blocked, and when a pending post has not
moved for 48 hours, with what it waits for. `/status` reports the same. Site
Health also says when posts wait and Make has not contacted the site for 48
hours.

### Make requests

- `POST /wp-json/post-mirror/v1/prepare` accepts the LinkedIn batch posts
  response. It stores eligible posts, their images and their link steps, and
  returns `accepted`, `duplicates`, `skipped`, `rejected`, `not_found`,
  `image_batches` and `post_batches`. Each image batch is a `List(...)` of
  LinkedIn image IDs that Make should ask LinkedIn about. Each post batch in
  `post_batches` holds requested post IDs for the recovery scenario, whether a
  person asked or LinkedIn answered 429 or 5xx for the post.
- `POST /wp-json/post-mirror/v1/images` accepts the LinkedIn batch images
  response with download addresses. It returns `supplied_references`,
  `unavailable_images` and `rejected`.
- `GET /wp-json/post-mirror/v1/status` returns queue `counts`,
  `images_waiting`, `problems`, `last_run`, `last_asked`, `health`, `rejected`,
  `skipped_reshares` and `requests` (each request has `urn`, `requested_at` and
  `requested_by`: `person` or `automatic`).

Prepare and Images require `Content-Type: application/json` (415 otherwise),
valid JSON (400 otherwise) and a body of at most 4 MB (413 otherwise). They
refuse malformed request fields with a 400 and a plain explanation.

Work runs in saved steps, in rounds of at most about 25 seconds. A step starts only
when its longest wait fits in the time left, and the first step of a round
always starts so a slow site never stops making progress. Image downloads
time out after at most 20 seconds, never later than the round's end. Every step
is committed before the next one starts, so a request killed at any point costs
one step and creates no duplicate.

## Post Mirror page

**Settings > Post Mirror** is one page with three tabs: **Settings**,
**Not imported** and **Reconcile**. It is available to administrators with
`manage_options`. Every form has a nonce and all output is escaped.

- **Settings** saves the organisation, author, optional category and tag, and
  the trailing people choice. Invalid values are reported without saving.
- **Make token** creates a new token and shows it once.
- **Addresses for Make** shows the Prepare, Images and Status addresses using
  the site's configured scheme.
- **Status** shows queue counts, the number of posts seen, the last worker run
  and the last time work was asked for, with a link to Site Health.
- The **Not imported** tab under **Settings > Post Mirror** shows one list at a time,
  chosen with `WP_List_Table` views that carry counts: **Failed and blocked**,
  **Skipped**, **Rejected** and **Requested**. Each is a paged, sortable,
  searchable table. The first
  three show the reason and the first and last sightings. Failed and blocked posts have a
  **Retry** link, a **Retry selected** bulk action and a **Retry all failed and
  blocked posts** button; retrying resets attempts, errors and image
  unavailable counts. Skipped posts have a **Fetch** link and bulk fetch
  action, and skipped reshares also link to the post on LinkedIn. The
  **Skipped** list includes skipped reshares, and its search also looks in the
  reason. **Requested**
  shows the post, whether a **Person** or an **Automatic** retry asked, and
  when, with a **Fetch** link and **Fetch selected** bulk action. Each list shows
  20 rows per page and page in SQL, so 2,000 posts do not slow the page down.
- **Fetch a post** sits at the top of the **Not imported** tab in every view. It
  takes a post's URN (`urn:li:share:...` or `urn:li:ugcPost:...`) or its
  LinkedIn address and asks Make to collect it on its next recovery run. An
  `activity` number is refused with a note saying where to find the post URN. A
  **Fetch** link sits beside each post in the skipped, rejected, requested and
  reconcile lists, and those lists have a **Fetch selected** bulk action.
- The **Reconcile** tab under **Settings > Post Mirror** compares the import
  queue with WordPress and changes nothing. It shows one of three differences
  at a time, chosen with views that carry counts: posts missing from WordPress,
  in the trash, and whose WordPress ID now belongs to another source. When
  earlier imports are not in the queue, one sentence gives how many; they are
  recognised before every import and will not be imported again. A **Fetch**
  link beside a post asks Make for it again.
- **Site Health** (`Tools > Site Health`) adds eleven Post Mirror tests:
  organisation, author, category, tag, Make token, uploads directory, queue
  tables, link lookups, HTTPS, WP-Cron and the last contact from Make.
  WordPress's own loopback test covers reaching the site. Site Health's debug
  information section shows the same Post Mirror facts without the token or
  its hash. If the site address uses HTTP outside local development, Site
  Health and the **Settings** tab warn that the Make token can be read on the way
  and to switch to HTTPS; requests are still accepted because reverse proxies
  often terminate HTTPS in front of an HTTP WordPress address.

All tabs and actions require `manage_options`, and every form and bulk action
uses a nonce.

## What gets imported

Each accepted post is saved as a draft and then left **Pending Review** under the
configured author. Its publication date comes from LinkedIn. Images are
imported into the Media Library in order with their alt text; the first is the
featured image. The post ends with a LinkedIn attribution paragraph.

### Text and blocks

Imported posts keep LinkedIn's paragraphs, line breaks, emoji and Unicode
text. Titles use the first line, join a short opening line with a descriptive
next line, and are limited to 100 characters. Trailing paragraphs that only
tag people are left out unless the setting says to keep them. Organisation
mentions link to LinkedIn; personal mentions are rendered as plain names.
Square brackets are escaped so imported text cannot become a WordPress
shortcode. Link punctuation is cleaned up, and standalone YouTube links become
native embed blocks.

### Links and page titles

Tracking parameters (`utm_*`, `fbclid`, `gclid`, `dclid`, `msclkid`, `mc_cid`,
`mc_eid`) are removed from imported links. `www.` links get an `https://`
scheme. A `lnkd.in` link is expanded by following redirects and LinkedIn's
interstitial pages one request at a time: the short-link steps stop at each
`Location` header, and only the destination page follows redirects for its
title. The final page's first `<h1>`, then `og:title`, then `<title>` becomes
the link text; error and access-gate titles fall back to the destination
address. The page parser uses WordPress's `WP_HTML_Tag_Processor`, skips inline
`<svg>` subtrees, and handles entity decoding, comments, raw
`<script>`/`<style>` text and cut-off markup.

Each link lookup is saved as its own worker step, so a slow page cannot use up
a request. A lookup that fails to resolve keeps the shortened link; when the
destination page answers 403, takes too long or is not HTML, the destination
address becomes the link text. A link lookup never fails the import. Every
request goes through `wp_safe_remote_get()` when WordPress can tell public
addresses from internal ones; it refuses private, loopback and link-local
addresses, including after each redirect, and only `http`/`https` addresses on
the default port without credentials are passed to it. On WordPress versions
that cannot make that check, link lookups are off: shortened links keep their
written form and page titles are not fetched, and Site Health says an update
turns lookups on. Requests are limited to 5 seconds each, 30 seconds of lookup
time per post (waiting between steps does not count, while a lookup stopped by
a killed worker charges its timeout), 256,000 bytes for redirect and
interstitial reads, and 512,000 bytes for HTML pages. WordPress follows up to
five redirects per request; the plugin keeps its own steps for `lnkd.in` and
LinkedIn's `/safety/go` interstitial pages.

### Reshares and skipped posts

A public organisation reshare is imported when its own visible text is 200
characters or more. Its title starts with `Reshare: ` and a note at the top
tells the editor to remove the prefix and note before publishing. Shorter
reshares, posts from another author, and posts that are no longer public and
published are skipped. A person's request imports a short reshare; an
automatic request does not.

Skipped and rejected posts are recorded with their reason and first and last
sightings. A post that was skipped or rejected is removed from that list and
imported when it later becomes eligible. Posts LinkedIn reports as missing
(404) are not recorded as seen.

### Failures and retries

A failing step is tried up to five times with a growing delay between attempts.
A download that is refused asks Make for a fresh image address before retrying.
A download cut short because the round ran out of time keeps its image address
and counts as one attempt.
A missing image status, 429 or 5xx answer is treated as temporary: the post
waits and retries later without counting towards blocking. A post whose
Prepare answer is 429 or 5xx becomes an automatic request and stays visible
with its reason until it arrives; a post with no status at all stays rejected.
Images answered only in LinkedIn's error map are handled like other unavailable
results and listed in the response. If LinkedIn keeps reporting an image as
unavailable three times, the post is marked blocked. Signed query strings are
redacted from stored error messages. Administrators can see the reason and
retry a failed or blocked post from the **Not imported** tab under **Settings >
Post Mirror**.

### Get one post again

On the **Not imported** tab under **Settings > Post Mirror**, above the list,
enter a post's URN (`urn:li:share:...` or `urn:li:ugcPost:...`) or its LinkedIn
address and press **Fetch post**. A **Fetch** link appears beside each post in
the skipped, rejected, requested and reconcile lists; failed and blocked posts
have a **Retry** link instead. After a fetch, the page returns to the tab and
view it came from with the result shown. An activity
number cannot be used; open the post
on LinkedIn and copy its address or URN instead, or find the URN in the
`Watch organization posts` output in Make.

Fetching records a person's request for the next recovery run. A post that is
already queued is refused, a failed or blocked post
must be retried first, and an imported post is only requested again when its
WordPress post is gone, in the trash, or no longer carries its source metadata.
The result says which of these applies. A requested post arrives with the next
recovery run, or at once with **Run once** in Make.

A request is made by a person or recorded automatically when LinkedIn answers
429 or 5xx for a post. A person's request replaces an automatic one, never the
reverse. A person's request imports a short reshare that would otherwise be
skipped and replaces a post that is already imported; an automatic request
does neither.

A request ends when the post arrives, is skipped, is rejected for a lasting
reason, or is reported as not found. It also ends when LinkedIn has answered 429
or 5xx for the post 14 times; the post stays in the **Rejected** list, where you
can fetch it again. Each Prepare answer holds at most 200 requests, oldest first,
and a post that fails again moves behind the rest. The
**Requested** list shows whether a person or an automatic retry asked.

### Posts already on the site

Before creating a post, the plugin looks for an existing copy by source
metadata. If no post has that metadata, it looks for an interrupted draft of
this import: a draft by the configured author with the reserved placeholder
slug. No other post counts as an import, whatever its text or slug says. If
more than one post matches, the import stops with a clear error instead of
picking one. Only a draft the importer can prove it started is changed;
everything else is left alone. A finished post is recognised before any image
or link is fetched, so importing it again creates no new attachments. A configured category or tag that no longer exists is
reported as an error with a reason. An image upload or draft left half-saved by
a killed request is recognised on retry by its unique attachment title or
placeholder slug; missing metadata and image sizes are filled in and the
existing row is finished instead of making a duplicate.

## Uninstall

Deleting the plugin removes its options, scheduled events, short-lived admin
transients and queue tables, including the `requests` table. Imported posts,
attachments and their files are left in place.

## Contributing

The [contributing guide](CONTRIBUTING.md) covers the development setup, the
formatting hook, every check and the test matrix. [SECURITY.md](SECURITY.md)
explains how to report a vulnerability. The [roadmap](docs/roadmap.md) says
where the project is going. Setting it up with an AI assistant? Point it to
[AGENTS.md](AGENTS.md).
