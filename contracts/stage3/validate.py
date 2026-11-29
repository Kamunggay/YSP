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
    "sales_invoices.read",
    "sales_invoices.manage",
    "sales_invoices.adjust",
    "payments.read",
    "payments.submit",
    "payments.verify",
    "payments.allocate",
    "finance_operations.read",
    "customer_releases.read",
    "customer_releases.prepare",
    "customer_releases.acknowledge",
    "customer_releases.post",
    "customer_releases.reconcile",
    "customer_release_operations.read",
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
    "/check-and-consume-release-coverage",
    "/verify-so-procurement-funding-gate",
    "/prepare-customer-release-inventory",
    "/stock-movements/post",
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
    "/stock-adjustments",
    "/adj/",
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


def check_sales_invoice_invariants(si, label):
    original = Decimal(si["original_invoice_total_php"])
    adjustments_total = Decimal(si["adjustments_total_php"])
    net_due = Decimal(si["net_invoice_due_php"])
    if original + adjustments_total != net_due:
        raise ValueError(f"{label}: SI original + adjustments_total != net_invoice_due_php")
    computed_adj = sum((Decimal(adj["adjustment_amount_php"]) for adj in si["adjustments"]), Decimal("0.00"))
    if computed_adj != adjustments_total:
        raise ValueError(f"{label}: SI adjustments sum {computed_adj} != adjustments_total_php {adjustments_total}")
    for line in si["lines"]:
        if Decimal(line["available_quantity"]) + Decimal(line["backordered_quantity"]) != Decimal(line["ordered_quantity"]):
            raise ValueError(f"{label}: SI line {line['id']} available + backordered != ordered")


def check_payment_invariants(payment, label):
    amount = Decimal(payment["amount_php"])
    allocated = Decimal(payment["allocated_total_php"])
    unallocated = Decimal(payment["unallocated_credit_php"])
    computed_alloc = sum((Decimal(alloc["amount_php"]) for alloc in payment["allocations"]), Decimal("0.00"))
    if computed_alloc != allocated:
        raise ValueError(f"{label}: payment allocations sum {computed_alloc} != allocated_total_php {allocated}")
    if payment["status"] == "verified":
        if allocated + unallocated != amount:
            raise ValueError(f"{label}: verified payment allocated + unallocated != amount_php")
        for alloc in payment["allocations"]:
            if Decimal(alloc["consumed_release_coverage_php"]) + Decimal(alloc["unconsumed_release_coverage_php"]) != Decimal(alloc["amount_php"]):
                raise ValueError(f"{label}: allocation {alloc['allocation_id']} consumed + unconsumed != amount_php")
        if payment["submitted_by"]["user_id"] == payment["verified_by"]["user_id"]:
            if (
                payment["channel"] != "cash"
                or payment["direct_finance_cash_collection"] is not True
                or payment["independent_reconciliation_required"] is not True
            ):
                raise ValueError(f"{label}: GOV-07 self-verified payment allowed only for direct Finance cash with independent_reconciliation_required: true")


def check_financial_summary_invariants(summary, label):
    or_sum = sum((Decimal(r["amount_php"]) for r in summary["verified_official_receipts"]), Decimal("0.00"))
    total_verified = Decimal(summary["total_verified_received_php"])
    total_allocated = Decimal(summary["total_allocated_credit_php"])
    total_unallocated = Decimal(summary["total_unallocated_credit_php"])
    total_funding = Decimal(summary["total_procurement_funding_designated_php"])
    total_consumed = Decimal(summary["total_release_coverage_consumed_php"])
    total_available = Decimal(summary["total_release_coverage_available_php"])
    if or_sum != total_verified:
        raise ValueError(f"{label}: verified_official_receipts sum {or_sum} != total_verified_received_php {total_verified}")
    if total_allocated + total_unallocated != total_verified:
        raise ValueError(f"{label}: allocated + unallocated != total_verified_received_php (PAY-06)")
    if total_funding > total_allocated:
        raise ValueError(f"{label}: procurement funding exceeds allocated customer credit")
    if total_consumed + total_available != total_allocated:
        raise ValueError(f"{label}: release_coverage consumed + available != total_allocated_credit_php (PAY-06)")
    line_alloc = sum((Decimal(l["allocated_credit_php"]) for l in summary["lines"]), Decimal("0.00"))
    line_fund = sum((Decimal(l["procurement_funding_designated_php"]) for l in summary["lines"]), Decimal("0.00"))
    line_cons = sum((Decimal(l["release_coverage_consumed_php"]) for l in summary["lines"]), Decimal("0.00"))
    line_avail = sum((Decimal(l["release_coverage_available_php"]) for l in summary["lines"]), Decimal("0.00"))
    if (line_alloc, line_fund, line_cons, line_avail) != (total_allocated, total_funding, total_consumed, total_available):
        raise ValueError(f"{label}: line financial totals diverge from SO summary totals")
    for line in summary["lines"]:
        if Decimal(line["release_coverage_consumed_php"]) + Decimal(line["release_coverage_available_php"]) != Decimal(line["allocated_credit_php"]):
            raise ValueError(f"{label}: line {line['so_line_id']} release coverage diverges from allocated_credit_php")
        if Decimal(line["procurement_funding_designated_php"]) > Decimal(line["allocated_credit_php"]):
            raise ValueError(f"{label}: line {line['so_line_id']} funding designation exceeds allocated_credit_php")


