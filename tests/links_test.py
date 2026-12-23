"""Run the link-expansion, page-title and address-safety checks."""

import base64
import json
import os
import subprocess
import sys
import time
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
CLI_IMAGE = os.environ.get("CLI_IMAGE", "wordpress:cli-php8.3")

HEADLINE_CASES = {
    "basic": '<title>Site</title><meta property="og:title" content="Social"><h1>Head</h1>',
    "single_quote_meta": "<meta property='og:title' content='Right'/>",
    "unquoted_meta": "<meta property=og:title content=Right>",
    "unquoted_selfclose": "<meta property=og:title content=Right/>",
    "spaced_equals": '<meta property = "og:title" content = "Spaced">',
    "gt_in_quotes": '<meta property="og:title" content="A > B">',
    "h1_nested": "<h1>Games &amp; <span>Innovation</span></h1>",
    "h1_first_empty_then_second": "<h1></h1><h1>Second</h1>",
    "h1_selfclosing": "<h1/>After<h1>Second</h1>",
    "h1_double": "<h1>First</h1><h1>Second</h1>",
    "h1_cut": "<h1>Cut",
    "h1_end_no_gt": "<h1>Hi</h1",
    "h1_end_extra": "<h1>Hi</h1 foo>",
    "h1_upper": "<H1>Upper</H1>",
    "h1_entity_once": "<h1>A &lt; B &amp;amp; C</h1>",
    "title_entities": "<title>&#8211;&#x2014;&#38; &nbsp;x</title>",
    "script_h1": '<script>var x = "<h1>Fake</h1>";</script><h1>Real</h1>',
    "style_h1": '<style>.x:after{content:"<h1>Fake</h1>"}</style><title>Real</title>',
    "xmp_h1": "<xmp><h1>Fake</h1></xmp><title>Real</title>",
    "iframe_h1": "<iframe><h1>Fake</h1></iframe><title>Real</title>",
    "noembed_h1": "<noembed><h1>Fake</h1></noembed><title>Real</title>",
    "noframes_h1": "<noframes><h1>Fake</h1></noframes><title>Real</title>",
    "script_selfclose": "<script/>After<h1>Real</h1>",
    "title_rcdata_tags": "<title>A<script><h1>X</h1></title><h1>Real</h1>",
    "title_only_rcdata_tags": "<title>A<script><h1>X</h1></title>",
    "textarea_h1": "<textarea><h1>Fake</h1></textarea><title>Real</title>",
    "textarea_selfclose": "<textarea/>After<h1>Real</h1>",
    "plaintext": "<plaintext><h1>Fake</h1>",
    "comment": "<!-- <h1>Fake</h1> --><title>Real</title>",
    "comment_unclosed": "<!-- unclosed <h1>Fake</h1> <h1>After</h1>",
    "comment_abrupt": "<!--> <h1>AfterAbrupt</h1>",
    "comment_abrupt2": "<!---> <h1>AfterAbrupt2</h1>",
    "comment_bang_close": "<!-- --!><title>T</title>",
    "comment_in_h1": "<h1>A<!-- x -->B</h1>",
    "comment_unclosed_in_h1": "<h1>A<!-- unclosed <h1>B</h1>",
    "bogus_endtag": "</3 <h1>Fake</h1>> <title>Real</title>",
    "doctype_ok": "<!DOCTYPE html><title>Real</title>",
    "doctype_cut": "<!DOCTYPE html <h1>Fake</h1> <title>Real</title>",
    "doctype_unclosed": "<!DOCTYPE html <h1>Fake</h1>",
    "cdata_ok": "<![CDATA[<h1>Fake</h1>]]><title>Real</title>",
    "cdata_unclosed": "<![CDATA[unclosed <h1>Fake</h1>",
    "cdata_lower": "<![cdata[<h1>Fake</h1>]]><title>Real</title>",
    "pi_ok": '<?xml version="1.0"?><title>Real</title>',
    "pi_unclosed": "<?unclosed <h1>Fake</h1>",
    "pi_in_h1": "<h1>A<?pi x?>B</h1>",
    "decl_in_h1": "<h1>A<!DOCTYPE x>B</h1>",
    "cdata_in_h1": "<h1>A<![CDATA[x]]>B</h1>",
    "bogus_end_in_h1": "<h1>A</3>B</h1>",
    "lt_not_tag": "<h1>1 < 2</h1>",
    "lt_eof": "<title>T</title><h1>Hello<",
    "slash_eof": "<h1>Hi</",
    "cut_starttag_in_h1": "<h1>Hello <b",
    "cut_title_in_h1": "<h1>Hello <title>X</title></h1>",
    "meta_cut": '<meta property="og:title" content="Cut',
    "unclosed_quote_attr": '<meta property="og:title" content="unclosed> <h1>After</h1>',
    "script_unclosed_h1": "<script>unclosed <h1>Fake</h1>",
    "script_in_h1": "<h1>Hello <script><b>X</b></script></h1>",
    "style_in_h1": '<h1>Hello <style>a{content:"<b>X</b>"}</style></h1>',
    "script_attr_close": '<script>x</script foo="bar"><h1>Real</h1>',
    "script_close_slash": "<script>x</script/><h1>Real</h1>",
    "script_upper_close": "<script>x</SCRIPT><h1>Real</h1>",
    "script_data_entities": "<script>&lt;h1&gt;</script><h1>Real</h1>",
    "title_close_attr": '<title>T</title foo="bar"><h1>H</h1>',
    "title_comment_text": "<title>A<!-- comment -->B</title>",
    "title_entity_nested": "<title>A &amp;lt; B</title>",
    "title_upper": "<TITLE>Upper title</TITLE>",
    "title_in_title": "<title>One <title>Two</title> Three</title>",
    "h1_unclosed_inside_title": "<title>A<h1>B</h1>C</title>",
    "plaintext_then_title": "<plaintext><h1>Fake</h1></plaintext><title>T</title>",
    "attr_spaces": '<meta   property =  "og:title"   content =  "Spaced"   >',
    "attr_newline": "<meta\nproperty = 'og:title'\ncontent = 'Line'>",
    "bool_and_dup": '<meta property="x" property="og:title" content="One" content="Two">',
    "bad_attr_quote": '<meta property="og:title" content="unclosed>',
    "h_equals": "<h1 =x>Maybe</h1>",
    "unquoted_slash": "<meta property=og:title content=Wrong/><title>Real</title>",
    "apos_attr": "<meta property='og:title' content='It&apos;s &quot;right&quot;'>",
    "numeric_attr": '<meta property="og:title" content="&#8211; &amp; &#x2014;">',
    "h1_close_attrs": '<h1>Hi</h1 foo="bar">',
    "h1_close_space": "<h1>Hi</h1 >",
    "h1_close_slash_space": "<h1>Hi</h1/ >",
    "selfclosing_space_slash": "<h1 / >After</h1>",
    "br_selfclose_in_h1": "<h1>Hello<br/>World</h1>",
    "entity_no_semicolon": "<h1>&#x41;&#66&#67; &amp</h1>",
    "entity_invalid_numeric": "<h1>&#x80; &#0; &#x0; &#x81; &#x9f;</h1>",
    "entity_legacy_prefix": "<title>&notit; &notin;</title>",
    "entity_unknown": "<title>&unknown; &ampx</title>",
}

