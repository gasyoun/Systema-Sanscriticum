import copy
import json
import os
import re
import sys
import uuid

GUARD_NS = uuid.UUID("6ba7b810-9dad-11d1-80b4-00c04fd430c8")

SPECS = [
    (
        "Get row(s) in sheet",
        "meeting_id",
        "Settings найдена?",
        "Recording route guard (Settings)",
        "Get row(s) in sheet1",
        "TG: нет Settings-строки",
        "Settings",
    ),
    (
        "Get row(s) in sheet1",
        "chat_id",
        "Titles найдены?",
        "Recording route guard (Titles)",
        "Format Title",
        "TG: нет Titles-строки",
        "Titles",
    ),
]


class PatchError(ValueError):
    """Raised when bundle structure or node constraints fail validation."""


def _validate_unique_names_ids(workflow, label):
    nodes = workflow.get("nodes")
    if not isinstance(nodes, list):
        raise PatchError(f"Missing or invalid nodes list in {label}")
    names, ids = set(), set()
    for n in nodes:
        if not isinstance(n, dict):
            raise PatchError(f"Malformed node entry in {label}")
        name, nid = n.get("name"), n.get("id")
        if not isinstance(name, str) or not name.strip():
            raise PatchError(f"Missing or invalid node name in {label}")
        if not isinstance(nid, str) or not nid.strip():
            raise PatchError(f"Missing or invalid node id in {label}")
        if name in names:
            raise PatchError(f"Duplicate node name '{name}' in {label}")
        if nid in ids:
            raise PatchError(f"Duplicate node id '{nid}' in {label}")
        names.add(name)
        ids.add(nid)


def _check_on_error(node, node_name):
    on_error = node.get("onError")
    if on_error is not None and on_error != "stopWorkflow":
        raise PatchError(
            f"Invalid onError '{on_error}' on node {node_name}; expected absent or 'stopWorkflow'"
        )


def _build_guard_code(entity_name):
    return (
        "const items = $input.all();\n"
        "if (items.length > 1) {\n"
        f'  throw new Error("RECORDING_ROUTE_AMBIGUOUS: correct [{entity_name}] mapping then replay.");\n'
        "}\n"
        "return items.length ? [{ ...items[0], pairedItem: { item: 0 } }] : [];"
    )


def _update_error_js(js_code, pat_str, new_names, node_name):
    matches = list(re.finditer(pat_str, js_code, flags=re.MULTILINE))
    if len(matches) != 1:
        raise PatchError(
            f"Expected exactly one pattern match in {node_name}, found {len(matches)}"
        )
    match = matches[0]
    raw_arr = match.group(1)
    try:
        arr = json.loads(raw_arr)
    except Exception as exc:
        raise PatchError(f"Malformed JSON array in {node_name}: {exc}")

    if not isinstance(arr, list) or not all(isinstance(x, str) for x in arr):
        raise PatchError(f"Allowlist must be a list of strings in {node_name}")

    for n in new_names:
        if n in arr:
            raise PatchError(f"Guard '{n}' is already present in {node_name}")
    for spec in SPECS:
        if spec[2] not in arr:
            raise PatchError(f"Missing expected '{spec[2]}' in {node_name}")

    arr.extend(new_names)
    start, end = match.span(1)
    return js_code[:start] + json.dumps(arr, ensure_ascii=False) + js_code[end:]


