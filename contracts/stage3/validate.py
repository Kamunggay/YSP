"""Validate the canonical Stage 3 OpenAPI 3.1.1 contract and worked examples."""

import argparse
import json
from datetime import datetime, timedelta
from decimal import Decimal
from importlib.metadata import version
from pathlib import Path

import yaml
from jsonschema import Draft202012Validator, FormatChecker
from openapi_spec_validator import OpenAPIV31SpecValidator, validate
from referencing import Registry, Resource
from referencing.jsonschema import DRAFT202012

STAGE1_EVIDENCE_PURPOSES = {"opening_receipt", "hold_clearance", "actual_issue"}
STAGE2_EVIDENCE_PURPOSES = {
    "quotation_attachment",
    "po_supplier_dr",
    "da_acknowledgment",
    "da_receipt",
    "donor_restriction_resolution",
    "receiving_discrepancy",
    "missing_source_hold",
}
STAGE3_EVIDENCE_PURPOSES = {
    "payment_submission_proof",
    "payment_verification_proof",
    "customer_dr_acknowledgment",
    "so_buyer_acceptance_evidence",
}
REQUIRED_STAGE3_ACTIONS = {
    "buyers.read",
    "buyers.manage",
    "payment_accounts.read",
    "evidence.read",
    "sales_orders.read",
    "sales_orders.manage",
    "sales_orders.review",
    "sales_orders.reserve",
    "sales_orders.cancel",
    "sales_operations.read",
}
FORBIDDEN_PUBLIC_PATH_FRAGMENTS = (
    "/policies",
    "/settings",
    "/record-policy",
    "/evidence-readiness",
    "/readiness-token",
    "/check-evidence-binding",
    "/reserve-so-stock",
    "/consume-so-reservation",
    "/financial-resolution-obligations",
    "/test-clock",
    "/set-clock",
    "/advance-clock",
    "/process-deadlines",
    "/handovers",
    "/operations/by-idempotency-key",
    "/buyer-auth",
    "/buyers/login",
    "/booths",
    "/adjustments",
    "/adj",
    "/refunds",
    "/export",
)


class UniqueKeysLoader(yaml.SafeLoader):
    """Reject duplicate YAML keys so published schemas/examples cannot silently shadow."""

    def construct_mapping(self, node, deep=False):
        mapping = {}
        for key_node, value_node in node.value:
            key = self.construct_object(key_node, deep=deep)
            if key in mapping:
                raise ValueError(f"Duplicate YAML key: {key}")
            mapping[key] = self.construct_object(value_node, deep=deep)
        return mapping


def pointer_part(value):
    return str(value).replace("~", "~0").replace("/", "~1")


def read_anchor_free_yaml(path):
    text = path.read_text(encoding="utf-8")
    for token in yaml.scan(text, Loader=yaml.SafeLoader):
        if isinstance(token, (yaml.AnchorToken, yaml.AliasToken)):
            raise ValueError(f"YAML anchors/aliases are forbidden in {path.name}")
    return yaml.load(text, Loader=UniqueKeysLoader)


def check_policy_value_invariants(policy_name, decoded, label):
    if policy_name == "payment_accounts":
        ids = set()
        codes = set()
        for entry in decoded["accounts"]:
            if entry["payment_account_id"] in ids:
                raise ValueError(f"{label}: duplicate payment_account_id in payment_accounts")
            if entry["account_code"] in codes:
                raise ValueError(f"{label}: duplicate account_code in payment_accounts")
            ids.add(entry["payment_account_id"])
            codes.add(entry["account_code"])
    elif policy_name == "so_sales_policy":
        prep = Decimal(decoded["max_preparer_discount_percent"])
        rev = Decimal(decoded["max_reviewer_discount_percent"])
        req_reason = Decimal(decoded["require_reason_above_discount_percent"])
        if prep > rev:
            raise ValueError(f"{label}: max_preparer_discount_percent exceeds max_reviewer_discount_percent")
        if req_reason > rev:
            raise ValueError(f"{label}: require_reason_above_discount_percent exceeds max_reviewer_discount_percent")


def assert_48h_elapsed(start_iso, end_iso, label):
    start = datetime.fromisoformat(start_iso.replace("Z", "+00:00"))
    end = datetime.fromisoformat(end_iso.replace("Z", "+00:00"))
    if end - start != timedelta(hours=48):
        raise ValueError(f"{label}: expected exactly 48 elapsed UTC hours")


