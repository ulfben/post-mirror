"""Run the settings, token, retry and uninstall checks."""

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
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())
BASE = os.environ.get("PUBLIC_BASE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"
API = f"{BASE}/wp-json/post-mirror/v1"


def compose(*args, **kw):
    return subprocess.run(["docker", "compose", *args], cwd=LAB, text=True, capture_output=True, **kw, check=False)


def php(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "eval", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout)


def web_php(code):
    result = compose("exec", "-T", "web", "php", "-r", "require '/var/www/html/wp-load.php'; " + code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout)


def status_code(token):
    request = urllib.request.Request(
        f"{API}/status",
        headers={"Authorization": "Bearer " + token, "User-Agent": "post-mirror-test"},
    )
    try:
        with urllib.request.urlopen(request, timeout=20) as response:
            return response.status
    except urllib.error.HTTPError as error:
        return error.code


def field(html, name):
    match = re.search(r'name="' + re.escape(name) + r'"[^>]*value="([^"]*)"', html)
    assert match, f"missing field {name}"
    return match.group(1)


def login_as(username, password):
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


def admin_flow():
    saved = web_php(
        "echo json_encode(["
        "'pmir_organization'=>get_option('pmir_organization', null),"
        "'pmir_author'=>get_option('pmir_author', null),"
        "'pmir_category'=>get_option('pmir_category', null),"
        "'pmir_tag'=>get_option('pmir_tag', null),"
        "'pmir_omit_trailing_people'=>get_option('pmir_omit_trailing_people', null),"
        "'pmir_token_hash'=>get_option('pmir_token_hash', null)]);"
    )
    urn = "urn:li:share:6701"
    web_php(f"""
    global $wpdb;
    $wpdb->delete(pmir_table('jobs'), ['urn' => '{urn}']);
    $wpdb->delete(pmir_table('images'), ['post_urn' => '{urn}']);
    $wpdb->insert(pmir_table('jobs'), ['urn' => '{urn}', 'payload' => null, 'published_ms' => 1,
        'state' => 'failed', 'attempts' => 5, 'error' => 'HTTP test failure', 'retry_at' => 60]);
    $wpdb->insert(pmir_table('images'), [
        'post_urn' => '{urn}', 'position' => 1, 'urn' => 'urn:li:image:X6701-1', 'unavailable' => 2,
    ]);
    echo 1;
    """)
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    settings_url = f"{BASE}/wp-admin/options-general.php?page=post-mirror"
    lists_url = settings_url + "&tab=not-imported"
    subscriber_id = None
    subscriber_login = "pmir_sub_" + secrets.token_hex(4)
    subscriber_password = secrets.token_urlsafe(18)
    try:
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
        opener.open(f"{BASE}/wp-login.php", timeout=20).read()
        login = urllib.parse.urlencode(
            {
                "log": "tester",
                "pwd": ENV["ADMIN_PASSWORD"],
                "wp-submit": "Log In",
                "redirect_to": f"{BASE}/wp-admin/",
                "testcookie": "1",
            }
        ).encode()
        response = opener.open(f"{BASE}/wp-login.php", data=login, timeout=20)
        assert response.geturl().startswith(f"{BASE}/wp-admin/"), response.geturl()
        page = opener.open(settings_url, timeout=20).read().decode()

        # The page is registered under Settings, for administrators only.
        assert "Addresses for Make" in page and "Create a new token" in page
        assert "tab=not-imported" in page
        lists_page = opener.open(lists_url, timeout=20).read().decode()
        assert "HTTP test failure" in lists_page and urn in lists_page
        save_nonce = field(page, "_wpnonce")
        options_url = f"{BASE}/wp-admin/options.php"

        # Without a nonce the handler refuses the request and saves nothing.
        form = urllib.parse.urlencode(
            {
                "option_page": "post-mirror",
                "action": "update",
                "pmir_organization": "888888",
                "pmir_author": "1",
            }
        ).encode()
        try:
            opener.open(options_url, data=form, timeout=20)
            raise AssertionError("a missing nonce should be refused")
        except urllib.error.HTTPError as error:
            assert error.code == 403, error.code
        assert web_php("echo json_encode(get_option('pmir_organization'));") == saved["pmir_organization"]

        # Invalid settings show their errors and keep their previous values.
        form = urllib.parse.urlencode(
            {
                "option_page": "post-mirror",
                "action": "update",
                "_wpnonce": save_nonce,
                "_wp_http_referer": settings_url,
                "pmir_organization": "not-an-org",
                "pmir_author": "999999",
                "pmir_category": "999999",
                "pmir_tag": "999999",
                "pmir_omit_trailing_people": "1",
            }
        ).encode()
        page = opener.open(options_url, data=form, timeout=20).read().decode()
        assert page.count("Organisation must be") == 1
        assert page.count("Choose an author") == 1
        assert page.count("category does not exist") == 1
        assert page.count("tag does not exist") == 1
        assert page.count("Settings saved.") == 0
        assert web_php("echo json_encode(get_option('pmir_organization'));") == saved["pmir_organization"]
        assert web_php("echo json_encode(get_option('pmir_author'));") == saved["pmir_author"]

        # Valid settings save and redirect back with a notice.
        form = urllib.parse.urlencode(
            {
                "option_page": "post-mirror",
                "action": "update",
                "_wpnonce": save_nonce,
                "_wp_http_referer": settings_url,
                "pmir_organization": "777777",
                "pmir_author": "1",
                "pmir_category": "0",
                "pmir_tag": "0",
                "pmir_omit_trailing_people": "0",
            }
        ).encode()
        page = opener.open(options_url, data=form, timeout=20).read().decode()
        assert page.count("Settings saved.") == 1
        assert web_php("echo json_encode(get_option('pmir_organization'));") == "urn:li:organization:777777"
        assert web_php("echo json_encode(get_option('pmir_omit_trailing_people'));") == "0"
        assert 'name="pmir_omit_trailing_people" value="1"' in page

        # Unchecked trailing people saves omission, as the hidden field sends the browser value.
        form = urllib.parse.urlencode(
            {
                "option_page": "post-mirror",
                "action": "update",
                "_wpnonce": save_nonce,
                "_wp_http_referer": settings_url,
                "pmir_organization": "777777",
                "pmir_author": "1",
                "pmir_category": "0",
                "pmir_tag": "0",
                "pmir_omit_trailing_people": "1",
            }
        ).encode()
        page = opener.open(options_url, data=form, timeout=20).read().decode()
        assert page.count("Settings saved.") == 1
        assert web_php("echo json_encode(get_option('pmir_omit_trailing_people'));") == "1"

        # The new-token form posts to this page. A missing nonce and a user
        # without manage_options are refused, and the old token keeps working.
        hash_before = web_php("echo json_encode(get_option('pmir_token_hash'));")
        try:
            opener.open(
                settings_url,
                data=urllib.parse.urlencode({"action": "pmir_new_token"}).encode(),
                timeout=20,
            )
            raise AssertionError("a missing nonce should be refused")
        except urllib.error.HTTPError as error:
            assert error.code == 403, error.code
        assert web_php("echo json_encode(get_option('pmir_token_hash'));") == hash_before
        assert status_code(ENV["MIRROR_TOKEN"]) == 200

        subscriber = login_as(subscriber_login, subscriber_password)
        subscriber_nonce = web_php(
            "wp_set_current_user(" + str(subscriber_id) + "); echo json_encode(wp_create_nonce('pmir_new_token'));"
        )
        try:
            subscriber.open(
                settings_url,
                data=urllib.parse.urlencode(
                    {"action": "pmir_new_token", "pmir_new_token_nonce": subscriber_nonce}
                ).encode(),
                timeout=20,
            )
            raise AssertionError("a subscriber should be refused")
        except urllib.error.HTTPError as error:
            assert error.code == 403, error.code
        assert web_php("echo json_encode(get_option('pmir_token_hash'));") == hash_before
        assert status_code(ENV["MIRROR_TOKEN"]) == 200

        # A new token is shown once on the page itself, with the admin menu and tabs.
        web_php(
            'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE '
            "option_name LIKE '_transient_pmir_new_token_%' OR "
            "option_name LIKE '_transient_timeout_pmir_new_token_%'\"); echo 1;"
        )
        page = opener.open(settings_url, timeout=20).read().decode()
        form = urllib.parse.urlencode(
            {
                "action": "pmir_new_token",
                "pmir_new_token_nonce": field(page, "pmir_new_token_nonce"),
            }
        ).encode()
        response = opener.open(settings_url, data=form, timeout=20)
        page = response.read().decode()
        assert "New Make token" in page
        assert response.geturl() == settings_url, response.geturl()
        assert 'id="adminmenu"' in page
        assert 'class="nav-tab-wrapper"' in page and "nav-tab-active" in page
        cache_control = response.headers.get("Cache-Control", "").lower()
        assert "no-cache" in cache_control or "no-store" in cache_control, cache_control
        token = field(page, "pmir_new_token")
        assert re.fullmatch(r"[A-Za-z0-9]{48}", token), len(token)
        stored_hash = web_php("echo json_encode(get_option('pmir_token_hash'));")
        assert stored_hash != token and stored_hash.startswith("$generic$"), stored_hash
        assert (
            web_php("echo json_encode(wp_verify_fast_hash(" + json.dumps(token) + ", get_option('pmir_token_hash')));")
            is True
        )
        leaked = web_php(
            """
        global $wpdb;
        $t = __TOKEN__;
        echo json_encode([
            'transients' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} "
                . "WHERE option_name LIKE '%_transient_pmir_new_token_%'"),
            'plain' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} "
                . "WHERE option_value LIKE %s", '%' . $wpdb->esc_like($t) . '%')),
        ]);
        """.replace("__TOKEN__", json.dumps(token))
        )
        assert leaked == {"transients": 0, "plain": 0}, leaked
        assert status_code(ENV["MIRROR_TOKEN"]) == 401
        assert status_code(token) == 200
        again = opener.open(settings_url, timeout=20).read().decode()
        assert token not in again, "the token must be shown only once"
        assert web_php("echo json_encode(get_option('pmir_token_hash'));") == stored_hash

        # Retry the failed post through the link the lists page holds.
        page = opener.open(lists_url, timeout=20).read().decode()
        links = [
            html_lib.unescape(match.group(1)) for match in re.finditer(r'href="([^"]*action=pmir_retry[^"]*)"', page)
        ]
        links = [link for link in links if urn in urllib.parse.unquote(link)]
        assert links, "retry link for the failed post"
        response = opener.open(urllib.request.Request(links[0], headers={"Referer": lists_url}), timeout=20)
        page = response.read().decode()
        assert response.geturl().startswith(lists_url), response.geturl()
        assert "queued for retry" in page
        state = web_php(
            "global $wpdb; echo json_encode($wpdb->get_row($wpdb->prepare("
            "'SELECT state, attempts, error, retry_at FROM ' . pmir_table('jobs') . ' WHERE urn = %s', "
            + json.dumps(urn)
            + "), ARRAY_A));"
        )
        assert state["state"] == "pending" and int(state["attempts"]) == 0, state
        assert state["error"] is None and int(state["retry_at"]) == 0, state
    finally:
        if subscriber_id:
            php(
                "require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user("
                + str(subscriber_id)
                + "); echo json_encode(true);"
            )
        web_php(
            """
        global $wpdb;
        $wpdb->delete(pmir_table('jobs'), ['urn' => __URN__]);
        $wpdb->delete(pmir_table('images'), ['post_urn' => __URN__]);
        $saved = json_decode(base64_decode('__SAVED__'), true);
        foreach ($saved as $name => $value) {
            if ($value === null) {
                delete_option($name);
            } else {
                update_option($name, $value, false);
            }
        }
        echo 1;
        """.replace("__URN__", json.dumps(urn)).replace(
                "__SAVED__", base64.b64encode(json.dumps(saved).encode()).decode()
            )
        )


def main():
    result = subprocess.run(
        ["docker", "compose", "run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/admin_cli.php"],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    admin_flow()
    print(f"PASS admin ({summary['checks']} CLI checks + wp-admin HTTP flow)")


if __name__ == "__main__":
    main()
