"""Run the work notice and health checks, and prove Make's requests alone finish an import."""

import base64
import json
import os
import subprocess
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())
PORT = ENV.get("LAB_PORT", "8088")
BASE = os.environ.get("PUBLIC_BASE") or f"http://{ENV['SITE_HOST']}:{PORT}/wp-json/post-mirror/v1"
ORG = "urn:li:organization:123456"
URN = "urn:li:share:6450"
IMAGE_URN = "urn:li:image:W6450-1"


def compose(*args, **kw):
    return subprocess.run(["docker", "compose", *args], cwd=LAB, text=True, capture_output=True, **kw, check=False)


def php(code):
    # WP-Cron also runs at shutdown in WP-CLI, where the loopback address is
    # unreachable and leaves its lock behind. Only the HTTP trigger starts cron.
    result = compose("run", "--rm", "-T", "cli", "wp", "eval", "$_SERVER['REQUEST_URI'] = '/wp-cron.php'; " + code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout)


def web_php(code):
    result = compose("exec", "-T", "web", "php", "-r", "require '/var/www/html/wp-load.php'; " + code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout)


def db_query(sql):
    env = dict(os.environ, MYSQL_PWD=ENV["DB_PASSWORD"])
    result = subprocess.run(
        [
            "docker",
            "compose",
            "exec",
            "-T",
            "-e",
            "MYSQL_PWD",
            "db",
            "mariadb",
            "-uwordpress",
            "wordpress",
            "-N",
            "-B",
            "-e",
            sql,
        ],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
        env=env,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return result.stdout.strip()


def call(path, body=None):
    headers = {
        "Authorization": "Bearer " + ENV["MIRROR_TOKEN"],
        "Content-Type": "application/json",
        "User-Agent": "post-mirror-test",
    }
    request = urllib.request.Request(
        f"{BASE}/{path}", headers=headers, data=None if body is None else json.dumps(body).encode()
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            return response.status, json.load(response)
    except urllib.error.HTTPError as error:
        return error.code, json.load(error)


def wait_for_disable_wp_cron(expected, timeout=15):
    site = os.environ.get("PUBLIC_SITE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"
    deadline = time.time() + timeout
    while time.time() < deadline:
        request = urllib.request.Request(
            f"{site}/wp-json/pmir-test/v1/config?t={time.time_ns()}",
            headers={"Cache-Control": "no-cache", "User-Agent": "post-mirror-test"},
        )
        try:
            with urllib.request.urlopen(request, timeout=5) as response:
                if bool(json.load(response).get("disable_wp_cron")) is expected:
                    return
        except (urllib.error.URLError, TimeoutError, json.JSONDecodeError):
            pass
        time.sleep(0.2)
    raise AssertionError(f"site did not report DISABLE_WP_CRON={expected} within {timeout}s")


CLEANUP = """
global $wpdb;
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$wpdb->delete($jobs, ['urn' => %s]);
$wpdb->delete($images, ['post_urn' => %s]);
foreach (get_posts(['post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
    'meta_key' => '_linkedin_mirror_source', 'meta_value' => %s, 'fields' => 'ids']) as $id) {
    wp_delete_post($id, true);
}
foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
    'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => %s, 'fields' => 'ids']) as $id) {
    wp_delete_attachment($id, true);
}
echo 1;
"""


def make_only():
    """Self-request and WP-Cron are blocked: Make's prepare and images requests finish the import."""
    web_php(CLEANUP % ((json.dumps(URN),) * 4))
    saved = web_php("echo json_encode(['org' => get_option('pmir_organization', null)]);")
    web_php(
        """
    global $wpdb;
    $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'test_paused' WHERE state = 'pending'");
    update_option('pmir_organization', __ORG__);
    update_option('pmir_test_no_loopback', 1);
    update_option('pmir_test_no_cron', 1);
    update_option('pmir_test_log_http', 1);
    delete_option('pmir_test_http_log');
    delete_option('pmir_last_run');
    wp_clear_scheduled_hook('pmir_worker');
    delete_transient('doing_cron');
    echo 1;
    """.replace("__ORG__", json.dumps(ORG))
    )
    try:
        payload = {
            "id": URN,
            "author": ORG,
            "visibility": "PUBLIC",
            "lifecycleState": "PUBLISHED",
            "publishedAt": 1600000064500,
            "commentary": "Synthetic Make-only import\n\nBody.",
            "content": {"media": {"id": IMAGE_URN, "altText": "Photo"}},
        }
        started = time.time()
        status, reply = call("prepare", {"requested_ids": [URN], "response": {"results": {URN: payload}}})
        prepare_seconds = time.time() - started
        assert status == 200 and reply["accepted"] == 1, (status, reply)
        assert len(reply["image_batches"]) == 1, reply
        batch_urns = [urllib.parse.unquote(u) for u in reply["image_batches"][0]["ids_query"][5:-1].split(",")]
        assert batch_urns == [IMAGE_URN], batch_urns

        started = time.time()
        status, images = call(
            "images",
            {
                "results": {
                    IMAGE_URN: {
                        "id": IMAGE_URN,
                        "status": "AVAILABLE",
                        "downloadUrl": f"https://fake.licdn.com/photo/{IMAGE_URN[-6:]}?sig=secret",
                        "downloadUrlExpiresAt": int((time.time() + 3600) * 1000),
                    }
                }
            },
        )
        images_seconds = time.time() - started
        assert status == 200 and images["supplied_references"] == 1, (status, images)
        assert images_seconds < 60, f"Make's request took {images_seconds:.1f}s"

        # No visit, no WP-Cron and no loopback: only the images request could have run the worker.
        status, current = call("status")
        assert status == 200, status
        state = web_php(
            "global $wpdb; echo json_encode($wpdb->get_var($wpdb->prepare("
            f"'SELECT state FROM ' . pmir_table('jobs') . ' WHERE urn = %s', {json.dumps(URN)})));"
        )
        assert state == "imported", state
        post = web_php(
            """
        $id = pmir_find_post(__URN__, pmir_post_slug(__URN__))['id'];
        $attachment = pmir_find_media(__URN__, __IMAGE__)['id'] ?? null;
        echo json_encode([
            'id' => $id,
            'status' => $id ? get_post_status($id) : null,
            'thumb' => $id ? (int) get_post_thumbnail_id($id) : 0,
            'attachment' => $attachment,
            'file' => $attachment ? is_readable(get_attached_file($attachment)) : false,
        ]);
        """.replace("__URN__", json.dumps(URN)).replace("__IMAGE__", json.dumps(IMAGE_URN))
        )
        assert post["id"] and post["status"] == "pending", post
        assert post["attachment"] and post["file"] and post["thumb"] == post["attachment"], post
        assert current["health"]["ok"] is True, current["health"]
        assert current["last_asked"], current["last_asked"]
        assert current["last_run"] and current["last_run"]["steps"] >= 2, current["last_run"]
        log = web_php("echo json_encode(get_option('pmir_test_http_log', []));")
        assert not any("/post-mirror/v1/work" in url for url in log), log
        assert any("wp-cron.php" in url for url in log), log
        scheduled = web_php("echo json_encode((bool) wp_next_scheduled('pmir_worker'));")
        assert scheduled, "the single worker event should stay queued when WP-Cron cannot run it"
        print(f"PASS make-only import ({prepare_seconds:.1f}s + {images_seconds:.1f}s in Make's requests)")
    finally:
        web_php("""
        global $wpdb;
        $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'pending' WHERE state = 'test_paused'");
        delete_option('pmir_test_no_loopback');
        delete_option('pmir_test_no_cron');
        delete_option('pmir_test_log_http');
        delete_option('pmir_test_http_log');
        wp_clear_scheduled_hook('pmir_worker');
        delete_transient('doing_cron');
        echo 1;
        """)
        if saved["org"] is None:
            web_php("delete_option('pmir_organization'); echo 1;")
        else:
            web_php(f"update_option('pmir_organization', {json.dumps(saved['org'])}); echo 1;")
        web_php(CLEANUP % ((json.dumps(URN),) * 4))


def busy_cron():
    """Work that comes due while another plugin's WP-Cron job runs starts when that job ends."""
    urn = "urn:li:share:7650"
    cleanup = CLEANUP % ((json.dumps(urn),) * 4)
    lock_sql = "SELECT COUNT(*) FROM wp_options WHERE option_name = '_transient_doing_cron'"
    state_sql = f"SELECT state FROM wp_pmir_jobs WHERE urn = '{urn}'"
    site = os.environ.get("PUBLIC_SITE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"
    web_php(cleanup)
    tick = web_php("echo json_encode(wp_next_scheduled('pmir_tick'));")
    org = web_php("echo json_encode(get_option('pmir_organization', null));")
    payload = {
        "id": urn,
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1600000064900,
        "commentary": "Busy cron import\n\nBody.",
        "content": {},
    }
    try:
        # Let WordPress's own due jobs finish, so that the slow one is the only one.
        for _ in range(60):
            web_php("wp_clear_scheduled_hook('pmir_tick'); wp_clear_scheduled_hook('pmir_worker'); echo 1;")
            if web_php("echo json_encode(count(wp_get_ready_cron_jobs()));") == 0 and db_query(lock_sql) == "0":
                break
            time.sleep(1)
        else:
            raise AssertionError("WP-Cron never became idle")
        web_php(
            f"update_option('pmir_organization', {json.dumps(ORG)});"
            "wp_schedule_single_event(time() - 1, 'pmir_test_slow_job'); echo 1;"
        )

        def run_slow_job():
            request = urllib.request.Request(f"{site}/wp-cron.php", headers={"User-Agent": "post-mirror-test"})
            with urllib.request.urlopen(request, timeout=60) as response:
                response.read()

        slow_job = threading.Thread(target=run_slow_job)
        slow_job.start()
        time.sleep(3)
        web_php(
            """
        global $wpdb;
        $wpdb->insert(pmir_table('jobs'), ['urn' => __URN__, 'payload' => base64_decode('__PAYLOAD__'),
            'published_ms' => 1600000064900, 'state' => 'pending', 'links_ready' => 1, 'ready_at' => time()]);
        pmir_schedule_work();
        echo 1;
        """.replace("__URN__", json.dumps(urn)).replace(
                "__PAYLOAD__", base64.b64encode(json.dumps(payload).encode()).decode()
            )
        )
        assert db_query(lock_sql) == "1", "the slow job should still hold the cron lock"
        assert db_query(state_sql) == "pending"
        slow_job.join()
        # Only the database is read from here on: nothing visits the site.
        deadline = time.time() + 20
        while db_query(state_sql) != "imported":
            assert time.time() < deadline, "the work was not started when the other job ended"
            time.sleep(1)
        print("PASS busy cron (work starts when another plugin's job ends)")
    finally:
        web_php(cleanup)
        if org is not None:
            web_php(f"update_option('pmir_organization', {json.dumps(org)}, false); echo 1;")
        if tick:
            web_php(f"wp_schedule_event({int(tick)}, 'pmir_minute', 'pmir_tick'); echo 1;")


def disable_wp_cron():
    """With DISABLE_WP_CRON, Make's requests still run one inline round and leave the event for system cron."""
    urn = "urn:li:share:6453"
    image_urn = "urn:li:image:D6453-1"
    web_php(CLEANUP % ((json.dumps(urn),) * 4))
    original = compose("exec", "-T", "web", "cat", "/var/www/html/wp-config.php")
    assert original.returncode == 0, original.stderr
    marker = "/* That's all, stop editing! Happy publishing. */"
    assert marker in original.stdout, "lab wp-config.php has the expected marker"
    patched = original.stdout.replace(marker, "define('DISABLE_WP_CRON', true);\n\n" + marker, 1)
    saved = web_php(
        "echo json_encode(['org' => get_option('pmir_organization', null), "
        "'no_loopback' => get_option('pmir_test_no_loopback', null), "
        "'log_http' => get_option('pmir_test_log_http', null)]);"
    )
    try:
        written = compose("exec", "-T", "web", "sh", "-c", "cat > /var/www/html/wp-config.php", input=patched)
        assert written.returncode == 0, written.stderr
        web_php(
            """
        global $wpdb;
        $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'test_paused' WHERE state = 'pending'");
        update_option('pmir_organization', __ORG__);
        update_option('pmir_test_no_loopback', 1);
        update_option('pmir_test_log_http', 1);
        delete_option('pmir_test_http_log');
        delete_option('pmir_last_run');
        delete_transient('doing_cron');
        wp_clear_scheduled_hook('pmir_worker');
        echo 1;
        """.replace("__ORG__", json.dumps(ORG))
        )
        wait_for_disable_wp_cron(True)
        payload = {
            "id": urn,
            "author": ORG,
            "visibility": "PUBLIC",
            "lifecycleState": "PUBLISHED",
            "publishedAt": 1600000064530,
            "commentary": "Disabled WP-Cron import\n\nBody.",
            "content": {"media": {"id": image_urn, "altText": "Photo"}},
        }
        status, reply = call("prepare", {"requested_ids": [urn], "response": {"results": {urn: payload}}})
        assert status == 200 and reply["accepted"] == 1, (status, reply)
        status, images = call(
            "images",
            {
                "results": {
                    image_urn: {
                        "id": image_urn,
                        "status": "AVAILABLE",
                        "downloadUrl": "https://fake.licdn.com/photo/D6453-1?sig=secret",
                        "downloadUrlExpiresAt": int((time.time() + 3600) * 1000),
                    }
                }
            },
        )
        assert status == 200 and images["supplied_references"] == 1, (status, images)
        state = web_php(
            "global $wpdb; echo json_encode($wpdb->get_var($wpdb->prepare("
            f"'SELECT state FROM ' . pmir_table('jobs') . ' WHERE urn = %s', {json.dumps(urn)})));"
        )
        assert state == "imported", state
        scheduled = web_php("echo json_encode((bool) wp_next_scheduled('pmir_worker'));")
        assert scheduled, "system cron still has the single worker event"
        log = web_php("echo json_encode(get_option('pmir_test_http_log', []));")
        assert not any("wp-cron.php" in url for url in log), log
        print("PASS disabled WP-Cron import")
    finally:
        restored = compose("exec", "-T", "web", "sh", "-c", "cat > /var/www/html/wp-config.php", input=original.stdout)
        assert restored.returncode == 0, restored.stderr
        web_php(
            """
        global $wpdb;
        $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'pending' WHERE state = 'test_paused'");
        wp_clear_scheduled_hook('pmir_worker');
        delete_transient('doing_cron');
        delete_option('pmir_test_log_http');
        delete_option('pmir_test_http_log');
        echo 1;
        """
        )
        wait_for_disable_wp_cron(False)
        options = {
            "org": "pmir_organization",
            "no_loopback": "pmir_test_no_loopback",
            "log_http": "pmir_test_log_http",
        }
        for name, value in saved.items():
            option = options[name]
            if value is None:
                web_php(f"delete_option({json.dumps(option)}); echo 1;")
            else:
                web_php(f"update_option({json.dumps(option)}, {json.dumps(value)}, false); echo 1;")
        web_php(CLEANUP % ((json.dumps(urn),) * 4))


def no_visitor_chain():
    """A round inside WP-Cron starts the next round without anyone visiting the site."""
    urns = [f"urn:li:share:{7601 + index}" for index in range(14)]
    cleanup_php = """
global $wpdb;
$urns = __URNS__;
$in = "'" . implode("','", $urns) . "'";
$wpdb->query("DELETE FROM " . pmir_table('jobs') . " WHERE urn IN ($in)");
$wpdb->query("DELETE FROM " . pmir_table('images') . " WHERE post_urn IN ($in)");
$wpdb->query("DELETE FROM " . pmir_table('links') . " WHERE post_urn IN ($in)");
foreach ($urns as $urn) {
    foreach (get_posts(['post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
        wp_delete_post($id, true);
    }
    foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
        wp_delete_attachment($id, true);
    }
}
"""
    tick = php(
        "$event = wp_get_scheduled_event('pmir_tick');"
        "echo json_encode($event ? ['timestamp' => (int) $event->timestamp, 'schedule' => $event->schedule] : null);"
    )
    saved = php(
        "echo json_encode(["
        "'org' => get_option('pmir_organization', null),"
        "'author' => get_option('pmir_author', null),"
        "'no_loopback' => get_option('pmir_test_no_loopback', null),"
        "'no_cron' => get_option('pmir_test_no_cron', null),"
        "'log_http' => get_option('pmir_test_log_http', null),"
        "'http_log' => get_option('pmir_test_http_log', null)"
        "]);"
    )
    setup = (
        cleanup_php.replace("__URNS__", json.dumps(urns))
        + """
global $wpdb;
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$wpdb->query("UPDATE $jobs SET state = 'test_paused' WHERE state = 'pending'");
update_option('pmir_organization', __ORG__);
update_option('pmir_author', 1);
delete_option('pmir_test_no_loopback');
delete_option('pmir_test_no_cron');
delete_option('pmir_test_log_http');
delete_option('pmir_test_http_log');
delete_option('pmir_last_run');
wp_clear_scheduled_hook('pmir_worker');
wp_clear_scheduled_hook('pmir_tick');
delete_transient('doing_cron');
foreach (__URNS__ as $index => $urn) {
    $image_urn = 'urn:li:image:NV' . $index . '-1';
    $payload = [
        'id' => $urn,
        'author' => __ORG__,
        'visibility' => 'PUBLIC',
        'lifecycleState' => 'PUBLISHED',
        'publishedAt' => 1600000064700 + $index,
        'commentary' => "No visitor import $index\\n\\nBody.",
        'content' => ['media' => ['id' => $image_urn, 'altText' => 'Photo']],
    ];
    $wpdb->insert($jobs, [
        'urn' => $urn,
        'payload' => wp_json_encode($payload),
        'published_ms' => 1600000064700 + $index,
        'state' => 'pending',
        'links_ready' => 1,
        'ready_at' => time(),
    ]);
    $wpdb->insert($images, [
        'post_urn' => $urn,
        'position' => 1,
        'urn' => $image_urn,
        'url' => 'https://fake.licdn.com/photo/NV' . $index . '?sig=secret',
        'expires' => time() + 3600,
        'alt' => 'Photo ' . $index,
    ]);
}
wp_schedule_single_event(time() + 2, 'pmir_worker');
echo json_encode(['ok' => true]);
""".replace("__ORG__", json.dumps(ORG)).replace("__URNS__", json.dumps(urns))
    )
    try:
        assert php(setup) == {"ok": True}
        site = os.environ.get("PUBLIC_SITE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"
        time.sleep(2.5)
        started = time.time()
        trigger = urllib.request.Request(f"{site}/wp-cron.php", headers={"User-Agent": "post-mirror-test"})
        with urllib.request.urlopen(trigger, timeout=60) as response:
            response.read()
        in_list = "','".join(urns)
        imported_sql = (
            "SELECT COUNT(*) FROM wp_pmir_jobs WHERE urn IN ('" + in_list + "') AND state = 'imported' AND wp_id > 0"
        )
        posts_sql = (
            "SELECT COUNT(*) FROM wp_posts p JOIN wp_postmeta m ON m.post_id = p.ID "
            "AND m.meta_key = '_linkedin_mirror_source' "
            "WHERE p.post_type = 'post' AND p.post_status = 'pending' "
            "AND m.meta_value IN ('" + in_list + "')"
        )
        deadline = started + 240
        last_count = -1
        last_progress = time.time()
        while time.time() < deadline:
            imported = int(db_query(imported_sql))
            if imported == len(urns):
                break
            if imported != last_count:
                last_count = imported
                last_progress = time.time()
            elif time.time() - last_progress > 30:
                state = php(
                    "global $wpdb; $due = [];"
                    "foreach (_get_cron_array() as $at => $hooks) {"
                    " if ($at <= time()) { $due[$at - time()] = array_keys($hooks); } }"
                    "echo json_encode(['due' => $due, 'doing_cron' => get_transient('doing_cron'),"
                    " 'now' => microtime(true),"
                    " 'last_run' => get_option('pmir_last_run'), 'worker' => wp_next_scheduled('pmir_worker'),"
                    " 'lock_free' => $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', pmir_db_lock_name())),"
                    " 'jobs' => $wpdb->get_results('SELECT state, attempts, error, COUNT(*) AS n FROM '"
                    " . pmir_table('jobs') . ' GROUP BY state, attempts, error')]);"
                )
                raise AssertionError(
                    f"import stopped at {imported}/{len(urns)} after {time.time() - started:.1f}s: {json.dumps(state)}"
                )
            time.sleep(1)
        else:
            raise AssertionError(f"import did not finish: {db_query(imported_sql)}/{len(urns)}")
        assert int(db_query(posts_sql)) == len(urns), "all imported posts exist"
        print(f"PASS no-visitor chain ({len(urns)} posts with one image in {time.time() - started:.1f}s)")
    finally:
        cleanup = (
            cleanup_php.replace("__URNS__", json.dumps(urns))
            + """
global $wpdb;
$wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'pending' WHERE state = 'test_paused'");
wp_clear_scheduled_hook('pmir_worker');
delete_transient('doing_cron');
delete_option('pmir_test_log_http');
delete_option('pmir_test_http_log');
echo json_encode(['ok' => true]);
"""
        )
        php(cleanup)
        options = {
            "org": "pmir_organization",
            "author": "pmir_author",
            "no_loopback": "pmir_test_no_loopback",
            "no_cron": "pmir_test_no_cron",
            "log_http": "pmir_test_log_http",
            "http_log": "pmir_test_http_log",
        }
        for name, value in saved.items():
            option = options[name]
            if value is None:
                php(f"delete_option({json.dumps(option)}); echo json_encode(1);")
            else:
                php(f"update_option({json.dumps(option)}, {json.dumps(value)}, false); echo json_encode(1);")
        if tick is not None:
            php(
                f"wp_clear_scheduled_hook('pmir_tick');"
                f"wp_schedule_event({int(tick['timestamp'])}, {json.dumps(tick['schedule'])}, 'pmir_tick');"
                "echo json_encode(1);"
            )
        db_query(
            "DELETE FROM wp_options WHERE option_name IN ('_transient_doing_cron', '_transient_timeout_doing_cron')"
        )


def setup_gate():
    """Make's posts are refused with 503 until an organisation and author exist."""
    saved = web_php(
        "echo json_encode(['org' => get_option('pmir_organization', null), "
        "'author' => get_option('pmir_author', null)]);"
    )
    urn = "urn:li:share:6451"
    payload = {
        "id": urn,
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1600000064510,
        "commentary": "Setup gate\n\nBody.",
        "content": {},
    }
    try:
        web_php("update_option('pmir_organization', ''); update_option('pmir_author', 0); echo 1;")
        status, reply = call("prepare", {"requested_ids": [urn], "response": {"results": {urn: payload}}})
        assert status == 503, (status, reply)
        error = reply.get("error", "")
        assert "organisation" in error and "author" in error and "Settings > Post Mirror" in error, reply
        status, current = call("status")
        assert status == 200 and current["health"]["ok"] is False, current["health"]
        assert error in current["health"]["messages"], current["health"]
        counts = web_php(
            """
        global $wpdb;
        echo json_encode([
            'jobs' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . pmir_table('jobs')
                . ' WHERE urn = %%s', %s)),
            'images' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . pmir_table('images')
                . ' WHERE post_urn = %%s', %s)),
            'links' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . pmir_table('links')
                . ' WHERE post_urn = %%s', %s)),
            'seen' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . pmir_table('seen_posts')
                . ' WHERE urn = %%s', %s)),
        ]);
        """
            % ((json.dumps(urn),) * 4)
        )
        assert counts == {"jobs": 0, "images": 0, "links": 0, "seen": 0}, counts

        web_php(f"update_option('pmir_organization', {json.dumps(ORG)}); update_option('pmir_author', 0); echo 1;")
        status, reply = call("prepare", {"requested_ids": [urn], "response": {"results": {urn: payload}}})
        assert status == 503, (status, reply)
        error = reply.get("error", "")
        assert "author" in error and "organisation" not in error, reply
        status, current = call("status")
        assert error in current["health"]["messages"], current["health"]
        print("PASS setup gate (503 before organisation and author are set)")
    finally:
        if saved["org"] is None:
            web_php("delete_option('pmir_organization'); echo 1;")
        else:
            web_php(f"update_option('pmir_organization', {json.dumps(saved['org'])}); echo 1;")
        if saved["author"] is None:
            web_php("delete_option('pmir_author'); echo 1;")
        else:
            web_php(f"update_option('pmir_author', {int(saved['author'])}); echo 1;")


def existing_post():
    """A pending job whose post is already published must finish without downloading anything."""
    urn = "urn:li:share:6452"
    old_slug = "linkedin-share-6452"
    script = (
        """
    global $wpdb;
    $urn = __URN__;
    $saved = [
        'org' => get_option('pmir_organization', null),
        'author' => get_option('pmir_author', null),
        'log_http' => get_option('pmir_test_log_http', null),
        'http_log' => get_option('pmir_test_http_log', null),
        'hosts' => get_option('pmir_test_hosts', null),
        'http' => get_option('pmir_test_http', null),
        'no_loopback' => get_option('pmir_test_no_loopback', null),
    ];
    $paused = $wpdb->get_col("SELECT urn FROM " . pmir_table('jobs') . " WHERE state = 'pending'");
    $post_id = 0;
    try {
        foreach (['jobs' => 'urn', 'images' => 'post_urn', 'links' => 'post_urn'] as $name => $column) {
            $wpdb->delete(pmir_table($name), [$column => $urn]);
        }
        foreach (get_posts(['post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
            wp_delete_post($id, true);
        }
        foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
            wp_delete_attachment($id, true);
        }
        $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'test_paused' WHERE state = 'pending'");
        update_option('pmir_organization', __ORG__);
        update_option('pmir_author', 1);
        update_option('pmir_test_log_http', 1);
        delete_option('pmir_test_http_log');
        update_option('pmir_test_hosts', ['lnkd.in' => ['93.184.216.34']], false);
        update_option('pmir_test_http', [[
            'https://lnkd.in/nofetch' => [
                'code' => 200,
                'headers' => ['content-type' => 'text/html'],
                'body' => '<title>Should not be fetched</title>',
            ],
        ]][0], false);
        $post_id = (int) wp_insert_post(wp_slash([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Existing post found by its old slug',
            'post_content' => 'Already on the site.',
            'post_name' => __SLUG__,
        ]), true);
        $payload = [
            'id' => $urn,
            'author' => __ORG__,
            'visibility' => 'PUBLIC',
            'lifecycleState' => 'PUBLISHED',
            'publishedAt' => 1600000064520,
            'commentary' => "Existing post with two images\\n\\nBody https://lnkd.in/nofetch",
            'content' => ['multiImage' => ['images' => [
                ['id' => 'urn:li:image:E6452-1', 'altText' => 'First image'],
                ['id' => 'urn:li:image:E6452-2', 'altText' => 'Second image'],
            ]]],
        ];
        $wpdb->insert(pmir_table('jobs'), [
            'urn' => $urn,
            'payload' => wp_json_encode($payload),
            'published_ms' => 1600000064520,
            'state' => 'pending',
            'links_ready' => 0,
        ]);
        foreach ([1, 2] as $position) {
            $wpdb->insert(pmir_table('images'), [
                'post_urn' => $urn,
                'position' => $position,
                'urn' => 'urn:li:image:E6452-' . $position,
                'url' => 'https://fake.licdn.com/photo/E6452-' . $position . '?sig=secret',
                'expires' => time() + 3600,
                'alt' => 'Image ' . $position,
            ]);
        }
        $wpdb->insert(pmir_table('links'), [
            'post_urn' => $urn,
            'position' => 1,
            'url' => 'https://lnkd.in/nofetch',
            'resolved' => 0,
        ]);
        for ($step = 0; $step < 6; $step++) {
            $job = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s",
                $urn,
            ));
            if (!$job || $job->state !== 'pending') {
                break;
            }
            pmir_step($job);
        }
        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . pmir_table('jobs') . " WHERE urn = %s",
            $urn,
        ));
        $attachments = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_linkedin_mirror_post_source' AND meta_value = %s",
            $urn,
        ));
        $result = [
            'post_id' => $post_id,
            'wp_id' => $job ? (int) $job->wp_id : 0,
            'state' => $job ? (string) $job->state : '',
            'attempts' => $job ? (int) $job->attempts : -1,
            'error' => $job ? $job->error : null,
            'payload' => $job ? $job->payload : null,
            'images' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM " . pmir_table('images') . " WHERE post_urn = %s",
                $urn,
            )),
            'links' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM " . pmir_table('links') . " WHERE post_urn = %s",
                $urn,
            )),
            'attachments' => array_map('intval', $attachments),
            'http_log' => array_values((array) get_option('pmir_test_http_log', [])),
        ];
    } finally {
        foreach ($paused as $paused_urn) {
            $wpdb->update(pmir_table('jobs'), ['state' => 'pending'], ['urn' => $paused_urn, 'state' => 'test_paused']);
        }
        if ($post_id) {
            wp_delete_post($post_id, true);
        }
        foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
            'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
            wp_delete_attachment($id, true);
        }
        foreach (['jobs' => 'urn', 'images' => 'post_urn', 'links' => 'post_urn'] as $name => $column) {
            $wpdb->delete(pmir_table($name), [$column => $urn]);
        }
        foreach ([
            'pmir_organization' => $saved['org'],
            'pmir_author' => $saved['author'],
            'pmir_test_log_http' => $saved['log_http'],
            'pmir_test_http_log' => $saved['http_log'],
            'pmir_test_hosts' => $saved['hosts'],
            'pmir_test_http' => $saved['http'],
            'pmir_test_no_loopback' => $saved['no_loopback'],
        ] as $name => $value) {
            if ($value === null) {
                delete_option($name);
            } else {
                update_option($name, $value, false);
            }
        }
    }
    echo json_encode($result);
    """.replace("__URN__", json.dumps(urn))
        .replace("__ORG__", json.dumps(ORG))
        .replace("__SLUG__", json.dumps(old_slug))
    )
    result = web_php(script)
    assert result["post_id"] > 0, result
    assert result["state"] == "imported", result
    assert result["wp_id"] == result["post_id"], result
    assert result["attempts"] == 0 and result["error"] is None and result["payload"] is None, result
    assert result["images"] == 0, result
    assert result["links"] == 0, result
    assert result["attachments"] == [], result
    assert result["http_log"] == [], result
    print("PASS existing post (found first: no image or link fetched)")


def main():
    result = subprocess.run(
        ["docker", "compose", "run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/work_cli.php"],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS work notices ({summary['checks']} checks)")
    setup_gate()
    existing_post()
    make_only()
    no_visitor_chain()
    busy_cron()
    disable_wp_cron()


if __name__ == "__main__":
    main()
