# Contributing

Thanks for taking a look. The [roadmap](docs/roadmap.md) says what the project
is meant to be and what comes next.

## Set up

You need PHP 8.1 or newer, Composer, Python 3.11 or newer, and Docker with
Compose. The plugin itself has no PHP extensions, Composer packages or
runtime dependencies beyond WordPress.

```sh
python3 -m venv .venv
. .venv/bin/activate        # Windows: .venv\Scripts\activate
python -m pip install -r requirements-dev.txt
composer install
python3 scripts/install_hooks.py   # Windows: python scripts/install_hooks.py
```

The last command installs a `pre-commit` hook that formats staged PHP and
Python files. It formats the version in the index, so a file that is only
partly staged keeps its unstaged part out of the commit, and it works on Linux
and on Windows with Git for Windows. The `pre-commit` tool's own fixers roll
back a partly staged file, which is why this hook is used instead.

`composer.lock` and `requirements-dev.txt` are committed. Update them when you
change a development dependency.

## Local checks

Run this from the root of the repository before pushing. CI calls the same
script, so local and CI checks cannot differ.

```sh
bash scripts/check.sh
```

It runs the independent checks at the same time, always runs all of them,
prints one line for each that passes and the full output only for those that
fail, and exits 1 if any failed. A missing tool is a failure that says how to
install it. The PHP tools and Composer run with local PHP 8.1 or newer, else
in Docker. The checks are:

- `composer validate --strict` and `composer audit`.
- PHP-CS-Fixer, PHPStan, PHPCS and PHPUnit.
- `ruff format --check .`, `ruff check .`, `mypy`, `shellcheck` and
  `actionlint`.
- The plugin zip build and check.

- **PHP-CS-Fixer** uses PER-CS, four-space indentation and short arrays.
- **PHPStan** runs at level 8 with the WordPress stubs, the strict rules and a
  cognitive complexity limit of 15 per function. There is no baseline file and
  unused ignores fail: fix each finding, or write an ignore in place with a
  comment that gives the reason. `strictRules.uselessCast` is off because the
  WordPress stubs describe ideal types while database rows, options and
  filters can return anything, so casts on them stay.
- **PHPCS** checks the WordPress security, database and internationalisation
  sniffs and PHPCompatibilityWP for PHP 8.1 and newer. Layout rules are left
  to PHP-CS-Fixer.
- **PHPUnit** runs the fast suite in `tests/phpunit/Fast` with the real
  WordPress functions and no database. It takes about a second once WordPress
  is cached. `bash scripts/install_wordpress.sh` downloads the newest WordPress
  into `.wp-cache/`; set `PMIR_WORDPRESS_DIR` to an existing WordPress
  directory, or `PMIR_WORDPRESS_URL` to another archive. Run it alone with
  `php vendor/bin/phpunit --configuration phpunit.xml.dist`.
- **PHP syntax** is checked with `php -l` on every PHP version CI tests:
  8.1, 8.2, 8.3, 8.4, 8.5 and 8.6. Run `bash scripts/check_php.sh` to check
  all six, or pass versions to check only those.
- **The plugin zip** is built from `plugin/post-mirror` and checked to contain
  the plugin and nothing else. After `scripts/check.sh` has built the zip,
  `bash scripts/check_plugin.sh` installs it in a clean WordPress, checks that
  the status endpoint answers 401 without a token, and runs the official
  Plugin Check on the installed plugin. It fails on any error or warning. The
  clean WordPress uses `127.0.0.1:8092`; set `CLEAN_PORT` to change it.
- **Secret scan** CI also runs gitleaks over the whole git history with a
  pinned release whose checksum is verified.

## Tests

The tests use synthetic LinkedIn data. They need no accounts, tokens or
network access to LinkedIn. `db_errors_test.py` breaks each queue write and
deciding read in turn, then forces a real deadlock and a lost connection
with a second database connection.

The PHPUnit suites cover the rules that do not need a browser:

- `tests/phpunit/Fast` checks text and titles, post parsing, rendering, links
  and page titles, image answers and addresses, LinkedIn result
  classification, and the rules for finding existing posts. Each case decides
  something from its input without a database, web server or network. Most
  use data providers, and the tests load the real WordPress functions without
  mocking them. Run them with
  `php vendor/bin/phpunit --configuration phpunit.xml.dist`.
- `tests/phpunit/Lab` checks post and media lookup against a real WordPress
  database and Media Library. It is part of the `unit` group and runs inside
  the lab's `cli` container.

Put a pure decision in the fast suite, and WordPress behaviour that needs the
database or WordPress APIs in the lab suite. Parity, HTTP, web-server,
killed-process and link-budget cases stay in the Python tests, so a pure case
is checked in one place.

The parity tests compare the plugin with `linkedin-wordpress-mirror` at tag
`v1.0.0`. Clone it once:

```sh
git clone --depth 1 --branch v1.0.0 https://github.com/ulfben/linkedin-wordpress-mirror.git /tmp/lwm-reference
export LWM_REFERENCE=/tmp/lwm-reference
```

`scripts/ci_run.sh` starts a fresh WordPress and MariaDB for one combination
and removes them afterwards. `scripts/run_tests.sh` runs one group of tests:

```sh
bash scripts/ci_run.sh apache 8.3 latest all
bash scripts/ci_run.sh apache 8.1 latest admin
bash scripts/ci_run.sh nginx 8.3 latest import
```

