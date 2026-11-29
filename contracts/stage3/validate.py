"""Validate the canonical Stage 3 OpenAPI 3.1.1 contract and worked examples."""

import argparse
import json
import re
from collections import defaultdict
from copy import deepcopy
from datetime import date, datetime, timedelta, timezone
from decimal import ROUND_FLOOR, Decimal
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
    "sales_orders.approve_backorder_cost",
    "sales_orders.resolve_backorder_cost",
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
    "/clock",
    "/process-deadlines",
    "/process-due-so-deadlines",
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


def assert_public_path_allowed(path, operation_id="", private_names=()):
    lowered = path.lower()
    for fragment in FORBIDDEN_PUBLIC_PATH_FRAGMENTS:
        if fragment in lowered:
            raise ValueError(f"Forbidden public policy/participant/legacy/Stage4 path: {path}")
    if lowered.endswith("/adj") or ("/adjustments" in lowered and "/sales-invoices/" not in lowered):
        raise ValueError(f"Forbidden non-SI /adjustments or Stage 4 /adj path: {path}")


    names = [re.sub(r"([a-z])([A-Z])", r"\1-\2", name) for name in [operation_id, *path.split("/")]]
    if any("adj" in re.split(r"[^a-z]+", name.lower()) for name in names):
        raise ValueError(f"Stage 4 ADJ HTTP operation exposed: {operation_id} {path}")
    normalized_identifiers = {
        re.sub(r"[^a-z0-9]", "", name.lower()) for name in names
    }
    private_identifiers = {name.lower() for name in private_names}
    if normalized_identifiers & private_identifiers:
        raise ValueError(f"Private participant or CLI procedure exposed: {operation_id} {path}")
    if any(re.search(r"booth|refund|testclock|clockoverride|setclock|advanceclock|returnslip|"
                     r"(^adj$|stockadjustment)|unequalexchange|financeexchange|^returns?$|^exchanges?$", name)
           for name in normalized_identifiers):
        raise ValueError(f"Stage 4 or test-clock HTTP operation exposed: {operation_id} {path}")


def assert_no_public_clock_input(node, at, seen):
    if isinstance(node, list):
        for item in node:
            assert_no_public_clock_input(item, at, seen)
    if isinstance(node, dict):
        if "evaluated_at" in node.get("properties", {}) or node.get("name") == "evaluated_at":
            raise ValueError("Internal evaluated_at clock override exposed as HTTP input")
        if (reference := node.get("$ref")) and reference not in seen:
            seen.add(reference)
            assert_no_public_clock_input(at(reference), at, seen)
        for key, value in node.items():
            if key not in {"example", "examples"}:
                assert_no_public_clock_input(value, at, seen)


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


def floor_to_scale(numerator, denominator, scale):
    quantum = Decimal("1") if scale == 0 else Decimal("1." + ("0" * scale))
    return (numerator / denominator).quantize(quantum, rounding=ROUND_FLOOR)


def check_backorder_cost_decision_invariants(decision, so_transitions, op_id, label):
    expected_op = "resolveBackorderCostExceedance" if decision["resolution_action"] is not None else "approveBackorderProcurementCost"
    if op_id != expected_op:
        raise ValueError(f"{label}: {op_id} disagrees with BackorderCostDecision resolution_action ({decision['resolution_action']})")
    from_state = decision["from_demand_state"]
    to_state = decision["to_demand_state"]
    allowed = so_transitions["line_demand_states"][op_id].get(from_state, [])
    if to_state not in allowed:
        raise ValueError(f"{label}: {op_id} transition {from_state} -> {to_state} violates x-stage3-so-transitions")
    agreed = Decimal(decision["agreed_selling_amount_php"])
    estimated = Decimal(decision["estimated_procurement_cost_php"])
    if decision["cost_exceeds_agreed_selling_amount"] != (estimated > agreed):
        raise ValueError(f"{label}: cost_exceeds_agreed_selling_amount disagrees with estimated vs agreed amounts")
    if to_state == "backorder_awaiting_deposit":
        if decision["rsv_04_funding_expires_at"] is None:
            raise ValueError(f"{label}: backorder_awaiting_deposit requires rsv_04_funding_expires_at")
        assert_48h_elapsed(decision["approved_at"], decision["rsv_04_funding_expires_at"], f"{label} RSV-04")
    elif decision["rsv_04_funding_expires_at"] is not None:
        raise ValueError(f"{label}: {to_state} must keep rsv_04_funding_expires_at null")
    if decision["resolution_action"] is None:
        if decision["cost_exceeds_agreed_selling_amount"] and (
            decision["deposit_request_permitted"] or decision["repf_funding_gate_eligible"]
        ):
            raise ValueError(f"{label}: RSV-06 exceedance must block deposit_request_permitted and repf_funding_gate_eligible")
    else:
        if decision["resolved_by"] is None or decision["resolved_by"]["user_id"] == decision["so_preparer_user_id"]:
            raise ValueError(f"{label}: GOV-07 resolveBackorderCostExceedance must be independent of so_preparer_user_id")


def check_operation_receipt_invariants(receipt, request, is_by_key, created_ops, resource_label, label):
    result = receipt["result"]
    if receipt["resource_id"] != result["id"] or receipt["committed_version"] != result["version"] or receipt["committed_material_version"] != result["material_version"]:
        raise ValueError(f"{label}: {resource_label} receipt metadata diverges from result")
    expected_status = 201 if receipt["operation_name"] in created_ops else 200
    if receipt["status_code"] != expected_status:
        raise ValueError(f"{label}: {resource_label} receipt status_code mismatch")
    if is_by_key:
        if receipt["operation_name"] != request["query"]["operation_name"] or receipt["action_key"] != request["query"]["action_key"]:
            raise ValueError(f"{label}: by-key receipt diverges from query selectors")


def collect_probe_rejections(probes, rejections):
    for fn, desc in probes:
        try:
            fn()
        except ValueError as err:
            rejections.append(str(err))
        else:
            raise ValueError(f"Invalid-example probe unexpectedly passed: {desc}")


