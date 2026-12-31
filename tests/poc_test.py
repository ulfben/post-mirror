"""Drive the test site as Make would, and check what WordPress ends up with.

Run on the VM: python3 tests/poc_test.py <scenario>. Uses synthetic posts only.
Each scenario removes its own queue rows, posts and attachments when it ends,
even after a failure; set LWM_REFERENCE to use a reference checkout of
linkedin-wordpress-mirror with parity.
"""

import http.client
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())
# PUBLIC_BASE sends Make's requests through the tunnel, as Make does.
PORT = ENV.get("LAB_PORT", "8088")
BASE = os.environ.get("PUBLIC_BASE") or f"http://{ENV['SITE_HOST']}:{PORT}/wp-json/post-mirror/v1"
ORG = "urn:li:organization:123456"


def call(path, body=None, token=None, header="Authorization", headers=None):
    value = ("Bearer " if header == "Authorization" else "") + (token or ENV["MIRROR_TOKEN"])
    all_headers = {header: value, "Content-Type": "application/json", "User-Agent": "post-mirror-test"}
    all_headers.update(headers or {})
    request = urllib.request.Request(
        f"{BASE}/{path}", headers=all_headers, data=None if body is None else json.dumps(body).encode()
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as r:
            return r.status, json.load(r)
    except urllib.error.HTTPError as e:
        return e.code, json.load(e)


def call_raw(path, body, content_type, token=None):
    request = urllib.request.Request(
        f"{BASE}/{path}",
        headers={
            "Authorization": "Bearer " + (token or ENV["MIRROR_TOKEN"]),
            "Content-Type": content_type,
            "User-Agent": "post-mirror-test",
        },
        data=body,
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as r:
            return r.status, json.load(r)
    except urllib.error.HTTPError as e:
        return e.code, json.load(e)


def call_chunked(path, body, content_type="application/json", token=None):
    """Send a chunked request with no Content-Length header."""
    parsed = urllib.parse.urlparse(BASE)
    assert parsed.hostname, BASE
    connection = http.client.HTTPConnection(parsed.hostname, parsed.port or 80, timeout=60)
    request_path = parsed.path.rstrip("/") + "/" + path
    connection.putrequest("POST", request_path)
    connection.putheader("Authorization", "Bearer " + (token or ENV["MIRROR_TOKEN"]))
    connection.putheader("Content-Type", content_type)
    connection.putheader("Transfer-Encoding", "chunked")
    connection.putheader("User-Agent", "post-mirror-test")
    connection.endheaders()
    connection.send(f"{len(body):x}\r\n".encode() + body + b"\r\n0\r\n\r\n")
    response = connection.getresponse()
    data = response.read()
    connection.close()
    return response.status, json.loads(data)


def compose(*args, **kw):
    return subprocess.run(["docker", "compose", *args], cwd=LAB, text=True, capture_output=True, **kw, check=False)


def php(code):
    r = compose("run", "--rm", "-T", "cli", "wp", "eval", code)
    assert r.returncode == 0, r.stderr
    return json.loads(r.stdout)


def post(n, images=0, text=None, **extra):
    urn = f"urn:li:share:{n}"
    media = [{"id": f"urn:li:image:I{n}-{i}", "altText": f"Photo {i}"} for i in range(1, images + 1)]
    content = {"multiImage": {"images": media}} if images > 1 else {"media": media[0]} if media else {}
    return {
        "id": urn,
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1600000000123 + n * 1000,
        "commentary": text or f"Synthetic post {n}\n\nBody.",
        "content": content,
    } | extra


def prepare(posts, headers=None):
    ids = [p["id"] for p in posts]
    return call(
        "prepare", {"requested_ids": ids, "response": {"results": {p["id"]: p for p in posts}}}, headers=headers
    )


def supply(reply, name="photo", headers=None):
    """Answer image batches the way the LinkedIn module in Make does."""
    total = 0
    for batch in reply["image_batches"]:
        urns = [urllib.parse.unquote(u) for u in batch["ids_query"][5:-1].split(",")]
        status, r = call(
            "images",
            {
                "results": {
                    u: {
                        "id": u,
                        "status": "AVAILABLE",
                        "downloadUrl": f"https://fake.licdn.com/{name}/{u[-6:]}?sig=secret",
                        "downloadUrlExpiresAt": int((time.time() + 3600) * 1000),
                    }
                    for u in urns
                }
            },
            headers=headers,
        )
        assert status == 200, r
        total += r["supplied_references"]
    return total


def wait(done, limit):
    start = time.time()
    while time.time() - start < limit:
        s = call("status")[1]
        if done(s):
            return round(time.time() - start, 1), s
        time.sleep(1)
    raise SystemExit(f"TIMEOUT after {limit}s: {json.dumps(call('status')[1])}")


def imported(numbers):
    """True once these posts exist, whatever else the queue holds."""

    def done(s):
        urllib.request.urlopen(f"http://{ENV['SITE_HOST']}:{PORT}/").read(1)  # A visit, which drives WP-Cron.
        waiting = php_jobs(numbers)
        return all(state == "imported" for state in waiting)

    return done


def sql(query):
    r = compose("exec", "-T", "db", "sh", "-c", "mariadb -N -uwordpress -p$MARIADB_PASSWORD wordpress", input=query)
    assert r.returncode == 0, r.stderr
    return r.stdout.strip()


SCENARIO_POSTS = {
    "contract": [1, 2, 3],
    "parity": list(range(400, 412)),
    "bulk": list(range(100, 103)),
    "killed": [200],
    "expired": [300],
    "noloopback": [500],
}
TEST_OPTIONS = [
    "pmir_test_no_loopback",
    "pmir_test_no_cron",
    "pmir_test_log_http",
    "pmir_test_http_log",
    "pmir_test_http",
    "pmir_test_hosts",
]
ACTIVE: set[int] = set()


def track(*numbers):
    ACTIVE.update(numbers)


def cleanup(numbers):
    """Remove a scenario's queue rows, posts, attachments and test switches."""
    urns = [f"urn:li:share:{n}" for n in sorted(set(numbers))]
    if not urns:
        return
    in_urns = ",".join(f"'{urn}'" for urn in urns)
    in_options = ",".join(f"'{option}'" for option in TEST_OPTIONS)
    pending = int(
        sql(f"""select
        (select count(*) from wp_pmir_jobs where urn in ({in_urns}))
        + (select count(*) from wp_pmir_images where post_urn in ({in_urns}))
        + (select count(*) from wp_pmir_links where post_urn in ({in_urns}))
        + (select count(*) from wp_pmir_seen_posts where urn in ({in_urns}))
        + (select count(*) from wp_pmir_requests where urn in ({in_urns}))
        + (select count(*) from wp_postmeta
            where meta_key in ('_linkedin_mirror_source', '_linkedin_mirror_post_source')
            and meta_value in ({in_urns}))
        + (select count(*) from wp_options where option_name in ({in_options}))""")
        or 0
    )
    if pending == 0:
        return
    php(
        """
        global $wpdb;
        $urns = """
        + json.dumps(urns)
        + """;
        $lock = 'pmir_' . md5(DB_NAME . $wpdb->prefix);
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 30)', $lock));
        try {
            foreach ($urns as $urn) {
                $wpdb->delete($wpdb->prefix . 'pmir_jobs', ['urn' => $urn]);
                $wpdb->delete($wpdb->prefix . 'pmir_images', ['post_urn' => $urn]);
                $wpdb->delete($wpdb->prefix . 'pmir_links', ['post_urn' => $urn]);
                $wpdb->delete($wpdb->prefix . 'pmir_seen_posts', ['urn' => $urn]);
                $wpdb->delete($wpdb->prefix . 'pmir_requests', ['urn' => $urn]);
                foreach (get_posts(['post_type' => 'any',
                    'post_status' => ['publish', 'pending', 'draft', 'future', 'private'],
                    'numberposts' => -1, 'meta_key' => '_linkedin_mirror_source',
                    'meta_value' => $urn, 'fields' => 'ids']) as $id) {
                    wp_delete_post($id, true);
                }
                foreach (get_posts(['post_type' => 'attachment',
                    'post_status' => ['inherit', 'publish', 'pending', 'draft', 'future', 'private'],
                    'numberposts' => -1,
                    'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {
                    wp_delete_attachment($id, true);
                }
            }
            foreach ("""
        + json.dumps(TEST_OPTIONS)
        + """ as $option) {
                delete_option($option);
            }
        } finally {
            if ($locked) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
        echo json_encode(['cleaned' => count($urns)]);
    """
    )


def run(name):
    """Run one scenario, always cleaning its queue rows so the next can start."""
    known = set(SCENARIO_POSTS.get(name, []))
    cleanup(known)
    ACTIVE.clear()
    try:
        globals()[name]()
    finally:
        cleanup(known | ACTIVE)


def php_jobs(numbers):
    urns = ",".join(f"'urn:li:share:{n}'" for n in numbers)
    states = sql(f"select state from wp_pmir_jobs where urn in ({urns})").split()
    return states if len(states) == len(list(numbers)) else ["missing"]


def check_posts(numbers, images):
    """Exactly one Pending post per source, one attachment per image, in order, with sizes."""
    found = php("""$o=[];foreach(get_posts(['post_status'=>'any','numberposts'=>-1,
      'meta_key'=>'_linkedin_mirror_source']) as $p){
      preg_match_all('/"id":(\\d+)/',$p->post_content,$m);
      $o[]=['urn'=>get_post_meta($p->ID,'_linkedin_mirror_source',true),'status'=>$p->post_status,'date'=>$p->post_date_gmt,
      'thumb'=>(int)get_post_thumbnail_id($p->ID),'title'=>$p->post_title,'content'=>$p->post_content,
      'images'=>array_map(fn($i)=>[get_post_meta($i,'_linkedin_mirror_image_source',true),
      count(wp_get_attachment_metadata($i)['sizes']??[]),is_readable(get_attached_file($i))],$m[1])];}
      $a=[];foreach(get_posts(['post_type'=>'attachment','numberposts'=>-1]) as $x)
      $a[]=get_post_meta($x->ID,'_linkedin_mirror_image_source',true);
      echo json_encode(['posts'=>$o,'attachments'=>$a]);""")
    for n in numbers:
        mine = [p for p in found["posts"] if p["urn"] == f"urn:li:share:{n}"]
        assert len(mine) == 1, (n, len(mine))
        p = mine[0]
        assert p["status"] == "pending", p["status"]
        assert p["date"] == time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(1600000000 + n)), p["date"]
        assert [i[0] for i in p["images"]] == [f"urn:li:image:I{n}-{i}" for i in range(1, images + 1)], p["images"]
        assert all(i[1] >= 4 and i[2] for i in p["images"]), p["images"]
        assert bool(p["thumb"]) == bool(images)
        for i in range(1, images + 1):
            assert found["attachments"].count(f"urn:li:image:I{n}-{i}") == 1, "duplicate or missing attachment"
    return found


def canonical_entities(text):
    """WordPress 6.9 pads numeric references; later versions keep them short."""
    return re.sub(r"&#0*(\d+);", lambda match: f"&#{int(match.group(1))};", text)


def contract():
    track(1, 2, 3)
    assert call("status", token="x" * 64)[0] == 401
    assert call("status", header="X-Post-Mirror-Token")[0] == 200
    assert call("work", {})[0] == 404, "the old worker endpoint is gone"
    assert call_raw("prepare", b"{}", "text/plain")[0] == 415
    status, reply = call_raw("prepare", b"{", "application/json")
    assert status == 400 and "Invalid JSON" in json.dumps(reply), (status, reply)
    status, reply = call_chunked("prepare", b'{"results":{}}')
    assert status == 200, ("chunked request without Content-Length", status, reply)
    status, reply = call_chunked("images", b'{"results":{}}')
    assert status == 200, ("chunked images request without Content-Length", status, reply)
    status, reply = call_chunked("prepare", b"{")
    assert status == 400 and "Invalid JSON" in json.dumps(reply), (status, reply)
    status, reply = call_raw("prepare", b" " * (4 * 1024 * 1024 + 1), "application/json; charset=utf-8")
    assert (status, reply) == (413, {"error": "Invalid request size"}), (status, reply)
    assert call_raw("images", b"{}", "text/plain")[0] == 415
    assert (call("prepare", {"nonsense": 1}), call_raw("prepare", b"{}", "application/json", token="wrong")) == (
        (400, {"error": "Expected a LinkedIn batch posts response with results"}),
        (401, {"error": "Unauthorized"}),
    )
    assert call_raw("prepare", b"{", "application/json") == (400, {"error": "Invalid JSON payload"})
    assert call("prepare", {"requested_ids": []}) == (
        400,
        {"error": "Expected a LinkedIn batch posts response with results"},
    )
    assert call("prepare", {"response": {"results": {}}}) == (
        400,
        {"error": "Missing requested LinkedIn post IDs"},
    )
    assert call("prepare", {"results": {}, "statuses": "x"}) == (
        400,
        {"error": "Expected LinkedIn status and error maps"},
    )
    assert call("images", {}) == (400, {"error": "Expected a LinkedIn batch images response with results"})
    assert call("images", {"results": {}, "errors": "x"}) == (
        400,
        {"error": "Expected a LinkedIn image error map"},
    )
    assert call("prepare", {"results": {}})[0] == 200
    text = (
        "Hello \\#world and @[Uni \\[X\\]](urn:li:organization:99) by @[Ann](urn:li:person:abc)\nline two "
        "https://example.org/a_b?x=1&y=2.\n\n[gallery ids=1] <script>alert(1)</script> {hashtag|\\#|GameDev} åäö 🎮"
    )
    good, other = post(1, text=text), post(2, author="urn:li:organization:9")
    _, r = call(
        "prepare",
        {
            "requested_ids": [good["id"], other["id"], "urn:li:share:3"],
            "response": {
                "results": {good["id"]: good, other["id"]: other},
                "errors": {"urn:li:share:3": {"status": 404}},
            },
        },
    )
    assert (r["accepted"], r["skipped"], r["not_found"]) == (1, 1, ["urn:li:share:3"]), r
    wait(lambda s: s["counts"].get("imported", 0) >= 1, 40)
    r = prepare([good])[1]
    assert (r["accepted"], r["duplicates"]) == (0, 1), r
    p = [x for x in check_posts([1], 0)["posts"] if x["urn"].endswith(":1")][0]
    print(p["title"])
    print(p["content"])
    c = p["content"]
    assert "[gallery" not in c and "<script" not in c and "#world" in c and "#GameDev" in c and "åäö 🎮" in c
    assert '<a href="https://www.linkedin.com/company/99/">Uni &#91;X&#93;</a>' in canonical_entities(c)


def parity():
    """The same request gives the same answer as the Python receiver."""
    track(*range(400, 412))
    import tempfile

    sys.path.insert(0, str(REFERENCE))
    from linkedin_mirror.queue import Queue

    posts = [
        post(400, 2),
        post(401, 1),
        post(402),
        post(403, author="urn:li:organization:9"),
        post(404, visibility="LOGGED_IN"),
        post(405, publishedAt=None),
        post(406),
        post(410, text="a" * 200, reshareContext={"parent": "urn:li:share:5"}),
        post(411, text="short reshare", reshareContext={"parent": "urn:li:share:6"}),
    ]
    results = {p["id"]: p for p in posts}
    errors = {"urn:li:share:407": {"status": 404}, "urn:li:share:408": {"status": 500}}
    body = {
        "requested_ids": [i for i in results if not i.endswith("406")] + list(errors) + ["urn:li:share:409"],
        "response": {"results": results, "errors": errors, "statuses": {}},
    }
    with tempfile.TemporaryDirectory() as d:
        want = Queue(Path(d) / "q.sqlite3", ORG).prepare(body)
    got = call("prepare", body)[1]
    for r in (want, got):
        r["rejected"].sort(key=lambda x: x["id"])
    # The plugin asks again for the post LinkedIn answered 500 to; the reference
    # receiver only sends out requests that were already open.
    assert want["post_batches"] == [], want
    assert got["post_batches"] == [
        {
            "ids": ["urn:li:share:408"],
            "ids_query": "List(" + urllib.parse.quote("urn:li:share:408", safe="") + ")",
        }
    ], got
    want["post_batches"] = got["post_batches"]
    assert got == want, f"\nwant {want}\ngot  {got}"
    print(json.dumps(got)[:300])
    assert supply(got) == 3


def bulk():
    """Three posts with seven photos of LinkedIn's largest usual size, imported unattended."""
    track(100, 101, 102)
    numbers = range(100, 103)
    t = time.time()
    r = prepare([post(n, 7) for n in numbers])[1]
    assert r["accepted"] == 3 and len(r["image_batches"]) == 2, r
    assert supply(r) == 21
    print("Make's requests took", round(time.time() - t, 1), "s")
    print(wait(imported(numbers), 240))
    check_posts(numbers, 7)


def killed():
    """Kill every web process again and again while images are being imported."""
    track(200)
    r = prepare([post(200, 6)])[1]
    assert supply(r, "huge") == 6
    for _ in range(3):
        time.sleep(4)
        compose("kill", "-s", "KILL", "web")
        print(
            "killed; attempts and images done:",
            sql(
                "select concat(attempts,' ',(select count(attachment_id) from wp_pmir_images "
                "where post_urn=j.urn)) from wp_pmir_jobs j where urn='urn:li:share:200'"
            ),
        )
        compose("up", "-d", "web")
        # Skip the back-off, so every kill lands in the middle of work.
        sql("update wp_pmir_jobs set retry_at=0 where urn='urn:li:share:200'")
        for _ in range(20):
            try:
                call("prepare", {"results": {}})
                break
            except OSError:
                time.sleep(0.5)
    print(wait(imported([200]), 240))
    check_posts([200], 6)


def expired():
    """A refused download asks Make for a new address and then succeeds."""
    track(300)
    r = prepare([post(300, 2)])[1]
    supply(r, "gone")
    _, s = wait(lambda s: any("403" in p["error"] for p in s["problems"]), 20)
    assert "sig=" not in json.dumps(s), "signed address leaked"
    r = call("prepare", {"results": {}})[1]
    assert r["image_batches"], "the recovery scenario should be asked for the image"
    assert supply(r) >= 1
    print(wait(imported([300]), 180))
    check_posts([300], 2)


def quiet():
    """Nobody visits the site, and a proxy header says https: Make's requests start the work."""
    headers = {"X-Forwarded-Proto": "https"}
    n = int(time.time())
    track(n)
    php(f"update_option('pmir_organization','{ORG}');echo 1;") if (
        org := php("echo json_encode(get_option('pmir_organization'));")
    ) != ORG else None
    try:
        assert supply(prepare([post(n, 1)], headers=headers)[1], headers=headers) == 1
        start = time.time()
        while php_jobs([n]) != ["imported"]:
            assert time.time() - start < 40, "work never started"
            time.sleep(1)
        print("imported after", round(time.time() - start, 1), "s without a visit")
    finally:
        php(f"update_option('pmir_organization','{org}');echo 1;")


def noloopback():
    """A host that blocks the site from calling itself: Make's requests finish the import inline."""
    track(500)
    php("update_option('pmir_test_no_loopback',1);echo 1;")
    try:
        assert supply(prepare([post(500, 2)])[1]) == 2
        # A round stops before a step whose longest wait does not fit in the
        # time left, so a slow image step can end a round between images. Each
        # Make request runs another inline round; no visit or loopback may be
        # needed to finish.
        for _ in range(5):
            if php_jobs([500]) == ["imported"]:
                break
            status, reply = call("prepare", {"results": {}})
            assert status == 200, (status, reply)
        assert php_jobs([500]) == ["imported"], php_jobs([500])
        check_posts([500], 2)
    finally:
        php("delete_option('pmir_test_no_loopback');echo 1;")


if __name__ == "__main__":
    for name in sys.argv[1:]:
        print("==", name)
        run(name)
        print("PASS", name, flush=True)