INTERSTITIAL_CASES = {
    "basic": '<a data-tracking-control-name="external_url_click" href="https://example.org/x">x</a>',
    "unquoted": "<a data-tracking-control-name=external_url_click href=https://example.org/x>",
    "single": "<a data-tracking-control-name='external_url_click' href='https://example.org/x'>",
    "selfclose": "<a data-tracking-control-name='external_url_click' href='https://example.org/x'/>",
    "refresh": '<meta http-equiv="refresh" content="0; url=https://example.org/y">',
    "refresh_unquoted": "<meta http-equiv=refresh content=0;url=https://example.org/y>",
    "refresh_newline": '<meta http-equiv="refresh" content="0; url=https://example.org/first\nsecond">',
    "refresh_quoted_url": "<meta http-equiv='REFRESH' content=\"0; URL = 'https://example.org/r'\">",
    "script_ignored": (
        '<script>var s=\'<a data-tracking-control-name="external_url_click" href="https://evil/">\';</script>'
        '<meta http-equiv="refresh" content="0;url=https://real.example/">'
    ),
    "style_ignored": (
        "<style>a{content:\"<a data-tracking-control-name='external_url_click' href='https://evil/'>\"}</style>"
        '<meta http-equiv="refresh" content="0;url=https://real/">'
    ),
    "comment_ignored": (
        '<!-- <a data-tracking-control-name="external_url_click" href="https://evil/"> -->'
        '<meta http-equiv="refresh" content="0;url=https://real/">'
    ),
    "cut_href": '<a data-tracking-control-name="external_url_click" href="https://cut',
    "h1_attr_tag": '<a data-tracking-control-name="external_url_click" href="https://example.org/a>b">',
    "gt_quote_attr": (
        '<a data-tracking-control-name="external_url_click" href="https://example.org/a>b">'
        '<meta http-equiv="refresh" content="0;url=https://fallback/">'
    ),
    "entity_href": '<a data-tracking-control-name="external_url_click" href="https://example.org/a?x=1&amp;y=2">',
    "bool_attr": '<a data-tracking-control-name href="https://example.org/ignored">',
    "missing_href": '<a data-tracking-control-name="external_url_click"><meta http-equiv="refresh" content="0;url=https://fallback/">',
    "empty_href": '<a data-tracking-control-name="external_url_click" href=""><meta http-equiv="refresh" content="0;url=https://fallback/">',
    "uppercase": '<A DATA-TRACKING-CONTROL-NAME="external_url_click" HREF="https://example.org/upper">',
}