def check_customer_release_invariants(release, label):
    material = release["material"]
    for header_field, rel_field in (
        ("chapter_id", "chapter_id"),
        ("release_id", "id"),
        ("dr_reference", "dr_reference"),
        ("so_id", "so_id"),
        ("so_reference", "so_reference"),
        ("buyer_snapshot", "buyer_snapshot"),
    ):
        if material[header_field] != release[rel_field]:
            raise ValueError(f"{label}: material.{header_field} diverges from release.{rel_field}")
    mat_lines_sum = sum((Decimal(l["batch_line_merchandise_value_php"]) for l in material["lines"]), Decimal("0.00"))
    total_merch = Decimal(release["total_merchandise_value_php"])
    if mat_lines_sum != total_merch or Decimal(material["total_merchandise_value_php"]) != total_merch:
        raise ValueError(f"{label}: material lines merchandise sum {mat_lines_sum} != total_merchandise_value_php {total_merch}")
    mat_by_line = {l["so_line_id"]: l for l in material["lines"]}
    cov_by_line = {c["so_line_id"]: c for c in release["line_coverages"]}
    if set(mat_by_line) != set(cov_by_line):
        raise ValueError(f"{label}: line_coverages keys diverge from material.lines")
    for line_id, mat_line in mat_by_line.items():
        cov = cov_by_line[line_id]
        if Decimal(cov["batch_line_merchandise_value_php"]) != Decimal(mat_line["batch_line_merchandise_value_php"]):
            raise ValueError(f"{label}: coverage batch value diverges from material line {line_id}")
    expected_snapshot_target = {"purpose": "customer_dr_acknowledgment", "record_id": release["id"]}
    if release["snapshot"]["target"] != expected_snapshot_target or release["snapshot"]["material_version"] != release["material_version"]:
        raise ValueError(f"{label}: release snapshot diverges from customer_dr_acknowledgment / material_version")
    total_consumed = Decimal(release["total_consumed_coverage_php"])
    if release["status"] in {"prepared", "acknowledged", "invalidated", "canceled"}:
        if total_consumed != Decimal("0.00"):
            raise ValueError(f"{label}: unposted release must have total_consumed_coverage_php == 0.00")
        for line_id, cov in cov_by_line.items():
            if Decimal(cov["consumed_coverage_php"]) != Decimal("0.00"):
                raise ValueError(f"{label}: unposted release line {line_id} consumed_coverage_php must be 0.00")
            if release["status"] != "canceled" and Decimal(cov["unconsumed_allocated_credit_php"]) < Decimal(cov["batch_line_merchandise_value_php"]):
                raise ValueError(f"{label}: line {line_id} unconsumed_allocated_credit_php < batch_line_merchandise_value_php (SO-08/PAY-05)")
    elif release["status"] == "posted":
        if total_consumed != total_merch:
            raise ValueError(f"{label}: posted release total_consumed_coverage_php {total_consumed} != {total_merch}")
        for line_id, cov in cov_by_line.items():
            if Decimal(cov["consumed_coverage_php"]) != Decimal(cov["batch_line_merchandise_value_php"]):
                raise ValueError(f"{label}: posted release line {line_id} consumed_coverage_php != batch_line_merchandise_value_php")
        if release["acknowledgment"]["evidence_binding"]["snapshot"] != release["snapshot"]:
            raise ValueError(f"{label}: posted release acknowledgment snapshot diverges from release snapshot")
        mv_qty = {m["so_line_id"]: Decimal(m["quantity"]) for m in release["posting"]["movements"]}
        for line_id, mat_line in mat_by_line.items():
            if mv_qty.get(line_id) != Decimal(mat_line["release_quantity"]):
                raise ValueError(f"{label}: posted movement quantity diverges from material line {line_id}")
    if release["status"] == "acknowledged":
        if release["acknowledgment"]["evidence_binding"]["snapshot"] != release["snapshot"]:
            raise ValueError(f"{label}: acknowledged release acknowledgment snapshot diverges from release snapshot")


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
        if lowered.endswith("/adj") or ("/adjustments" in lowered and "/sales-invoices/" not in lowered):
            raise ValueError(f"Forbidden non-SI /adjustments or Stage 4 /adj path: {path}")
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
    finance_ops = set(document["components"]["schemas"]["FinanceOperationName"]["enum"])
    if finance_ops - unsafe_operations:
        raise ValueError(f"FinanceOperationName references non-unsafe or unknown operations: {sorted(finance_ops - unsafe_operations)}")
    release_ops = set(document["components"]["schemas"]["CustomerReleaseOperationName"]["enum"])
    if release_ops - unsafe_operations:
        raise ValueError(f"CustomerReleaseOperationName references non-unsafe or unknown operations: {sorted(release_ops - unsafe_operations)}")

    # Verify x-stage3-si-transitions, x-stage3-payment-transitions, and x-stage3-customer-release-transitions
    si_transitions = document.get("x-stage3-si-transitions", {})
    valid_si_statuses = set(document["components"]["schemas"]["SalesInvoiceStatus"]["enum"]) | {"absent"}
    if not si_transitions:
        raise ValueError("Missing x-stage3-si-transitions")
    for op_name, mapping in si_transitions.items():
        for src, dsts in mapping.items():
            if src not in valid_si_statuses or not dsts or not set(dsts) <= valid_si_statuses:
                raise ValueError(f"x-stage3-si-transitions[{op_name}] has invalid state {src} -> {dsts}")
    payment_transitions = document.get("x-stage3-payment-transitions", {})
    valid_payment_statuses = set(document["components"]["schemas"]["PaymentStatus"]["enum"]) | {"absent"}
    if not payment_transitions:
        raise ValueError("Missing x-stage3-payment-transitions")
    for op_name, mapping in payment_transitions.items():
        for src, dsts in mapping.items():
            if src not in valid_payment_statuses or not dsts or not set(dsts) <= valid_payment_statuses:
                raise ValueError(f"x-stage3-payment-transitions[{op_name}] has invalid state {src} -> {dsts}")
    release_transitions = document.get("x-stage3-customer-release-transitions", {})
    valid_release_statuses = set(document["components"]["schemas"]["CustomerReleaseStatus"]["enum"]) | {"absent"}
    if not release_transitions:
        raise ValueError("Missing x-stage3-customer-release-transitions")
    for op_name, mapping in release_transitions.items():
        for src, dsts in mapping.items():
            if src not in valid_release_statuses or not dsts or not set(dsts) <= valid_release_statuses:
                raise ValueError(f"x-stage3-customer-release-transitions[{op_name}] has invalid state {src} -> {dsts}")
    inv_participants = document.get("x-stage3-inventory-participants", {})
    prep_inv = inv_participants.get("prepareCustomerReleaseInventory", {})
    if (
        prep_inv.get("public_http_route_permitted") is not False
        or prep_inv.get("source_free_posting_permitted") is not False
        or not prep_inv.get("transaction_lock_sequence")
    ):
        raise ValueError("prepareCustomerReleaseInventory must forbid public/source-free posting and define transaction_lock_sequence")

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

    # Verify print security headers and GOV-07 independence_required 403 branches
    for print_op in ("printSalesOrder", "printSalesInvoice", "printPayment", "printCustomerRelease"):
        _, print_resp = dereference(operations[print_op][0] + "/responses/200")
        if not {"Cache-Control", "Content-Security-Policy", "X-Content-Type-Options"} <= set(print_resp.get("headers", {})):
            raise ValueError(f"{print_op} 200 missing PrintCsp/NoSniff/NoStore headers")
    for indep_op in ("reviewSalesOrder", "verifyPaymentAndIssueOr"):
        _, indep_403 = dereference(operations[indep_op][0] + "/responses/403")
        indep_codes = indep_403["content"]["application/json"]["schema"]["allOf"][1]["properties"]["error"]["properties"]["code"]["enum"]
        if "independence_required" not in indep_codes:
            raise ValueError(f"{indep_op} 403 must allow independence_required")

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
    si_states = {}
    payment_states = {}
    release_states = {}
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
            if case["operationId"] in {"findFinanceOperationByKey", "readFinanceOperation"} and status == "200":
                receipt = response["body"]["data"]
                result = receipt["result"]
                if receipt["resource_id"] != result["id"] or receipt["committed_version"] != result["version"] or receipt["committed_material_version"] != result["material_version"]:
                    raise ValueError(f"{name}: finance operation receipt metadata diverges from result")
                created_ops = {"issueSalesInvoice", "recordPaymentSubmission"}
                expected_status = 201 if receipt["operation_name"] in created_ops else 200
                if receipt["status_code"] != expected_status:
                    raise ValueError(f"{name}: finance operation receipt status_code mismatch")
                if case["operationId"] == "findFinanceOperationByKey":
                    if receipt["operation_name"] != request["query"]["operation_name"] or receipt["action_key"] != request["query"]["action_key"]:
                        raise ValueError(f"{name}: findFinanceOperationByKey receipt diverges from query selectors")
            if case["operationId"] in {"issueSalesInvoice", "readSalesInvoice", "recordSalesInvoiceAdjustment"} and status.startswith("2"):
                si = response["body"]["data"]
                check_sales_invoice_invariants(si, name)
                op_id = case["operationId"]
                if op_id in si_transitions:
                    si_id = si["id"]
                    if op_id == "issueSalesInvoice":
                        if si["status"] not in si_transitions[op_id].get("absent", []):
                            raise ValueError(f"{name}: issueSalesInvoice status violates x-stage3-si-transitions")
                    elif si_id in si_states and request.get("body", {}).get("expected_version") == si_states[si_id]["version"]:
                        prev_si = si_states[si_id]
                        if si["status"] not in si_transitions[op_id].get(prev_si["status"], []):
                            raise ValueError(f"{name}: {op_id} transition {prev_si['status']} -> {si['status']} violates x-stage3-si-transitions")
                        if si["original_invoice_total_php"] != prev_si["original_invoice_total_php"]:
                            raise ValueError(f"{name}: {op_id} mutated original_invoice_total_php")
                    si_states[si_id] = {
                        "version": si["version"],
                        "status": si["status"],
                        "original_invoice_total_php": si["original_invoice_total_php"],
                    }
            if case["operationId"] in {"recordPaymentSubmission", "readPayment", "verifyPaymentAndIssueOr", "rejectPaymentSubmission", "allocatePaymentCredit"} and status.startswith("2"):
                payment = response["body"]["data"]
                check_payment_invariants(payment, name)
                op_id = case["operationId"]
                req_body = request.get("body", {})
                if op_id in {"recordPaymentSubmission", "verifyPaymentAndIssueOr"} and req_body.get("evidence_id") is not None:
                    binding = payment["submission_evidence_binding"] if op_id == "recordPaymentSubmission" else payment["verification_evidence_binding"]
                    expected_purpose = "payment_submission_proof" if op_id == "recordPaymentSubmission" else "payment_verification_proof"
                    expected_ack_at = req_body["buyer_paid_at"] if op_id == "recordPaymentSubmission" else req_body["actual_received_at"]
                    if (
                        binding is None
                        or binding["acknowledged_at"] != expected_ack_at
                        or binding["snapshot"]["target"] != {"purpose": expected_purpose, "record_id": payment["id"]}
                        or binding["snapshot"]["material_version"] != payment["material_version"]
                        or binding["bytes"]["evidence_id"] != req_body["evidence_id"]
                        or binding["bytes"]["version_id"] != req_body["evidence_version_id"]
                        or not any(att["sha256"] == req_body["evidence_sha256"] for att in binding["bytes"]["attachments"])
                    ):
                        raise ValueError(f"{name}: {expected_purpose} binding diverges from request")
                if op_id == "allocatePaymentCredit":
                    for effect in payment["so_line_effects"]:
                        if effect["to_demand_state"] not in so_transitions["line_demand_states"]["allocatePaymentCredit"].get(effect["from_demand_state"], []):
                            raise ValueError(f"{name}: allocatePaymentCredit line transition {effect['from_demand_state']} -> {effect['to_demand_state']} violates x-stage3-so-transitions")
                if op_id in payment_transitions:
                    pay_id = payment["id"]
                    if op_id == "recordPaymentSubmission":
                        if payment["status"] not in payment_transitions[op_id].get("absent", []):
                            raise ValueError(f"{name}: recordPaymentSubmission status violates x-stage3-payment-transitions")
                    elif pay_id in payment_states and req_body.get("expected_version") == payment_states[pay_id]["version"]:
                        prev_pay = payment_states[pay_id]
                        if payment["status"] not in payment_transitions[op_id].get(prev_pay["status"], []):
                            raise ValueError(f"{name}: {op_id} transition {prev_pay['status']} -> {payment['status']} violates x-stage3-payment-transitions")
                    payment_states[pay_id] = {
                        "version": payment["version"],
                        "status": payment["status"],
                    }
            if case["operationId"] == "readSalesOrderFinancialSummary" and status == "200":
                check_financial_summary_invariants(response["body"]["data"], name)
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
            if op_id in {
                "prepareCustomerRelease",
                "readCustomerRelease",
                "reviseCustomerRelease",
                "cancelCustomerRelease",
                "matchCustomerReleaseAcknowledgment",
                "postCustomerRelease",
                "recordCustomerReleaseReconciliation",
            } and status.startswith("2"):
                rel = response["body"]["data"]
                check_customer_release_invariants(rel, name)
                req_body = request.get("body", {})
                if op_id == "matchCustomerReleaseAcknowledgment":
                    ack = rel["acknowledgment"]
                    binding = ack["evidence_binding"] if ack else None
                    if (
                        ack is None
                        or binding is None
                        or rel["handed_over_at"] != req_body["handed_over_at"]
                        or rel["acknowledged_at"] != req_body["acknowledged_at"]
                        or binding["acknowledged_at"] != req_body["acknowledged_at"]
                        or binding["snapshot"]["target"] != {"purpose": "customer_dr_acknowledgment", "record_id": rel["id"]}
                        or binding["snapshot"]["material_version"] != rel["material_version"]
                        or binding["snapshot"]["sha256"] != req_body["expected_snapshot"]["sha256"]
                        or binding["bytes"]["evidence_id"] != req_body["evidence"]["evidence_id"]
                        or binding["bytes"]["version_id"] != req_body["evidence"]["version_id"]
                        or binding["bytes"]["attachments"] != req_body["evidence"]["attachments"]
                    ):
                        raise ValueError(f"{name}: customer_dr_acknowledgment binding diverges from request")
                if op_id == "postCustomerRelease":
                    posting = rel["posting"]
                    if posting["so_status_after"] not in so_transitions["order_status"]["postCustomerRelease"].get(posting["so_status_before"], []):
                        raise ValueError(f"{name}: postCustomerRelease SO transition {posting['so_status_before']} -> {posting['so_status_after']} violates x-stage3-so-transitions")
                    for lout in posting["line_outcomes"]:
                        if lout["to_demand_state"] not in so_transitions["line_demand_states"]["postCustomerRelease"].get(lout["from_demand_state"], []):
                            raise ValueError(f"{name}: postCustomerRelease line transition {lout['from_demand_state']} -> {lout['to_demand_state']} violates x-stage3-so-transitions")
                if op_id in release_transitions:
                    rel_id = rel["id"]
                    if op_id == "prepareCustomerRelease":
                        if rel["status"] not in release_transitions[op_id].get("absent", []):
                            raise ValueError(f"{name}: prepareCustomerRelease status violates x-stage3-customer-release-transitions")
                    elif rel_id in release_states and req_body.get("expected_version") == release_states[rel_id]["version"]:
                        prev_rel = release_states[rel_id]
                        if rel["status"] not in release_transitions[op_id].get(prev_rel["status"], []):
                            raise ValueError(f"{name}: {op_id} transition {prev_rel['status']} -> {rel['status']} violates x-stage3-customer-release-transitions")
                        if rel["dr_reference"] != prev_rel["dr_reference"]:
                            raise ValueError(f"{name}: {op_id} mutated dr_reference")
                        if op_id == "reviseCustomerRelease" and rel["material_version"] != prev_rel["material_version"] + 1:
                            raise ValueError(f"{name}: reviseCustomerRelease must increment material_version by 1")
                    release_states[rel_id] = {
                        "version": rel["version"],
                        "material_version": rel["material_version"],
                        "status": rel["status"],
                        "dr_reference": rel["dr_reference"],
                    }
            if op_id in {"findCustomerReleaseOperationByKey", "readCustomerReleaseOperation"} and status == "200":
                receipt = response["body"]["data"]
                result = receipt["result"]
                if receipt["resource_id"] != result["id"] or receipt["committed_version"] != result["version"] or receipt["committed_material_version"] != result["material_version"]:
                    raise ValueError(f"{name}: customer release operation receipt metadata diverges from result")
                expected_status = 201 if receipt["operation_name"] == "prepareCustomerRelease" else 200
                if receipt["status_code"] != expected_status:
                    raise ValueError(f"{name}: customer release operation receipt status_code mismatch")
                if op_id == "findCustomerReleaseOperationByKey":
                    if receipt["operation_name"] != request["query"]["operation_name"] or receipt["action_key"] != request["query"]["action_key"]:
                        raise ValueError(f"{name}: findCustomerReleaseOperationByKey receipt diverges from query selectors")
            if status.startswith("2") and op_id in so_transitions["order_status"] and op_id not in {"recordSalesOrderCommunication", "postCustomerRelease"}:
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
        if participant_id == "verifySoProcurementFundingGate" and case["output"]["outcome"] == "ready":
            for vline in case["output"]["verified_lines"]:
                if Decimal(vline["verified_designated_funding_php"]) < Decimal(vline["approved_procurement_cost_php"]):
                    raise ValueError(f"{name}: verified_designated_funding_php < approved_procurement_cost_php")
                desig_sum = sum((Decimal(d["designated_amount_php"]) for d in vline["verified_designations"]), Decimal("0.00"))
                if desig_sum != Decimal(vline["verified_designated_funding_php"]):
                    raise ValueError(f"{name}: verified_designations sum != verified_designated_funding_php")
        if participant_id == "checkAndConsumeReleaseCoverage" and case["output"]["outcome"] == "ready":
            req_by_line = {item["so_line_id"]: Decimal(item["required_merchandise_value_php"]) for item in case["input"]["items"]}
            for item in case["output"]["consumed_items"]:
                if Decimal(item["consumed_coverage_php"]) != req_by_line.get(item["so_line_id"]):
                    raise ValueError(f"{name}: consumed_coverage_php diverges from required_merchandise_value_php")
        if participant_id == "prepareCustomerReleaseInventory" and case["output"]["outcome"] == "ready":
            posting = case["output"]["posting"]
            if posting["acknowledgment_id"] != case["input"]["commit_request"]["acknowledgment_id"]:
                raise ValueError(f"{name}: posting acknowledgment_id diverges from commit_request")
            if case["input"]["evidence_check"]["outcome"] != "ready" or case["input"]["coverage_check"]["outcome"] != "ready" or case["input"]["reservation_check"]["outcome"] != "ready":
                raise ValueError(f"{name}: ready inventory posting requires ready evidence, coverage, and reservation checks")
            in_qty = {l["so_line_id"]: Decimal(l["quantity"]) for l in case["input"]["lines"]}
            mv_qty = {m["so_line_id"]: Decimal(m["quantity"]) for m in posting["movements"]}
            if in_qty != mv_qty:
                raise ValueError(f"{name}: inventory movement quantities diverge from input lines")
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
            (
                "#/components/schemas/SalesInvoice",
                {
                    "id": "d6000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000001",
                    "so_reference": "CEBSO-2026-000001",
                    "si_reference": "CEBSI-2026-000099",
                    "status": "issued",
                    "version": 1,
                    "material_version": 1,
                    "currency": "PHP",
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
                    "original_invoice_total_php": "1000.00",
                    "adjustments_total_php": "0.00",
                    "net_invoice_due_php": "1000.00",
                    "is_proof_of_payment": True,
                    "authorizes_release": False,
                    "lines": [
                        {
                            "id": "d6100000-0000-4000-8000-000000000099",
                            "so_line_id": "d2000000-0000-4000-8000-000000000001",
                            "line_number": 1,
                            "variant_id": "e1000000-0000-4000-8000-000000000001",
                            "unit_id": "e2000000-0000-4000-8000-000000000001",
                            "quantity_scale": 0,
                            "ordered_quantity": "4",
                            "available_quantity": "4",
                            "backordered_quantity": "0",
                            "approved_unit_price_php": "250.00",
                            "discount_percent": "0.00",
                            "discount_amount_php": "0.00",
                            "effective_unit_price_php": "250.00",
                            "line_gross_php": "1000.00",
                            "line_net_php": "1000.00",
                        }
                    ],
                    "adjustments": [],
                    "issued_by": {"user_id": "10000000-0000-4000-8000-000000000013", "display_name": "Efren Finance"},
                    "issued_at": "2026-11-29T04:22:00.000000Z",
                    "notes": None,
                    "updated_at": "2026-11-29T04:22:00.000000Z",
                },
                "deliberately invalid SalesInvoice claiming is_proof_of_payment: true",
            ),
            (
                "#/components/schemas/Payment",
                {
                    "id": "d7000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000003",
                    "so_reference": "CEBSO-2026-000003",
                    "si_id": None,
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
                    "status": "pending_verification",
                    "version": 1,
                    "material_version": 1,
                    "currency": "PHP",
                    "channel": "gcash",
                    "payment_account_snapshot": {
                        "payment_account_id": "b2000000-0000-4000-8000-000000000002",
                        "policy_id": "73000000-0000-4000-8000-000000000005",
                        "policy_version": 1,
                        "channel": "gcash",
                        "account_code": "CEB_GCASH_OFFICIAL",
                        "label": "Cebu Chapter Official GCash",
                        "treasury_or_account_holder": "Youth Service Philippines Cebu Chapter",
                        "masked_account_number": "****-***-0188",
                    },
                    "amount_php": "400.00",
                    "channel_transaction_reference": "GCASH-FAKE-0099",
                    "buyer_paid_at": "2026-11-29T04:24:00.000000Z",
                    "actual_received_at": None,
                    "or_reference": "CEBOR-2026-000099",
                    "direct_finance_cash_collection": False,
                    "independent_reconciliation_required": False,
                    "grants_credit_authority": False,
                    "grants_funding_authority": False,
                    "grants_release_authority": True,
                    "allocated_total_php": "0.00",
                    "unallocated_credit_php": "0.00",
                    "submission_evidence_binding": None,
                    "verification_evidence_binding": None,
                    "submitted_by": {"user_id": "10000000-0000-4000-8000-000000000010", "display_name": "Glenn Sales"},
                    "submitted_at": "2026-11-29T04:24:10.000000Z",
                    "verified_by": None,
                    "verified_at": None,
                    "rejected_by": None,
                    "rejected_at": None,
                    "rejection_reason": None,
                    "allocations": [],
                    "so_line_effects": [],
                    "notes": None,
                    "updated_at": "2026-11-29T04:24:10.000000Z",
                },
                "deliberately invalid pending_verification Payment with OR reference and release authority",
            ),
            (
                "#/components/schemas/VerifyPaymentAndIssueOrRequest",
                {
                    "expected_version": 1,
                    "expected_material_version": 1,
                    "payment_account_id": "b2000000-0000-4000-8000-000000000002",
                    "channel": "gcash",
                    "verified_amount_php": "400.00",
                    "channel_transaction_reference": "GCASH-CEB-20261129-4001",
                    "actual_received_at": "2026-11-29T04:24:05.000000Z",
                    "direct_finance_cash_self_verification": True,
                    "evidence_id": None,
                    "evidence_version_id": None,
                    "evidence_sha256": None,
                    "verification_notes": None,
                },
                "deliberately invalid VerifyPaymentAndIssueOrRequest claiming direct_finance_cash_self_verification on gcash",
            ),
            (
                "#/components/schemas/RejectPaymentSubmissionRequest",
                {
                    "expected_version": 1,
                    "expected_material_version": 1,
                    "reason": "   ",
                },
                "deliberately invalid RejectPaymentSubmissionRequest with blank reason",
            ),
            (
                "#/components/schemas/PaymentCreditAllocation",
                {
                    "allocation_id": "d7100000-0000-4000-8000-000000000099",
                    "payment_id": "d7000000-0000-4000-8000-000000000001",
                    "or_reference": "CEBOR-2026-000001",
                    "so_id": "d1000000-0000-4000-8000-000000000003",
                    "so_line_id": "d2000000-0000-4000-8000-000000000003",
                    "purpose": "procurement_funding",
                    "amount_php": "400.00",
                    "consumed_release_coverage_php": "0.00",
                    "unconsumed_release_coverage_php": "400.00",
                    "counts_once_for_line_release_coverage": True,
                    "creates_second_payment": True,
                    "shared_with_other_lines": False,
                    "allocated_by": {"user_id": "10000000-0000-4000-8000-000000000013", "display_name": "Efren Finance"},
                    "allocated_at": "2026-11-29T04:26:00.000000Z",
                    "notes": None,
                },
                "deliberately invalid PaymentCreditAllocation claiming creates_second_payment: true (PAY-06)",
            ),
            (
                "#/components/schemas/PaymentConflict",
                {
                    "request_id": "55000000-0000-4000-8000-000000000399",
                    "error": {
                        "code": "duplicate_payment_reference",
                        "message": "Duplicate reference.",
                    },
                    "failed_intent_committed": False,
                    "current": {
                        "id": "d7000000-0000-4000-8000-000000000001",
                        "chapter_id": "60000000-0000-4000-8000-000000000002",
                        "so_id": "d1000000-0000-4000-8000-000000000009",
                        "so_reference": "DVO-2026-000001",
                        "si_id": None,
                        "buyer_snapshot": {
                            "buyer_id": "a1000000-0000-4000-8000-000000000009",
                            "buyer_material_version": 1,
                            "buyer_type": "external",
                            "display_name": "Foreign Chapter Buyer",
                            "organization_name": None,
                            "contact_person": None,
                            "phone": None,
                            "email": None,
                            "address": None,
                            "member_reference": None,
                            "login_account_supported": False,
                        },
                        "status": "verified",
                        "version": 1,
                        "material_version": 1,
                        "currency": "PHP",
                        "channel": "gcash",
                        "payment_account_snapshot": {
                            "payment_account_id": "b2000000-0000-4000-8000-000000000002",
                            "policy_id": "73000000-0000-4000-8000-000000000005",
                            "policy_version": 1,
                            "channel": "gcash",
                            "account_code": "CEB_GCASH_OFFICIAL",
                            "label": "Cebu Chapter Official GCash",
                            "treasury_or_account_holder": "Youth Service Philippines Cebu Chapter",
                            "masked_account_number": "****-***-0188",
                        },
                        "amount_php": "400.00",
                        "channel_transaction_reference": "GCASH-CEB-20261129-4001",
                        "buyer_paid_at": "2026-11-29T04:24:00.000000Z",
                        "actual_received_at": "2026-11-29T04:24:05.000000Z",
                        "or_reference": "DVOR-2026-000001",
                        "direct_finance_cash_collection": False,
                        "independent_reconciliation_required": False,
                        "grants_credit_authority": True,
                        "grants_funding_authority": True,
                        "grants_release_authority": True,
                        "allocated_total_php": "0.00",
                        "unallocated_credit_php": "400.00",
                        "submission_evidence_binding": None,
                        "verification_evidence_binding": None,
                        "submitted_by": {"user_id": "10000000-0000-4000-8000-000000000010", "display_name": "Glenn Sales"},
                        "submitted_at": "2026-11-29T04:24:10.000000Z",
                        "verified_by": {"user_id": "10000000-0000-4000-8000-000000000013", "display_name": "Efren Finance"},
                        "verified_at": "2026-11-29T04:25:00.000000Z",
                        "rejected_by": None,
                        "rejected_at": None,
                        "rejection_reason": None,
                        "allocations": [],
                        "so_line_effects": [],
                        "notes": None,
                        "updated_at": "2026-11-29T04:25:00.000000Z",
                    },
                    "setup_blockers": [],
                },
                "deliberately invalid duplicate_payment_reference conflict leaking foreign current payment",
            ),
            (
                "#/components/schemas/MatchCustomerReleaseAcknowledgmentRequest",
                {
                    "expected_version": 1,
                    "expected_material_version": 1,
                    "expected_snapshot": {
                        "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000001"},
                        "material_version": 1,
                        "sha256": "5" * 64,
                    },
                    "evidence": {
                        "evidence_id": "c4000000-0000-4000-8000-000000000501",
                        "version_id": "c4000000-0000-4000-8000-000000000502",
                        "attachments": [{"attachment_id": "c4000000-0000-4000-8000-000000000503", "sha256": "5" * 64}],
                    },
                    "capture_mode": "canvas_signature",
                    "attachment_media_type": "application/pdf",
                    "canvas_stroke_metadata": None,
                    "handed_over_at": "2026-11-29T05:26:00.000000Z",
                    "acknowledged_at": "2026-11-29T05:26:10.000000Z",
                    "matches_recipient_proof": True,
                },
                "deliberately invalid canvas_signature using application/pdf instead of image/png",
            ),
            (
                "#/components/schemas/MatchCustomerReleaseAcknowledgmentRequest",
                {
                    "expected_version": 1,
                    "expected_material_version": 1,
                    "expected_snapshot": {
                        "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000001"},
                        "material_version": 1,
                        "sha256": "5" * 64,
                    },
                    "evidence": {
                        "evidence_id": "c4000000-0000-4000-8000-000000000501",
                        "version_id": "c4000000-0000-4000-8000-000000000502",
                        "attachments": [{"attachment_id": "c4000000-0000-4000-8000-000000000503", "sha256": "5" * 64}],
                    },
                    "capture_mode": "canvas_signature",
                    "attachment_media_type": "image/png",
                    "canvas_stroke_metadata": {
                        "stroke_count": 0,
                        "point_count": 0,
                        "canvas_width_px": 640,
                        "canvas_height_px": 220,
                        "captured_duration_ms": 0,
                        "ink_coverage_ratio": 0,
                    },
                    "handed_over_at": "2026-11-29T05:26:00.000000Z",
                    "acknowledged_at": "2026-11-29T05:26:10.000000Z",
                    "matches_recipient_proof": True,
                },
                "deliberately invalid empty canvas_signature with stroke_count 0 (ADD-AC-06)",
            ),
            (
                "#/components/schemas/MatchCustomerReleaseAcknowledgmentRequest",
                {
                    "expected_version": 1,
                    "expected_material_version": 1,
                    "expected_snapshot": {
                        "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000002"},
                        "material_version": 1,
                        "sha256": "5" * 64,
                    },
                    "evidence": {
                        "evidence_id": "c4000000-0000-4000-8000-000000000510",
                        "version_id": "c4000000-0000-4000-8000-000000000511",
                        "attachments": [{"attachment_id": "c4000000-0000-4000-8000-000000000512", "sha256": "5" * 64}],
                    },
                    "capture_mode": "signed_paper_scan",
                    "attachment_media_type": "application/pdf",
                    "canvas_stroke_metadata": {
                        "stroke_count": 3,
                        "point_count": 50,
                        "canvas_width_px": 640,
                        "canvas_height_px": 220,
                        "captured_duration_ms": 1000,
                        "ink_coverage_ratio": 0.1,
                    },
                    "handed_over_at": "2026-11-29T05:36:00.000000Z",
                    "acknowledged_at": "2026-11-29T05:36:10.000000Z",
                    "matches_recipient_proof": True,
                },
                "deliberately invalid signed_paper_scan with non-null canvas_stroke_metadata",
            ),
            (
                "#/components/schemas/CustomerReleaseLineCoverage",
                {
                    "so_line_id": "d2000000-0000-4000-8000-000000000003",
                    "batch_line_merchandise_value_php": "500.00",
                    "unconsumed_allocated_credit_php": "500.00",
                    "consumed_coverage_php": "0.00",
                    "source_allocation_ids": ["d7100000-0000-4000-8000-000000000001"],
                    "includes_procurement_funding_credit": False,
                    "double_charged": False,
                    "cross_line_credit_used": False,
                    "invoice_or_unverified_only": True,
                },
                "deliberately invalid CustomerReleaseLineCoverage claiming invoice_or_unverified_only: true",
            ),
            (
                "#/components/schemas/CustomerReleaseReconciliation",
                {
                    "reconciliation_id": "c8000000-0000-4000-8000-000000000599",
                    "release_id": "c3000000-0000-4000-8000-000000000001",
                    "observed_by": {"user_id": "10000000-0000-4000-8000-000000000012", "display_name": "Nadia Reviewer"},
                    "observed_at": "2026-11-29T05:31:00.000000Z",
                    "finding": "committed",
                    "reason": "Invalid retry permission on committed posting.",
                    "evidence": None,
                    "accepted_post_operation_id": "4e000000-0000-4000-8000-000000000001",
                    "retry_permitted": True,
                    "inventory_delta": "none",
                },
                "deliberately invalid CustomerReleaseReconciliation permitting retry when finding is committed",
            ),
            (
                "#/components/schemas/CustomerRelease",
                {
                    "id": "c3000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000003",
                    "so_reference": "CEBSO-2026-000003",
                    "dr_reference": "CEBDR-2026-000099",
                    "version": 2,
                    "material_version": 1,
                    "status": "posted",
                    "handover_fence": "committed",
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
                    "material": {
                        "chapter_id": "60000000-0000-4000-8000-000000000001",
                        "release_id": "c3000000-0000-4000-8000-000000000099",
                        "dr_reference": "CEBDR-2026-000099",
                        "dr_reference_policy_id": "73000000-0000-4000-8000-000000000002",
                        "dr_reference_policy_version": 1,
                        "so_id": "d1000000-0000-4000-8000-000000000003",
                        "so_reference": "CEBSO-2026-000003",
                        "so_material_version": 5,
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
                        "issuing_officer": {"user_id": "10000000-0000-4000-8000-000000000011", "display_name": "Diego Dispatch"},
                        "recipient_name": "Mara Santos",
                        "recipient_relationship": "buyer_self",
                        "recipient_id_presented": None,
                        "lines": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000003",
                                "reservation_id": "d3000000-0000-4000-8000-000000000003",
                                "reservation_status": "reserved_paid_protected",
                                "variant_id": "e1000000-0000-4000-8000-000000000001",
                                "unit_id": "e2000000-0000-4000-8000-000000000001",
                                "quantity_scale": 0,
                                "historical_variant_label": "First Aid Kit",
                                "location_id": "e3000000-0000-4000-8000-000000000001",
                                "intervals": [{"lot_id": "f1000000-0000-4000-8000-000000000001", "basis_segment_id": "f2000000-0000-4000-8000-000000000001", "offset_quantity": "0", "quantity": "2"}],
                                "release_quantity": "2",
                                "effective_unit_price_php": "250.00",
                                "batch_line_merchandise_value_php": "500.00",
                            }
                        ],
                        "total_merchandise_value_php": "500.00",
                        "recipient_accepts_partial": False,
                    },
                    "snapshot": {"target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000099"}, "material_version": 1, "sha256": "5" * 64},
                    "handed_over_at": "2026-11-29T05:29:00.000000Z",
                    "acknowledged_at": "2026-11-29T05:29:10.000000Z",
                    "acknowledgment": None,
                    "line_coverages": [
                        {
                            "so_line_id": "d2000000-0000-4000-8000-000000000003",
                            "batch_line_merchandise_value_php": "500.00",
                            "unconsumed_allocated_credit_php": "500.00",
                            "consumed_coverage_php": "500.00",
                            "source_allocation_ids": ["d7100000-0000-4000-8000-000000000001"],
                            "includes_procurement_funding_credit": False,
                            "double_charged": False,
                            "cross_line_credit_used": False,
                            "invoice_or_unverified_only": False,
                        }
                    ],
                    "total_merchandise_value_php": "500.00",
                    "total_consumed_coverage_php": "500.00",
                    "posting": None,
                    "reconciliation": None,
                    "canceled_by": None,
                    "canceled_at": None,
                    "cancellation_reason": None,
                    "notes": None,
                    "created_by": {"user_id": "10000000-0000-4000-8000-000000000011", "display_name": "Diego Dispatch"},
                    "created_at": "2026-11-29T05:25:00.000000Z",
                    "updated_at": "2026-11-29T05:30:00.000000Z",
                    "setup_blockers": [],
                },
                "deliberately invalid posted CustomerRelease missing acknowledgment and posting",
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
        finance_invariant_probes = [
            (
                lambda: check_sales_invoice_invariants(
                    {
                        "original_invoice_total_php": "2000.00",
                        "adjustments_total_php": "-750.00",
                        "net_invoice_due_php": "2000.00",
                        "adjustments": [{"adjustment_amount_php": "-750.00"}],
                        "lines": [],
                    },
                    "deliberately invalid SI with unapplied adjustment in net_invoice_due_php",
                ),
                "SI net_invoice_due_php mismatch",
            ),
            (
                lambda: check_financial_summary_invariants(
                    {
                        "total_verified_received_php": "1400.00",
                        "total_allocated_credit_php": "1000.00",
                        "total_unallocated_credit_php": "0.00",
                        "total_procurement_funding_designated_php": "400.00",
                        "total_release_coverage_consumed_php": "0.00",
                        "total_release_coverage_available_php": "1000.00",
                        "verified_official_receipts": [{"amount_php": "400.00"}, {"amount_php": "600.00"}],
                        "lines": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000003",
                                "allocated_credit_php": "1000.00",
                                "procurement_funding_designated_php": "400.00",
                                "release_coverage_consumed_php": "0.00",
                                "release_coverage_available_php": "1000.00",
                            }
                        ],
                    },
                    "deliberately invalid PAY-06 double-charged total_verified_received_php (1400.00 vs 1000.00)",
                ),
                "PAY-06 double-charging summary",
            ),
            (
                lambda: check_payment_invariants(
                    {
                        "status": "verified",
                        "channel": "gcash",
                        "amount_php": "400.00",
                        "allocated_total_php": "0.00",
                        "unallocated_credit_php": "400.00",
                        "allocations": [],
                        "direct_finance_cash_collection": False,
                        "independent_reconciliation_required": False,
                        "submitted_by": {"user_id": "10000000-0000-4000-8000-000000000010"},
                        "verified_by": {"user_id": "10000000-0000-4000-8000-000000000010"},
                    },
                    "deliberately invalid GOV-07 self-verified GCash payment",
                ),
                "GOV-07 self-verified GCash payment",
            ),
            (
                lambda: check_customer_release_invariants(
                    {
                        "id": "c3000000-0000-4000-8000-000000000099",
                        "material_version": 1,
                        "status": "prepared",
                        "total_merchandise_value_php": "500.00",
                        "total_consumed_coverage_php": "0.00",
                        "snapshot": {
                            "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000099"},
                            "material_version": 1,
                            "sha256": "5" * 64,
                        },
                        "material": {
                            "chapter_id": "60000000-0000-4000-8000-000000000001",
                            "release_id": "c3000000-0000-4000-8000-000000000099",
                            "dr_reference": "CEBDR-2026-000099",
                            "so_id": "d1000000-0000-4000-8000-000000000003",
                            "so_reference": "CEBSO-2026-000003",
                            "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
                            "total_merchandise_value_php": "500.00",
                            "lines": [
                                {"so_line_id": "d2000000-0000-4000-8000-000000000003", "batch_line_merchandise_value_php": "500.00", "release_quantity": "2"}
                            ],
                        },
                        "chapter_id": "60000000-0000-4000-8000-000000000001",
                        "dr_reference": "CEBDR-2026-000099",
                        "so_id": "d1000000-0000-4000-8000-000000000003",
                        "so_reference": "CEBSO-2026-000003",
                        "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
                        "line_coverages": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000003",
                                "batch_line_merchandise_value_php": "500.00",
                                "unconsumed_allocated_credit_php": "400.00",
                                "consumed_coverage_php": "0.00",
                            }
                        ],
                    },
                    "deliberately invalid under-covered CustomerRelease (400.00 < 500.00)",
                ),
                "under-covered CustomerRelease (SO-08/PAY-05)",
            ),
            (
                lambda: check_customer_release_invariants(
                    {
                        "id": "c3000000-0000-4000-8000-000000000098",
                        "material_version": 2,
                        "status": "acknowledged",
                        "total_merchandise_value_php": "500.00",
                        "total_consumed_coverage_php": "0.00",
                        "snapshot": {
                            "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000098"},
                            "material_version": 2,
                            "sha256": "5" * 64,
                        },
                        "material": {
                            "chapter_id": "60000000-0000-4000-8000-000000000001",
                            "release_id": "c3000000-0000-4000-8000-000000000098",
                            "dr_reference": "CEBDR-2026-000098",
                            "so_id": "d1000000-0000-4000-8000-000000000003",
                            "so_reference": "CEBSO-2026-000003",
                            "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
                            "total_merchandise_value_php": "500.00",
                            "lines": [
                                {"so_line_id": "d2000000-0000-4000-8000-000000000003", "batch_line_merchandise_value_php": "500.00", "release_quantity": "2"}
                            ],
                        },
                        "chapter_id": "60000000-0000-4000-8000-000000000001",
                        "dr_reference": "CEBDR-2026-000098",
                        "so_id": "d1000000-0000-4000-8000-000000000003",
                        "so_reference": "CEBSO-2026-000003",
                        "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
                        "line_coverages": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000003",
                                "batch_line_merchandise_value_php": "500.00",
                                "unconsumed_allocated_credit_php": "500.00",
                                "consumed_coverage_php": "0.00",
                            }
                        ],
                        "acknowledgment": {
                            "evidence_binding": {
                                "snapshot": {
                                    "target": {"purpose": "customer_dr_acknowledgment", "record_id": "c3000000-0000-4000-8000-000000000098"},
                                    "material_version": 1,
                                    "sha256": "1" * 64,
                                }
                            }
                        },
                    },
                    "deliberately invalid stale acknowledgment bound to material_version 1 on release material_version 2",
                ),
                "stale acknowledgment material_version mismatch",
            ),
        ]
        for fn, desc in finance_invariant_probes:
            try:
                fn()
            except ValueError as err:
                rejections.append(str(err))
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {desc}")
        raise ValueError("; ".join(rejections))


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"FAIL {type(error).__name__}: {error}" if isinstance(error, ValueError) else f"FAIL {type(error).__name__}")
        raise SystemExit(1) from None
