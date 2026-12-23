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
