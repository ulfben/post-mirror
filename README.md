# Post Mirror

A WordPress plugin that takes LinkedIn post batches from Make and imports them
as Pending Review posts, with no separate server. It speaks the same requests
as `linkedin-wordpress-mirror` and imports complete posts in small saved
steps: download one image, resolve one link, or create the post.

## Requirements

- WordPress with PHP 8.1 or newer.
- No extra PHP extensions or Composer dependencies beyond WordPress's own
  requirements.

## Layout

- `plugin/post-mirror/`: the plugin.
- `lab/`: a private WordPress with shared-host limits (128 MB, 30 s, no shell
  functions). `bash lab/setup.sh` starts it; secrets go to `lab/.env`. Set
  `SITE_HOST`, `BIND_IP`, `LAB_PORT`, `LAB_TUNNEL_PORT` or
  `COMPOSE_PROJECT_NAME` to run it somewhere else. The defaults are the
  Tailscale address and port 8088.
- `tests/poc_test.py`: the end-to-end checks. Run a scenario by name, for
  example `python3 tests/poc_test.py contract parity expired bulk killed
  noloopback quiet`. `parity` needs `linkedin-wordpress-mirror` in
  `reference/` (or `LWM_REFERENCE` pointing at a checkout).
- `tests/parity_test.py`: renders synthetic posts through the Python reference
  and the plugin, with the same link-lookup stubs, and requires identical
  titles, blocks and featured images.

## Text and blocks

Imported posts keep LinkedIn's paragraphs, line breaks, emoji and Unicode
text. Titles use the first line, join a short opening line with a descriptive
next line, and are limited to 100 characters. Trailing paragraphs that only
tag people are left out unless the setting says to keep them. Organisation
mentions link to LinkedIn; personal mentions are rendered as plain names.
Square brackets are escaped so imported text cannot become a WordPress
shortcode. Link punctuation is handled the same way as the Python version,
and standalone YouTube links become native embed blocks.

Each image is imported into the Media Library in order, with its alt text; the
first is the featured image. The post ends with the LinkedIn attribution
paragraph.

## Links and page titles

Tracking parameters (`utm_*`, `fbclid`, `gclid`, `dclid`, `msclkid`,
`mc_cid`, `mc_eid`) are removed from imported links. `www.` links get an
`https://` scheme. A `lnkd.in` link is expanded by following redirects and
LinkedIn's interstitial pages one request at a time. The final page's first
`<h1>`, then `og:title`, then `<title>` becomes the link text; error and
access-gate titles fall back to the destination address.

Each link lookup is saved as its own worker step, so a slow page cannot use up
a request. A lookup that fails keeps the shortened link and never fails the
import. Every address is checked before it is requested: only `http`/`https`,
ports 80 and 443, and public IP addresses are allowed. Requests are limited
to 5 seconds each, 30 seconds per post, 256,000 bytes for redirect and
interstitial reads, and 512,000 bytes for HTML pages. WordPress's HTTP API
cannot pin a connection to the checked IP, so a hostname that changes address
between the check and the request is a known gap.

## Reshares and skipped posts

A public organization reshare is imported when its own visible text is 200
characters or more. Its title starts with `Reshare: ` and a note at the top
tells the editor to remove the prefix and note before publishing. Shorter
reshares, posts from another author, and posts that are no longer public and
published are skipped.

Skipped and rejected posts are recorded with their reason and first and last
sightings. A post that was skipped or rejected is removed from that list and
imported when it later becomes eligible. Posts LinkedIn reports as missing
(404) are not recorded as seen. `/status` lists rejected posts and skipped
reshares with their reasons and dates.
