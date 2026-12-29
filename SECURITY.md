# Security

## Report a vulnerability

Use [GitHub's private vulnerability reporting](https://github.com/ulfben/post-mirror/security/advisories/new).
Don't open a public issue, and don't include tokens or private addresses.

## The Make token

Make proves who it is with one token. The plugin stores only its SHA-256 hash
in the WordPress options table. Someone who has the token can add posts to the
queue; imported posts wait under Pending Review, and the token cannot publish
anything or log in to WordPress.

Create a token in **Settings > Post Mirror** under **Make token**. The value
is shown once. To replace it, press **Create a new token** there; the old
token stops working immediately. Update the connection in Make, choose it in
the HTTP modules, and delete the old connection.

## In WordPress

- The plugin runs inside WordPress with the site's existing PHP user and
  database access. It does not run as root and needs no separate server or
  account.
- Only administrators with `manage_options` can open **Settings > Post Mirror**,
  its Reconcile and Report pages, or change its settings. Every form, fetch
  button and bulk action has a nonce, and all output is escaped.
- The plugin has its own queue tables. It does not read or change other
  plugins' data.
- The plugin's worker request uses a separate per-site key, not the Make
  token.
- Uninstalling the plugin removes its options, scheduled event, short-lived
  transients and queue tables. Imported posts, attachments and their files
  stay.

## Content from LinkedIn

Posts, links and page titles come from outside and are not trusted:

- Text and attributes are escaped, and square brackets are encoded so they
  cannot become WordPress shortcodes.
- Images are downloaded only from LinkedIn's HTTPS image hosts, with redirects
  refused, up to 25 MB each. The file type must be JPEG, PNG, GIF, WebP or
  AVIF.
- Page titles are fetched only from public IP addresses, never from private,
  loopback or link-local addresses. Every address of the host is checked
  before the request, and the request is pinned to those addresses. Each
  request has a 5-second timeout, each post has a 30-second lookup budget, and
  redirects and pages have byte limits. A request that cannot be pinned is
  refused, and the shortened link is kept.
- The self-reachability check sends no token, so a 401 is the expected answer.

The wording of a page title is still up to whoever owns the page. Read each
post before you publish it.