The groups are `unit` (the database-backed PHPUnit suite, parity, links,
images, link steps, link budget, reshares, post lookup rules, request
validation, commands and Site Health, schema, uninstall, database errors,
time limits, interrupted imports and the Make blueprints), `admin` (the admin
page, its commands and the worker), `make` (Make scenario replays, then the
fast import scenarios), `bulk` (three posts with 21 images), `killed` (workers
killed during an import) and `import` (the `contract` and `expired` scenarios
alone, for a quick check). `all` runs every group except `import`, whose
scenarios are in `make`.

`scripts/select_wordpress.py` chooses the WordPress release. `latest` is the
newest stable release, `6.9` is the oldest supported line, and `coming` is the
next beta, release candidate or nightly.

CI runs the quick checks first: `scripts/check.sh` (which includes the fast
PHPUnit suite), the fast PHPUnit suite on PHP 8.1 and 8.6, PHP syntax on PHP
8.1 to 8.6, and the gitleaks secret scan. The PHP 8.1 PHPUnit job uses PCOV
and `scripts/print_coverage.py` prints statement coverage for the fast suite
and the files it covers, not for the whole plugin; there is no required
percentage. The jobs that start WordPress wait for the quick
checks.
A pull request, or a manual run, tests the groups in `all` on two pairs: PHP 8.1
with WordPress 6.9, the oldest we support, and PHP 8.6 with the newest
WordPress. It also runs `import` on nginx with PHP-FPM and PHP 8.3, and Plugin
Check. A push to `main` runs only the quick checks. Every week, PHP 8.1 and 8.6 are tested in
every combination with WordPress 6.9, the newest and the coming version, and
`import` runs on PHP 8.2 to 8.5 and on nginx, with `composer audit` and the fast
PHPUnit suite on PHP 8.1 and 8.6. A fault that needs an old PHP and a new
WordPress, or the reverse, can therefore first show up there. A selected test
group that cannot run fails; it is never skipped.
GitHub turns the weekly schedule off after 60 days without activity; turn it
on again in the Actions tab.

## Layout

- `plugin/post-mirror/`: the plugin.
  - `post-mirror.php`: bootstrap, constants and hook registration.
  - `includes/schema.php`: tables and stored schema version.
  - `includes/text.php`, `model.php`, `render.php`: LinkedIn text rules and
    rendering.
  - `includes/links.php`: shortened link resolution and page titles.
  - `includes/media.php`: image download and Media Library import.
  - `includes/post.php`: creating the WordPress post.
  - `includes/queue.php`: saved steps, the worker and health reporting.
  - `includes/rest.php`: REST registration, authentication, shared response
    rules and status.
  - `includes/rest-posts.php`: the `/prepare` route, post batches,
    classification and storage.
  - `includes/rest-images.php`: the `/images` route, image answers, validation
    and storage.
  - `includes/admin.php`: the Post Mirror page, its tabs, settings and
    administrative actions.
  - `includes/commands.php`: fetch requests, reconciliation and reporting.
  - `includes/admin-commands.php`: the Lists, Reconcile and Report tabs, fetch,
    retry-all, forms and bulk actions.
  - `includes/lists.php`: the `WP_List_Table` lists for problems, skipped,
    rejected and requested posts, reconcile differences and report reasons.
  - `includes/doctor.php`: Site Health tests and debug information.
  - `uninstall.php`: removal of options, transients, cron and queue tables.
- `make/`: the two Make scenario blueprints, generated by
  `make/build_blueprints.py` and checked in CI.
- `lab/`: a small WordPress with shared-host limits for local testing.
  `bash lab/setup.sh` starts it and writes generated secrets to `lab/.env`.
  `lab/compose.nginx.yaml` and `lab/nginx.conf` serve the same site through
  nginx and PHP-FPM. Set `SITE_HOST`, `BIND_IP`, `LAB_PORT`,
  `LAB_TUNNEL_PORT`, `WEB_SERVER`, `WEB_IMAGE`, `CLI_IMAGE` or
  `COMPOSE_PROJECT_NAME` to run it elsewhere.
- `scripts/`: the hook, the zip builder and checks, the coverage printer and
  the test runner.
- `tests/`: the automated checks. `tests/phpunit/Fast` holds the fast PHPUnit
  suite and `tests/phpunit/Lab` the database-backed one. `tests/poc_test.py`
  drives the site as Make would; run a scenario by name, for example
  `python3 tests/poc_test.py contract parity expired`. The other Python files
  cover text parity, links, link steps, link budgets, images, reshares,
  automatic requests, work notices, schema upgrades, the admin page and
  uninstall. `commands_test.py`
  and `admin_commands_test.py` cover fetch, reconcile, report, retry-all, the
  list tables and Site Health; `find_rules_test.py` and `prepare_test.py`
  compare post lookup and request validation; `test_blueprints.py` checks the
  generated Make files, and `blueprints_replay_test.py` replays the recovery
  scenario over HTTP.
  `tests/public_test.sh` checks a public address and its tunnel by hand and is
  not part of CI.

## Pull requests

Each pull request should make one focused change and keep CI green. Fixes and
new behaviour need a test that fails without the change; if you add or change
a check, update this file. Changes to documented behaviour belong in the
README or `docs/`.

If an AI model wrote most of a change, say which model and tool in the commits
(a `Co-Authored-By:` trailer) and in the pull request description. That is
fine, and it helps the review.

The repository is public. Use synthetic posts, made-up names and
`example.org`-style addresses in files, issues and pull requests. Do not paste
real posts, names, URNs, hosts or server paths.