def build_cases():
    cases = []
    for name, html in HEADLINE_CASES.items():
        cases.append((name, html))
    for name, html in INTERSTITIAL_CASES.items():
        cases.append(("interstitial:" + name, html))
    return cases


def big_page_parts():
    chunk = '<div class="item">Some &amp; text</div>'
    tail = '<script>var x = "<h1>Fake</h1>";</script><h1>Final &amp; Real Headline</h1>'
    repeat = (512000 - len(tail)) // len(chunk)
    pad = 512000 - (len(chunk) * repeat + len(tail))
    return {"chunk": chunk, "repeat": repeat, "tail": tail, "pad": pad}


def big_page():
    parts = big_page_parts()
    page = parts["chunk"] * parts["repeat"] + parts["tail"] + " " * parts["pad"]
    assert len(page.encode()) == 512000
    return page


def run_php_unit():
    result = subprocess.run(
        ["docker", "compose", "run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/links_cli.php"],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS links ({summary['checks']} checks)")


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        capture_output=True,
        check=False,
    )


def run_pin_checks():
    network = f"pmir-pin-{os.getpid()}"
    server = f"pmir-pin-server-{os.getpid()}"
    web = compose("ps", "-q", "web").stdout.strip()
    if not web:
        raise SystemExit("web container is not running")
    created = subprocess.run(
        ["docker", "network", "create", "--subnet", "93.184.216.0/24", network],
        text=True,
        capture_output=True,
        check=False,
    )
    if created.returncode != 0:
        raise SystemExit(created.stderr or created.stdout)
    started = False
    connected = False
    try:
        result = subprocess.run(
            ["docker", "network", "connect", "--ip", "93.184.216.3", network, web],
            text=True,
            capture_output=True,
            check=False,
        )
        if result.returncode != 0:
            raise SystemExit(result.stderr or result.stdout)
        connected = True
        launched = subprocess.run(
            [
                "docker",
                "run",
                "--rm",
                "-d",
                "--name",
                server,
                "--network",
                network,
                "--ip",
                "93.184.216.2",
                "--entrypoint",
                "php",
                "-v",
                f"{REPO / 'tests'}:/srv:ro",
                CLI_IMAGE,
                "-S",
                "93.184.216.2:80",
                "/srv/links_pin_router.php",
            ],
            text=True,
            capture_output=True,
            check=False,
        )
        if launched.returncode != 0:
            raise SystemExit(launched.stderr or launched.stdout)
        started = True
        script = (REPO / "tests" / "links_pin_cli.php").read_text()
        result = compose(
            "exec",
            "-T",
            "-e",
            "PMIR_PIN_IP=93.184.216.2",
            "-e",
            "PMIR_UNREACHABLE_IP=93.184.216.99",
            "web",
            "php",
            input_text=script,
        )
    finally:
        if started:
            subprocess.run(["docker", "stop", server], capture_output=True, check=False)
        if connected:
            subprocess.run(["docker", "network", "disconnect", network, web], capture_output=True, check=False)
        subprocess.run(["docker", "network", "rm", network], capture_output=True, check=False)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS dns pinning ({summary['checks']} checks)")