def validate_notifications(root, document, events, examples, operations, participants, dereference):
    schema = read_anchor_free_yaml(root / "events.schema.yaml")
    stage2_schema = read_anchor_free_yaml(root.parent / "stage2/events.schema.yaml")
    stage2_events = read_anchor_free_yaml(root.parent / "stage2/events.yaml")
    Draft202012Validator.check_schema(schema)
    validator = Draft202012Validator(schema, format_checker=FormatChecker())
    channels = events["channel_conventions"]
    if (
        schema["$schema"] != stage2_schema["$schema"]
        or channels != stage2_events["channel_conventions"]
        or channels["synthetic_alert_events_allowed"] is not False
    ):
        raise ValueError("Stage 3 notification dialect or inherited channels drifted")

    methods = {name: pointer.rsplit("/", 1)[-1] for name, (pointer, _) in operations.items()}
    evidence_operations = set()
    stage1_events = read_anchor_free_yaml(root.parent / "stage1/events.yaml")
    inherited_definitions = {1: stage1_events["definitions"], 2: stage2_events["definitions"]}
    for stage in (1, 2):
        stage_root = root.parent / f"stage{stage}"
        with (stage_root / "openapi.yaml").open(encoding="utf-8") as source:
            paths = yaml.load(source, Loader=UniqueKeysLoader)["paths"]
        for path, item in paths.items():
            for method, operation in item.items():
                if isinstance(operation, dict) and "operationId" in operation:
                    name = operation["operationId"]
                    methods.setdefault(name, method)
                    if stage == 1 and path.split("/{chapter_id}/", 1)[-1].split("/", 1)[0] == "evidence":
                        evidence_operations.add(name)

    definitions = events["definitions"]
    subjects = {
        "buyer": ("Buyer", "Glenn", "readBuyer"),
        "sales-order": ("SalesOrder", "Glenn", "readSalesOrder"),
        "sales-invoice": ("SalesInvoice", "Efren", "readSalesInvoice"),
        "payment": ("Payment", "Efren", "readPayment"),
        "customer-release": ("CustomerRelease", "Efren", "readCustomerRelease"),
    }
    if definitions.keys() != {f"stage3.{slug}.changed.v1" for slug in subjects}:
        raise ValueError("Stage 3 must define exactly its five domain event names")
    inherited = events["inherited_events"]
    inherited_refresh = {}
    for name, definition in inherited.items():
        upstream = inherited_definitions[definition["source_stage"]].get(name)
        if upstream is None:
            raise ValueError(f"{name}: inherited event must reference its owning registry")
        stage2_additions = stage2_events["co_emitted_stage1_events"].get(name, {})
        inherited_refresh[name] = upstream["refresh_operations"] + stage2_additions.get("stage2_refresh_operations", [])
    for name, definition in (definitions | inherited).items():
        refresh = definition["refresh_operations"] + inherited_refresh.get(name, [])
        if not refresh or any(methods.get(operation_id) != "get" for operation_id in refresh):
            raise ValueError(f"{name}: refresh_operations must reference canonical safe GETs")

    envelope = stage2_schema["$defs"]["repf"]
    primitives = {name: value for name, value in stage2_schema["$defs"].items()
                  if value.get("type") != "object"}
    if schema["$defs"].keys() != primitives.keys() | subjects.keys() or any(
        schema["$defs"][name] != value for name, value in primitives.items()
    ):
        raise ValueError("Stage 3 event schema definitions differ from inherited primitives or subjects")
    schema_refs = [{"$ref": f"#/$defs/{slug}"} for slug in subjects]
    if len(schema["oneOf"]) != len(schema_refs) or any(ref not in schema["oneOf"] for ref in schema_refs):
        raise ValueError("Stage 3 event union must contain each Stage 3 subject exactly once")

    field_bindings = {
        "id_field": ("id", "resource_id"),
        "resource_version_field": ("version", "resource_version"),
        "material_version_field": ("material_version", "material_version"),
    }
    for slug, (subject, owner, read_operation) in subjects.items():
        name = f"stage3.{slug}.changed.v1"
        definition = definitions[name]
        props = envelope["properties"] | {
            "event_name": {"const": name}, "resource_kind": {"const": slug.replace("-", "_")},
        }
        if schema["$defs"][slug] != envelope | {"properties": props}:
            raise ValueError(f"{name}: event must match the inherited closed eight-field envelope")
        if (
            definition["schema"] != f"#/$defs/{slug}"
            or definition["subject_schema"] != subject
            or definition["owner"] != owner
            or definition["channel"] != "chapter"
            or definition["logical_channel"] != channels["logical_chapter_channel"]
            or definition["delivery_channel"] != channels["delivery_chapter_channel"]
            or definition["read_operation"] != read_operation
            or definition["read_action"] != operations[read_operation][1]["x-required-action"]
            or read_operation not in definition["refresh_operations"]
        ):
            raise ValueError(f"{name}: subject, owner, channels or read authorization drifted")

        subject_pointer = f"#/components/schemas/{subject}"
        _, subject_schema = dereference(subject_pointer)
        for binding, (field, payload_key) in field_bindings.items():
            if definition[binding] != field or field not in subject_schema["required"]:
                raise ValueError(f"{name}: invalid required HTTP field binding {binding}")
            _, http_field = dereference(f"{subject_pointer}/properties/{field}")
            wire_field = schema["$defs"][props[payload_key]["$ref"].removeprefix("#/$defs/")]
            parity_keys = ("type", "format") if field == "id" else ("type", "minimum", "maximum")
            if any(http_field.get(key) != wire_field[key] for key in parity_keys):
                raise ValueError(f"{name}: HTTP and event field definitions differ for {field}")

    dispositions = events["operation_disposition"]
    procedures = events["procedure_disposition"]
    internal = events["participant_disposition"]
    compatibility = events["compatibility_disposition"]
    cli_participants = {name for name, participant in participants.items()
                        if "durable_cli_scheduled_catch_up" in participant.get("execution_modes", [])}
    expected_compatibility = {
        name: set(extension["operations"])
        for name, extension in document["x-stage2-compatibility"].items()
    } | {
        "paperEvidencePurposes": evidence_operations,
        "evidenceCandidatesPurposes": {"listEvidenceCandidates"},
        "derivedOfficerAlerts": {"listOfficerAlerts"},
    }
    for disposition, expected, label in (
        (dispositions, operations.keys(), "HTTP operations"),
        (procedures, document["x-controlled-procedures"].keys() | cli_participants, "CLI procedures"),
        (internal, participants.keys(), "internal participants"),
        (compatibility, expected_compatibility.keys(), "compatibility extensions"),
        *((compatibility[name], expected, name) for name, expected in expected_compatibility.items()
          if name in compatibility),
    ):
        if disposition.keys() != expected:
            raise ValueError(
                f"Notification disposition must cover {label}: "
                f"missing={sorted(expected - disposition.keys())}, extra={sorted(disposition.keys() - expected)}"
            )

    emitted = set()
    for scope in (dispositions, procedures, internal, *compatibility.values()):
        for operation_id, disposition in scope.items():
            notices = disposition["events"]
            if set(notices) - (definitions.keys() | inherited.keys()) or len(notices) != len(set(notices)):
                raise ValueError(f"{operation_id}: unknown or duplicate notification disposition")
            if methods.get(operation_id) == "get" and notices:
                raise ValueError(f"{operation_id}: safe GET cannot emit committed notices")
            if operation_id in operations and methods[operation_id] != "get" and not notices:
                raise ValueError(f"{operation_id}: missing committed event")
            if not notices and not disposition.get("reason"):
                raise ValueError(f"{operation_id}: missing no-event reason")
            emitted.update(notices)
    if emitted != definitions.keys() | inherited.keys():
        raise ValueError("Notification registry contains events without a disposition")

    so = "stage3.sales-order.changed.v1"
    si = "stage3.sales-invoice.changed.v1"
    release = "stage3.customer-release.changed.v1"
    release_events = {release, so, "stage1.stock-lot.changed.v1"}
    cancel_events = {so, "stage2.repf.changed.v1", "stage2.purchase-order.changed.v1"}
    for disposition, expected, label in (
        (dispositions["postCustomerRelease"], release_events, "postCustomerRelease"),
        (internal["prepareCustomerReleaseInventory"], release_events, "prepareCustomerReleaseInventory"),
        (dispositions["cancelSalesOrder"], cancel_events, "cancelSalesOrder"),
        (compatibility["cancelSalesOrderFundedProcurementCompatibility"]["cancelSalesOrder"],
         cancel_events, "funded cancellation"),
        (compatibility["postReceivingReportFundedSoProtection"]["postReceivingReport"], {so}, "funded receiving"),
        (internal["processDueSoDeadlines"], {so, si}, "inline deadline processing"),
        (procedures["processDueSoDeadlines"], {so, si}, "CLI deadline processing"),
        (procedures["recordPolicy"], set(stage1_events["procedure_disposition"]["recordPolicy"]["events"]),
         "inherited policy procedure"),
    ):
        if set(disposition["events"]) != expected:
            raise ValueError(f"{label}: required co-emissions differ from the contract")

    def check_event(payload, label, expected_valid=True):
        if validator.is_valid(payload) != expected_valid:
            detail = "does not match the event schema" if expected_valid else "expected schema rejection"
            raise ValueError(f"{label}: {detail}")

    cases = {case["name"]: case for case in examples["cases"]}
    positive, negative, names = set(), set(), set()
    for sample in events["examples"]:
        name, payload = sample["definition"], sample["payload"]
        label = sample["name"]
        if name not in definitions or name != payload["event_name"] or label in names:
            raise ValueError(f"{label}: unknown event, mismatched event name or duplicate example")
        names.add(label)
        check_event(payload, label, sample["valid"])
        if not sample["valid"]:
            negative.add(name)
            continue
        positive.add(name)
        definition = definitions[name]
        operation_id = sample["operation"]
        if name not in dispositions[operation_id]["events"]:
            raise ValueError(f"{label}: event is outside its HTTP operation disposition")
        current = cases[sample["current_http_case"]]
        response = current["response"]
        data = response["body"]["data"]
        if (not 200 <= int(response["status"]) < 300
                or payload["chapter_id"] != data["chapter_id"]
                or any(payload[payload_key] != data[definition[binding]]
                       for binding, (_, payload_key) in field_bindings.items())):
            raise ValueError(f"{label}: event differs from the canonical HTTP subject identity or versions")
        if operation_id == "recordSalesOrderCommunication":
            communication = cases[sample["committed_http_case"]]
            child = communication["response"]["body"]["data"]
            if (communication["operationId"] != operation_id or child["so_id"] != payload["resource_id"]
                    or child["chapter_id"] != payload["chapter_id"]
                    or payload["committed_at"] != child["created_at"]
                    or payload["committed_at"] <= data["updated_at"]):
                raise ValueError(f"{label}: equal-version notice must bind a later committed SO communication")
        elif current["operationId"] != operation_id:
            raise ValueError(f"{label}: worked HTTP case must match the event's committing operation")
    if positive != definitions.keys() or negative != definitions.keys():
        raise ValueError("Every Stage 3 event requires positive and negative examples")

    sample = next(case["payload"] for case in events["examples"] if case["valid"])
    invalid_envelopes = {
        "missing material_version": {key: value for key, value in sample.items() if key != "material_version"},
        "private buyer phone": sample | {"phone": "09123456789"},
        "synthetic alert event": sample | {"event_name": "stage3.alert.changed.v1", "resource_kind": "officer_alert"},
        "non-v4 event ID": sample | {"event_id": "f3000000-0000-7000-8000-000000000001"},
        "non-UTC commit timestamp": sample | {"committed_at": "2026-11-29T12:05:00.000000+08:00"},
        "null resource version": sample | {"resource_version": None},
        "material version overflow": sample | {"material_version": 2147483648},
    }
    probes = []
    for defect, payload in invalid_envelopes.items():
        label = f"deliberately invalid event envelope ({defect})"
        probes.append((lambda payload=payload, label=label: check_event(payload, label), label))
    return len(definitions), len(names), probes


