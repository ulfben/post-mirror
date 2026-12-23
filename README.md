# Post Mirror

A WordPress plugin that takes LinkedIn post batches from Make and imports them
as Pending Review posts, with no separate server. It speaks the same requests
as `linkedin-wordpress-mirror` and imports complete posts in small saved steps:
download one image, resolve one link, or create the post.

## Requirements

- WordPress with PHP 8.1 or newer.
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
   The settings page and the administrator notice show the same message.
3. In **Make token**, press **Create a new token** and copy the value shown.
   It is displayed once, uncached, in the response to that button press. Only
   its SHA-256 hash is stored, and reloading the page does not create another
   token. Creating a new token stops the old token from working immediately.
4. Copy the **Prepare** and **Images** addresses into Make. Send the token as
   `Authorization: Bearer <token>`. Some hosts drop the `Authorization` header
   before PHP sees it, so the same token is also accepted in
   `X-Post-Mirror-Token`.
5. Press **Check the site can reach itself**. The result says in plain words
   whether the site answered its own status address. A 401 is expected because
   the check sends no token.

The plugin starts its own work with a request to itself. If that request is
blocked or times out, the next Prepare or Images request from Make does the
work inline after saving its data, within the same 15-second budget. WP-Cron
runs every minute as a final safety net. If posts are ready for more than 15
minutes with no worker run, a post has failed, or a post is blocked, an
administrator notice appears in wp-admin and `/status` reports the same
health information.

### Make requests

- `POST /wp-json/post-mirror/v1/prepare` accepts the LinkedIn batch posts
  response. It stores eligible posts, their images and their link steps, and
  returns `accepted`, `duplicates`, `skipped`, `rejected`, `not_found`,
  `image_batches` and `post_batches`. Each image batch is a `List(...)` of
  LinkedIn image IDs that Make should ask LinkedIn about.
- `POST /wp-json/post-mirror/v1/images` accepts the LinkedIn batch images
  response with download addresses. It returns `supplied_references`,
  `unavailable_images` and `rejected`.
- `GET /wp-json/post-mirror/v1/status` returns queue `counts`,
  `images_waiting`, `problems`, `last_run`, `last_asked`, `health`, `rejected`
  and `skipped_reshares`.
- `POST /wp-json/post-mirror/v1/work` is for the plugin's own worker request
  and is not called by Make.

Work runs in saved steps with a 15-second budget per worker request. Every step
is committed before the next one starts, so a request killed at any point costs
one step and creates no duplicate.

## Status page

**Settings > Post Mirror** is available to administrators with
`manage_options`. Every form has a nonce and all output is escaped.

- **Settings** saves the organisation, author, optional category and tag, and
  the trailing people choice. Invalid values are reported without saving.
- **Make token** creates a new token and shows it once.
- **Addresses for Make** shows the Prepare, Images and Status addresses using
  the site's configured scheme.
- **Self-reachability** checks the site's own status address and explains the
  result in plain words.
- **Status** shows queue counts, the last worker run and the last time work was
  asked for.
- **Posts that failed or are blocked** shows each post, state, attempt count
  and reason, with a **Retry** button that resets the job and starts a worker.
- **Skipped reshares** and **Rejected posts** show their reasons and first and
  last sightings; skipped reshares link to the post on LinkedIn.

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
shortcode. Link punctuation is handled the same way as the Python version, and
standalone YouTube links become native embed blocks.

### Links and page titles

Tracking parameters (`utm_*`, `fbclid`, `gclid`, `dclid`, `msclkid`, `mc_cid`,
`mc_eid`) are removed from imported links. `www.` links get an `https://`
scheme. A `lnkd.in` link is expanded by following redirects and LinkedIn's
interstitial pages one request at a time. The final page's first `<h1>`, then
`og:title`, then `<title>` becomes the link text; error and access-gate titles
fall back to the destination address. Pages are parsed like the Python
version's HTML parser, including single-quoted and unquoted attributes, entity
decoding, comments, raw `<script>`/`<style>` text and cut-off markup.

