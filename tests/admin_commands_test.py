"""Exercise the fetch, reconcile, retry-all and bulk commands through wp-admin."""

import base64
import html as html_lib
import http.cookiejar
import json
import os
import re
import secrets
import subprocess
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())
BASE = os.environ.get("PUBLIC_BASE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"

PREFIX = "urn:li:share:772"
SHARED_OPTIONS = [
    "pmir_organization",
    "pmir_author",
    "pmir_category",
    "pmir_tag",
    "pmir_omit_trailing_people",
    "pmir_token_hash",
    "pmir_last_asked",
    "pmir_last_make_contact",
    "pmir_last_run",
    "pmir_test_no_loopback",
]


def compose(*args):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )


def php(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "eval", "require_once '/tests/pmir_test_helper.php'; " + code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def web_php(code):
    result = compose("exec", "-T", "web", "php", "-r", 'require "/var/www/html/wp-load.php"; ' + code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def field(html, name):
    match = re.search(r'name="' + re.escape(name) + r'"[^>]*value="([^"]*)"', html)
    assert match, f"missing field {name}"
    return match.group(1)


class FormAndLinkParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.form_depth = 0
        self.nested_forms = 0
        self.hrefs = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == "form":
            if self.form_depth > 0:
                self.nested_forms += 1
            self.form_depth += 1
        elif tag == "a" and attributes.get("href"):
            self.hrefs.append(html_lib.unescape(attributes["href"]))

    def handle_endtag(self, tag):
        if tag == "form" and self.form_depth > 0:
            self.form_depth -= 1


def assert_no_nested_forms(page, where):
    parser = FormAndLinkParser()
    parser.feed(page)
    assert parser.nested_forms == 0, f"{where} has a form inside a form"
    return parser.hrefs


VOID_TAGS = {
    "area",
    "base",
    "br",
    "col",
    "embed",
    "hr",
    "img",
    "input",
    "link",
    "meta",
    "param",
    "source",
    "track",
    "wbr",
}


class AdminMenuParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.stack = []
        self.menu_depth = None
        self.current = None
        self.links = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if self.menu_depth is None and attributes.get("id") == "adminmenu":
            self.menu_depth = len(self.stack)
        if tag not in VOID_TAGS:
            self.stack.append(tag)
        if tag == "a" and self.menu_depth is not None:
            self.current = {"href": attributes.get("href", ""), "text": ""}

    def handle_startendtag(self, tag, attrs):
        pass

    def handle_data(self, data):
        if self.current is not None:
            self.current["text"] += data

    def handle_endtag(self, tag):
        if tag == "a" and self.current is not None:
            self.links.append(self.current)
            self.current = None
        if tag in VOID_TAGS:
            return
        if tag in self.stack:
            index = len(self.stack) - 1 - self.stack[::-1].index(tag)
            del self.stack[index:]
        if self.menu_depth is not None and len(self.stack) <= self.menu_depth:
            self.menu_depth = None


def tabs(page):
    match = re.search(r'<nav class="nav-tab-wrapper" aria-label="[^"]+">(.*?)</nav>', page, re.S)
    assert match, "missing tab navigation"
    nav = match.group(1)
    links = re.findall(r"<a\b[^>]*>.*?</a>", nav, re.S)
    assert len(links) == 3, links
    active = [link for link in links if "nav-tab-active" in link and 'aria-current="page"' in link]
    assert len(active) == 1, links
    assert nav.count('aria-current="page"') == 1, "more than one current tab"
    return links, active[0]


def link_for(html, action, post_urn=None):
    parser = FormAndLinkParser()
    parser.feed(html)
    for href in parser.hrefs:
        query = urllib.parse.parse_qs(urllib.parse.urlparse(href).query)
        if query.get("action") != [action]:
            continue
        if post_urn is not None and query.get("urn") != [post_urn]:
            continue
        return href
    raise AssertionError(f"missing {action} link" + (f" for {post_urn}" if post_urn else ""))


def urn(number):
    return f"{PREFIX}{number:06d}"


def bulk_nonce_for(html, table_name):
    pattern = (
        r'<form[^>]*>\s*<input type="hidden" name="pmir_table" value="'
        + re.escape(table_name)
        + r'" />.*?name="_wpnonce" value="([^"]+)"'
    )
    match = re.search(pattern, html, re.S)
    assert match, f"missing bulk form for {table_name}"
    return match.group(1)


def login(username, password):
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    opener.open(f"{BASE}/wp-login.php", timeout=20).read()
    credentials = urllib.parse.urlencode(
        {
            "log": username,
            "pwd": password,
            "wp-submit": "Log In",
            "redirect_to": f"{BASE}/wp-admin/",
            "testcookie": "1",
        }
    ).encode()
    response = opener.open(f"{BASE}/wp-login.php", data=credentials, timeout=20)
    assert response.geturl().startswith(f"{BASE}/wp-admin/"), response.geturl()
    return opener


def post(opener, url, values):
    data = urllib.parse.urlencode(values, doseq=True).encode()
    return opener.open(url, data=data, timeout=30)


def post_status(opener, url, values):
    try:
        response = opener.open(url, data=urllib.parse.urlencode(values, doseq=True).encode(), timeout=30)
        return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def get_status(opener, url):
    try:
        response = opener.open(url, timeout=30)
        return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def seed():
    php(
        """
global $wpdb;
$prefix = 'urn:li:share:772';
foreach (['jobs' => 'urn', 'images' => 'post_urn', 'links' => 'post_urn',
          'seen_posts' => 'urn', 'requests' => 'urn'] as $name => $column) {
    $table = pmir_table($name);
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE $column LIKE %s", $prefix . '%'));
}
$ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 'Post Mirror admin command test%'");
foreach ($ids as $id) {
    wp_delete_post((int) $id, true);
}
function pmir_admin_test_post($source, $status = 'publish', $complete = false) {
    $meta = ['_linkedin_mirror_source' => $source];
    if ($complete) {
        $meta['_linkedin_mirror_complete'] = '1';
    }
    $id = wp_insert_post(wp_slash([
        'post_type' => 'post', 'post_status' => $status,
        'post_title' => 'Post Mirror admin command test ' . uniqid(),
        'post_content' => 'Synthetic content.', 'meta_input' => $meta,
    ]), true);
    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }
    return (int) $id;
}
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$seen = pmir_table('seen_posts');
$requests = pmir_table('requests');
$wpdb->insert($jobs, ['urn' => 'urn:li:share:772000001', 'published_ms' => 1, 'state' => 'failed',
    'attempts' => 3, 'error' => 'Special failure for search', 'retry_at' => 60]);
$wpdb->insert($images, ['post_urn' => 'urn:li:share:772000001', 'position' => 1,
    'urn' => 'urn:li:image:7721', 'unavailable' => 2]);
$wpdb->insert($jobs, ['urn' => 'urn:li:share:772000002', 'published_ms' => 2, 'state' => 'blocked',
    'attempts' => 2, 'error' => 'blocked on an image', 'retry_at' => 60]);
$wpdb->insert($images, ['post_urn' => 'urn:li:share:772000002', 'position' => 1,
    'urn' => 'urn:li:image:7722', 'unavailable' => 3]);
foreach ([
    ['urn:li:share:772000003', 'skipped', PMIR_SHORT_RESHARE_REASON],
    ['urn:li:share:772000013', 'skipped', PMIR_SHORT_RESHARE_REASON],
    ['urn:li:share:772000005', 'skipped', 'other skipped reason'],
    ['urn:li:share:772000006', 'rejected', 'not an organisation post'],
    ['urn:li:share:772000007', 'rejected', 'visibility is LOGGED_IN'],
] as [$seen_urn, $outcome, $reason]) {
    $wpdb->insert($seen, ['urn' => $seen_urn, 'outcome' => $outcome, 'reason' => $reason,
        'first_seen' => 1700000000, 'last_seen' => 1700000100, 'seen' => 2]);
}
$wpdb->insert($jobs, ['urn' => 'urn:li:share:772000008', 'published_ms' => 8, 'state' => 'imported',
    'wp_id' => 99999999]);
$trashed = pmir_admin_test_post('urn:li:share:772000009', 'trash');
$wpdb->insert($jobs, ['urn' => 'urn:li:share:772000009', 'published_ms' => 9, 'state' => 'imported',
    'wp_id' => $trashed]);
$reassigned = pmir_admin_test_post('urn:li:share:772000011', 'publish');
$wpdb->insert($jobs, ['urn' => 'urn:li:share:772000010', 'published_ms' => 10, 'state' => 'imported',
    'wp_id' => $reassigned]);
pmir_admin_test_post('urn:li:share:772000012', 'publish', true);
$wpdb->insert($requests, ['urn' => 'urn:li:share:772000014', 'requested_at' => 1700000200,
    'requested_by' => 'person']);
$wpdb->insert($requests, ['urn' => 'urn:li:share:772000015', 'requested_at' => 1700000100,
    'requested_by' => 'automatic']);
echo json_encode(['ok' => true]);
"""
    )


def clear_and_restore(saved_tables, saved_options):
    php(
        """
global $wpdb;
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    $wpdb->query("DELETE FROM $table");
}
$ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 'Post Mirror admin command test%'");
foreach ($ids as $id) {
    wp_delete_post((int) $id, true);
}
$saved = json_decode(base64_decode('__SAVED__'), true);
foreach ($saved as $table => $rows) {
    $name = pmir_table($table);
    foreach ($rows as $row) {
        $wpdb->insert($name, $row);
    }
}
$options = json_decode(base64_decode('__OPTIONS__'), true);
foreach ($options as $name => $value) {
    if ($value === null) {
        delete_option($name);
    } else {
        update_option($name, $value, false);
    }
}
echo json_encode(['ok' => true]);
""".replace("__SAVED__", base64.b64encode(json.dumps(saved_tables).encode()).decode()).replace(
            "__OPTIONS__", base64.b64encode(json.dumps(saved_options).encode()).decode()
        )
    )


def dump_tables():
    return php(
        """
global $wpdb;
$out = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    $out[$name] = $wpdb->get_results("SELECT * FROM $table", ARRAY_A);
}
echo json_encode($out);
"""
    )


def snapshot():
    return php(
        """
global $wpdb;
$out = [];
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    $out[$name] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
}
echo json_encode($out);
"""
    )


def admin_post(source, status="publish", complete=False):
    return php(
        """
$meta = ['_linkedin_mirror_source' => __SOURCE__];
if (__COMPLETE__) {
    $meta['_linkedin_mirror_complete'] = '1';
}
$id = wp_insert_post(wp_slash([
    'post_type' => 'post',
    'post_status' => __STATUS__,
    'post_title' => 'Post Mirror admin command test ' . uniqid(),
    'post_content' => 'Synthetic content.',
    'meta_input' => $meta,
]), true);
if (is_wp_error($id)) {
    throw new RuntimeException($id->get_error_message());
}
echo json_encode((int) $id);
""".replace("__SOURCE__", json.dumps(source))
        .replace("__STATUS__", json.dumps(status))
        .replace("__COMPLETE__", "true" if complete else "false")
    )


def main():
    saved_tables = dump_tables()
    saved_options = php(
        "echo json_encode([" + ",".join(f"{name!r} => get_option({name!r}, null)" for name in SHARED_OPTIONS) + "]);"
    )
    subscriber_id = None
    subscriber_login = "pmir_sub_" + secrets.token_hex(4)
    subscriber_password = secrets.token_urlsafe(18)
    try:
        php(
            """
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = pmir_table($name);
    global $wpdb;
    $wpdb->query("DELETE FROM $table");
}
update_option('pmir_organization', 'urn:li:organization:772000', false);
update_option('pmir_author', 1, false);
update_option('pmir_category', 0, false);
update_option('pmir_tag', 0, false);
update_option('pmir_test_no_loopback', 1, false);
echo json_encode(['ok' => true]);
"""
        )
        seed()
        subscriber_id = int(
            php(
                "$id = wp_create_user("
                + json.dumps(subscriber_login)
                + ", "
                + json.dumps(subscriber_password)
                + ", 'Post Mirror Subscriber');"
                "(new WP_User($id))->set_role('subscriber'); echo json_encode((int) $id);"
            )
        )

        opener = login("tester", ENV["ADMIN_PASSWORD"])
        settings_url = f"{BASE}/wp-admin/options-general.php?page=post-mirror"
        not_imported_url = settings_url + "&tab=not-imported"
        skipped_url = not_imported_url + "&view=skipped"
        reconcile_url = settings_url + "&tab=reconcile"
        poster = f"{BASE}/wp-admin/admin-post.php"

        page = opener.open(settings_url, timeout=20).read().decode()
        assert_no_nested_forms(page, "settings page")
        assert "Fetch a post" not in page and 'name="pmir_fetch"' not in page
        assert 'name="pmir_fetch_input_nonce"' not in page
        assert "tab=not-imported" in page and "tab=reconcile" in page and "tab=report" not in page
        status_section = page.split("<h2>Status</h2>", 1)[1]
        assert "Site Health checks the settings" in status_section
        assert 'site-health.php">Open Site Health</a>' in status_section
        seen_match = re.search(r"<td>Seen posts</td>\s*<td>(\d+)</td>", status_section)
        assert seen_match and seen_match.group(1) == "10", seen_match
        assert "Failed" in page and "Blocked" in page and "Skipped" in page and "Rejected" in page
        assert "Requested" in page

        # The Settings menu holds one Post Mirror entry and each tab marks itself current.
        menu = AdminMenuParser()
        menu.feed(page)
        entries = [
            link
            for link in menu.links
            if urllib.parse.parse_qs(urllib.parse.urlparse(link["href"]).query).get("page") == ["post-mirror"]
        ]
        assert len(entries) == 1, entries
        assert entries[0]["text"].strip() == "Post Mirror", entries
        for tab, url, expected in (
            ("settings", settings_url, "tab="),
            ("not-imported", not_imported_url, "tab=not-imported"),
            ("reconcile", reconcile_url, "tab=reconcile"),
        ):
            tab_page = page if tab == "settings" else opener.open(url, timeout=20).read().decode()
            links, active = tabs(tab_page)
            match = re.search(r'href="([^"]+)"', active)
            assert match, active
            href = html_lib.unescape(match.group(1))
            if tab == "settings":
                assert expected not in href, href
            else:
                assert expected in href, href
            others = [link for link in links if link != active]
            assert all("nav-tab-active" not in link and "aria-current" not in link for link in others), others
        unknown = opener.open(settings_url + "&tab=unknown", timeout=20).read().decode()
        _, active = tabs(unknown)
        assert 'href="' + html_lib.escape(settings_url) + '"' in active, active

        # The Not imported page shows one list at a time, picked by WP_List_Table's views.
        lists_page = opener.open(not_imported_url + "&view=problems", timeout=20).read().decode()
        assert_no_nested_forms(lists_page, "Not imported page")
        assert lists_page.count('class="wp-list-table') == 1, "one list table per page"
        assert 'Failed and blocked <span class="count">(2)</span>' in lists_page
        assert 'Skipped <span class="count">(3)</span>' in lists_page
        assert 'Rejected <span class="count">(2)</span>' in lists_page
        assert 'Requested <span class="count">(2)</span>' in lists_page
        assert 'type="search"' in lists_page and 'name="s"' in lists_page
        assert "Retry all failed and blocked posts" in lists_page
        assert urn(1) in lists_page and urn(2) in lists_page
        assert "Special failure for search" in lists_page
        assert link_for(lists_page, "pmir_retry", urn(1))
        assert bulk_nonce_for(lists_page, "problems")

        skipped_page = opener.open(skipped_url, timeout=20).read().decode()
        assert_no_nested_forms(skipped_page, "skipped list")
        assert skipped_page.count('class="wp-list-table') == 1
        assert urn(3) in skipped_page and urn(13) in skipped_page
        assert urn(5) in skipped_page
        assert link_for(skipped_page, "pmir_fetch_urn", urn(3))
        skipped_reshare_search = opener.open(skipped_url + "&s=under+200", timeout=20).read().decode()
        assert urn(3) in skipped_reshare_search and urn(13) in skipped_reshare_search
        assert urn(5) not in skipped_reshare_search
        skipped_other_search = opener.open(skipped_url + "&s=other+skipped+reason", timeout=20).read().decode()
        assert urn(5) in skipped_other_search and urn(3) not in skipped_other_search

        rejected_page = opener.open(not_imported_url + "&view=rejected", timeout=20).read().decode()
        assert_no_nested_forms(rejected_page, "rejected list")
        assert rejected_page.count('class="wp-list-table') == 1
        assert urn(6) in rejected_page and urn(7) in rejected_page
        assert link_for(rejected_page, "pmir_fetch_urn", urn(7))
        assert bulk_nonce_for(rejected_page, "rejected")

        requests_page = opener.open(not_imported_url + "&view=requests", timeout=20).read().decode()
        assert_no_nested_forms(requests_page, "requests list")
        assert requests_page.count('class="wp-list-table') == 1
        assert urn(14) in requests_page and urn(15) in requests_page
        assert "Person" in requests_page and "Automatic" in requests_page
        assert link_for(requests_page, "pmir_fetch_urn", urn(15))
        assert bulk_nonce_for(requests_page, "requests")
        for view_name, view_page in (
            ("problems", lists_page),
            ("skipped", skipped_page),
            ("rejected", rejected_page),
            ("requests", requests_page),
        ):
            assert view_page.count('name="pmir_fetch"') == 1, f"one fetch form on {view_name}"
            assert view_page.count('name="pmir_fetch_input_nonce"') == 1, f"one fetch nonce on {view_name}"
            assert "Fetch a post" in view_page, f"fetch heading on {view_name}"

        # The Fetch link beside an automatic request makes it a person's request.
        response = opener.open(link_for(requests_page, "pmir_fetch_urn", urn(15)), timeout=20).read().decode()
        assert f"Requested {urn(15)}" in response
        assert php("global $wpdb; echo json_encode(pmir_request_source(" + json.dumps(urn(15)) + "));") == "person"

        # Search, sorting and paging controls stay on the Not imported tab and view.
        lists_links = assert_no_nested_forms(lists_page, "Not imported page")
        sort_link = next(link for link in lists_links if "orderby=attempts" in link)
        sort_query = urllib.parse.parse_qs(urllib.parse.urlparse(sort_link).query)
        assert sort_query.get("tab") == ["not-imported"] and sort_query.get("view") == ["problems"], sort_link
        searched = (
            opener.open(
                not_imported_url + "&view=problems&s=Special+failure&orderby=attempts&order=desc&paged=1",
                timeout=20,
            )
            .read()
            .decode()
        )
        assert "Special failure for search" in searched and "blocked on an image" not in searched
        assert "Retry selected" in searched
        assert 'name="page" value="post-mirror"' in searched
        assert 'name="tab" value="not-imported"' in searched
        assert 'name="view" value="problems"' in searched
        assert "tab=not-imported" in searched and "view=problems" in searched and "orderby=attempts" in searched
        _, active = tabs(searched)
        assert "tab=not-imported" in active

        fetch_nonce = field(lists_page, "pmir_fetch_input_nonce")
        fetch_referer = html_lib.unescape(field(lists_page, "_wp_http_referer"))

        # The fetch field refuses empty, activity and unrelated input.
        response = (
            post(
                opener,
                poster,
                {
                    "action": "pmir_fetch_input",
                    "pmir_fetch_input_nonce": fetch_nonce,
                    "_wp_http_referer": fetch_referer,
                    "pmir_fetch": "",
                },
            )
            .read()
            .decode()
        )
        assert "Enter a LinkedIn post URN or address." in response
        response = (
            post(
                opener,
                poster,
                {
                    "action": "pmir_fetch_input",
                    "pmir_fetch_input_nonce": fetch_nonce,
                    "_wp_http_referer": fetch_referer,
                    "pmir_fetch": "urn:li:activity:1234567890",
                },
            )
            .read()
            .decode()
        )
        assert "cannot be used" in response and "Watch organization posts" in response
        response = (
            post(
                opener,
                poster,
                {
                    "action": "pmir_fetch_input",
                    "pmir_fetch_input_nonce": fetch_nonce,
                    "_wp_http_referer": fetch_referer,
                    "pmir_fetch": "https://example.org/not-linkedin",
                },
            )
            .read()
            .decode()
        )
        assert "Not a LinkedIn post URN" in response

        # Fetch by URN, by LinkedIn address and again.
        response = post(
            opener,
            poster,
            {
                "action": "pmir_fetch_input",
                "pmir_fetch_input_nonce": fetch_nonce,
                "_wp_http_referer": fetch_referer,
                "pmir_fetch": urn(4),
            },
        )
        page = response.read().decode()
        assert response.geturl() == not_imported_url + "&view=problems", response.geturl()
        assert f"Requested {urn(4)}" in page
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(4)) + "));") is True
        response = (
            post(
                opener,
                poster,
                {
                    "action": "pmir_fetch_input",
                    "pmir_fetch_input_nonce": fetch_nonce,
                    "_wp_http_referer": fetch_referer,
                    "pmir_fetch": "https://www.linkedin.com/posts/name_words-share-772000006-AbCd",
                },
            )
            .read()
            .decode()
        )
        assert f"Requested {urn(6)}" in response
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(6)) + "));") is True
        response = (
            post(
                opener,
                poster,
                {
                    "action": "pmir_fetch_input",
                    "pmir_fetch_input_nonce": fetch_nonce,
                    "_wp_http_referer": fetch_referer,
                    "pmir_fetch": urn(4),
                },
            )
            .read()
            .decode()
        )
        assert "already requested" in response

        # Fetching from the Skipped view returns to the Skipped view with the result shown.
        skipped_fetch_nonce = field(skipped_page, "pmir_fetch_input_nonce")
        skipped_referer = html_lib.unescape(field(skipped_page, "_wp_http_referer"))
        assert urllib.parse.urljoin(BASE, skipped_referer) == skipped_url, skipped_referer
        response = post(
            opener,
            poster,
            {
                "action": "pmir_fetch_input",
                "pmir_fetch_input_nonce": skipped_fetch_nonce,
                "_wp_http_referer": skipped_referer,
                "pmir_fetch": urn(32),
            },
        )
        page = response.read().decode()
        assert response.geturl() == skipped_url, response.geturl()
        assert f"Requested {urn(32)}" in page
        assert "Fetch a post" in page
        _, active = tabs(page)
        assert "tab=not-imported" in active
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(32)) + "));") is True

        # The Fetch link beside a skipped post.
        response = opener.open(
            urllib.request.Request(link_for(skipped_page, "pmir_fetch_urn", urn(3)), headers={"Referer": skipped_url}),
            timeout=20,
        )
        page = response.read().decode()
        assert response.geturl() == skipped_url, response.geturl()
        assert f"Requested {urn(3)}" in page
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(3)) + "));") is True

        # Reconcile shows one of the three differences at a time, with counts.
        before = snapshot()
        reconcile = opener.open(reconcile_url, timeout=20).read().decode()
        assert_no_nested_forms(reconcile, "reconcile page")
        assert "Fetch a post" not in reconcile
        assert 'name="pmir_fetch"' not in reconcile
        assert 'name="pmir_fetch_input_nonce"' not in reconcile
        assert reconcile.count('class="wp-list-table') == 1, "one reconcile table per page"
        assert 'type="search"' in reconcile and 'name="s"' in reconcile
        assert "Fetch beside a post asks Make for it again." in reconcile
        for label in (
            "Missing from WordPress",
            "In the WordPress trash",
            "WordPress ID now belongs to another source",
        ):
            assert label in reconcile
        assert "Finished imports the queue does not know" not in reconcile
        assert 'Missing from WordPress <span class="count">(1)</span>' in reconcile
        assert 'In the WordPress trash <span class="count">(1)</span>' in reconcile
        assert 'WordPress ID now belongs to another source <span class="count">(1)</span>' in reconcile
        assert urn(8) in reconcile
        assert urn(9) not in reconcile and urn(10) not in reconcile and urn(12) not in reconcile
        reconcile_text = html_lib.unescape(reconcile)
        assert "1 earlier import is not in the queue. It is recognised and won't be imported again." in reconcile_text
        assert "1 earlier imports" not in reconcile_text
        assert snapshot() == before, "reconcile must change nothing"

        trashed_page = opener.open(reconcile_url + "&view=in_trash", timeout=20).read().decode()
        assert_no_nested_forms(trashed_page, "reconcile trash view")
        assert urn(9) in trashed_page and urn(8) not in trashed_page
        response = opener.open(link_for(trashed_page, "pmir_fetch_urn", urn(9)), timeout=20).read().decode()
        assert "trash" in response

        reassigned_page = opener.open(reconcile_url + "&view=reassigned", timeout=20).read().decode()
        assert_no_nested_forms(reassigned_page, "reconcile reassigned view")
        assert urn(10) in reassigned_page and urn(11) in reassigned_page and urn(8) not in reassigned_page
        assert "WordPress source now" in reassigned_page
        response = opener.open(link_for(reassigned_page, "pmir_fetch_urn", urn(10)), timeout=20).read().decode()
        assert "another LinkedIn post" in response

        missing_page = opener.open(reconcile_url, timeout=20).read().decode()
        response = opener.open(link_for(missing_page, "pmir_fetch_urn", urn(8)), timeout=20).read().decode()
        assert f"Requested {urn(8)}" in response and "gone" in response
        for number in (8, 9, 10):
            assert (
                php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(number)) + "));") is True
            )

        # Only finished imports that are not in the queue are counted.
        admin_post(urn(16), "draft", False)
        admin_post(urn(17), "trash", True)
        ignored_page = html_lib.unescape(opener.open(reconcile_url, timeout=20).read().decode())
        assert urn(16) not in ignored_page and urn(17) not in ignored_page
        assert "1 earlier import is not in the queue. It is recognised and won't be imported again." in ignored_page
        assert "3 earlier imports" not in ignored_page
        admin_post(urn(18), "publish", True)
        admin_post(urn(19), "publish", True)
        several_page = html_lib.unescape(opener.open(reconcile_url, timeout=20).read().decode())
        assert (
            "3 earlier imports are not in the queue. They are recognised and won't be imported again." in several_page
        )
        assert "1 earlier import is not in the queue." not in several_page
        php(
            """
global $wpdb;
$wpdb->query("DELETE pm FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id "
    . "WHERE pm.meta_key = '_linkedin_mirror_complete' "
    . "AND p.post_title LIKE 'Post Mirror admin command test%'");
echo json_encode(['ok' => true]);
"""
        )
        none_page = html_lib.unescape(opener.open(reconcile_url, timeout=20).read().decode())
        assert "earlier import" not in none_page

        # Retry all resets failed and blocked jobs and their unavailable images.
        lists_for_retry = opener.open(not_imported_url, timeout=20).read().decode()
        retry_all_nonce = field(lists_for_retry, "pmir_retry_all_nonce")
        retry_all_referer = html_lib.unescape(field(lists_for_retry, "_wp_http_referer"))
        assert urllib.parse.urljoin(BASE, retry_all_referer).startswith(not_imported_url), retry_all_referer
        php("update_option('pmir_last_run', ['sentinel' => 1], false); echo json_encode(1);")
        response = post(
            opener,
            poster,
            {
                "action": "pmir_retry_all",
                "pmir_retry_all_nonce": retry_all_nonce,
                "_wp_http_referer": retry_all_referer,
            },
        )
        page = response.read().decode()
        assert response.geturl().startswith(not_imported_url), response.geturl()
        assert "2 posts were queued for retry." in page
        assert php("echo json_encode(get_option('pmir_last_run'));") == {"sentinel": 1}
        rows = php(
            "global $wpdb; $out = []; foreach (['urn:li:share:772000001','urn:li:share:772000002'] as $u) {"
            "$out[$u] = $wpdb->get_row($wpdb->prepare("
            "'SELECT state, attempts, error, retry_at FROM ' . pmir_table('jobs') . ' WHERE urn = %s', $u), ARRAY_A);"
            "$out[$u]['unavailable'] = (int) $wpdb->get_var($wpdb->prepare("
            "'SELECT unavailable FROM ' . pmir_table('images') . ' WHERE post_urn = %s', $u)); }"
            "echo json_encode($out);"
        )
        for post_urn in (urn(1), urn(2)):
            assert rows[post_urn]["state"] == "pending", rows
            assert int(rows[post_urn]["attempts"]) == 0, rows
            assert rows[post_urn]["error"] is None, rows
            assert int(rows[post_urn]["retry_at"]) == 0, rows
            assert rows[post_urn]["unavailable"] == 0, rows

        # Seed two more failed jobs for the bulk retry action.
        php(
            """
global $wpdb;
foreach ([
    ['urn:li:share:772000020', 'failed', 4, 'bulk failure one'],
    ['urn:li:share:772000021', 'blocked', 2, 'bulk blocked two'],
] as [$u, $state, $attempts, $error]) {
    $wpdb->insert(pmir_table('jobs'), ['urn' => $u, 'published_ms' => 20, 'state' => $state,
        'attempts' => $attempts, 'error' => $error, 'retry_at' => 60]);
    $wpdb->insert(pmir_table('images'), ['post_urn' => $u, 'position' => 1,
        'urn' => 'urn:li:image:' . substr(md5($u), 0, 8), 'unavailable' => 2]);
}
echo json_encode(['ok' => true]);
"""
        )
        problems_url = not_imported_url + "&view=problems"
        problems_list = opener.open(problems_url, timeout=20).read().decode()
        problems_nonce = bulk_nonce_for(problems_list, "problems")
        php("update_option('pmir_last_run', ['sentinel' => 1], false); echo json_encode(1);")
        response = post(
            opener,
            problems_url,
            {
                "pmir_table": "problems",
                "_wpnonce": problems_nonce,
                "_wp_http_referer": problems_url,
                "action": "retry",
                "urn[]": [urn(20), urn(21)],
            },
        )
        page = response.read().decode()
        assert response.geturl() == problems_url, response.geturl()
        assert "2 posts were queued for retry." in page
        assert php("echo json_encode(get_option('pmir_last_run'));") == {"sentinel": 1}
        states = php(
            "global $wpdb; echo json_encode($wpdb->get_col('SELECT DISTINCT state FROM ' . pmir_table('jobs') . "
            "\" WHERE urn IN ('urn:li:share:772000020','urn:li:share:772000021')\"));"
        )
        assert states == ["pending"], states

        # Bulk fetch from the rejected list.
        rejected_url = not_imported_url + "&view=rejected"
        rejected_list = opener.open(rejected_url, timeout=20).read().decode()
        rejected_nonce = bulk_nonce_for(rejected_list, "rejected")
        response = post(
            opener,
            rejected_url,
            {
                "pmir_table": "rejected",
                "_wpnonce": rejected_nonce,
                "_wp_http_referer": rejected_url,
                "action": "fetch",
                "urn[]": [urn(7)],
            },
        )
        page = response.read().decode()
        assert response.geturl() == rejected_url, response.geturl()
        assert f"Requested {urn(7)}" in page
        _, active = tabs(page)
        assert "tab=not-imported" in active
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(7)) + "));") is True

        # Bulk actions without a selection or without an action explain what to do.
        response = post(
            opener,
            problems_url,
            {"pmir_table": "problems", "_wpnonce": problems_nonce, "_wp_http_referer": problems_url, "action": "retry"},
        )
        page = response.read().decode()
        assert response.geturl() == problems_url, response.geturl()
        assert "Select at least one post." in page
        response = post(
            opener,
            rejected_url,
            {
                "pmir_table": "rejected",
                "_wpnonce": rejected_nonce,
                "_wp_http_referer": rejected_url,
                "action": "",
                "urn[]": [urn(6)],
            },
        )
        page = response.read().decode()
        assert response.geturl() == rejected_url, response.geturl()
        assert "Choose a bulk action first." in page

        # 25 rejected posts must not hide the only failed post on page 2.
        php(
            """
global $wpdb;
for ($i = 40; $i <= 64; $i++) {
    $wpdb->insert(pmir_table('seen_posts'), [
        'urn' => sprintf('urn:li:share:772%06d', $i), 'outcome' => 'rejected',
        'reason' => 'many rejected', 'first_seen' => 1700000000, 'last_seen' => 1700000100, 'seen' => 1,
    ]);
}
$wpdb->insert(pmir_table('jobs'), [
    'urn' => 'urn:li:share:772000065', 'published_ms' => 65, 'state' => 'failed',
    'attempts' => 1, 'error' => 'lone failure', 'retry_at' => 60,
]);
echo json_encode(['ok' => true]);
"""
        )
        rejected_page_2 = opener.open(not_imported_url + "&view=rejected&paged=2", timeout=20).read().decode()
        assert rejected_page_2.count('class="wp-list-table') == 1
        assert "many rejected" in rejected_page_2
        assert urn(65) not in rejected_page_2
        problems_after = opener.open(not_imported_url + "&view=problems", timeout=20).read().decode()
        assert urn(65) in problems_after and "lone failure" in problems_after

        # Every action refuses a missing nonce with 403.
        refusals = [
            (poster, {"action": "pmir_fetch_input", "pmir_fetch": urn(30)}),
            (poster, {"action": "pmir_fetch_urn", "urn": urn(30)}),
            (poster, {"action": "pmir_retry_all"}),
            (poster, {"action": "pmir_retry", "urn": urn(30)}),
            (not_imported_url, {"pmir_table": "problems", "action": "retry", "urn[]": [urn(30)]}),
            (not_imported_url + "&view=skipped", {"pmir_table": "skipped", "action": "fetch", "urn[]": [urn(30)]}),
        ]
        for url, values in refusals:
            code, body = post_status(opener, url, values)
            assert code == 403, (url, code, body[:200])
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(30)) + "));") is False

        # A subscriber cannot view or use the command pages.
        subscriber = login(subscriber_login, subscriber_password)
        for url in (settings_url, not_imported_url, reconcile_url):
            code, body = get_status(subscriber, url)
            assert code == 403, (url, code, body[:200])
        nonce = web_php(
            "wp_set_current_user(" + str(subscriber_id) + "); echo json_encode(wp_create_nonce('pmir_fetch_input'));"
        )
        code, body = post_status(
            subscriber,
            poster,
            {"action": "pmir_fetch_input", "pmir_fetch_input_nonce": nonce, "pmir_fetch": urn(31)},
        )
        assert code == 403, (code, body[:200])
        assert php("global $wpdb; echo json_encode(pmir_test_is_requested(" + json.dumps(urn(31)) + "));") is False
        code, body = post_status(
            subscriber,
            not_imported_url,
            {"pmir_table": "problems", "_wpnonce": "irrelevant", "action": "retry", "urn[]": [urn(31)]},
        )
        assert code == 403, (code, body[:200])

        print("PASS admin commands (fetch field and buttons, reconcile, retry all, bulk actions, nonces, capability)")
    finally:
        if subscriber_id:
            php(
                "require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user("
                + str(subscriber_id)
                + "); echo json_encode(true);"
            )
        clear_and_restore(saved_tables, saved_options)


if __name__ == "__main__":
    main()