def check_process_due_so_deadlines_invariants(case_input, case_output, so_transitions, label):
    if case_input.get("public_http_bypass_used") is not False:
        raise ValueError(f"{label}: public_http_bypass_used must be false")
    if case_output.get("boundary_rule_applied") != "now >= expires_at":
        raise ValueError(f"{label}: boundary_rule_applied must be 'now >= expires_at'")
    evaluated_at = datetime.fromisoformat(case_input["evaluated_at"].replace("Z", "+00:00"))
    commitments_by_line = {c["line_id"]: c for c in case_input["candidate_commitments"]}
    deadline_transitions = so_transitions["line_demand_states"]["processDueSoDeadlines"]

    for outcome in case_output["rsv_01_outcomes"]:
        line_id = outcome["so_line_id"]
        commitment = commitments_by_line.get(line_id)
        if commitment is None or commitment["commitment_kind"] != "so_unpaid_available_reservation":
            raise ValueError(f"{label}: RSV-01 outcome references missing/invalid commitment {line_id}")
        if outcome["to_demand_state"] not in deadline_transitions.get(outcome["from_demand_state"], []):
            raise ValueError(f"{label}: RSV-01 transition {outcome['from_demand_state']} -> {outcome['to_demand_state']} violates x-stage3-so-transitions")
        orig = Decimal(outcome["original_reserved_quantity"])
        prot = Decimal(outcome["protected_paid_quantity"])
        rel = Decimal(outcome["released_unpaid_quantity"])
        if prot + rel != orig:
            raise ValueError(f"{label}: protected_paid_quantity + released_unpaid_quantity != original_reserved_quantity")
        if outcome["credit_forfeited_php"] != "0.00" or outcome["protected_reservation_expires_at"] is not None:
            raise ValueError(f"{label}: RSV-01 outcome forfeited credit or kept expires_at on protected units")
        expires_at = datetime.fromisoformat(commitment["expires_at"].replace("Z", "+00:00"))
        action = outcome["action"]
        if action in {"expired_full_unpaid", "partial_floor_protected_and_unpaid_released", "race_won_by_expiry_enter_rsv09"}:
            if evaluated_at < expires_at:
                raise ValueError(f"{label}: {action} requires evaluated_at >= expires_at")
        elif action == "race_won_by_timely_payment":
            if evaluated_at >= expires_at:
                raise ValueError(f"{label}: race_won_by_timely_payment forbidden when evaluated_at >= expires_at")
        if action == "partial_floor_protected_and_unpaid_released":
            unit_price = Decimal(commitment["effective_unit_price_php"])
            alloc_credit = Decimal(outcome["allocated_line_credit_php"])
            expected_floor = floor_to_scale(alloc_credit, unit_price, outcome["quantity_scale"])
            if prot != expected_floor:
                raise ValueError(f"{label}: partial protection {prot} != exact variant-scale floor {expected_floor}")
            expected_retained = (alloc_credit - (prot * unit_price)).quantize(Decimal("0.01"))
            if Decimal(outcome["retained_fractional_credit_php"]) != expected_retained:
                raise ValueError(f"{label}: retained_fractional_credit_php != expected {expected_retained}")

    for outcome in case_output["rsv_04_outcomes"]:
        line_id = outcome["so_line_id"]
        commitment = commitments_by_line.get(line_id)
        if commitment is None or commitment["commitment_kind"] != "so_accepted_backorder_unfunded":
            raise ValueError(f"{label}: RSV-04 outcome references missing/invalid commitment {line_id}")
        if outcome["to_demand_state"] not in deadline_transitions.get(outcome["from_demand_state"], []):
            raise ValueError(f"{label}: RSV-04 transition {outcome['from_demand_state']} -> {outcome['to_demand_state']} violates x-stage3-so-transitions")
        expires_at = datetime.fromisoformat(commitment["expires_at"].replace("Z", "+00:00"))
        cost = Decimal(outcome["approved_procurement_cost_php"])
        funding = Decimal(outcome["verified_designated_funding_php"])
        action = outcome["action"]
        if action in {"lapsed_unfunded", "lapsed_with_partial_deposit_obligation", "race_won_by_lapse"}:
            if evaluated_at < expires_at:
                raise ValueError(f"{label}: {action} requires evaluated_at >= expires_at")
            if funding >= cost:
                raise ValueError(f"{label}: {action} requires verified_designated_funding_php < approved_procurement_cost_php")
            if commitment["has_issued_si"] and (not outcome["automatic_si_adjustment_posted"] or Decimal(outcome["si_adjustment_amount_php"]) >= Decimal("0.00")):
                raise ValueError(f"{label}: lapsed backorder with issued SI must post negative SI adjustment")
            if funding > Decimal("0.00") and (
                outcome["stage4_obligation"] is None or outcome["stage4_obligation"]["kind"] != "partial_deposit_unfunded_lapse"
            ):
                raise ValueError(f"{label}: insufficient partial deposit must create partial_deposit_unfunded_lapse obligation")
        elif action == "race_won_by_timely_funding":
            if evaluated_at >= expires_at or funding < cost:
                raise ValueError(f"{label}: race_won_by_timely_funding requires evaluated_at < expires_at and funding >= cost")
        if outcome["credit_forfeited_php"] != "0.00":
            raise ValueError(f"{label}: RSV-04 outcome forfeited credit")

    for untouched in case_output["untouched_commitments"]:
        if Decimal(untouched["released_quantity"]) != Decimal("0") or untouched["credit_forfeited_php"] != "0.00":
            raise ValueError(f"{label}: untouched commitment {untouched['commitment_kind']} released stock or forfeited credit")

    for route in case_output["rsv_09_late_payment_routes"]:
        verified_at = datetime.fromisoformat(route["verified_at"].replace("Z", "+00:00"))
        expired_at = datetime.fromisoformat(route["expired_at"].replace("Z", "+00:00"))
        if verified_at < expired_at:
            raise ValueError(f"{label}: RSV-09 late payment route requires verified_at >= expired_at")


def check_compatibility_case_invariants(compat_key, value, label):
    if compat_key == "repfSoShortageExtension":
        chap_sum = sum((Decimal(l["estimated_line_total_php"]) for l in value["lines"] if l["funding_source"] == "chapter_funds"), Decimal("0.00"))
        so_sum = sum((Decimal(l["estimated_line_total_php"]) for l in value["lines"] if l["funding_source"] == "buyer_or_deposit"), Decimal("0.00"))
        if chap_sum != Decimal(value["chapter_funds_total_php"]) or so_sum != Decimal(value["buyer_or_deposit_total_php"]):
            raise ValueError(f"{label}: RepF funding split totals diverge from line totals")
        if chap_sum + so_sum != Decimal(value["estimated_total_php"]):
            raise ValueError(f"{label}: RepF estimated_total_php != chapter_funds_total_php + buyer_or_deposit_total_php")
        for line in value["lines"]:
            if line["trigger_kind"] == "so_shortage":
                attr = line["so_funding_attribution"]
                if Decimal(attr["verified_designated_funding_php"]) < Decimal(attr["approved_procurement_cost_php"]):
                    raise ValueError(f"{label}: so_shortage line {line['id']} funding < approved cost")
    elif compat_key == "replenishmentNeedsSoShortageExtension":
        gross = Decimal(value["gross_rf_shortage_need"]) + Decimal(value["gross_rop_replenishment_need"]) + Decimal(value["gross_funded_so_shortage_need"])
        if gross != Decimal(value["gross_combined_need"]):
            raise ValueError(f"{label}: gross_combined_need diverges from non-overlapping trigger sums")
        uncov = Decimal(value["uncovered_rf_shortage_quantity"]) + Decimal(value["uncovered_rop_replenishment_quantity"]) + Decimal(value["uncovered_funded_so_shortage_quantity"])
        if uncov != Decimal(value["proposed_uncovered_quantity"]):
            raise ValueError(f"{label}: proposed_uncovered_quantity diverges from uncovered trigger sums")
    elif compat_key == "postReceivingReportFundedSoProtection":
        for alloc in value["allocations"]:
            accepted = Decimal(alloc["accepted_usable_quantity"])
            open_bo = Decimal(alloc["open_funded_backorder_quantity"])
            prot = Decimal(alloc["protected_so_quantity"])
            excess = Decimal(alloc["excess_to_unrestricted_stockroom_quantity"])
            if prot > min(accepted, open_bo) or prot + excess != accepted:
                raise ValueError(f"{label}: funded-SO receiving protection split violates accepted/open backorder bounds")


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



