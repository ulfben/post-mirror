"""Check the generated Make blueprints and their account-neutral contents."""

import json
import sys
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(REPO))

from make.build_blueprints import fetch_bridge, main_bridge, recovery_bridge  # noqa: E402

MAKE_DIR = REPO / "make"


def serialized(blueprint):
    return json.dumps(blueprint)


def check_files_and_account_neutrality():
    for name, blueprint in [
        ("acquisition", main_bridge()),
        ("recovery", recovery_bridge()),
        ("fetch", fetch_bridge()),
    ]:
        saved = json.loads((MAKE_DIR / f"{name}.blueprint.json").read_text(encoding="utf-8"))
        assert saved == blueprint, f"{name}.blueprint.json is out of date; run make/build_blueprints.py"
        text = serialized(blueprint)
        for forbidden in ("__IMTCONN__", "custom-js", "wordpress:", "apiKeyAccount", "Bearer"):
            assert forbidden not in text, f"{name} blueprint contains {forbidden}"
        for forbidden in ("linkedin-wordpress-mirror", "linkedin-mirror"):
            assert forbidden not in text, f"{name} blueprint names another tool"
        assert blueprint["name"].startswith("Post Mirror - "), blueprint["name"]


def http_modules(blueprint):
    return [module for module in blueprint["flow"] if module["module"].startswith("http:")]


def check_http_modules():
    for blueprint, endpoints, calls in (
        (main_bridge(), ["/prepare", "/images"], 2),
        (recovery_bridge(), ["/prepare", "/images"], 2),
        (fetch_bridge(), ["/prepare", "/prepare", "/images"], 3),
    ):
        modules = http_modules(blueprint)
        assert len(modules) == calls, (blueprint["name"], len(modules))
        assert [module["mapper"]["url"] for module in modules] == [
            "https://example.invalid/wp-json/post-mirror/v1" + endpoint for endpoint in endpoints
        ]
        for module in modules:
            assert (module["module"], module["version"]) == ("http:MakeRequest", 4)
            assert module["parameters"]["authenticationType"] == "apiKeyConnection"
            mapper = module["mapper"]
            assert "headers" not in mapper
            assert mapper["method"] == "post"
            assert mapper["contentType"] == "json"
            assert mapper["inputMethod"] == "jsonString"
            assert mapper["parseResponse"] is True
            assert mapper["stopOnHttpError"] is True
            assert mapper["allowRedirects"] is False
            assert mapper["shareCookies"] is False
            assert mapper["timeout"] == 60


def check_acquisition():
    blueprint = main_bridge()
    flow = blueprint["flow"]
    assert [module["module"] for module in flow] == [
        "linkedin:watchOrganizationPosts2",
        "builtin:BasicAggregator",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "json:TransformToJSON",
        "http:MakeRequest",
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "http:MakeRequest",
    ]
    assert flow[0]["parameters"]["limit"] == 20
    assert flow[0]["parameters"]["organization"] == "urn:li:organization:123456"
    assert flow[1]["parameters"]["feeder"] == 1
    assert flow[1]["mapper"] == {"id": "{{1.id}}"}
    assert flow[2]["mapper"]["url"] == "/rest/posts"
    assert flow[2]["mapper"]["qs"] == [
        {"key": "ids", "value": 'List({{replace(join(map(2.array; "id"); ","); ":"; "%3A")}})'}
    ]
    assert flow[2]["filter"]["conditions"] == [[{"a": "{{length(2.array)}}", "o": "number:greater", "b": "0"}]]
    assert flow[3]["mapper"] == {"object": "{{3.body}}"}
    assert flow[4]["mapper"] == {"object": '{{map(2.array; "id")}}'}
    assert flow[5]["mapper"]["jsonStringBodyContent"] == '{"requested_ids":{{5.json}},"response":{{4.json}}}'
    assert flow[6]["mapper"] == {"array": "{{6.data.image_batches}}"}
    assert flow[7]["mapper"]["url"] == "/rest/images"
    assert flow[7]["mapper"]["qs"] == [{"key": "ids", "value": "{{7.ids_query}}"}]
    assert flow[8]["mapper"] == {"object": "{{8.body}}"}
    assert flow[9]["mapper"]["url"] == "https://example.invalid/wp-json/post-mirror/v1/images"
    assert flow[9]["mapper"]["jsonStringBodyContent"] == "{{9.json}}"


def check_recovery():
    flow = recovery_bridge()["flow"]
    assert [module["module"] for module in flow] == [
        "http:MakeRequest",
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "http:MakeRequest",
    ]
    assert flow[0]["mapper"]["url"] == "https://example.invalid/wp-json/post-mirror/v1/prepare"
    assert flow[0]["mapper"]["jsonStringBodyContent"] == '{"results":{}}'
    assert flow[1]["mapper"] == {"array": "{{1.data.image_batches}}"}
    assert flow[2]["mapper"]["url"] == "/rest/images"
    assert flow[2]["mapper"]["qs"] == [{"key": "ids", "value": "{{2.ids_query}}"}]
    assert flow[3]["mapper"] == {"object": "{{3.body}}"}
    assert flow[4]["mapper"]["url"] == "https://example.invalid/wp-json/post-mirror/v1/images"
    assert flow[4]["mapper"]["jsonStringBodyContent"] == "{{4.json}}"


def check_fetch():
    flow = fetch_bridge()["flow"]
    assert [module["module"] for module in flow] == [
        "http:MakeRequest",
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "json:TransformToJSON",
        "http:MakeRequest",
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "http:MakeRequest",
    ]
    assert flow[0]["mapper"]["url"] == "https://example.invalid/wp-json/post-mirror/v1/prepare"
    assert flow[0]["mapper"]["jsonStringBodyContent"] == '{"results":{}}'
    assert flow[1]["mapper"] == {"array": "{{1.data.post_batches}}"}
    assert flow[2]["mapper"]["url"] == "/rest/posts"
    assert flow[2]["mapper"]["qs"] == [{"key": "ids", "value": "{{2.ids_query}}"}]
    assert flow[3]["mapper"] == {"object": "{{3.body}}"}
    assert flow[4]["mapper"] == {"object": "{{2.ids}}"}
    assert flow[5]["mapper"]["jsonStringBodyContent"] == '{"requested_ids":{{5.json}},"response":{{4.json}}}'
    assert flow[6]["mapper"] == {"array": "{{6.data.image_batches}}"}
    assert flow[7]["mapper"]["url"] == "/rest/images"
    assert flow[7]["mapper"]["qs"] == [{"key": "ids", "value": "{{7.ids_query}}"}]
    assert flow[8]["mapper"] == {"object": "{{8.body}}"}
    assert flow[9]["mapper"]["url"] == "https://example.invalid/wp-json/post-mirror/v1/images"
    assert flow[9]["mapper"]["jsonStringBodyContent"] == "{{9.json}}"


def main():
    check_files_and_account_neutrality()
    check_http_modules()
    check_acquisition()
    check_recovery()
    check_fetch()
    print("PASS blueprints (3 generated scenarios and their account-neutral HTTP contracts)")


if __name__ == "__main__":
    main()