def check_reserve_so_stock_invariants(case_input, case_output, label):
    lots_by_id = {lot["lot_id"]: lot for lot in case_input["candidate_lots"]}
    for reservation in case_output.get("reservations", []):
        excluded_ids = set(reservation.get("excluded_non_saleable_lot_ids", []))
        for interval in reservation["intervals"]:
            lot_id = interval["lot_id"]
            if lot_id in excluded_ids:
                raise ValueError(f"{label}: reserved lot {lot_id} also listed as excluded")
            lot = lots_by_id.get(lot_id)
            if lot is None:
                raise ValueError(f"{label}: reserved unknown lot {lot_id}")
            if "variant_id" in lot and "variant_id" in reservation and lot["variant_id"] != reservation["variant_id"]:
                raise ValueError(f"{label}: reserved lot {lot_id} variant_id mismatch")
            if lot["lot_condition"] != "usable" or lot["custody"] != "stockroom":
                raise ValueError(f"{label}: reserved lot {lot_id} is not usable stockroom stock")
            restriction = lot["restriction"]
            saleable = restriction["state"] == "unrestricted" or (
                restriction["state"] == "bounded" and "sale" in restriction["allowed_uses"]
            )
            if not saleable:
                raise ValueError(f"{label}: AC-12 violation reserving non-saleable lot {lot_id} ({restriction['state']})")
        if reservation["status"] == "reserved_unpaid":
            assert_48h_elapsed(case_input["committed_at"], reservation["rsv_01_expires_at"], f"{label} RSV-01")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--invalid-example", action="store_true")
    args = parser.parse_args()
    root = Path(__file__).resolve().parent
    contract_path = root / "openapi.yaml"
    document = read_anchor_free_yaml(contract_path)
    examples = read_anchor_free_yaml(root / "examples.yaml")
    uri = contract_path.as_uri()

    def at(pointer):
        node = document
        for part in pointer.removeprefix("#/").split("/"):
            key = part.replace("~1", "/").replace("~0", "~")
            node = node[int(key)] if isinstance(node, list) else node[key]
        return node

    def dereference(pointer):
        node = at(pointer)
        seen = set()
        while isinstance(node, dict) and "$ref" in node:
            if pointer in seen:
                raise ValueError(f"Reference cycle outside a schema: {pointer}")
            seen.add(pointer)
            pointer = node["$ref"]
            node = at(pointer)
        return pointer, node

    def check_references(node):
        if isinstance(node, dict):
            if "$ref" in node:
                reference = node["$ref"]
                if not reference.startswith("#/"):
                    raise ValueError(f"Only local contract references are supported: {reference}")
                at(reference)
            for value in node.values():
                check_references(value)
        elif isinstance(node, list):
            for value in node:
                check_references(value)

    def check_closed_objects(node, location="#/components/schemas"):
        if isinstance(node, dict):
            if node.get("type") == "object" and node.get("additionalProperties") is not False:
                raise ValueError(f"Open object schema missing additionalProperties: false at {location}")
            for key, value in node.items():
                check_closed_objects(value, f"{location}/{pointer_part(key)}")
        elif isinstance(node, list):
            for idx, value in enumerate(node):
                check_closed_objects(value, f"{location}/{idx}")

    check_references(document)
    check_closed_objects(document["components"]["schemas"])
    validate(document, base_uri=uri, cls=OpenAPIV31SpecValidator)
    registry = Registry().with_resource(
        uri, Resource.from_contents(document, default_specification=DRAFT202012)
    )
    checked = 0

    def check_value(pointer, value, label, expected_valid=True):
        nonlocal checked
        validator = Draft202012Validator(
            {"$ref": uri + pointer}, registry=registry, format_checker=FormatChecker()
        )
        errors = list(validator.iter_errors(value))
        if bool(errors) == expected_valid:
            detail = "expected schema rejection"
            if errors:
                error = errors[0]
                location = "/" + "/".join(map(str, error.absolute_path))
                detail = f"{location} violates {error.validator}"
            raise ValueError(f"{label}: {detail}")
        checked += 1

    def check_inline_examples(pointer):
        _, node = dereference(pointer)
        if "schema" not in node:
            return
        if "example" in node:
            check_value(pointer + "/schema", node["example"], pointer + " example")
        for name in node.get("examples", {}):
            _, example = dereference(pointer + "/examples/" + pointer_part(name))
            if "value" not in example:
                raise ValueError(f"Example {name} must have a local value")
            check_value(pointer + "/schema", example["value"], pointer + " " + name)

    for param_name in document.get("components", {}).get("parameters", {}):
        check_inline_examples("#/components/parameters/" + pointer_part(param_name))
    for header_name in document.get("components", {}).get("headers", {}):
        check_inline_examples("#/components/headers/" + pointer_part(header_name))

    # Verify exact Stage 1 + Stage 2 + Stage 3 additive EvidencePurpose coverage
    purposes = set(document["components"]["schemas"]["EvidencePurpose"]["enum"])
    expected_purposes = STAGE1_EVIDENCE_PURPOSES | STAGE2_EVIDENCE_PURPOSES | STAGE3_EVIDENCE_PURPOSES
    if purposes != expected_purposes:
        raise ValueError("EvidencePurpose must equal Stage 1 + Stage 2 + additive Stage 3 values")

    # Verify supersession and clock-invariant metadata
    supersession = document.get("x-stage3-supersession", {})
    if supersession.get("status") != "full_supersession_of_legacy_placeholders" or not supersession.get("legacy_routes_superseded"):
        raise ValueError("Missing explicit legacy placeholder supersession declaration")
    clocks = document.get("x-stage3-clock-invariants", {})
    if (
        clocks.get("rsv_01_available_stock_hours") != 48
        or clocks.get("rsv_04_backorder_funding_hours") != 48
        or clocks.get("configurable_via_policy") is not False
        or clocks.get("public_clock_bypass_permitted") is not False
    ):
        raise ValueError("Stage 3 clock invariants must lock fixed 48-hour clocks with zero policy/public bypass")

    # Verify action duties use canonical 14-duty vocabulary and cover required Ticket 01 actions
    valid_duties = set(document["components"]["schemas"]["Duty"]["enum"])
    action_duties = document.get("x-stage3-action-duties", {})
    missing_actions = REQUIRED_STAGE3_ACTIONS - action_duties.keys()
    if missing_actions:
        raise ValueError(f"Missing required x-stage3-action-duties entries: {sorted(missing_actions)}")
    for action, duties in action_duties.items():
        if not duties or not set(duties) <= valid_duties:
            raise ValueError(f"Action {action} references invalid or empty duties")

    operations = {}
    unsafe_operations = set()
    for path, path_item in document["paths"].items():
        lowered = path.lower()
        for fragment in FORBIDDEN_PUBLIC_PATH_FRAGMENTS:
            if fragment in lowered:
                raise ValueError(f"Forbidden public policy/participant/legacy/Stage4 path: {path}")
        for method, operation in path_item.items():
            if method not in {"get", "post", "put", "patch", "delete", "options", "head", "trace"}:
                continue
            operation_id = operation["operationId"]
            if operation_id in operations:
                raise ValueError(f"Duplicate operation ID: {operation_id}")
            required_action = operation.get("x-required-action")
            if not required_action or required_action not in action_duties:
                raise ValueError(f"Operation {operation_id} action missing from x-stage3-action-duties")
            pointer = f"#/paths/{pointer_part(path)}/{method}"
            operations[operation_id] = (pointer, operation)
            for index, _ in enumerate(operation.get("parameters", [])):
                parameter_pointer, _ = dereference(pointer + f"/parameters/{index}")
                check_inline_examples(parameter_pointer)
            if "requestBody" in operation:
                body_pointer, body = dereference(pointer + "/requestBody")
                for media in body["content"]:
                    check_inline_examples(body_pointer + "/content/" + pointer_part(media))
            for status in operation["responses"]:
                response_pointer, response = dereference(pointer + "/responses/" + status)
                if "Cache-Control" not in response.get("headers", {}):
                    raise ValueError(f"Operation {operation_id} status {status} missing Cache-Control header")
                for media in response.get("content", {}):
                    check_inline_examples(response_pointer + "/content/" + pointer_part(media))
                for header in response.get("headers", {}):
                    header_pointer, _ = dereference(response_pointer + "/headers/" + pointer_part(header))
                    check_inline_examples(header_pointer)
            sec_list = operation.get("security", [])
            if method == "get":
                if not sec_list or not all("browserSession" in sec for sec in sec_list):
                    raise ValueError(f"Safe GET operation {operation_id} must require browserSession on every security branch")
            elif method in {"post", "put", "patch", "delete"}:
                unsafe_operations.add(operation_id)
                required_headers = {
                    param["name"]
                    for idx in range(len(operation.get("parameters", [])))
                    for param in [dereference(pointer + f"/parameters/{idx}")[1]]
                    if param.get("in") == "header" and param.get("required") is True
                }
                if not {"Origin", "X-Action-Key"} <= required_headers:
                    raise ValueError(f"Unsafe operation {operation_id} must require Origin and X-Action-Key headers")
                if not sec_list or not all("browserSession" in sec and "csrfProof" in sec for sec in sec_list):
                    raise ValueError(f"Unsafe operation {operation_id} must require browserSession and csrfProof on every security branch")
                if "419" not in operation["responses"]:
                    raise ValueError(f"Unsafe operation {operation_id} missing 419 CsrfMismatch response")
                if "requestBody" in operation:
                    _, body = dereference(pointer + "/requestBody")
                    if "application/json" in body.get("content", {}) and "415" not in operation["responses"]:
                        raise ValueError(f"Unsafe JSON operation {operation_id} missing 415 UnsupportedMedia response")
                for status in operation["responses"]:
                    if status.startswith("2"):
                        _, resp = dereference(pointer + "/responses/" + status)
                        if "X-Action-Replayed" not in resp.get("headers", {}):
                            raise ValueError(f"Unsafe operation {operation_id} {status} missing X-Action-Replayed")

    sales_ops = set(document["components"]["schemas"]["SalesOperationName"]["enum"])
    if sales_ops - unsafe_operations:
        raise ValueError(f"SalesOperationName references non-unsafe or unknown operations: {sorted(sales_ops - unsafe_operations)}")

    # Verify x-stage3-so-transitions covers valid SalesOrderStatus and SalesOrderLineDemandState enums
    so_transitions = document.get("x-stage3-so-transitions", {})
    valid_so_statuses = set(document["components"]["schemas"]["SalesOrderStatus"]["enum"]) | {"absent"}
    valid_line_states = set(document["components"]["schemas"]["SalesOrderLineDemandState"]["enum"]) | {"absent"}
    if not so_transitions.get("order_status") or not so_transitions.get("line_demand_states"):
        raise ValueError("x-stage3-so-transitions must define both order_status and line_demand_states")
    for op_name, mapping in so_transitions["order_status"].items():
        for src, dsts in mapping.items():
            if src not in valid_so_statuses or not dsts or not set(dsts) <= valid_so_statuses:
                raise ValueError(f"x-stage3-so-transitions.order_status[{op_name}] has invalid state {src} -> {dsts}")
    for op_name, mapping in so_transitions["line_demand_states"].items():
        for src, dsts in mapping.items():
            if src not in valid_line_states or not dsts or not set(dsts) <= valid_line_states:
                raise ValueError(f"x-stage3-so-transitions.line_demand_states[{op_name}] has invalid state {src} -> {dsts}")

    # Verify printSalesOrder security headers and reviewSalesOrder GOV-07 independence_required 403 branch
    _, print_resp = dereference(operations["printSalesOrder"][0] + "/responses/200")
    if not {"Cache-Control", "Content-Security-Policy", "X-Content-Type-Options"} <= set(print_resp.get("headers", {})):
        raise ValueError("printSalesOrder 200 missing PrintCsp/NoSniff/NoStore headers")
    _, review_403 = dereference(operations["reviewSalesOrder"][0] + "/responses/403")
    review_codes = review_403["content"]["application/json"]["schema"]["allOf"][1]["properties"]["error"]["properties"]["code"]["enum"]
    if "independence_required" not in review_codes:
        raise ValueError("reviewSalesOrder 403 must allow independence_required")

    for cand_op, required_params in (
        ("listBuyerCandidates", {"chapter_id", "q", "buyer_type", "limit", "cursor"}),
        ("listPaymentAccountCandidates", {"chapter_id", "q", "channel", "limit", "cursor"}),
        ("listEvidenceCandidates", {"chapter_id", "purpose", "record_id", "q", "limit", "cursor"}),
    ):
        c_ptr, c_def = operations[cand_op]
        c_params = {
            dereference(c_ptr + f"/parameters/{i}")[1]["name"]
            for i in range(len(c_def.get("parameters", [])))
        }
        if not required_params <= c_params:
            raise ValueError(f"Candidate operation {cand_op} missing parameters: {sorted(required_params - c_params)}")
        if not {"200", "400", "401", "403", "404", "409", "429", "503"} <= set(c_def.get("responses", {})):
            raise ValueError(f"Candidate operation {cand_op} missing required status branches")

    covered = set()
    names = set()
    so_states = {}
    for case in examples["cases"]:
        name = case["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        pointer, operation = operations[case["operationId"]]
        request = case.get("request", {})
        request_schema = None
        if "requestBody" in operation:
            body_pointer, _ = dereference(pointer + "/requestBody")
            request_media = request.get("media_type", "application/json")
            request_schema = body_pointer + "/content/" + pointer_part(request_media) + "/schema"
            check_value(request_schema, request["body"], name + " request", case.get("request_valid", True))
        elif "body" in request:
            raise ValueError(f"{name}: operation has no request body")
        request_headers = examples["request_defaults"]["headers"] | request.get("headers", {})
        if pointer.endswith("/get"):
            if "X-Action-Key" in request.get("headers", {}):
                raise ValueError(f"{name}: GET must not send X-Action-Key")
            for header in ("X-Action-Key", "X-XSRF-TOKEN", "Origin", "Content-Type"):
                request_headers.pop(header, None)
        request_locations = {
            "header": request_headers,
            "path": request.get("path", {}),
            "query": request.get("query", {}),
        }
        for index, _ in enumerate(operation.get("parameters", [])):
            parameter_pointer, parameter = dereference(pointer + f"/parameters/{index}")
            values = request_locations[parameter["in"]]
            if parameter["name"] not in values:
                if parameter.get("required", False):
                    raise ValueError(f"{name}: missing {parameter['in']} parameter {parameter['name']}")
                continue
            check_value(
                parameter_pointer + "/schema",
                values[parameter["name"]],
                name + " " + parameter["in"],
                parameter["in"] + "." + parameter["name"] not in case.get("invalid_parameters", []),
            )
        response = case["response"]
        status = response["status"]
        response_pointer, definition = dereference(pointer + "/responses/" + status)
        if status.startswith("2"):
            covered.add(case["operationId"])
        if "content" in definition:
            response_media = response.get("media_type", "application/json")
            check_value(
                response_pointer + "/content/" + pointer_part(response_media) + "/schema",
                response["body"],
                name + " response",
            )
            if case["operationId"] in {"findSalesOperationByKey", "readSalesOperation"} and status == "200":
                receipt = response["body"]["data"]
                result = receipt["result"]
                if receipt["resource_id"] != result["id"] or receipt["committed_version"] != result["version"] or receipt["committed_material_version"] != result["material_version"]:
                    raise ValueError(f"{name}: sales operation receipt metadata diverges from result")
                created_ops = {"createBuyer", "createSalesOrder", "recordSalesOrderCommunication"}
                expected_status = 201 if receipt["operation_name"] in created_ops else 200
                if receipt["status_code"] != expected_status:
                    raise ValueError(f"{name}: sales operation receipt status_code mismatch")
                if case["operationId"] == "findSalesOperationByKey":
                    if receipt["operation_name"] != request["query"]["operation_name"] or receipt["action_key"] != request["query"]["action_key"]:
                        raise ValueError(f"{name}: findSalesOperationByKey receipt diverges from query selectors")
            if case["operationId"] == "reserveSalesOrderStock" and status == "200":
                so = response["body"]["data"]
                for rsv in so["reservations"]:
                    if rsv["status"] == "reserved_unpaid":
                        assert_48h_elapsed(rsv["created_at"], rsv["rsv_01_expires_at"], f"{name} RSV-01")
            if case["operationId"] == "recordSalesOrderAcceptance" and status == "200":
                so = response["body"]["data"]
                req_body = request["body"]
                summary = so["acceptance_summary"]
                if req_body["evidence_id"] is not None:
                    binding = summary["evidence_binding"]
                    if (
                        binding is None
                        or binding["acknowledged_at"] != req_body["accepted_at"]
                        or binding["snapshot"]["target"] != {"purpose": "so_buyer_acceptance_evidence", "record_id": so["id"]}
                        or binding["snapshot"]["material_version"] != req_body["expected_material_version"]
                        or binding["bytes"]["evidence_id"] != req_body["evidence_id"]
                        or binding["bytes"]["version_id"] != req_body["evidence_version_id"]
                        or not any(att["sha256"] == req_body["evidence_sha256"] for att in binding["bytes"]["attachments"])
                    ):
                        raise ValueError(f"{name}: so_buyer_acceptance_evidence binding diverges from request")
                if summary and any(line["rsv_04_funding_expires_at"] for line in so["lines"]):
                    for line in so["lines"]:
                        if line["rsv_04_funding_expires_at"]:
                            assert_48h_elapsed(summary["accepted_at"], line["rsv_04_funding_expires_at"], f"{name} RSV-04")
            op_id = case["operationId"]
            if status.startswith("2") and op_id in so_transitions["order_status"] and op_id != "recordSalesOrderCommunication":
                so = response["body"]["data"]
                so_id = so["id"]
                if op_id == "createSalesOrder":
                    if so["status"] not in so_transitions["order_status"][op_id].get("absent", []):
                        raise ValueError(f"{name}: createSalesOrder target status violates x-stage3-so-transitions")
                    for line in so["lines"]:
                        if line["demand_state"] not in so_transitions["line_demand_states"][op_id].get("absent", []):
                            raise ValueError(f"{name}: createSalesOrder line state violates x-stage3-so-transitions")
                elif so_id in so_states and request.get("body", {}).get("expected_version") == so_states[so_id]["version"]:
                    prev = so_states[so_id]
                    if so["status"] not in so_transitions["order_status"][op_id].get(prev["status"], []):
                        raise ValueError(f"{name}: {op_id} transition {prev['status']} -> {so['status']} violates x-stage3-so-transitions")
                    if op_id in so_transitions["line_demand_states"]:
                        for line in so["lines"]:
                            prev_line = prev["lines"].get(line["id"])
                            if prev_line and line["demand_state"] not in so_transitions["line_demand_states"][op_id].get(prev_line, []):
                                raise ValueError(f"{name}: {op_id} line transition {prev_line} -> {line['demand_state']} violates x-stage3-so-transitions")
                so_states[so_id] = {
                    "version": so["version"],
                    "status": so["status"],
                    "lines": {line["id"]: line["demand_state"] for line in so["lines"]},
                }
        elif "body" in response:
            raise ValueError(f"{name}: bodyless status contains a body")
        response_headers = {
            hname: value
            for hname, value in examples["response_defaults"]["headers"].items()
            if hname in definition.get("headers", {})
        } | response.get("headers", {})
        for header_name in definition.get("headers", {}):
            header_pointer, header = dereference(response_pointer + "/headers/" + pointer_part(header_name))
            if header_name not in response_headers:
                if header.get("required", False):
                    raise ValueError(f"{name}: missing response header {header_name}")
                continue
            values = response_headers[header_name]
            if not isinstance(values, list):
                values = [values]
            for value in values:
                check_value(header_pointer + "/schema", value, name + " response header")
        if status == "422" and request_schema is not None:
            _, schema = dereference(request_schema)
            allowed_props = set(schema.get("properties", {}))
            for branch_key in ("oneOf", "anyOf", "allOf"):
                for branch in schema.get(branch_key, []):
                    resolved = dereference(branch["$ref"])[1] if "$ref" in branch else branch
                    allowed_props.update(resolved.get("properties", {}))
            for field in response["body"]["error"]["fields"]:
                field_pointer = field["pointer"]
                if field_pointer and field["code"] != "unexpected_field":
                    key = field_pointer.split("/")[1].replace("~1", "/").replace("~0", "~")
                    if key not in allowed_props:
                        raise ValueError(f"{name}: 422 pointer {field_pointer} points outside operation body")

    if covered != operations.keys():
        raise ValueError(f"Missing worked success: {sorted(operations.keys() - covered)}")

    # Validate controlled CLI-only Stage 3 policy procedures
    procedures = document.get("x-controlled-procedures", {})
    stage3_policies = document.get("x-stage3-policy-values", {})
    reused_policies = document.get("x-stage1-reused-policy-values", {})
    policy_lookup = {
        (entry.get("setting_key", key), entry["schema"]["$ref"]): (key, entry)
        for key, entry in (stage3_policies | reused_policies).items()
    }
    procedure_coverage = set()
    stage3_policy_coverage = set()
    for case in examples.get("procedure_cases", []):
        name = case["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        procedure_id = case["procedureId"]
        procedure = procedures[procedure_id]
        input_valid = case.get("input_valid", True)
        check_value(procedure["input"]["$ref"], case["input"], name + " input", input_valid)
        if procedure_id == "recordPolicy" and input_valid:
            policy = case["input"]["input"]
            match = policy_lookup.get((policy["setting_key"], policy["value_schema_reference"]))
            if not match:
                raise ValueError(f"{name}: unrecognized Stage 3 policy setting/schema")
            policy_name, policy_def = match
            chapter_policy = policy_def["subject_scope"] == "chapter"
            if (policy["subject_id"] is None) != chapter_policy or policy["ownership"] != policy_def["ownership"]:
                raise ValueError(f"{name}: policy subject/ownership mismatch")
            approver_authorities = {a["authority"] for a in case["input"]["approvals"]}
            if policy_def["approval_owner"] not in approver_authorities:
                raise ValueError(f"{name}: missing required approval_owner {policy_def['approval_owner']}")
            decoded = json.loads(policy["value"])
            if json.dumps(decoded, sort_keys=True, separators=(",", ":")) != policy["value"]:
                raise ValueError(f"{name}: policy value is not canonical compact JSON")
            check_value(
                policy_def["schema"]["$ref"],
                decoded,
                name + " decoded policy value",
                case.get("policy_value_valid", True),
            )
            if case.get("policy_value_valid", True):
                check_policy_value_invariants(policy_name, decoded, name)
            if case["output"]["outcome"] == "committed" and case.get("policy_value_valid", True):
                stage3_policy_coverage.add(policy_name)
        check_value(procedure["output"]["$ref"], case["output"], name + " output")
        if case["input"]["procedure_id"] != procedure_id or case["output"]["procedure_id"] != procedure_id:
            raise ValueError(f"{name}: procedure identity mismatch")
        if case["output"]["outcome"] == "committed" and input_valid:
            procedure_coverage.add(procedure_id)
    if procedure_coverage != procedures.keys():
        raise ValueError(f"Missing worked controlled success: {sorted(procedures.keys() - procedure_coverage)}")
    if stage3_policy_coverage != stage3_policies.keys():
        raise ValueError(f"Missing committed Stage 3 policy example: {sorted(stage3_policies.keys() - stage3_policy_coverage)}")

    # Validate internal synchronous participants (zero public HTTP routes)
    participants = {}
    for ext_key, ext_val in document.items():
        if ext_key.startswith("x-stage3-") and ext_key.endswith("-participants") and isinstance(ext_val, dict):
            participants.update(ext_val)
    if participants.keys() & operations.keys():
        raise ValueError("Internal participant exposed as public HTTP operationId")
    participant_coverage = set()
    for case in examples.get("participant_cases", []):
        name = case["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        participant_id = case["participantId"]
        participant = participants[participant_id]
        check_value(participant["input"]["$ref"], case["input"], name + " input", case.get("input_valid", True))
        check_value(participant["output"]["$ref"], case["output"], name + " output")
        if participant_id == "reserveSoStock" and case["output"]["outcome"] == "ready":
            check_reserve_so_stock_invariants(case["input"], case["output"], name)
        if case["output"]["outcome"] == "ready" and case.get("input_valid", True):
            participant_coverage.add(participant_id)
    if participant_coverage != participants.keys():
        raise ValueError(f"Missing worked participant success: {sorted(participants.keys() - participant_coverage)}")

    print(
        "Versions: "
        + ", ".join(
            f"{pkg}={version(pkg)}" for pkg in ("openapi-spec-validator", "jsonschema", "PyYAML", "referencing")
        )
    )
    print(
        f"PASS OpenAPI 3.1.1; local references; {len(operations)} operations; "
        f"{len(procedures)} controlled procedures; {len(stage3_policies)} Stage 3 policies; "
        f"{len(participants)} internal participants; {len(names)} worked cases; "
        f"{checked} schema/example checks"
    )
    if args.invalid_example:
        probes = [
            (
                "#/components/schemas/Buyer",
                {
                    "id": "a1000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "status": "active",
                    "buyer_type": "external",
                    "display_name": "Invalid Login Buyer",
                    "organization_name": None,
                    "contact_person": None,
                    "phone": None,
                    "email": None,
                    "address": None,
                    "member_reference": None,
                    "notes": None,
                    "login_account_supported": True,
                    "snapshot_on_downstream_records": True,
                    "version": 1,
                    "material_version": 1,
                    "created_by": {"user_id": "10000000-0000-4000-8000-000000000010", "display_name": "Glenn Sales"},
                    "updated_by": {"user_id": "10000000-0000-4000-8000-000000000010", "display_name": "Glenn Sales"},
                    "created_at": "2026-11-29T04:00:00.000000Z",
                    "updated_at": "2026-11-29T04:00:00.000000Z",
                },
                "deliberately invalid buyer claiming login_account_supported: true",
            ),
            (
                "#/components/schemas/PaymentAccountCandidate",
                {
                    "payment_account_id": "b2000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "policy_id": "73000000-0000-4000-8000-000000000005",
                    "policy_version": 1,
                    "channel": "maya",
                    "account_code": "PERSONAL_ACCT",
                    "label": "Personal Wallet",
                    "treasury_or_account_holder": "Personal",
                    "masked_account_number": None,
                    "active": False,
                },
                "deliberately invalid unapproved/inactive payment account candidate",
            ),
            (
                "#/components/schemas/RecordPolicyProcedure",
                {
                    "procedure_id": "recordPolicy",
                    "action_key": "41000000-0000-4000-8000-000000000999",
                    "operator_id": "10000000-0000-4000-8000-000000000001",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target_id": "73000000-0000-4000-8000-000000000099",
                    "expected_version": 0,
                    "reason": "Invalid operational ownership for OR series",
                    "approvals": [
                        {
                            "id": "73100000-0000-4000-8000-000000000099",
                            "approver_id": "10000000-0000-4000-8000-000000000002",
                            "authority": "CHAPTER_HEAD",
                            "approved_at": "2026-11-29T02:00:00.000000Z",
                            "evidence_reference": "HEAD-MEMO-999",
                        }
                    ],
                    "input": {
                        "setting_key": "reference_series",
                        "subject_id": None,
                        "ownership": "operational",
                        "value": "{\"document_kind\":\"OR\",\"prefix\":\"BADOR\",\"sequence_width\":6,\"year_basis\":\"Asia/Manila\"}",
                        "value_schema_reference": "#/components/schemas/OrReferenceSeriesPolicyValue",
                        "effective_from": "2026-11-29T02:05:00.000000Z",
                        "effective_until": None,
                    },
                },
                "deliberately invalid OR reference series recorded with operational ownership",
            ),
            (
                "#/components/schemas/SoSalesPolicyValue",
                {
                    "max_preparer_discount_percent": "5.00",
                    "max_reviewer_discount_percent": "15.00",
                    "require_reason_above_discount_percent": "0.00",
                    "default_pickup_window_days": 7,
                    "allow_custom_pickup_deadline": True,
                    "require_independent_so_review": True,
                    "allow_unapproved_price_override": True,
                },
                "deliberately invalid so_sales_policy allowing unapproved price override",
            ),
            (
                "#/components/schemas/EvidenceCandidate",
                {
                    "evidence_id": "c4000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target": {
                        "purpose": "payment_submission_proof",
                        "record_id": "c3000000-0000-4000-8000-000000000099",
                    },
                    "version_id": "c4000000-0000-4000-8000-000000000098",
                    "version": 1,
                    "technical_state": "invalid",
                    "uploaded_by": "10000000-0000-4000-8000-000000000010",
                    "uploaded_by_name": "Glenn Sales",
                    "uploaded_by_public_id": "glenn.sales@ysp.invalid",
                    "uploaded_at": "2026-11-29T04:10:00.000000Z",
                    "replacement_reason": None,
                    "attachments": [
                        {
                            "attachment_id": "c4000000-0000-4000-8000-000000000097",
                            "position": 1,
                            "media_type": "image/png",
                            "byte_length": 1024,
                            "sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                        }
                    ],
                },
                "deliberately invalid evidence candidate exposing non-ready manifest",
            ),
            (
                "#/components/schemas/ValidationError",
                {
                    "request_id": "55000000-0000-4000-8000-000000000999",
                    "error": {
                        "code": "invalid_input",
                        "message": "Invalid field.",
                        "fields": [
                            {
                                "pointer": "display_name",
                                "code": "bad_value",
                                "message": "Invalid pointer and field code.",
                            }
                        ],
                    },
                },
                "deliberately invalid 422 ValidationError non-RFC-6901 pointer and bad code",
            ),
            (
                "#/components/schemas/RecordPolicyProcedure",
                {
                    "procedure_id": "recordPolicy",
                    "action_key": "41000000-0000-4000-8000-000000000998",
                    "operator_id": "10000000-0000-4000-8000-000000000001",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target_id": "73000000-0000-4000-8000-000000000098",
                    "expected_version": 0,
                    "reason": "Financial SI series with only CHAPTER_HEAD approval",
                    "approvals": [
                        {
                            "id": "73100000-0000-4000-8000-000000000098",
                            "approver_id": "10000000-0000-4000-8000-000000000002",
                            "authority": "CHAPTER_HEAD",
                            "approved_at": "2026-11-29T02:00:00.000000Z",
                            "evidence_reference": "HEAD-MEMO-998",
                        }
                    ],
                    "input": {
                        "setting_key": "reference_series",
                        "subject_id": None,
                        "ownership": "financial",
                        "value": "{\"document_kind\":\"SI\",\"prefix\":\"BADSI\",\"sequence_width\":6,\"year_basis\":\"Asia/Manila\"}",
                        "value_schema_reference": "#/components/schemas/SiReferenceSeriesPolicyValue",
                        "effective_from": "2026-11-29T02:05:00.000000Z",
                        "effective_until": None,
                    },
                },
                "deliberately invalid financial SI series lacking FINANCE approval",
            ),
            (
                "#/components/schemas/Stage3Conflict",
                {
                    "request_id": "55000000-0000-4000-8000-000000000998",
                    "error": {
                        "code": "version_conflict",
                        "message": "Conflict claiming intent committed.",
                    },
                    "failed_intent_committed": True,
                    "current": None,
                    "setup_blockers": [],
                },
                "deliberately invalid Stage3Conflict claiming failed_intent_committed: true",
            ),
            (
                "#/components/schemas/BuyerSnapshot",
                {
                    "buyer_id": "a1000000-0000-4000-8000-000000000001",
                    "buyer_material_version": 1,
                    "buyer_type": "external",
                    "display_name": "Invalid Login Snapshot",
                    "organization_name": None,
                    "contact_person": None,
                    "phone": None,
                    "email": None,
                    "address": None,
                    "member_reference": None,
                    "login_account_supported": True,
                },
                "deliberately invalid BuyerSnapshot claiming login_account_supported: true",
            ),
            (
                "#/components/schemas/ReviewSalesOrderRequest",
                {
                    "expected_version": 3,
                    "expected_material_version": 3,
                    "decision": "return",
                    "reason": None,
                },
                "deliberately invalid reviewSalesOrder return missing mandatory reason",
            ),
            (
                "#/components/schemas/CancelSalesOrderRequest",
                {
                    "expected_version": 3,
                    "expected_material_version": 3,
                    "reason": "   ",
                    "cancel_line_ids": None,
                },
                "deliberately invalid cancelSalesOrder with blank reason",
            ),
            (
                "#/components/schemas/FinancialResolutionObligation",
                {
                    "obligation_id": "d5000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000001",
                    "so_line_id": None,
                    "status": "pending_stage4_resolution",
                    "kind": "funded_so_cancellation",
                    "amount_php": "400.00",
                    "or_ids": [],
                    "repf_id": None,
                    "po_id": None,
                    "linked_demand_canceled": True,
                    "blocks_so_closure": False,
                    "read_only_in_stage3": True,
                    "reason": "Invalid non-blocking Stage 4 obligation.",
                    "created_at": "2026-11-29T04:30:00.000000Z",
                },
                "deliberately invalid FinancialResolutionObligation with blocks_so_closure: false",
            ),
            (
                "#/components/schemas/SoStockReservation",
                {
                    "reservation_id": "d3000000-0000-4000-8000-000000000099",
                    "so_id": "d1000000-0000-4000-8000-000000000001",
                    "so_line_id": "d2000000-0000-4000-8000-000000000001",
                    "variant_id": "e1000000-0000-4000-8000-000000000001",
                    "unit_id": "e2000000-0000-4000-8000-000000000001",
                    "quantity_scale": 0,
                    "status": "reserved_unpaid",
                    "quantity": "5",
                    "consumed_quantity": "0",
                    "released_quantity": "0",
                    "intervals": [
                        {
                            "lot_id": "f1000000-0000-4000-8000-000000000001",
                            "basis_segment_id": "f2000000-0000-4000-8000-000000000001",
                            "offset_quantity": "0",
                            "quantity": "5",
                        }
                    ],
                    "source_lot_condition": "usable",
                    "source_lot_custody": "stockroom",
                    "excluded_non_saleable_lot_ids": [],
                    "rsv_01_expires_at": None,
                    "created_at": "2026-11-29T04:15:00.000000Z",
                    "updated_at": "2026-11-29T04:15:00.000000Z",
                },
                "deliberately invalid reserved_unpaid SoStockReservation missing RSV-01 expiry",
            ),
            (
                "#/components/schemas/ReserveSalesOrderStockRequest",
                {
                    "expected_version": 7,
                    "expected_material_version": 7,
                    "mode": "targeted",
                    "targets": [],
                },
                "deliberately invalid targeted reservation with empty targets",
            ),
            (
                "#/components/schemas/RecordSalesOrderAcceptanceRequest",
                {
                    "expected_version": 8,
                    "expected_material_version": 8,
                    "decision": "backorder",
                    "accepted_at": "2026-11-29T04:20:00.000000Z",
                    "channel": "phone",
                    "evidence_id": "c4000000-0000-4000-8000-000000000011",
                    "evidence_version_id": None,
                    "evidence_sha256": None,
                    "line_decisions": [
                        {
                            "so_line_id": "d2000000-0000-4000-8000-000000000001",
                            "accepted_available_quantity": "5",
                            "accepted_backorder_quantity": "3",
                            "declined_quantity": "0",
                        }
                    ],
                    "notes": None,
                },
                "deliberately invalid acceptance with partial evidence tuple",
            ),
            (
                "#/components/schemas/SalesOrder",
                {
                    "id": "d1000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_reference": "CEBSO-2026-000099",
                    "buyer_id": "a1000000-0000-4000-8000-000000000001",
                    "buyer_snapshot": {
                        "buyer_id": "a1000000-0000-4000-8000-000000000001",
                        "buyer_material_version": 1,
                        "buyer_type": "external",
                        "display_name": "Cebu Youth Cooperative",
                        "organization_name": None,
                        "contact_person": None,
                        "phone": None,
                        "email": None,
                        "address": None,
                        "member_reference": None,
                        "login_account_supported": False,
                    },
                    "order_kind": "standard",
                    "status": "closed",
                    "version": 11,
                    "material_version": 11,
                    "pickup_deadline_at": "2026-12-06T09:00:00.000000Z",
                    "currency": "PHP",
                    "gross_total_php": "2000.00",
                    "discount_total_php": "0.00",
                    "net_total_php": "0.00",
                    "price_policy_status": "bound_from_stage1_price",
                    "so_sales_policy_id": "73000000-0000-4000-8000-000000000006",
                    "so_sales_policy_version": 1,
                    "prepared_by": {"user_id": "10000000-0000-4000-8000-000000000010", "display_name": "Glenn Sales"},
                    "reviewed_by": {"user_id": "10000000-0000-4000-8000-000000000012", "display_name": "Nadia Reviewer"},
                    "reviewed_at": "2026-11-29T04:10:00.000000Z",
                    "review_decision": "approve",
                    "review_reason": "Approved.",
                    "canceled_by": None,
                    "canceled_at": None,
                    "cancellation_reason": None,
                    "acceptance_summary": None,
                    "lines": [
                        {
                            "id": "d2000000-0000-4000-8000-000000000099",
                            "line_number": 1,
                            "variant_id": "e1000000-0000-4000-8000-000000000001",
                            "unit_id": "e2000000-0000-4000-8000-000000000001",
                            "quantity_scale": 0,
                            "ordered_quantity": "8",
                            "reserved_quantity": "0",
                            "shortage_quantity": "0",
                            "accepted_backorder_quantity": "0",
                            "fulfilled_quantity": "0",
                            "canceled_quantity": "8",
                            "demand_state": "canceled",
                            "approved_unit_price_php": "250.00",
                            "price_policy_id": "73000000-0000-4000-8000-000000000010",
                            "price_policy_version": 1,
                            "discount_percent": "0.00",
                            "discount_reason": None,
                            "effective_unit_price_php": "250.00",
                            "line_net_php": "0.00",
                            "rsv_01_expires_at": None,
                            "rsv_04_funding_expires_at": None,
                            "notes": None,
                        }
                    ],
                    "reservations": [],
                    "financial_resolution_status": "pending_stage4_resolution",
                    "blocks_so_closure": True,
                    "financial_resolution_obligations": [
                        {
                            "obligation_id": "d5000000-0000-4000-8000-000000000099",
                            "chapter_id": "60000000-0000-4000-8000-000000000001",
                            "so_id": "d1000000-0000-4000-8000-000000000099",
                            "so_line_id": None,
                            "status": "pending_stage4_resolution",
                            "kind": "funded_so_cancellation",
                            "amount_php": "400.00",
                            "or_ids": [],
                            "repf_id": None,
                            "po_id": None,
                            "linked_demand_canceled": True,
                            "blocks_so_closure": True,
                            "read_only_in_stage3": True,
                            "reason": "Pending Stage 4 refund.",
                            "created_at": "2026-11-29T04:30:00.000000Z",
                        }
                    ],
                    "notes": None,
                    "created_at": "2026-11-29T04:01:00.000000Z",
                    "updated_at": "2026-11-29T04:30:00.000000Z",
                },
                "deliberately invalid closed SalesOrder while financial_resolution_status is pending_stage4_resolution (PAY-12)",
            ),
        ]
        rejections = []
        for schema_ptr, payload, probe_label in probes:
            try:
                check_value(schema_ptr, payload, probe_label)
            except ValueError as err:
                rejections.append(str(err))
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {probe_label}")
        invariant_probes = [
            (
                "so_sales_policy",
                {
                    "max_preparer_discount_percent": "20.00",
                    "max_reviewer_discount_percent": "10.00",
                    "require_reason_above_discount_percent": "0.00",
                    "default_pickup_window_days": 7,
                    "allow_custom_pickup_deadline": True,
                    "require_independent_so_review": True,
                    "allow_unapproved_price_override": False,
                },
                "deliberately invalid so_sales_policy with preparer discount exceeding reviewer discount",
            ),
            (
                "payment_accounts",
                {
                    "accounts": [
                        {
                            "payment_account_id": "b2000000-0000-4000-8000-000000000001",
                            "channel": "cash",
                            "account_code": "DUP_1",
                            "label": "Cash 1",
                            "treasury_or_account_holder": "Treasury",
                            "masked_account_number": None,
                            "active": True,
                        },
                        {
                            "payment_account_id": "b2000000-0000-4000-8000-000000000001",
                            "channel": "gcash",
                            "account_code": "DUP_2",
                            "label": "GCash 2",
                            "treasury_or_account_holder": "Chapter",
                            "masked_account_number": "****-***-0001",
                            "active": True,
                        },
                    ]
                },
                "deliberately invalid payment_accounts with duplicate payment_account_id",
            ),
        ]
        for policy_name, decoded, probe_label in invariant_probes:
            try:
                check_policy_value_invariants(policy_name, decoded, probe_label)
            except ValueError as err:
                rejections.append(str(err))
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {probe_label}")
        try:
            check_reserve_so_stock_invariants(
                {
                    "committed_at": "2026-11-29T04:15:00.000000Z",
                    "candidate_lots": [
                        {
                            "lot_id": "f1000000-0000-4000-8000-000000000003",
                            "lot_condition": "usable",
                            "custody": "stockroom",
                            "restriction": {"state": "bounded", "allowed_uses": ["internal_use"]},
                        }
                    ],
                },
                {
                    "reservations": [
                        {
                            "status": "reserved_unpaid",
                            "excluded_non_saleable_lot_ids": [],
                            "rsv_01_expires_at": "2026-12-01T04:15:00.000000Z",
                            "intervals": [
                                {
                                    "lot_id": "f1000000-0000-4000-8000-000000000003",
                                    "basis_segment_id": "f2000000-0000-4000-8000-000000000003",
                                    "offset_quantity": "0",
                                    "quantity": "2",
                                }
                            ],
                        }
                    ]
                },
                "deliberately invalid reserveSoStock reserving bounded non-saleable donation lot (AC-12)",
            )
        except ValueError as err:
            rejections.append(str(err))
        else:
            raise ValueError("Invalid-example probe unexpectedly passed: AC-12 bounded non-saleable lot reservation")
        raise ValueError("; ".join(rejections))


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"FAIL {type(error).__name__}: {error}" if isinstance(error, ValueError) else f"FAIL {type(error).__name__}")
        raise SystemExit(1) from None