FINANCE_REPORT_OPERATIONS = ("readFinanceReport", "printFinanceReport")


def check_officer_alert_list(feed, chapter_id, query, label):
    seen = set()
    for row in feed["data"]:
        key = f'{row["alert_type"]}:{row["record_kind"]}:{row["record_id"]}'
        if row["alert_key"] != key or key in seen:
            raise ValueError(f"{label}: invalid or duplicate alert key")
        seen.add(key)
        if row["responsible_duty"] not in feed["caller_matched_duties"]:
            raise ValueError(f"{label}: alert belongs to a duty the caller does not hold")
        if not row["target_route_hint"].startswith(f"/api/v1/chapters/{chapter_id}/"):
            raise ValueError(f"{label}: alert target belongs to another chapter")
        if any(row[key] != query[key] for key in ("alert_type", "severity", "responsible_duty") if key in query):
            raise ValueError(f"{label}: alert does not match requested selectors")


def check_finance_report(report, chapter_id, query, label):
    if report["chapter_id"] != chapter_id or any(report[key] != query[key] for key in ("date_from", "date_to")):
        raise ValueError(f"{label}: report scope differs from request")
    manila_business_time = timezone(timedelta(hours=8))
    channel_totals = {}
    account_totals = {}
    seen_receipts = set()
    for order in report["orders"]:
        if any(
            order[key] != query[selector]
            for selector, key in (("buyer_id", "buyer_id"), ("so_id", "so_id"), ("status", "so_status"))
            if selector in query
        ):
            raise ValueError(f"{label}: order outside report scope")
        receipts = order["verified_official_receipts"]
        receipts_by_id = {row["payment_id"]: row for row in receipts}
        receipt_ids = set(receipts_by_id)
        if len(receipt_ids) != len(receipts) or seen_receipts & receipt_ids:
            raise ValueError(f"{label}: verified OR counted more than once")
        seen_receipts.update(receipt_ids)
        invoice = order["sales_invoice"]
        total = sum(Decimal(row["amount_php"]) for row in receipts)
        if invoice and (
            Decimal(invoice["original_invoice_total_php"]) + Decimal(invoice["adjustments_total_php"])
            != Decimal(invoice["net_invoice_due_php"])
        ):
            raise ValueError(f"{label}: invoice and adjustment totals do not reconcile")
        net_due = Decimal(invoice["net_invoice_due_php"]) if invoice else Decimal(0)
        if Decimal(order["remaining_balance_due_php"]) != max(0, net_due - total):
            raise ValueError(f"{label}: remaining balance does not reconcile")
        lines_by_id = {row["so_line_id"]: row for row in order["lines"]}
        allocations_by_line = defaultdict(list)
        allocated_by_receipt = defaultdict(Decimal)
        seen_allocations = set()
        for allocation in order["credit_allocations"]:
            receipt = receipts_by_id.get(allocation["payment_id"])
            amount = Decimal(allocation["amount_php"])
            if (
                allocation["allocation_id"] in seen_allocations
                or allocation["so_id"] != order["so_id"]
                or allocation["so_line_id"] not in lines_by_id
                or receipt is None
                or allocation["or_reference"] != receipt["or_reference"]
                or Decimal(allocation["consumed_release_coverage_php"])
                + Decimal(allocation["unconsumed_release_coverage_php"]) != amount
            ):
                raise ValueError(f"{label}: invalid allocation scope or coverage")
            seen_allocations.add(allocation["allocation_id"])
            allocations_by_line[allocation["so_line_id"]].append(allocation)
            allocated_by_receipt[allocation["payment_id"]] += amount
        for receipt in receipts:
            allocated = allocated_by_receipt[receipt["payment_id"]]
            if allocated != Decimal(receipt["allocated_amount_php"]) or (
                allocated + Decimal(receipt["unallocated_amount_php"]) != Decimal(receipt["amount_php"])
            ):
                raise ValueError(f"{label}: allocations do not reconcile with verified OR credit")
        for line_id, line in lines_by_id.items():
            allocations = allocations_by_line[line_id]
            for summary_field, amount_field in (
                ("allocated_credit_php", "amount_php"),
                ("release_coverage_consumed_php", "consumed_release_coverage_php"),
                ("release_coverage_available_php", "unconsumed_release_coverage_php"),
            ):
                if Decimal(line[summary_field]) != sum(Decimal(row[amount_field]) for row in allocations):
                    raise ValueError(f"{label}: {summary_field} does not reconcile with line allocations")
            funding = sum(Decimal(row["amount_php"]) for row in allocations if row["purpose"] == "procurement_funding")
            if Decimal(line["procurement_funding_designated_php"]) != funding:
                raise ValueError(f"{label}: procurement funding does not reconcile with line allocations")
        consumed = sum(Decimal(row["release_coverage_consumed_php"]) for row in order["lines"])
        posted = sum(Decimal(row["release_coverage_consumed_php"]) for row in order["posted_customer_releases"])
        if posted != consumed:
            raise ValueError(f"{label}: posted releases do not reconcile with consumed coverage")
        if any(
            item["so_id"] != order["so_id"] or item["chapter_id"] != chapter_id
            for item in order["financial_resolution_obligations"]
        ):
            raise ValueError(f"{label}: obligation outside report scope")

        matched = False
        for receipt in receipts:
            received_on = datetime.fromisoformat(receipt["actual_received_at"]).astimezone(manila_business_time).date().isoformat()
            if not query["date_from"] <= received_on <= query["date_to"] or any(
                receipt[key] != query[key] for key in ("channel", "payment_account_id") if key in query
            ):
                continue
            matched = True
            for totals, key in (
                (channel_totals, receipt["channel"]),
                (account_totals, (receipt["payment_account_id"], receipt["channel"])),
            ):
                count, amount = totals.get(key, (0, Decimal(0)))
                totals[key] = count + 1, amount + Decimal(receipt["amount_php"])
        ordered_in_period = query["date_from"] <= order["order_date"] <= query["date_to"]
        receipt_required = bool({"channel", "payment_account_id"} & query.keys()) or not ordered_in_period
        if receipt_required and not matched:
            raise ValueError(f"{label}: filtered order has no matching period receipt")

    for field, keys, totals in (
        ("collections_by_channel", ("channel",), {(channel,): value for channel, value in channel_totals.items()}),
        ("collections_by_payment_account", ("payment_account_id", "channel"), account_totals),
    ):
        rows = report[field]
        actual = {tuple(row[key] for key in keys): (row["receipt_count"], Decimal(row["collected_php"])) for row in rows}
        if actual != totals or len(actual) != len(rows):
            raise ValueError(f"{label}: {field} does not reconcile with period ORs")


REQUIRED_HANDOFF_REQUIREMENTS = {
    *(f"SO-{n:02}" for n in range(1, 13)),
    *(f"PAY-{n:02}" for n in range(1, 13)),
    *(f"RSV-{n:02}" for n in range(1, 11)),
    *(f"TR-{n:02}" for n in range(10, 16)),
    "PRC-01", "PRC-02", "PRC-03", "RPT-01", "RPT-05",
    "AC-03", "AC-08", "AC-09", "AC-10", "AC-11", "AC-12", "AC-14", "AC-20",
    "ADD-AC-02", "ADD-AC-05", "ADD-AC-06", "ADD-AC-11",
}
HANDOFF_SCENARIOS = {
    "covered-signed-release", "unpaid-available-expiry", "unfunded-backorder-lapse",
    "deadline-races", "late-payment", "installments-and-duplicate-reference",
    "sale-eligible-stock-and-returned-order", "funded-procurement-and-receiving",
    "funded-cancellation", "dual-mode-evidence-and-recovery", "connected-ui",
}


