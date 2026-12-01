#!/usr/bin/env python3
"""Builds etc/mcp/tools.json, the tool list the MCP endpoint serves.

The Agentic Commerce Protocol defines its MCP tools in an OpenRPC document whose parameter schemas
point into the protocol's JSON Schema bundle. MCP clients need self-contained schemas, so this script
inlines, per tool, the definitions its parameters reach.

    git clone https://github.com/agentic-commerce-protocol/agentic-commerce-protocol
    python3 dev/build-mcp-tools.py agentic-commerce-protocol/spec/2026-04-17

One addition to the protocol's schemas: request items accept an optional `quantity`, which the
module's REST API accepts as well.
"""
import json
import pathlib
import sys

spec = pathlib.Path(sys.argv[1])
openrpc = json.loads((spec / "openrpc/openrpc.agentic_checkout.json").read_text())
bundle = json.loads((spec / "json-schema/schema.agentic_checkout.json").read_text())
defs = bundle["$defs"]
BUNDLE_REF = "../json-schema/schema.agentic_checkout.json#/$defs/"
LOCAL_REF = "#/$defs/"

ANNOTATIONS = {
    "create_checkout_session": {"readOnlyHint": False, "destructiveHint": False, "idempotentHint": False},
    "get_checkout_session": {"readOnlyHint": True, "idempotentHint": True},
    "update_checkout_session": {"readOnlyHint": False, "destructiveHint": False, "idempotentHint": False},
    "complete_checkout_session": {"readOnlyHint": False, "destructiveHint": True, "idempotentHint": False},
    "cancel_checkout_session": {"readOnlyHint": False, "destructiveHint": True, "idempotentHint": True},
}


def strip(node):
    """Drops examples, which only add weight to a schema an LLM reads."""
    if isinstance(node, dict):
        return {key: strip(value) for key, value in node.items() if key not in ("example", "examples")}
    if isinstance(node, list):
        return [strip(value) for value in node]
    return node


def collect(node, found):
    if isinstance(node, dict):
        ref = node.get("$ref")
        if isinstance(ref, str) and ref.startswith(LOCAL_REF):
            name = ref[len(LOCAL_REF):]
            if name not in found:
                found[name] = strip(definition(name))
                collect(found[name], found)
        for value in node.values():
            collect(value, found)
    elif isinstance(node, list):
        for value in node:
            collect(value, found)


def definition(name):
    schema = defs[name]
    if name == "Item":
        schema = json.loads(json.dumps(schema))
        schema["properties"]["quantity"] = {
            "type": "integer",
            "minimum": 1,
            "default": 1,
            "description": "Number of units. Defaults to 1.",
        }
    return schema


tools = []
for method in openrpc["methods"]:
    properties, required, found = {}, [], {}
    for param in method["params"]:
        schema = param["schema"]
        ref = schema.get("$ref", "")
        if ref == "#/components/schemas/meta":
            schema = strip(openrpc["components"]["schemas"]["meta"])
        elif ref.startswith(BUNDLE_REF):
            schema = {"$ref": LOCAL_REF + ref[len(BUNDLE_REF):]}
        if "description" in param and "$ref" not in schema:
            schema = {**schema, "description": param["description"]}
        collect(schema, found)
        properties[param["name"]] = schema
        if param.get("required"):
            required.append(param["name"])
    input_schema = {"type": "object", "properties": properties, "required": required}
    if found:
        input_schema["$defs"] = dict(sorted(found.items()))
    tools.append({
        "name": method["name"],
        "title": method["summary"],
        "description": method["description"],
        "inputSchema": input_schema,
        "annotations": ANNOTATIONS[method["name"]],
    })

out = pathlib.Path(__file__).resolve().parent.parent / "etc/mcp/tools.json"
out.write_text(json.dumps({"spec_version": openrpc["info"]["version"], "tools": tools}, separators=(",", ":")) + "\n")
print(f"{out}: {len(tools)} tools, {out.stat().st_size} bytes")
