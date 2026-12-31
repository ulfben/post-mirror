"""Check the generated Make blueprints and their account-neutral contents."""

import json
import sys
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(REPO))

from make.build_blueprints import API_VERSION, main_bridge, recovery_bridge  # noqa: E402

MAKE_DIR = REPO / "make"
BASE_URL = "https://example.invalid/wp-json/post-mirror/v1"
LINKEDIN_HEADERS = [
    {"key": "X-Restli-Protocol-Version", "value": "2.0.0"},
    {"key": "Linkedin-Version", "value": API_VERSION},
    {"key": "X-RestLi-Method", "value": "BATCH_GET"},
]


def serialized(blueprint):
    return json.dumps(blueprint)


def modules(flow):
    for module in flow:
        yield module
        yield from modules(module.get("onerror", []))
        for route in module.get("routes", []):
            yield from modules(route["flow"])


def check_files_and_account_neutrality():
    assert not (MAKE_DIR / "fetch.blueprint.json").exists(), "the fetch scenario was replaced by recovery"
    for name, blueprint in [
        ("acquisition", main_bridge()),
        ("recovery", recovery_bridge()),
    ]:
        saved = json.loads((MAKE_DIR / f"{name}.blueprint.json").read_text(encoding="utf-8"))
        assert saved == blueprint, f"{name}.blueprint.json is out of date; run make/build_blueprints.py"
        text = serialized(blueprint)
        for forbidden in ("__IMTCONN__", "custom-js", "wordpress:", "apiKeyAccount", "Bearer"):
            assert forbidden not in text, f"{name} blueprint contains {forbidden}"
        for forbidden in ("linkedin-wordpress-mirror", "linkedin-mirror"):
            assert forbidden not in text, f"{name} blueprint names another tool"
        assert blueprint["name"].startswith("Post Mirror - "), blueprint["name"]
        ids = [module["id"] for module in modules(blueprint["flow"])]
        assert sorted(ids) == list(range(1, len(ids) + 1)), (name, ids)


def check_http_modules():
    for blueprint, endpoints in (
        (main_bridge(), ["/prepare", "/images"]),
        (recovery_bridge(), ["/prepare", "/prepare", "/prepare", "/images"]),
    ):
        http_modules = [module for module in modules(blueprint["flow"]) if module["module"].startswith("http:")]
        assert len(http_modules) == len(endpoints), (blueprint["name"], len(http_modules))
        assert [module["mapper"]["url"] for module in http_modules] == [BASE_URL + endpoint for endpoint in endpoints]
        for module in http_modules:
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


def check_linkedin_module(module, resource, ids):
    assert (module["module"], module["version"]) == ("linkedin:MakeAPICall", 2)
    mapper = module["mapper"]
    assert mapper["url"] == f"/rest/{resource}"
    assert mapper["method"] == "GET"
    assert mapper["sendUnencodedQueryString"] is True
    assert mapper["qs"] == [{"key": "ids", "value": ids}]
    assert mapper["headers"] == LINKEDIN_HEADERS
    assert API_VERSION[:4] == "2026"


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
    check_linkedin_module(flow[2], "posts", 'List({{replace(join(map(2.array; "id"); ","); ":"; "%3A")}})')
    assert flow[2]["filter"]["conditions"] == [[{"a": "{{length(2.array)}}", "o": "number:greater", "b": "0"}]]
    assert flow[3]["mapper"] == {"object": "{{3.body}}"}
    assert flow[4]["mapper"] == {"object": '{{map(2.array; "id")}}'}
    assert flow[5]["mapper"]["jsonStringBodyContent"] == '{"requested_ids":{{5.json}},"response":{{4.json}}}'
    assert flow[6]["mapper"] == {"array": "{{6.data.image_batches}}"}
    check_linkedin_module(flow[7], "images", "{{7.ids_query}}")
    assert flow[8]["mapper"] == {"object": "{{8.body}}"}
    assert flow[9]["mapper"]["url"] == BASE_URL + "/images"
    assert flow[9]["mapper"]["jsonStringBodyContent"] == "{{9.json}}"