def handoff_inventory(document, events, agreement, operations, participants, counts):
    owners = {}
    ownership = agreement.split("## 3. Ownership and UI consumer obligations", 1)[1].split("\n## ", 1)[0]
    for line in ownership.splitlines():
        if not line.startswith("|"):
            continue
        identifiers, kind, owner, _, reviewers = [part.strip() for part in line.split("|")[1:-1]]
        if not kind.startswith("Public"):
            continue
        for operation_id in re.findall(r"`(\w+)`", identifiers):
            if operation_id in owners:
                raise ValueError(f"Duplicate agreement ownership for {operation_id}")
            owners[operation_id] = (owner, reviewers.split(", "))
    if owners.keys() != operations.keys():
        raise ValueError(f"Agreement operation coverage drift: {sorted(owners.keys() ^ operations.keys())}")

    requirements = set()
    requirement_rows = []
    traceability = agreement.split("## 12. Requirement Traceability & Downstream Acceptance Obligations\n", 1)[1]
    traceability = traceability.split("\n## ", 1)[0]
    for row in traceability.splitlines():
        if not row.startswith("|"):
            continue
        _, identifiers, coverage, _ = row.split("|", 3)
        row_requirements = []
        for match in re.finditer(r"([A-Z]+(?:-[A-Z]+)?)-(\d{2})(?:–([A-Z]+(?:-[A-Z]+)?)-(\d{2}))?", identifiers.replace("`", "")):
            prefix, start, end_prefix, end = match.groups()
            if end_prefix and (prefix != end_prefix or int(start) > int(end)):
                raise ValueError(f"Invalid agreement requirement range: {match[0]}")
            if not coverage.strip():
                raise ValueError(f"Missing normative coverage for {match[0]}")
            for number in range(int(start), int(end or start) + 1):
                row_requirements.append(f"{prefix}-{number:02}")
        if row_requirements:
            requirements.update(row_requirements)
            requirement_rows.append({"requirements": row_requirements, "coverage": coverage.strip()})
    if missing := REQUIRED_HANDOFF_REQUIREMENTS - requirements:
        raise ValueError(f"Missing normative agreement requirements: {sorted(missing)}")

    public_operations = {}
    for operation_id, (pointer, operation) in operations.items():
        path, method = pointer.removeprefix("#/paths/").rsplit("/", 1)
        path = path.replace("~1", "/").replace("~0", "~")
        owner, reviewers = owners[operation_id]
        public_operations[operation_id] = {
            "method": method.upper(),
            "path": path,
            "owner": owner,
            "ui_consumer": "Glenn",
            "reviewers": reviewers,
            "required_action": operation["x-required-action"],
            "notification": events["operation_disposition"][operation_id],
        }
    return {
        "counts": counts,
        "http_operations": public_operations,
        "action_duties": document["x-stage3-action-duties"],
        "controlled_procedures": document["x-controlled-procedures"],
        "stage3_cli_policies": document["x-stage3-policy-values"],
        "reused_stage1_cli_policies": document["x-stage1-reused-policy-values"],
        "additive_evidence_purposes": sorted(
            set(document["components"]["schemas"]["EvidencePurpose"]["enum"])
            - STAGE1_EVIDENCE_PURPOSES - STAGE2_EVIDENCE_PURPOSES
        ),
        "stage1_stage2_compatibility": {
            "canonical_declaration": document["x-stage1-stage2-compatibility"],
            "evidence": ["Stage 1 evidence routes", "listEvidenceCandidates", "checkEvidenceBinding"],
            "alerts": "listOfficerAlerts",
            "procurement": document["x-stage2-compatibility"],
        },
        "internal_participants": participants,
        "committed_events": events["definitions"],
        "inherited_events": events["inherited_events"],
        "deferred_reporting": document["x-stage3-deferred-reporting"],
        "stage4_exclusions": {
            "excluded": ["event_booths", "stock_adjustment_and_return_slips",
                         "return_and_exchange_execution", "finance_refund_execution"],
            "read_only_seam": "FinancialResolutionObligation",
        },
        "requirement_coverage": requirement_rows,
        "human_review": dict.fromkeys(("Efren", "Glenn", "Leader"), "Pending actual combined review"),
    }


def handoff_scenarios(agreement):
    table = agreement.split("## 14. Downstream scenario traceability\n", 1)[1]
    scenarios = {}
    for line in table.splitlines():
        if not line.startswith("|") or line.startswith(("| Scenario |", "| --- |")):
            continue
        _, name, requirements, worked_cases, runtime_check, _ = line.split("|")
        name = name.strip()
        if name in scenarios:
            raise ValueError(f"Duplicate downstream scenario: {name}")
        scenarios[name] = {
            "requirements": requirements.strip().split(", "),
            "worked_cases": worked_cases.strip().split(", "),
            "runtime_check": runtime_check.strip(),
        }
    return scenarios


def check_handoff_inventory(manifest, expected):
    if manifest.keys() != expected.keys():
        raise ValueError("Handoff manifest sections differ from the combined inventory")
    for section, value in expected.items():
        if manifest[section] != value:
            raise ValueError(f"Handoff parity drift in {section}")


def handoff_tables(manifest):
    tables = [
        "| Inventory | Count |",
        "| --- | ---: |",
        *(f"| {label} | {count} |" for label, count in manifest["counts"].items()),
        "| Downstream scenario | Required runtime verification |",
        "| --- | --- |",
        *(f"| `{name}` | {entry['runtime_check']} |"
          for name, entry in manifest["downstream_scenarios"].items()),
        "| Reviewer | Status |",
        "| --- | --- |",
        *(f"| {person} | {status} |" for person, status in manifest["human_review"].items()),
    ]
    return tables


