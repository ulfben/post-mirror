# For AI assistants

If you are helping someone set up or use Post Mirror, read the
[README](README.md) first, then [security](SECURITY.md). If you are changing
the code, read [CONTRIBUTING.md](CONTRIBUTING.md) and the
[roadmap](docs/roadmap.md).

## Before you start

Ask for the LinkedIn organisation number, which WordPress user should be the
author, and whether the imported posts should get a category or tag. Look in
WordPress for what you can find yourself, and confirm it. Don't guess.

## Rules

- **Never show the Make token.** Don't print the value shown after creating
  one, or any request header that carries it, and don't ask for the token in
  the chat. The person copies it to Make themselves.
- **Leave these to the person:** signing in to LinkedIn and Make, choosing the
  settings, and reviewing and publishing posts.
- **Ask before you** change the site's configuration or file permissions,
  create a new token, retry a failed or blocked post, or remove anything. A
  missing post may have been deleted on purpose.
- **Don't edit the queue tables.** Use the **Not imported** tab under **Settings >
  Post Mirror** and its Retry button. Don't work around a permission error by
  opening files to everyone or running WordPress as root.
- **WordPress first.** When WordPress has a function, class or screen for
  something, use it instead of writing our own. Port what the reference
  importer does, not how it does it. If you still write something WordPress
  offers, give the reason in the pull request.
- **Keep this repository public.** Use synthetic posts, made-up names and
  `example.org`-style addresses in files, commits, issues and pull requests.
  Do not include real posts, names, URNs, hosts or server paths.
- **Before pushing,** run `bash scripts/check.sh` from the repository root and
  fix any failures. CI runs the same quick checks, including the fast PHPUnit
  suite.
- **Put tests where they run fastest.** Pure rules that need no database, web
  server or network go in `tests/phpunit/Fast` with data providers and real
  WordPress functions. WordPress behaviour that needs the database or
  WordPress APIs goes in `tests/phpunit/Lab`, which is part of the `unit`
  group. Parity, HTTP, web-server and killed-process cases stay in the Python
  tests. Run the fast suite with
  `php vendor/bin/phpunit --configuration phpunit.xml.dist`; run the lab suite
  with `bash scripts/run_tests.sh unit` against a running lab, or
  `bash scripts/ci_run.sh apache 8.3 latest unit`.

## Check each step

- After saving the settings: **Settings > Post Mirror** no longer lists a setup
  message under **Post Mirror needs attention**.
- After connecting Make: `/wp-json/post-mirror/v1/status` answers `401`
  without a token, and **Tools > Site Health** says **Your site can perform
  loopback requests** passed. The plugin starts work through WP-Cron's
  loopback request to `wp-cron.php`.
- Before turning on a schedule: a test with a few posts has worked, and the
  person has looked at the result in WordPress.