def patch_bundle(bundle):
    if not isinstance(bundle, dict):
        raise PatchError("Bundle must be a dictionary")
    if set(bundle.keys()) != {"main", "error"}:
        raise PatchError("Bundle keys must be exactly {'main', 'error'}")

    main = copy.deepcopy(bundle["main"])
    error = copy.deepcopy(bundle["error"])
    if not isinstance(main, dict) or not isinstance(error, dict):
        raise PatchError("Malformed main or error workflow")

    _validate_unique_names_ids(main, "main")
    _validate_unique_names_ids(error, "error")

    main_id = main.get("id")
    if not isinstance(main_id, str) or not main_id.strip():
        raise PatchError("Main workflow missing valid id")

    err_wf_id = main.get("settings", {}).get("errorWorkflow")
    if not err_wf_id or err_wf_id != error.get("id"):
        raise PatchError("Invalid or mismatched main.settings.errorWorkflow")

    main_nodes = {n["name"]: n for n in main["nodes"]}
    existing_main_ids = {n["id"] for n in main["nodes"]}
    connections = main.setdefault("connections", {})

    for _, _, _, guard_name, _, _, _ in SPECS:
        if guard_name in main_nodes:
            raise PatchError(f"Guard node name already exists: '{guard_name}'")
        guard_id = str(uuid.uuid5(GUARD_NS, f"{main_id}:{guard_name}"))
        if guard_id in existing_main_ids:
            raise PatchError(f"Guard node id already exists: '{guard_id}'")

    incoming = {}
    for src, targets in connections.items():
        if not isinstance(targets, dict):
            continue
        for out_name, out_conns in targets.items():
            if not isinstance(out_conns, list):
                continue
            for branch in out_conns:
                if not isinstance(branch, list):
                    continue
                for edge in branch:
                    if isinstance(edge, dict) and "node" in edge:
                        incoming.setdefault(edge["node"], []).append(
                            (src, out_name, edge.get("index", 0))
                        )

    new_guard_names = []
    for (
        sheets_name,
        lookup_col,
        if_name,
        guard_name,
        true_dst,
        false_dst,
        entity_name,
    ) in SPECS:
        if sheets_name not in main_nodes or if_name not in main_nodes:
            raise PatchError(f"Missing target node {sheets_name} or {if_name}")
        s_node, if_node = main_nodes[sheets_name], main_nodes[if_name]

        if s_node.get("disabled") or s_node.get("continueOnFail"):
            raise PatchError(f"Unsafe settings on {sheets_name}")
        if if_node.get("disabled") or if_node.get("continueOnFail"):
            raise PatchError(f"Unsafe settings on {if_name}")

        _check_on_error(s_node, sheets_name)
        _check_on_error(if_node, if_name)

        if s_node.get("executeOnce"):
            raise PatchError(f"executeOnce is forbidden on Sheets node {sheets_name}")

        if s_node.get("type") != "n8n-nodes-base.googleSheets" or s_node.get(
            "typeVersion"
        ) != 4.7:
            raise PatchError(f"Invalid type/typeVersion for {sheets_name}")
        if s_node.get("alwaysOutputData") is not True:
            raise PatchError(f"{sheets_name} must have alwaysOutputData: true")

        params = s_node.setdefault("parameters", {})
        if "filters" in params:
            raise PatchError(f"Unwanted params.filters in {sheets_name}")

        filters_ui = params.get("filtersUI")
        if not isinstance(filters_ui, dict):
            raise PatchError(f"Missing filtersUI in {sheets_name}")
        vals = filters_ui.get("values")
        if not isinstance(vals, list) or len(vals) != 1:
            raise PatchError(f"Invalid filtersUI.values in {sheets_name}")
        val = vals[0]
        if not isinstance(val, dict) or val.get("lookupColumn") != lookup_col:
            raise PatchError(f"Unexpected lookupColumn in {sheets_name}")
        val_str = val.get("lookupValue")
        if not isinstance(val_str, str) or not val_str.startswith("="):
            raise PatchError(f"Invalid lookupValue expression in {sheets_name}")

        params.setdefault("options", {})["returnFirstMatch"] = False

        if if_node.get("type") != "n8n-nodes-base.if" or if_node.get(
            "typeVersion"
        ) != 2.2:
            raise PatchError(f"Invalid type/typeVersion for {if_name}")

        if incoming.get(if_name) != [(sheets_name, "main", 0)]:
            raise PatchError(f"Unexpected incoming edge to {if_name}")

        if true_dst not in main_nodes or false_dst not in main_nodes:
            raise PatchError(
                f"Missing destination nodes '{true_dst}' or '{false_dst}' for {if_name}"
            )

        expected_if_conns = {
            "main": [
                [{"node": true_dst, "type": "main", "index": 0}],
                [{"node": false_dst, "type": "main", "index": 0}],
            ]
        }
        if connections.get(if_name) != expected_if_conns:
            raise PatchError(
                f"Full connections for {if_name} do not strictly match expected specification"
            )

        expected_sheets_conn = {
            "main": [[{"node": if_name, "type": "main", "index": 0}]]
        }
        if connections.get(sheets_name) != expected_sheets_conn:
            raise PatchError(f"Unexpected connections out of {sheets_name}")

        s_pos = s_node.get("position", [0, 0])
        if_pos = if_node.get("position", [0, 0])
        guard_pos = [(s_pos[0] + if_pos[0]) // 2, (s_pos[1] + if_pos[1]) // 2]
        guard_id = str(uuid.uuid5(GUARD_NS, f"{main_id}:{guard_name}"))

        guard_node = {
            "parameters": {
                "jsCode": _build_guard_code(entity_name),
                "mode": "runOnceForAllItems",
            },
            "id": guard_id,
            "name": guard_name,
            "type": "n8n-nodes-base.code",
            "typeVersion": 2,
            "position": guard_pos,
            "onError": "stopWorkflow",
        }
        main["nodes"].append(guard_node)
        connections[sheets_name] = {
            "main": [[{"node": guard_name, "type": "main", "index": 0}]]
        }
        connections[guard_name] = {
            "main": [[{"node": if_name, "type": "main", "index": 0}]]
        }
        new_guard_names.append(guard_name)

    _validate_unique_names_ids(main, "main post-patch")

    err_nodes = {n["name"]: n for n in error["nodes"]}
    target_err_names = [
        ("Дедуп-чистка: страж", r"^[ \t]*const[ \t]+PRE_DOWNLOAD[ \t]*=[ \t]*(\[[^\n\r]*\])[ \t]*;?"),
        ("Дедуп-чистка: uuid и стадия", r"^[ \t]*const[ \t]+PRE[ \t]*=[ \t]*new[ \t]+Set\(([ \t]*\[[^\n\r]*\][ \t]*)\)[ \t]*;?"),
    ]

    for err_name, pattern in target_err_names:
        node = err_nodes.get(err_name)
        if not node:
            raise PatchError(f"Missing error dedup node: '{err_name}'")
        if node.get("disabled") is True:
            raise PatchError(f"Error target node '{err_name}' must be enabled")
        if (
            node.get("type") != "n8n-nodes-base.code"
            or node.get("typeVersion") != 2
        ):
            raise PatchError(
                f"Error target node '{err_name}' must be Code v2 node"
            )
        _check_on_error(node, err_name)

        js_code = node.get("parameters", {}).get("jsCode")
        if not isinstance(js_code, str):
            raise PatchError(f"Missing jsCode in '{err_name}'")

        node["parameters"]["jsCode"] = _update_error_js(
            js_code, pattern, new_guard_names, err_name
        )

    return {"main": main, "error": error}


def main(argv=None):
    if argv is None:
        argv = sys.argv
    if len(argv) != 3:
        sys.stderr.write("Usage: <program> <input_bundle.json> <output_bundle.json>\n")
        return 2

    in_path, out_path = argv[1], argv[2]
    try:
        with open(in_path, "r", encoding="utf-8") as f:
            data = json.load(f)
        patched = patch_bundle(data)
        out_bytes = (
            json.dumps(patched, ensure_ascii=False, indent=2) + "\n"
        ).encode("utf-8")

        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
        fd = os.open(out_path, flags, 0o600)
        with open(fd, "wb", closefd=True) as out_f:
            out_f.write(out_bytes)
        return 0
    except (PatchError, ValueError, json.JSONDecodeError, OSError) as exc:
        sys.stderr.write(f"Error: {type(exc).__name__}\n")
        return 1
    except Exception:
        sys.stderr.write("Error: Unexpected failure\n")
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