def validate_handoff(root, document, events, examples, operations, participants, names, checked):
    agreement = (root / "agreement.md").read_text(encoding="utf-8")
    summary = (root / "handoff.md").read_text(encoding="utf-8")
    manifest = read_anchor_free_yaml(root / "handoff.yaml")
    counts = {
        "HTTP operations": len(operations),
        "Action duties": len(document["x-stage3-action-duties"]),
        "Controlled CLI procedures": len(document["x-controlled-procedures"]),
        "Stage 3 CLI policies": len(document["x-stage3-policy-values"]),
        "Reused Stage 1 CLI policies": len(document["x-stage1-reused-policy-values"]),
        "Additive evidence purposes": len(STAGE3_EVIDENCE_PURPOSES),
        "Internal participants": len(participants),
        "Stage 2 procurement compatibility extensions": len(document["x-stage2-compatibility"]),
        "Stage 3 committed event definitions": len(events["definitions"]),
        "Inherited event definitions": len(events["inherited_events"]),
        "HTTP worked cases": len(examples["cases"]),
        "CLI worked cases": len(examples["procedure_cases"]),
        "Participant worked cases": len(examples["participant_cases"]),
        "Compatibility worked cases": len(examples["compatibility_cases"]),
        "Event worked cases": len(events["examples"]),
        "Schema/example checks": checked,
    }
    expected = handoff_inventory(document, events, agreement, operations, participants, counts)
    scenarios = handoff_scenarios(agreement)
    expected["downstream_scenarios"] = scenarios
    check_handoff_inventory(manifest, expected)

    if scenarios.keys() != HANDOFF_SCENARIOS:
        raise ValueError("Handoff downstream scenario coverage drift")
    requirements = {requirement for row in expected["requirement_coverage"] for requirement in row["requirements"]}
    case_names = names | {case["name"] for case in events["examples"]}
    for name, scenario in scenarios.items():
        if (not scenario["runtime_check"] or not scenario["requirements"] or not scenario["worked_cases"]
                or set(scenario["requirements"]) - requirements
                or set(scenario["worked_cases"]) - case_names):
            raise ValueError(f"Missing runtime obligation or unresolved traceability in {name}")
    if [line for line in summary.splitlines() if line.startswith("|")] != handoff_tables(manifest):
        raise ValueError("Handoff Markdown inventory, scenarios or review status drift")

    missing_race_case = deepcopy(manifest)
    missing_race_case["downstream_scenarios"]["deadline-races"]["worked_cases"].pop()
    return [
        (lambda: check_handoff_inventory(missing_race_case, expected), "missing deadline-race case"),
        *[
            (lambda section=section: check_handoff_inventory(dict(manifest, **{section: {}}), expected),
             f"missing handoff {section}")
            for section in ("http_operations", "requirement_coverage", "human_review")
        ],
        (lambda: assert_public_path_allowed("/adj-slips", "executeAdj"), "public ADJ route"),
        (lambda: assert_public_path_allowed("/testClock", "runTestClock"), "public clock route alias"),
        (lambda: assert_public_path_allowed("/inventory-sync", "reserveSoStock", participants),
         "public internal participant alias"),
        (lambda: assert_no_public_clock_input(
            {"$ref": "#/internal"}, lambda _: {"properties": {"evaluated_at": {}}}, set()
        ), "public HTTP referenced clock override"),
    ]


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
        or clocks.get("automatic_extension_from_screenshots_permitted") is not False
        or clocks.get("automatic_extension_from_staff_delay_permitted") is not False
        or clocks.get("backdating_permitted") is not False
        or clocks.get("fractional_credit_forfeiture_permitted") is not False
        or clocks.get("overdue_pickup_auto_expiry_permitted") is not False
        or clocks.get("late_payment_recheck_operation") != "reserveSalesOrderStock"
        or clocks.get("enforcement_modes") != ["inline_commit_time_row_lock", "durable_cli_scheduled_catch_up"]
    ):
        raise ValueError("Stage 3 clock invariants must lock fixed 48-hour clocks with zero policy/public bypass or forfeiture")
    stage2_compat = document.get("x-stage2-compatibility", {})
    expected_compat_keys = {
        "repfSoShortageExtension",
        "replenishmentNeedsSoShortageExtension",
        "postReceivingReportFundedSoProtection",
        "cancelSalesOrderFundedProcurementCompatibility",
    }
    if stage2_compat.keys() != expected_compat_keys:
        raise ValueError(f"x-stage2-compatibility must define {sorted(expected_compat_keys)}")
    for compat_key, compat_entry in stage2_compat.items():
        at(compat_entry["schema"]["$ref"])
        if "line_schema" in compat_entry:
            at(compat_entry["line_schema"]["$ref"])

    # Verify action duties use canonical 14-duty vocabulary and cover required Ticket 01 actions
    valid_duties = set(document["components"]["schemas"]["Duty"]["enum"])
    action_duties = document.get("x-stage3-action-duties", {})
    missing_actions = REQUIRED_STAGE3_ACTIONS - action_duties.keys()
    if missing_actions:
        raise ValueError(f"Missing required x-stage3-action-duties entries: {sorted(missing_actions)}")
    for action, duties in action_duties.items():
        if not duties or not set(duties) <= valid_duties:
            raise ValueError(f"Action {action} references invalid or empty duties")

    participants = {}
    for ext_key, ext_val in document.items():
        if ext_key.startswith("x-stage3-") and ext_key.endswith("-participants") and isinstance(ext_val, dict):
            participants.update(ext_val)
    private_names = participants.keys() | document["x-controlled-procedures"].keys()
    operations = {}
    unsafe_operations = set()
    for path, path_item in document["paths"].items():
        if "$ref" in path_item:
            raise ValueError(f"Public Path Item must declare its operations inline: {path}")
        assert_public_path_allowed(path, private_names=private_names)
        assert_no_public_clock_input(path_item.get("parameters", []), at, set())
        for method, operation in path_item.items():
            if method not in {"get", "post", "put", "patch", "delete", "options", "head", "trace"}:
                continue
            operation_id = operation["operationId"]
            assert_public_path_allowed("", operation_id, private_names)
            assert_no_public_clock_input([operation.get("parameters", []), operation.get("requestBody", {})], at, set())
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
    for print_op in ("printSalesOrder", "printSalesInvoice", "printPayment", "printCustomerRelease", "printFinanceReport"):
        _, print_resp = dereference(operations[print_op][0] + "/responses/200")
        if not {"Cache-Control", "Content-Security-Policy", "X-Content-Type-Options"} <= set(print_resp.get("headers", {})):
            raise ValueError(f"{print_op} 200 missing PrintCsp/NoSniff/NoStore headers")
    for indep_op in ("reviewSalesOrder", "verifyPaymentAndIssueOr", "resolveBackorderCostExceedance"):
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

    read_report, print_report = (operations[name][1] for name in FINANCE_REPORT_OPERATIONS)
    for key in ("parameters", "security", "x-required-action"):
        if read_report[key] != print_report[key]:
            raise ValueError(f"Finance JSON and print must share {key}")
    if set(read_report["responses"]) != set(print_report["responses"]) or any(
        read_report["responses"][status] != response
        for status, response in print_report["responses"].items()
        if status != "200"
    ):
        raise ValueError("Finance JSON and print must share status and error branches")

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
        response = case["response"]
        status = response["status"]
        is_finance_report = case["operationId"] in FINANCE_REPORT_OPERATIONS
        query = request_locations["query"]
        invalid_selector = False
        if is_finance_report:
            allowed = {
                parameter["name"]
                for index in range(len(operation["parameters"]))
                for _, parameter in [dereference(pointer + f"/parameters/{index}")]
                if parameter["in"] == "query"
            }
            invalid_selector = bool(query.keys() - allowed)
        for index, _ in enumerate(operation.get("parameters", [])):
            parameter_pointer, parameter = dereference(pointer + f"/parameters/{index}")
            values = request_locations[parameter["in"]]
            if is_finance_report and parameter["in"] == "query":
                if parameter["name"] not in query:
                    invalid_selector |= parameter.get("required", False)
                    continue
                value = query[parameter["name"]]
                try:
                    check_value(parameter_pointer + "/schema", value, name + " query")
                except ValueError:
                    invalid_selector = True
                continue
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
        if is_finance_report:
            if not invalid_selector:
                span = (date.fromisoformat(query["date_to"]) - date.fromisoformat(query["date_from"])).days
                invalid_selector = not 0 <= span < 366
            if (status == "400") != invalid_selector:
                raise ValueError(f"{name}: invalid selectors must produce 400 invalid_selector")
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
                check_operation_receipt_invariants(
                    response["body"]["data"],
                    request,
                    case["operationId"] == "findSalesOperationByKey",
                    {"createBuyer", "createSalesOrder", "recordSalesOrderCommunication"},
                    "sales operation",
                    name,
                )
            if case["operationId"] in {"findFinanceOperationByKey", "readFinanceOperation"} and status == "200":
                check_operation_receipt_invariants(
                    response["body"]["data"],
                    request,
                    case["operationId"] == "findFinanceOperationByKey",
                    {"issueSalesInvoice", "recordPaymentSubmission"},
                    "finance operation",
                    name,
                )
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
            if case["operationId"] == "listOfficerAlerts" and status == "200":
                feed = response["body"]
                check_officer_alert_list(feed, request["path"]["chapter_id"], query, name)
                if "expiry_context" in case:
                    context = case["expiry_context"]
                    contacted = context["buyer_contact_logged_at"]
                    cleared = contacted is not None and context["expired_at"] <= contacted <= feed["observed_at"]
                    expiry_visible = any(
                        row["alert_type"] == "so_reservation_expired_notify_buyer" and row["record_id"] == context["so_id"]
                        for row in feed["data"]
                    )
                    if expiry_visible == cleared:
                        raise ValueError(f"{name}: expiry alert disagrees with post-expiry buyer contact")
            if case["operationId"] == "readFinanceReport" and status == "200":
                check_finance_report(response["body"], request["path"]["chapter_id"], query, name)
            if case["operationId"] == "readSalesOrderFinancialSummary" and status == "200":
                check_financial_summary_invariants(response["body"]["data"], name)
            if case["operationId"] in {"approveBackorderProcurementCost", "resolveBackorderCostExceedance"} and status == "200":
                check_backorder_cost_decision_invariants(response["body"]["data"], so_transitions, case["operationId"], name)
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
                    if op_name := op_id:
                        if op_name == "prepareCustomerRelease":
                            if rel["status"] not in release_transitions[op_name].get("absent", []):
                                raise ValueError(f"{name}: prepareCustomerRelease status violates x-stage3-customer-release-transitions")
                        elif rel_id in release_states and req_body.get("expected_version") == release_states[rel_id]["version"]:
                            prev_rel = release_states[rel_id]
                            if rel["status"] not in release_transitions[op_name].get(prev_rel["status"], []):
                                raise ValueError(f"{name}: {op_name} transition {prev_rel['status']} -> {rel['status']} violates x-stage3-customer-release-transitions")
                            if rel["dr_reference"] != prev_rel["dr_reference"]:
                                raise ValueError(f"{name}: {op_name} mutated dr_reference")
                            if op_name == "reviseCustomerRelease" and rel["material_version"] != prev_rel["material_version"] + 1:
                                raise ValueError(f"{name}: reviseCustomerRelease must increment material_version by 1")
                    release_states[rel_id] = {
                        "version": rel["version"],
                        "material_version": rel["material_version"],
                        "status": rel["status"],
                        "dr_reference": rel["dr_reference"],
                    }
            if op_id in {"findCustomerReleaseOperationByKey", "readCustomerReleaseOperation"} and status == "200":
                check_operation_receipt_invariants(
                    response["body"]["data"],
                    request,
                    op_id == "findCustomerReleaseOperationByKey",
                    {"prepareCustomerRelease"},
                    "customer release",
                    name,
                )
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
        if participant_id == "processDueSoDeadlines" and case["output"]["outcome"] == "ready":
            check_process_due_so_deadlines_invariants(case["input"], case["output"], so_transitions, name)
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

    compatibility_coverage = set()
    for case in examples.get("compatibility_cases", []):
        name = case["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        compat_key = case["compatibilityKey"]
        if compat_key not in stage2_compat:
            raise ValueError(f"{name}: unknown compatibilityKey {compat_key}")
        expected_schema = stage2_compat[compat_key]["schema"]["$ref"]
        if case["schema"] != expected_schema:
            raise ValueError(f"{name}: compatibility case schema {case['schema']} != {expected_schema}")
        check_value(case["schema"], case["value"], name)
        check_compatibility_case_invariants(compat_key, case["value"], name)
        compatibility_coverage.add(compat_key)
    if compatibility_coverage != stage2_compat.keys():
        raise ValueError(f"Missing worked compatibility case: {sorted(stage2_compat.keys() - compatibility_coverage)}")

    events = read_anchor_free_yaml(root / "events.yaml")
    notification_count, event_case_count, notification_probes = validate_notifications(
        root, document, events, examples, operations, participants, dereference
    )
    handoff_probes = validate_handoff(root, document, events, examples, operations, participants, names, checked)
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
        f"{checked} schema/example checks; {notification_count} committed event definitions; "
        f"{event_case_count} worked event cases; handoff manifest and summary parity"
    )
    if args.invalid_example:
        finance_case = next(case for case in examples["cases"] if case["name"] == "stage3-06-finance-json")
        valid_report = finance_case["response"]["body"]
        alert_case = next(case for case in examples["cases"] if case["name"] == "stage3-06-alerts-all-eight")
        valid_feed = alert_case["response"]["body"]
        cost_pending = next(row for row in valid_feed["data"] if row["alert_type"] == "so_backorder_cost_pending")
        probes = [
            (
                "#/components/schemas/OfficerAlertList",
                valid_feed | {"persisted_ack_supported": True},
                "deliberately invalid alert feed allowing persisted acknowledgment",
            ),
            (
                "#/components/schemas/OfficerAlert",
                cost_pending | {"responsible_duty": "SALES_OFFICER"},
                "deliberately invalid backorder cost alert assigned to Sales",
            ),
            (
                "#/components/schemas/FinanceReport",
                valid_report | {"booth_reconciliation_deferred_to_stage4": False},
                "deliberately invalid Track 1 report exposing Stage 4 booth reconciliation",
            ),
            (
                "#/components/schemas/FinanceReport",
                valid_report | {"currency": "USD"},
                "deliberately invalid non-PHP Track 1 report",
            ),
            (
                "#/components/schemas/FinanceReportReceipt",
                valid_report["orders"][0]["verified_official_receipts"][0] | {"independent_reconciliation_required": True},
                "deliberately invalid GCash OR using the direct cash reconciliation exception",
            ),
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
                "#/components/schemas/Stage3RepfLineExtension",
                {
                    "id": "e8100000-0000-4000-8000-000000000099",
                    "line_number": 1,
                    "trigger_kind": "so_shortage",
                    "funding_source": "chapter_funds",
                    "variant_id": "e1000000-0000-4000-8000-000000000001",
                    "unit_id": "e2000000-0000-4000-8000-000000000001",
                    "quantity_scale": 0,
                    "requested_quantity": "3",
                    "estimated_unit_cost_php": "150.00",
                    "estimated_line_total_php": "450.00",
                    "rf_id": None,
                    "rf_line_id": None,
                    "so_id": "d1000000-0000-4000-8000-000000000001",
                    "so_line_id": "d2000000-0000-4000-8000-000000000001",
                    "funding_designation_ids": [],
                    "so_funding_attribution": None,
                    "linked_demand_canceled": False,
                    "linked_demand_canceled_at": None,
                },
                "deliberately invalid unfunded so_shortage RepF line without buyer OR funding",
            ),
            (
                "#/components/schemas/Stage3RepfLineExtension",
                {
                    "id": "e8100000-0000-4000-8000-000000000098",
                    "line_number": 1,
                    "trigger_kind": "rf_shortage",
                    "funding_source": "buyer_or_deposit",
                    "variant_id": "e1000000-0000-4000-8000-000000000001",
                    "unit_id": "e2000000-0000-4000-8000-000000000001",
                    "quantity_scale": 0,
                    "requested_quantity": "2",
                    "estimated_unit_cost_php": "100.00",
                    "estimated_line_total_php": "200.00",
                    "rf_id": "c1000000-0000-4000-8000-000000000001",
                    "rf_line_id": "c2000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000003",
                    "so_line_id": None,
                    "funding_designation_ids": [],
                    "so_funding_attribution": None,
                    "linked_demand_canceled": False,
                    "linked_demand_canceled_at": None,
                },
                "deliberately invalid rf_shortage RepF line mislabeled with buyer_or_deposit/so_id (ADD-AC-11)",
            ),
            (
                "#/components/schemas/BackorderCostDecision",
                {
                    "id": "d8000000-0000-4000-8000-000000000099",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "so_id": "d1000000-0000-4000-8000-000000000004",
                    "so_reference": "CEBSO-2026-000004",
                    "so_line_id": "d2000000-0000-4000-8000-000000000014",
                    "so_status": "approved",
                    "so_preparer_user_id": "10000000-0000-4000-8000-000000000010",
                    "from_demand_state": "backorder_pending_cost",
                    "to_demand_state": "backorder_awaiting_deposit",
                    "agreed_selling_amount_php": "750.00",
                    "estimated_procurement_cost_php": "900.00",
                    "cost_exceeds_agreed_selling_amount": True,
                    "deposit_request_permitted": True,
                    "repf_funding_gate_eligible": False,
                    "resolution_action": None,
                    "revised_unit_price_php": None,
                    "revised_line_net_php": None,
                    "requires_fresh_buyer_acceptance": False,
                    "rsv_04_funding_expires_at": "2026-12-01T04:21:00.000000Z",
                    "cost_basis_notes": "Exceeds selling price.",
                    "supplier_quote_reference": None,
                    "resolution_reason": None,
                    "approved_by": {"user_id": "10000000-0000-4000-8000-000000000013", "display_name": "Efren Finance"},
                    "approved_at": "2026-11-29T04:21:00.000000Z",
                    "resolved_by": None,
                    "resolved_at": None,
                    "version": 6,
                    "material_version": 6,
                },
                "deliberately invalid BackorderCostDecision permitting deposit despite RSV-06 cost exceedance",
            ),
            (
                "#/components/schemas/ResolveBackorderCostExceedanceRequest",
                {
                    "expected_version": 6,
                    "expected_material_version": 6,
                    "so_line_id": "d2000000-0000-4000-8000-000000000014",
                    "decision": "revise_terms_require_fresh_buyer_acceptance",
                    "revised_unit_price_php": None,
                    "revised_price_policy_id": None,
                    "revised_price_policy_version": None,
                    "reason": "Missing revised unit price.",
                },
                "deliberately invalid ResolveBackorderCostExceedanceRequest omitting revised_unit_price_php",
            ),
            (
                "#/components/schemas/ProcessDueSoDeadlinesInput",
                {
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "trigger_mode": "cli_verification_seam",
                    "evaluated_at": "2026-12-01T04:15:00.000000Z",
                    "target_so_ids": None,
                    "public_http_bypass_used": True,
                    "candidate_commitments": [],
                },
                "deliberately invalid ProcessDueSoDeadlinesInput claiming public_http_bypass_used: true",
            ),
            (
                "#/components/schemas/FundedSoReceivingProtectionOutcome",
                {
                    "rm_id": "e9000000-0000-4000-8000-000000000001",
                    "rm_reference": "CEBRM-2026-000021",
                    "po_id": "ea000000-0000-4000-8000-000000000001",
                    "committed_at": "2026-11-30T08:00:00.000000Z",
                    "atomic_same_mysql_commit": True,
                    "reservation_participant": "reserveSoStock",
                    "co_emitted_event": "stage3.sales-order.changed.v1",
                    "allocations": [
                        {
                            "so_id": "d1000000-0000-4000-8000-000000000003",
                            "so_reference": "CEBSO-2026-000003",
                            "so_line_id": "d2000000-0000-4000-8000-000000000003",
                            "po_id": "ea000000-0000-4000-8000-000000000001",
                            "po_line_id": "ea100000-0000-4000-8000-000000000001",
                            "variant_id": "e1000000-0000-4000-8000-000000000001",
                            "quantity_scale": 0,
                            "accepted_usable_quantity": "4",
                            "open_funded_backorder_quantity": "4",
                            "protected_so_quantity": "4",
                            "excess_to_unrestricted_stockroom_quantity": "0",
                            "from_demand_state": "backorder_funded",
                            "to_demand_state": "backorder_replenished_protected",
                            "reservation": {
                                "reservation_id": "d3000000-0000-4000-8000-000000000040",
                                "so_id": "d1000000-0000-4000-8000-000000000003",
                                "so_line_id": "d2000000-0000-4000-8000-000000000003",
                                "variant_id": "e1000000-0000-4000-8000-000000000001",
                                "unit_id": "e2000000-0000-4000-8000-000000000001",
                                "quantity_scale": 0,
                                "status": "backorder_replenished_protected",
                                "quantity": "4",
                                "consumed_quantity": "0",
                                "released_quantity": "0",
                                "intervals": [
                                    {
                                        "lot_id": "f1000000-0000-4000-8000-000000000040",
                                        "basis_segment_id": "f2000000-0000-4000-8000-000000000040",
                                        "offset_quantity": "0",
                                        "quantity": "4",
                                    }
                                ],
                                "source_lot_condition": "usable",
                                "source_lot_custody": "stockroom",
                                "excluded_non_saleable_lot_ids": [],
                                "rsv_01_expires_at": "2026-12-02T08:00:00.000000Z",
                                "created_at": "2026-11-30T08:00:00.000000Z",
                                "updated_at": "2026-11-30T08:00:00.000000Z",
                            },
                        }
                    ],
                },
                "deliberately invalid FundedSoReceivingProtectionOutcome setting non-null expiry on protected replenishment",
            ),
            (
                "#/components/schemas/FundedSoCancellationCompatibilityOutcome",
                {
                    "so_id": "d1000000-0000-4000-8000-000000000003",
                    "so_reference": "CEBSO-2026-000003",
                    "committed_at": "2026-11-30T09:00:00.000000Z",
                    "flagged_open_repfs": [],
                    "flagged_open_pos": [],
                    "financial_resolution_obligations": [
                        {
                            "obligation_id": "d5000000-0000-4000-8000-000000000499",
                            "chapter_id": "60000000-0000-4000-8000-000000000001",
                            "so_id": "d1000000-0000-4000-8000-000000000003",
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
                            "reason": "Forfeiture check.",
                            "created_at": "2026-11-30T09:00:00.000000Z",
                        }
                    ],
                    "paid_stock_auto_released": False,
                    "buyer_funds_forfeited": True,
                    "supplier_commitments_preserved": True,
                    "co_emitted_events": ["stage3.sales-order.changed.v1"],
                },
                "deliberately invalid FundedSoCancellationCompatibilityOutcome claiming buyer_funds_forfeited: true (AC-20)",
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
        collect_probe_rejections(
            [
                (lambda p=p, d=d, l=l: check_policy_value_invariants(p, d, l), l)
                for p, d, l in invariant_probes
            ]
            + [
                (
                    lambda: check_reserve_so_stock_invariants(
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
                    ),
                    "AC-12 bounded non-saleable lot reservation",
                )
            ],
            rejections,
        )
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
        ]
        clock_and_deadline_probes = [
            (
                lambda: assert_public_path_allowed("/api/v1/chapters/{chapter_id}/test-clock"),
                "public /test-clock endpoint",
            ),
            (
                lambda: assert_public_path_allowed("/api/v1/chapters/{chapter_id}/process-deadlines"),
                "public /process-deadlines endpoint",
            ),
            (
                lambda: check_process_due_so_deadlines_invariants(
                    {
                        "evaluated_at": "2026-12-01T04:15:00.000000Z",
                        "public_http_bypass_used": False,
                        "candidate_commitments": [
                            {
                                "commitment_kind": "so_unpaid_available_reservation",
                                "line_id": "d2000000-0000-4000-8000-000000000001",
                                "effective_unit_price_php": "250.00",
                                "expires_at": "2026-12-01T04:15:00.000000Z",
                            }
                        ],
                    },
                    {
                        "boundary_rule_applied": "now >= expires_at",
                        "rsv_01_outcomes": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000001",
                                "quantity_scale": 0,
                                "action": "partial_floor_protected_and_unpaid_released",
                                "from_demand_state": "reserved_unpaid",
                                "to_demand_state": "payment_hold_reservation_expired",
                                "original_reserved_quantity": "5",
                                "protected_paid_quantity": "3",
                                "released_unpaid_quantity": "2",
                                "allocated_line_credit_php": "600.00",
                                "retained_fractional_credit_php": "0.00",
                                "credit_forfeited_php": "0.00",
                                "protected_reservation_expires_at": None,
                            }
                        ],
                        "rsv_04_outcomes": [],
                        "untouched_commitments": [],
                        "rsv_09_late_payment_routes": [],
                    },
                    so_transitions,
                    "deliberately invalid partial protection rounding up to 3 instead of floor 2",
                ),
                "wrong partial floor protection",
            ),
            (
                lambda: check_process_due_so_deadlines_invariants(
                    {
                        "evaluated_at": "2026-12-01T04:15:00.000000Z",
                        "public_http_bypass_used": False,
                        "candidate_commitments": [
                            {
                                "commitment_kind": "so_unpaid_available_reservation",
                                "line_id": "d2000000-0000-4000-8000-000000000021",
                                "effective_unit_price_php": "250.00",
                                "expires_at": "2026-12-01T04:15:00.000000Z",
                            }
                        ],
                    },
                    {
                        "boundary_rule_applied": "now >= expires_at",
                        "rsv_01_outcomes": [
                            {
                                "so_line_id": "d2000000-0000-4000-8000-000000000021",
                                "quantity_scale": 0,
                                "action": "race_won_by_timely_payment",
                                "from_demand_state": "reserved_unpaid",
                                "to_demand_state": "reserved_paid_protected",
                                "original_reserved_quantity": "2",
                                "protected_paid_quantity": "2",
                                "released_unpaid_quantity": "0",
                                "allocated_line_credit_php": "500.00",
                                "retained_fractional_credit_php": "0.00",
                                "credit_forfeited_php": "0.00",
                                "protected_reservation_expires_at": None,
                            }
                        ],
                        "rsv_04_outcomes": [],
                        "untouched_commitments": [],
                        "rsv_09_late_payment_routes": [],
                    },
                    so_transitions,
                    "deliberately invalid exact-boundary evaluated_at == expires_at treated as timely payment",
                ),
                "exact equality boundary treated as timely payment",
            ),
        ]
        customer_release_invariant_probes = [
            (
                lambda: check_customer_release_invariants(
                    {
                        "id": "c3000000-0000-4000-8000-000000000099",
                        "chapter_id": "60000000-0000-4000-8000-000000000001",
                        "dr_reference": "CEBDR-2026-000099",
                        "so_id": "d1000000-0000-4000-8000-000000000003",
                        "so_reference": "CEBSO-2026-000003",
                        "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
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
                        "chapter_id": "60000000-0000-4000-8000-000000000001",
                        "dr_reference": "CEBDR-2026-000098",
                        "so_id": "d1000000-0000-4000-8000-000000000003",
                        "so_reference": "CEBSO-2026-000003",
                        "buyer_snapshot": {"buyer_id": "a1000000-0000-4000-8000-000000000001"},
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
        overstated_line = deepcopy(valid_report)
        overstated_line["orders"][0]["lines"][0]["release_coverage_available_php"] = "800.00"
        collect_probe_rejections(
            [(lambda: check_finance_report(
                overstated_line, valid_report["chapter_id"], finance_case["request"]["query"],
                "deliberately invalid finance report overstating available line coverage",
            ), "overstated line coverage")],
            rejections,
        )
        collect_probe_rejections(finance_invariant_probes + clock_and_deadline_probes + customer_release_invariant_probes, rejections)
        collect_probe_rejections(notification_probes + handoff_probes, rejections)
        raise ValueError("; ".join(rejections))


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"FAIL {type(error).__name__}: {error}" if isinstance(error, ValueError) else f"FAIL {type(error).__name__}")
        raise SystemExit(1) from None