def check_recovery():
    flow = recovery_bridge()["flow"]
    assert len(flow) == 2
    root, router = flow
    assert root["module"] == "http:MakeRequest"
    assert root["mapper"]["url"] == BASE_URL + "/prepare"
    assert root["mapper"]["jsonStringBodyContent"] == '{"results":{}}'

    assert (router["module"], router["version"]) == ("builtin:BasicRouter", 1)
    assert router["parameters"] == {}
    assert "else" not in router["parameters"]
    assert router["mapper"] is None
    assert len(router["routes"]) == 2

    post_route, image_route = router["routes"]
    post_flow = post_route["flow"]
    image_flow = image_route["flow"]
    assert [module["id"] for module in post_flow] == [3, 4, 5, 6, 7]
    assert [module["id"] for module in image_flow] == [8, 9, 10, 11, 12]
    assert [module["module"] for module in post_flow] == [
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "json:TransformToJSON",
        "http:MakeRequest",
    ]
    assert [module["module"] for module in image_flow] == [
        "http:MakeRequest",
        "builtin:BasicFeeder",
        "linkedin:MakeAPICall",
        "json:TransformToJSON",
        "http:MakeRequest",
    ]

    assert [module["id"] for module in modules(flow) if "filter" in module] == [3, 8]
    assert post_flow[0]["filter"] == {
        "name": "There are posts to fetch",
        "conditions": [[{"a": "{{length(1.data.post_batches)}}", "o": "number:greater", "b": "0"}]],
    }
    assert image_flow[0]["filter"] == {
        "name": "There was work in the first answer",
        "conditions": [
            [{"a": "{{length(1.data.post_batches)}}", "o": "number:greater", "b": "0"}],
            [{"a": "{{length(1.data.image_batches)}}", "o": "number:greater", "b": "0"}],
        ],
    }

    assert post_flow[0]["mapper"] == {"array": "{{1.data.post_batches}}"}
    check_linkedin_module(post_flow[1], "posts", "{{3.ids_query}}")
    assert post_flow[2]["mapper"] == {"object": "{{4.body}}"}
    assert post_flow[3]["mapper"] == {"object": "{{3.ids}}"}
    assert post_flow[4]["mapper"]["url"] == BASE_URL + "/prepare"
    assert post_flow[4]["mapper"]["jsonStringBodyContent"] == '{"requested_ids":{{6.json}},"response":{{5.json}}}'

    assert image_flow[0]["mapper"]["url"] == BASE_URL + "/prepare"
    assert image_flow[0]["mapper"]["jsonStringBodyContent"] == '{"results":{}}'
    assert image_flow[1]["mapper"] == {"array": "{{8.data.image_batches}}"}
    check_linkedin_module(image_flow[2], "images", "{{9.ids_query}}")
    assert image_flow[3]["mapper"] == {"object": "{{10.body}}"}
    assert image_flow[4]["mapper"]["url"] == BASE_URL + "/images"
    assert image_flow[4]["mapper"]["jsonStringBodyContent"] == "{{11.json}}"

    handler_ids = []
    for module in post_flow:
        handlers = module.get("onerror", [])
        assert len(handlers) == 1, module["id"]
        handler = handlers[0]
        assert (handler["module"], handler["version"]) == ("builtin:Ignore", 1)
        assert "parameters" not in handler and "mapper" not in handler
        handler_ids.append(handler["id"])
    assert handler_ids == [13, 14, 15, 16, 17]
    for module in image_flow:
        assert "onerror" not in module, module["id"]

    all_modules = list(modules(flow))
    assert sum(module["module"] == "linkedin:MakeAPICall" for module in all_modules) == 2
    assert sum((module.get("mapper") or {}).get("url") == "/rest/images" for module in all_modules) == 1
    assert sum((module.get("mapper") or {}).get("url") == BASE_URL + "/images" for module in all_modules) == 1


def filter_passes(filter_definition, answer):
    def condition_passes(condition):
        prefix = "{{length(1.data."
        expression = condition["a"]
        assert expression.startswith(prefix) and expression.endswith(")}}"), expression
        value = len(answer.get(expression[len(prefix) : -3], []))
        assert condition["o"] == "number:greater", condition["o"]
        return value > int(condition["b"])

    return any(all(condition_passes(condition) for condition in group) for group in filter_definition["conditions"])


def recovery_operations(post_batches, first_image_batches, second_image_batches):
    blueprint = recovery_bridge()
    root, router = blueprint["flow"]
    assert root["module"] == "http:MakeRequest" and router["module"] == "builtin:BasicRouter"
    operations = 1
    first_answer = {"post_batches": [None] * post_batches, "image_batches": [None] * first_image_batches}
    post_flow, image_flow = (route["flow"] for route in router["routes"])
    if filter_passes(post_flow[0]["filter"], first_answer):
        operations += len(post_flow) * post_batches
    if filter_passes(image_flow[0]["filter"], first_answer):
        operations += 1
        if second_image_batches:
            operations += len(image_flow[1:]) * second_image_batches
        else:
            operations += 1
    return operations


def check_operation_counts():
    assert recovery_operations(0, 0, 0) == 1
    assert recovery_operations(1, 0, 1) == 11
    assert recovery_operations(0, 1, 1) == 6


def main():
    check_files_and_account_neutrality()
    check_http_modules()
    check_acquisition()
    check_recovery()
    check_operation_counts()
    print("PASS blueprints (2 generated scenarios, router order, error isolation and operation counts)")


if __name__ == "__main__":
    main()
