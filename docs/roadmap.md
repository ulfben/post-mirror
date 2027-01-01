# Roadmap

What Post Mirror is meant to be, the steps that got it here, and what comes
next. Only steps that change what the plugin does, or how far you can trust
it, are listed.

## What it is meant to be

A WordPress plugin that keeps an organisation's copy of what it has posted on
LinkedIn, on a website it controls, with no separate server. These decisions
follow from that, and new work is measured against them:

- **A person publishes.** Everything waits for review.
- **Finished posts are left alone.** Running an import again creates no
  duplicates and does not overwrite a post that is already Pending Review or
  published.
- **Nothing goes missing in silence.** A post that can't be imported is
  recorded with the reason, and one bad post can't stop the others.
- **Content from LinkedIn is untrusted.** It must not be able to run anything
  in WordPress, or make the site fetch internal addresses.
- **There is no separate server.** The plugin uses WordPress, PHP and MariaDB,
  with no extra service or runtime dependency.
- **Make sends the batches to WordPress.** The plugin's two Make blueprints
  work with any site address and keep the token out of the scenarios.

## How it is developed

AI models write most of the code. That makes these rules matter more:

- A person decides what gets built and merges every change.
- A fix comes with a test that fails without it.
- CI must pass before a merge, including an import into a real WordPress and
  MariaDB.
- The code is read before it is merged, not only tested, and by a different
  model than the one that wrote it.
- Every commit names the model that wrote it.

## Done

- [x] **Imports batches through Make.** The Prepare, Images and Status requests
      accept LinkedIn's batch shapes, refuse malformed and oversized input,
      and return `post_batches` for requested posts. The two Make blueprints
      cover acquisition and recovery, and are checked by CI.
- [x] **Complete posts wait for review.** Text, links, images, dates, featured
      images, alt text, YouTube embeds, reshares with 200 characters or more of
      their own text, and a LinkedIn attribution.
- [x] **Existing posts are recognised.** Source metadata identifies an import;
      if no post has it, an interrupted draft is found by its placeholder slug,
      draft status and the configured author. Ambiguity stops the import
      instead of guessing, and finished posts are left alone.
- [x] **Interrupted imports recover.** Work is saved in small steps, retries
      are bounded, a refused image download asks Make for a fresh address, and
      running an import again creates no duplicates or overwrites finished
      posts.
- [x] **One bad post can't stop the rest.** Failed, blocked, rejected and
      skipped posts are recorded with their reasons, and an administrator
      sees them on the **Not imported** tab under **Settings > Post Mirror**.
- [x] **The commands live in wp-admin.** Fetch by URN or LinkedIn address, a
      read-only **Reconcile** tab, retry-all, paged and
      sortable lists with bulk actions, and Post Mirror checks in WordPress's
      own Site Health.
- [x] **Imported text can't act on the site or the server.** Text is escaped
      and shortcodes are encoded, images are fetched only from LinkedIn's
      HTTPS hosts up to 25 MB, and page titles are fetched through WordPress's
      safe HTTP API, which refuses private addresses, with byte and time
      limits.
- [x] **The Post Mirror page explains what is happening.** Its three tabs hold
      settings, token, Make addresses, queue counts, fetch, failures with
      retry, the lists of posts that were not imported, and reconcile
      differences.
- [x] **WordPress's own tools are used first.** HTML parsing, safe HTTP
      requests, redirects, block serialization, WP-Cron, the Settings API,
      Site Health, fast token hashes and translation functions.
- [x] **Uninstall is clean.** Removing the plugin deletes its options, cron,
      transients and queue tables, and leaves imported posts and media alone.
- [x] **Every change is checked automatically.** Formatting on commit and in
      CI, PHPStan, WordPress security, database and internationalisation
      sniffs, PHPCompatibilityWP, ruff, mypy, shellcheck and actionlint.
      Plugin Check runs on the built zip in a clean WordPress, and the test
      matrix imports into a real WordPress and MariaDB on PHP 8.1 and 8.6,
      WordPress 6.9 and the newest release, with the coming release weekly and
      nginx with PHP-FPM.
- [x] **Make is documented.** `docs/make.md` covers the token, the two
      blueprints, testing with a small batch, scheduling and confidential data.
- [x] **Quality is enforced automatically.** CI limits complexity, requires
      types and measures coverage; one command runs every quick check, and
      nothing merges unless CI passes.
- [x] **An external review is worked through.** A model that had no part in the
      plugin reviewed all of it, and each finding was checked against the code
      before it was accepted. Database failures stop the batch or step, link
      lookups refuse internal addresses, worker rounds stay within shared
      hosting limits, an interrupted image upload leaves no duplicate, Site
      Health warns about stalled Make contact and missing HTTPS, nightly
      recovery collects requested and transiently failed posts, and request
      and queue code are simpler.

## Before 1.0

- [ ] **A trial on our own site.** The version to be released first imports
      real posts there for several nights.
- [ ] **A tagged release.** A changelog, and install and upgrade instructions
      that use the tag.

## Under consideration

Each of these needs a decision first.

- **Follow edits made on LinkedIn.** Today the first import is kept. Updating
  it must not overwrite an editor's work.
- **Import a post whose image is gone for good,** with a visible note in the
  draft. Today the post is blocked until someone looks at it.
- **Report content that is left out,** such as native videos and documents.
- **Reach more sites.** Try the plugin on inexpensive shared hosting, guide the
  first setup, and submit it to WordPress.org. Whether LinkedIn's terms allow
  this use has to be settled before a submission.
- **Support WordPress multisite.** Until then the plugin is for single sites.