Each link lookup is saved as its own worker step, so a slow page cannot use up
a request. A lookup that fails keeps the shortened link and never fails the
import. Every address is checked before it is requested: only `http`/`https`,
ports 80 and 443, and public IP addresses are allowed. Requests are limited to
5 seconds each, 30 seconds of lookup time per post (waiting between steps does
not count, while a lookup stopped by a killed worker charges its timeout),
256,000 bytes for redirect and interstitial reads, and 512,000 bytes for HTML
pages. Each request is pinned to the checked addresses with cURL's
`CURLOPT_RESOLVE` for that request only, and the hook is removed afterwards. A
request that would not go through cURL is refused, so the shortened link is
kept instead of connecting to an unchecked address.

### Reshares and skipped posts

A public organisation reshare is imported when its own visible text is 200
characters or more. Its title starts with `Reshare: ` and a note at the top
tells the editor to remove the prefix and note before publishing. Shorter
reshares, posts from another author, and posts that are no longer public and
published are skipped.

Skipped and rejected posts are recorded with their reason and first and last
sightings. A post that was skipped or rejected is removed from that list and
imported when it later becomes eligible. Posts LinkedIn reports as missing
(404) are not recorded as seen.

### Failures and retries

A failing step is tried up to five times with a growing delay between attempts.
A download that is refused asks Make for a fresh image address before retrying.
A missing image status, 429 or 5xx answer is treated as temporary: the post
waits and retries later without counting towards blocking. Images answered only
in LinkedIn's error map are handled like other unavailable results and listed in
the response. If LinkedIn keeps reporting an image as unavailable three times,
the post is marked blocked. Signed query strings are redacted from stored error messages.
Administrators can see the reason and retry a failed or blocked post from the
settings page.

## Uninstall

Deleting the plugin removes its options, scheduled event, short-lived admin
transients and queue tables. Imported posts, attachments and their files are
left in place.

## Layout

- `plugin/post-mirror/`: the plugin.
  - `post-mirror.php`: bootstrap, constants and hook registration.
  - `includes/schema.php`: tables and stored schema version.
  - `includes/text.php`, `model.php`, `render.php`: LinkedIn text rules and
    rendering.
  - `includes/links.php`: shortened link resolution and public-address checks.
  - `includes/media.php`: image download and Media Library import.
  - `includes/post.php`: creating the WordPress post.
  - `includes/queue.php`: saved steps, the worker and health reporting.
  - `includes/rest.php`: REST endpoints and authentication.
  - `includes/admin.php`: settings, status page and administrative actions.
  - `uninstall.php`: removal of options, transients, cron and queue tables.
- `lab/`: a small WordPress with shared-host limits for local testing.
  `bash lab/setup.sh` starts it and writes generated secrets to `lab/.env`.
  Set `SITE_HOST`, `BIND_IP`, `LAB_PORT`, `LAB_TUNNEL_PORT` or
  `COMPOSE_PROJECT_NAME` to run it somewhere else.
- `tests/`: the automated checks. `tests/poc_test.py` drives the site as Make
  would: run a scenario by name, for example
  `python3 tests/poc_test.py contract parity expired bulk killed noloopback quiet`.
  `parity` needs `linkedin-wordpress-mirror` in `reference/` or
  `LWM_REFERENCE` pointing at a checkout. The other Python files cover text
  parity, links, link steps, reshares, work notices, schema upgrades, the admin
  page and uninstall.

## Development checks

The plugin's security sniffs (escaping, nonces, validated input, safe redirects
and prepared SQL) pass the WordPress coding standard in a container:

```sh
phpcs --standard=WordPress \
  --sniffs=WordPress.Security.EscapeOutput,WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput,WordPress.Security.SafeRedirect,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders \
  plugin/post-mirror
```
