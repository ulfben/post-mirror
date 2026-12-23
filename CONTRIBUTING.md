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

Run these from the root of the repository before pushing. CI runs them too.
The PHP tools are developed for PHP 8.1, as `composer.json` says.

```sh
php vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no
php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
php vendor/bin/phpcs --standard=phpcs.xml.dist -s
ruff format --check .
ruff check .
mypy
shellcheck lab/setup.sh scripts/*.sh tests/public_test.sh
actionlint
bash scripts/check_php.sh
python3 scripts/build_zip.py && python3 scripts/check_zip.py
bash scripts/check_plugin.sh
```

- **PHP-CS-Fixer** uses PER-CS, four-space indentation and short arrays.
- **PHPStan** runs at level 5 with the WordPress stubs. That level finds real
  faults, such as wrong types and impossible branches, without requiring a
  docblock or annotation on every array. There is no baseline file: fix each
  finding, or ignore one with a comment that gives the reason.
- **PHPCS** checks the WordPress security, database and internationalisation
  sniffs and PHPCompatibilityWP for PHP 8.1 and newer. Layout rules are left
  to PHP-CS-Fixer.
- **PHP syntax** is checked with `php -l` on every PHP version CI tests:
  8.1, 8.2, 8.3, 8.4, 8.5 and 8.6. `bash scripts/check_php.sh 8.1 8.6`
  checks only the versions you name.
- **The plugin zip** is built from `plugin/post-mirror` and checked to contain
  the plugin and nothing else. `scripts/check_plugin.sh` installs the built zip
  in a clean WordPress, checks that the status endpoint answers 401 without a
  token, and runs the official Plugin Check on the installed plugin. It fails
  on any error or warning. The clean WordPress uses `127.0.0.1:8092`; set
  `CLEAN_PORT` to change it.

## Tests

The tests use synthetic LinkedIn data. They need no accounts, tokens or
network access to LinkedIn.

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
bash scripts/ci_run.sh apache 8.1 latest web
bash scripts/ci_run.sh nginx 8.3 latest import
```

The groups are `unit` (parity, links, images, link steps, link budget,
reshares, post and media lookup, prepare rules, commands and Site Health, the
one-use queue takeover, schema, uninstall and the Make blueprints), `web`
(admin, admin commands, work, Make scenario replays, then the fast import
scenarios), `bulk` (three posts with 21 images), `killed` (workers killed
during an import) and `import` (the `contract` and `expired` scenarios alone,
for a quick check). `all` runs `unit`, `web`, `bulk` and `killed`.

`scripts/select_wordpress.py` chooses the WordPress release. `latest` is the
newest stable release, `6.9` is the oldest supported line, and `coming` is the
next beta, release candidate or nightly.

CI runs `unit`, `web`, `bulk` and `killed` on PHP 8.1 and 8.6 against the
newest WordPress and 6.9. PHP 8.2 to 8.5 each run an import, and nginx with
PHP-FPM runs an import as well. Every week the same matrix also runs against
the coming WordPress version. A test that cannot run fails; it is never
skipped. GitHub turns the weekly schedule off after 60 days without activity;
turn it on again in the Actions tab.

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
  - `includes/commands.php`: fetch requests, reconciliation and reporting.
  - `includes/admin-commands.php`: fetch, reconcile, report and retry-all
    pages, forms and bulk actions.
  - `includes/lists.php`: the `WP_List_Table` lists for problems, skipped and
    rejected posts, reconcile differences and report reasons.
  - `includes/doctor.php`: Site Health tests and debug information.
  - `uninstall.php`: removal of options, transients, cron and queue tables.
- `make/`: the three Make scenario blueprints, generated by
  `make/build_blueprints.py` and checked in CI.
- `lab/`: a small WordPress with shared-host limits for local testing.
  `bash lab/setup.sh` starts it and writes generated secrets to `lab/.env`.
  `lab/compose.nginx.yaml` and `lab/nginx.conf` serve the same site through
  nginx and PHP-FPM. Set `SITE_HOST`, `BIND_IP`, `LAB_PORT`,
  `LAB_TUNNEL_PORT`, `WEB_SERVER`, `WEB_IMAGE`, `CLI_IMAGE` or
  `COMPOSE_PROJECT_NAME` to run it elsewhere.
- `scripts/`: the hook, the zip builder and checks, and the test runner.
- `tests/`: the automated checks. `tests/poc_test.py` drives the site as Make
  would; run a scenario by name, for example
  `python3 tests/poc_test.py contract parity expired`. The other Python files
  cover text parity, links, link steps, link budgets, images, reshares, work
  notices, schema upgrades, the admin page and uninstall. `commands_test.py`
  and `admin_commands_test.py` cover fetch, reconcile, report, retry-all, the
  list tables and Site Health; `find_rules_test.py` and `prepare_test.py`
  compare post lookup and request validation; `test_blueprints.py` checks the
  generated Make files, and `blueprints_replay_test.py` replays the recovery
  and fetch scenarios over HTTP.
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
