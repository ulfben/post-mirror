# Security

## Report a vulnerability

Use [GitHub's private vulnerability reporting](https://github.com/ulfben/post-mirror/security/advisories/new).
Don't open a public issue, and don't include tokens or private addresses.

## The Make token

Make proves who it is with one token. The plugin stores only a one-way hash in
the WordPress options table (`wp_fast_hash()`). Someone who has the token can
add posts to the queue, and their images are saved in the Media Library before
the post is reviewed. WordPress serves uploads to anyone who knows the address
and through its REST API. Only images from LinkedIn's HTTPS image hosts are
accepted. The post itself waits under Pending Review, and the token cannot
publish it or log in to WordPress.

Create a token in **Settings > Post Mirror** under **Make token**. The value
is shown once. To replace it, press **Create a new token** there; the old
token stops working immediately. Update the connection in Make, choose it in
the HTTP modules, and delete the old connection. The token is sent with every
Make request: use HTTPS so it cannot be read on the way. When the site address
uses HTTP outside local development, Site Health and the **Settings** tab warn
that the token can be read on the way and to switch the site to HTTPS.

## In WordPress

- The plugin runs inside WordPress with the site's existing PHP user and
  database access. It does not run as root and needs no separate server or
  account.
- Only administrators with `manage_options` can open **Settings > Post Mirror**,
  its **Lists**, **Reconcile** and **Report** tabs, or change its settings. Every form,
  fetch button and bulk action has a nonce, and all output is escaped.
- The plugin has its own queue tables. It does not read or change other
  plugins' data.
- The plugin exposes only the Prepare, Images and Status endpoints. Its worker
  runs in-process from WP-Cron or an inline pass and has no HTTP endpoint or
  separate key. A MySQL lock keeps two workers from running at once.
- Uninstalling the plugin removes its options, scheduled events, short-lived
  transients and queue tables. Imported posts, attachments and their files
  stay.

## Content from LinkedIn

Posts, links and page titles come from outside and are not trusted:

- Text and attributes are escaped, and square brackets are encoded so they
  cannot become WordPress shortcodes.
- Images are downloaded only from LinkedIn's HTTPS image hosts, with redirects
  refused, up to 25 MB each. The file type must be JPEG, PNG, GIF, WebP or
  AVIF.
- When WordPress can tell public addresses from internal ones, page titles and
  shortened links are fetched through `wp_safe_remote_get()`, which refuses
  private, loopback, link-local and other reserved IP addresses and validates
  every redirect the same way. Only `http`/`https` addresses on the default
  port without credentials are passed to it. On WordPress versions that cannot
  make that check, link lookups are off: shortened links keep their written
  form and no page is fetched. Each request has a 5-second timeout, each post
  has a 30-second lookup budget, and redirects and pages have byte limits. A
  refused or failed short-link request keeps the shortened link; a destination
  page that cannot be read keeps the destination address as its label. A link
  lookup never fails the import.

The wording of a page title is still up to whoever owns the page. Read each
post before you publish it.
