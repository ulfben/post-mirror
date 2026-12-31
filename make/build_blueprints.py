"""Generate account-neutral Make scenario blueprints for Post Mirror."""

import json
from pathlib import Path

HERE = Path(__file__).parent
API_VERSION = "202611"  # LinkedIn retires each monthly version after about a year.
BASE_URL = "https://example.invalid/wp-json/post-mirror/v1"


def module(number, app, version, name, parameters=None, mapper=None, filter=None, onerror=None):
    result = {
        "id": number,
        "module": app,
        "version": version,
        "parameters": parameters or {},
        "mapper": mapper or {},
        "metadata": {"designer": {"x": 300 * number, "y": 0, "name": name}},
    }
    if filter:
        result["filter"] = filter
    if onerror:
        result["onerror"] = onerror
    return result


def router(number, name, routes):
    return {
        "id": number,
        "module": "builtin:BasicRouter",
        "version": 1,
        "parameters": {},
        "mapper": None,
        "metadata": {"designer": {"x": 300 * number, "y": 0, "name": name}},
        "routes": routes,
    }


def ignore(number, name="Ignore a failed post batch"):
    return {
        "id": number,
        "module": "builtin:Ignore",
        "version": 1,
        "metadata": {"designer": {"x": 300 * number, "y": 150, "name": name}},
    }


def linkedin_batch(number, name, resource, ids, filter=None, onerror=None):
    return module(
        number,
        "linkedin:MakeAPICall",
        2,
        name,
        mapper={
            "url": f"/rest/{resource}",
            "method": "GET",
            "sendUnencodedQueryString": True,
            "qs": [{"key": "ids", "value": ids}],
            "headers": [
                {"key": "X-Restli-Protocol-Version", "value": "2.0.0"},
                {"key": "Linkedin-Version", "value": API_VERSION},
                {"key": "X-RestLi-Method", "value": "BATCH_GET"},
            ],
        },
        filter=filter,
        onerror=onerror,
    )


def stringify(number, expression, name="Serialize LinkedIn response", onerror=None):
    return module(number, "json:TransformToJSON", 1, name, {"space": ""}, {"object": expression}, onerror=onerror)


def send(number, name, endpoint, body, filter=None, onerror=None):
    # The body is a JSON string built from earlier modules' JSON output. The
    # parsed response is available as `data`. Redirects are refused, so the
    # token only goes to the configured address.
    # The token is kept in a Make connection, not in the scenario. Select that
    # connection and the actual server only in the imported scenario.
    return module(
        number,
        "http:MakeRequest",
        4,
        name,
        {"authenticationType": "apiKeyConnection", "tlsType": ""},
        {
            "url": BASE_URL + endpoint,
            "method": "post",
            "contentType": "json",
            "inputMethod": "jsonString",
            "jsonStringBodyContent": body,
            "parseResponse": True,
            "stopOnHttpError": True,
            "timeout": 60,
            "allowRedirects": False,
            "shareCookies": False,
            "requestCompressedContent": True,
        },
        filter=filter,
        onerror=onerror,
    )


def supply_images(prepare_id, start):
    return [
        module(
            start,
            "builtin:BasicFeeder",
            1,
            "Iterate missing image batches",
            mapper={"array": f"{{{{{prepare_id}.data.image_batches}}}}"},
        ),
        linkedin_batch(start + 1, "Get image download URLs", "images", f"{{{{{start}.ids_query}}}}"),
        stringify(start + 2, f"{{{{{start + 1}.body}}}}"),
        send(start + 3, "Supply image download URLs", "/images", f"{{{{{start + 2}.json}}}}"),
    ]


def post_batches_route(first_id):
    feeder = module(
        first_id,
        "builtin:BasicFeeder",
        1,
        "Iterate requested post batches",
        mapper={"array": "{{1.data.post_batches}}"},
        filter={
            "name": "There are posts to fetch",
            "conditions": [[{"a": "{{length(1.data.post_batches)}}", "o": "number:greater", "b": "0"}]],
        },
        onerror=[ignore(13)],
    )
    posts = linkedin_batch(
        first_id + 1,
        "Get requested posts",
        "posts",
        f"{{{{{first_id}.ids_query}}}}",
        onerror=[ignore(14)],
    )
    response_json = stringify(first_id + 2, f"{{{{{first_id + 1}.body}}}}", onerror=[ignore(15)])
    ids_json = stringify(
        first_id + 3,
        f"{{{{{first_id}.ids}}}}",
        name="Serialize requested post IDs",
        onerror=[ignore(16)],
    )
    send_posts = send(
        first_id + 4,
        "Queue requested posts",
        "/prepare",
        f'{{"requested_ids":{{{{{first_id + 3}.json}}}},"response":{{{{{first_id + 2}.json}}}}}}',
        onerror=[ignore(17)],
    )
    return {
        "flow": [feeder, posts, response_json, ids_json, send_posts],
    }


def image_recovery_route(first_id):
    prepare = send(
        first_id,
        "Find missing image downloads",
        "/prepare",
        '{"results":{}}',
        filter={
            "name": "There was work in the first answer",
            "conditions": [
                [{"a": "{{length(1.data.post_batches)}}", "o": "number:greater", "b": "0"}],
                [{"a": "{{length(1.data.image_batches)}}", "o": "number:greater", "b": "0"}],
            ],
        },
    )
    return {"flow": [prepare, *supply_images(first_id, first_id + 1)]}


def blueprint(name, flow):
    return {
        "name": name,
        "flow": flow,
        "metadata": {
            "instant": False,
            "version": 1,
            "scenario": {
                "roundtrips": 1,
                "maxErrors": 3,
                "autoCommit": True,
                "autoCommitTriggerLast": True,
                "sequential": True,
                "dataloss": False,
                "dlq": True,
                "confidential": False,
                "freshVariables": False,
            },
            "designer": {"orphans": []},
        },
    }


def main_bridge():
    return blueprint(
        "Post Mirror - batch acquisition",
        [
            module(
                1,
                "linkedin:watchOrganizationPosts2",
                2,
                "Watch organization posts",
                {"limit": 20, "organization": "urn:li:organization:123456"},
            ),
            module(2, "builtin:BasicAggregator", 1, "Collect post URNs", {"feeder": 1}, {"id": "{{1.id}}"}),
            linkedin_batch(
                3,
                "Get full posts",
                "posts",
                'List({{replace(join(map(2.array; "id"); ","); ":"; "%3A")}})',
                {
                    "name": "Posts received",
                    "conditions": [[{"a": "{{length(2.array)}}", "o": "number:greater", "b": "0"}]],
                },
            ),
            stringify(4, "{{3.body}}"),
            stringify(5, '{{map(2.array; "id")}}'),
            send(
                6,
                "Queue posts and find missing images",
                "/prepare",
                '{"requested_ids":{{5.json}},"response":{{4.json}}}',
            ),
            *supply_images(6, 7),
        ],
    )


def recovery_bridge():
    return blueprint(
        "Post Mirror - recovery",
        [
            send(1, "Find requested posts and missing image downloads", "/prepare", '{"results":{}}'),
            router(
                2,
                "Fetch requested posts, then images",
                [post_batches_route(3), image_recovery_route(8)],
            ),
        ],
    )


if __name__ == "__main__":
    for filename, value in [
        ("acquisition.blueprint.json", main_bridge()),
        ("recovery.blueprint.json", recovery_bridge()),
    ]:
        (HERE / filename).write_text(json.dumps(value, indent=2) + "\n", encoding="utf-8")