def run_without_mbstring():
    """Numeric character references decode on a host without the mbstring extension."""
    result = compose(
        "run",
        "--rm",
        "-T",
        "cli",
        "php",
        "-d",
        "disable_functions=mb_chr",
        "-r",
        "define('ABSPATH', '/var/www/html/');"
        "require '/var/www/html/wp-content/plugins/post-mirror/includes/links.php';"
        "echo pmir_html_unescape('&#x41;&#x1F600;&#128512;');",
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    assert result.stdout == "A\U0001f600\U0001f600", repr(result.stdout)
    print("PASS html unescape without mbstring")


def test_html_parity():
    sys.path.insert(0, str(REFERENCE))
    from linkedin_mirror.links import Interstitial
    from linkedin_mirror.page_titles import PageHeadline

    cases = build_cases()
    big = big_page()

    def python_headline(html):
        parser = PageHeadline()
        parser.feed(html)
        parser.close()
        return parser.headline()

    def python_interstitial(html):
        parser = Interstitial()
        parser.feed(html)
        parser.close()
        return parser.destination or parser.refresh or ""

    started = time.perf_counter()
    want_big = python_headline(big)
    python_seconds = time.perf_counter() - started
    assert want_big == "Final & Real Headline", want_big

    payload = base64.b64encode(
        json.dumps(
            {
                "cases": [html for _, html in cases],
                "big": big_page_parts(),
            }
        ).encode()
    ).decode()
    result = subprocess.run(
        [
            "docker",
            "compose",
            "run",
            "--rm",
            "-T",
            "-e",
            f"PMIR_HTML_CASES={payload}",
            "cli",
            "wp",
            "eval-file",
            "/tests/html_parity_cli.php",
        ],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    got = json.loads(result.stdout.strip().splitlines()[-1])

    mismatches = []
    for (name, html), actual in zip(cases, got["results"], strict=True):
        expected_headline = python_headline(html)
        expected_interstitial = python_interstitial(html)
        if actual["headline"] != expected_headline:
            mismatches.append(f"{name}: headline want {expected_headline!r} got {actual['headline']!r}")
        if actual["interstitial"] != expected_interstitial:
            mismatches.append(f"{name}: interstitial want {expected_interstitial!r} got {actual['interstitial']!r}")
    if mismatches:
        raise AssertionError(f"{len(mismatches)} HTML parser mismatches:\n  " + "\n  ".join(mismatches[:25]))

    big_result = got["big"]
    assert big_result["headline"] == want_big, big_result
    memory_delta = big_result["peak_mb"] - big_result["before_mb"]
    assert big_result["seconds"] < 2.0, f"PHP parsed 512000 bytes in {big_result['seconds']:.2f}s"
    assert memory_delta < 64, f"PHP used {memory_delta:.1f} MB extra on 512000 bytes"
    assert python_seconds < 2.0, f"Python parsed 512000 bytes in {python_seconds:.2f}s"
    print(
        f"PASS html parity ({len(cases)} cases; 512000 bytes: "
        f"PHP {big_result['seconds']:.3f}s +{memory_delta:.1f}MB, "
        f"Python {python_seconds:.3f}s)"
    )


def main():
    run_php_unit()
    run_pin_checks()
    run_without_mbstring()
    test_html_parity()


if __name__ == "__main__":
    main()
