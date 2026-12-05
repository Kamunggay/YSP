"""Validate the canonical Stage 4 OpenAPI 3.1.1 contract and worked examples."""

from copy import deepcopy
import argparse
import hashlib
import json
import re
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal, ROUND_HALF_UP
from html import escape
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
STAGE4_DUAL_MODE_EVIDENCE_PURPOSES = {
    "booth_checkout_acknowledgment",
    "booth_return_acknowledgment",
    "adj_replacement_acknowledgment",
}
STAGE4_STANDARD_EVIDENCE_PURPOSES = {
    "booth_manual_or",
    "booth_count_sheet",
    "booth_remittance_proof",
    "adj_claim_evidence",
    "adj_inspection_evidence",
    "adj_variance_count_sheet",
    "adj_quarantine_disposition",
    "refund_execution_proof",
    "supplier_followup_evidence",
}
CANONICAL_14_DUTIES = {
    "COMMITTEE_REQUESTER",
    "RF_APPROVER",
    "SALES_OFFICER",
    "SALES_REVIEWER",
    "FINANCE",
    "INVENTORY",
    "PURCHASING",
    "BUDGET_APPROVER",
    "RECEIVING",
    "DISPATCH",
    "BOOTH_CUSTODIAN",
    "BOOTH_CASHIER",
    "INDEPENDENT_REVIEWER",
    "CHAPTER_HEAD",
}
REQUIRED_STAGE4_ACTIONS = {
    "evidence.read",
    "booth_operations.read",
    "adj_operations.read",
    "finance_operations.read",
    "repf.read",
}
INHERITED_STAGE3_EVIDENCE_READ_DUTIES = {
    "INVENTORY",
    "RECEIVING",
    "DISPATCH",
    "RF_APPROVER",
    "SALES_OFFICER",
    "SALES_REVIEWER",
    "FINANCE",
    "PURCHASING",
    "BUDGET_APPROVER",
    "INDEPENDENT_REVIEWER",
    "CHAPTER_HEAD",
}
INHERITED_STAGE3_FINANCE_OP_DUTIES = {
    "SALES_OFFICER",
    "SALES_REVIEWER",
    "FINANCE",
    "INDEPENDENT_REVIEWER",
    "CHAPTER_HEAD",
}
INHERITED_STAGE2_REPF_READ_DUTIES = {
    "INVENTORY",
    "PURCHASING",
    "BUDGET_APPROVER",
    "CHAPTER_HEAD",
    "FINANCE",
    "INDEPENDENT_REVIEWER",
}
FORBIDDEN_PUBLIC_PATH_SEGMENTS = (
    "policies",
    "settings",
    "recordpolicy",
    "evidencereadiness",
    "readinesstoken",
    "checkevidencebinding",
    "testclock",
    "setclock",
    "advanceclock",
    "processdeadlines",
    "export",
    "pdf",
    "csv",
    "stage5",
    "rehearsal",
    "dossier",
    "prepareboothcheckoutinventory",
    "postboothsaleinventory",
    "prepareboothreturninventory",
    "prepareadjinventory",
    "adjustpaymentcoverageforrefund",
    "checkandlinksuppliercommitment",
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


def check_forbidden_paths(paths):
    for path in paths:
        if re.search(r"/alerts/.+", path) or (path.endswith("/alerts") and isinstance(paths, dict) and set(paths[path]) != {"get"}):
            raise ValueError(f"Persisted alert acknowledgment/dismissal route: {path}")
        segments = [seg.lower() for seg in path.strip("/").split("/") if seg]
        normalized = [re.sub(r"[^a-z0-9]", "", seg) for seg in segments]
        source_free = (
            ("adjs", {"post", "quarantinedispositions", "replacementhandover"}),
            ("financialresolutions", {"execute", "collectadditionalpayment"}),
            ("booths", {"post", "checkouts", "sales", "manualsales", "returns", "close"}),
            ("inventory", {"post", "adjust", "adjustments", "movements"}),
            ("finance", {"post", "refund", "refunds", "execute"}),
        )
        if any(parent == resource and child in actions
               for parent, child in zip(normalized, normalized[1:]) for resource, actions in source_free):
            raise ValueError(f"Source-free public posting route: {path}")
        for seg, norm in zip(segments, normalized):
            if seg.endswith((".pdf", ".csv")):
                raise ValueError(f"Forbidden binary export path: {path}")
            if norm in FORBIDDEN_PUBLIC_PATH_SEGMENTS:
                raise ValueError(f"Forbidden public policy/participant/export/Stage5 path: {path}")
        for forbidden in FORBIDDEN_PUBLIC_PATH_SEGMENTS:
            if forbidden in normalized:
                raise ValueError(f"Forbidden public policy/participant/export/Stage5 path: {path}")


def check_closed_objects(node, location="#/components/schemas"):
    if isinstance(node, dict):
        if node.get("type") == "object" and node.get("additionalProperties") is not False:
            raise ValueError(f"Open object schema missing additionalProperties: false at {location}")
        for key, value in node.items():
            check_closed_objects(value, f"{location}/{pointer_part(key)}")
    elif isinstance(node, list):
        for idx, value in enumerate(node):
            check_closed_objects(value, f"{location}/{idx}")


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
    elif policy_name == "booth_policy":
        if Decimal(decoded["max_float_php"]) < Decimal("0.00"):
            raise ValueError(f"{label}: negative max_float_php")
    elif policy_name == "adj_operational_policy":
        ordinary = decoded["ordinary_claim_approving_duties"]
        fallback = decoded["variance_fallback_approving_duties"]
        if len(ordinary) != len(set(ordinary)):
            raise ValueError(f"{label}: duplicate ordinary_claim_approving_duties")
        if len(fallback) != len(set(fallback)):
            raise ValueError(f"{label}: duplicate variance_fallback_approving_duties")
        if not (set(fallback) - {"CHAPTER_HEAD", "FINANCE"}):
            raise ValueError(
                f"{label}: variance_fallback_approving_duties must include at least one duty outside CHAPTER_HEAD/FINANCE"
            )
    elif policy_name == "adj_financial_policy":
        if not decoded["allow_booth_cash_refunds"]:
            if Decimal(decoded["max_booth_cash_refund_php"]) != Decimal("0.00"):
                raise ValueError(f"{label}: max_booth_cash_refund_php must be 0.00 when booth cash refunds disabled")
            if "booth_cash" in decoded["allowed_refund_disbursement_sources"]:
                raise ValueError(f"{label}: booth_cash disallowed when allow_booth_cash_refunds is false")



def check_booth_checkout_gate(gate):
    if (
        gate["booth_status"] != "approved"
        or not gate["operational_approved"]
        or not gate["financial_approved"]
        or not gate["prices_approved"]
        or not gate["float_approved"]
    ):
        raise ValueError("Booth checkout requires current independent setup, price and float approvals")


def check_booth_approver(actor_id, prepared_by, other_approver_id):
    if actor_id in (prepared_by, other_approver_id):
        raise ValueError("403 independence_required")


def check_booth_rf_funding(extension):
    if (extension["shortage"]["funding"], extension["shortage"]["buyer_deposit_permitted"]) != ("chapter_funded", False):
        raise ValueError("Booth RF shortages must be chapter-funded without buyer deposits")


def check_booth_transition(case, transitions):
    operation = case["operationId"]
    before = case.get("before", {})
    data = case["response"]["body"]["data"]
    if operation in transitions["setup"]:
        expected = transitions["setup"][operation].get(before["booth_status"])
    else:
        expected = transitions["checkout"][operation].get(before["checkout_status"])
    if expected != data["status"]:
        raise ValueError(f"{operation}: worked state disagrees with booth transition")


BOOTH_SALE_OPERATIONS = {"recordBoothLiveSale", "recordBoothManualSale"}


def check_sale_references(case):
    request = case["request"]["body"]
    payment = request["payment"]
    fields = ("payment_account_id", "channel_transaction_reference")
    if payment["channel"] == "gcash" and any(
        all(payment[field] == previous[field] for field in fields)
        for previous in case.get("prior_payment_references", [])
    ):
        raise ValueError("duplicate_payment_reference")
    if [request.get("manual_or_book_id"), request.get("manual_or_number")] in case.get("prior_manual_receipts", []):
        raise ValueError("duplicate_manual_or_reference")


def check_booth_sale(case):
    request = case["request"]["body"]
    sale = case["response"]["body"]["data"]
    line_keys = ("variant_id", "quantity")
    lines = [{key: line[key] for key in line_keys} for line in sale["lines"]]
    if lines != request["lines"] or len({line["variant_id"] for line in lines}) != len(lines):
        raise ValueError("sale lines must match distinct requested variants")
    for line in sale["lines"]:
        quantity = Decimal(line["quantity"])
        price = Decimal(line["unit_price_php"])
        if (
            quantity <= 0
            or -quantity.as_tuple().exponent != line["quantity_scale"]
            or (quantity * price).quantize(Decimal("0.01"), rounding=ROUND_HALF_UP) != Decimal(line["line_total_php"])
        ):
            raise ValueError("sale line precision, quantity or approved price total diverges")
    total = sum(Decimal(line["line_total_php"]) for line in sale["lines"])
    if total != Decimal(sale["total_php"]) or total != Decimal(request["payment"]["amount_php"]):
        raise ValueError("verified payment must equal the sale total")
    if any(sale["payment"][key] != value for key, value in request["payment"].items()):
        raise ValueError("verified payment must retain the submitted payment facts")
    check_sale_references(case)
    before, after = case["before"], case["after"]
    if before["stockroom_usable"] != after["stockroom_usable"]:
        raise ValueError("Track 2 sale debited stockroom a second time")
    if Decimal(before["booth_usable"]) - Decimal(after["booth_usable"]) != sum(
        Decimal(line["quantity"]) for line in lines
    ) or Decimal(after["booth_usable"]) < 0:
        raise ValueError("Track 2 sale must debit booth custody exactly once")
    if case["operationId"] == "recordBoothManualSale":
        if (
            sale["entry_mode"] != "manual_outage"
            or any(sale[key] != request[key] for key in ("manual_or_book_id", "manual_or_number", "original_sold_at", "evidence"))
            or sale["original_sold_at"] > sale["entered_at"]
        ):
            raise ValueError("manual sale must retain its paper receipt, evidence and both clocks")
    elif sale["entry_mode"] != "live" or sale["entered_at"] != sale["original_sold_at"]:
        raise ValueError("live sale must use the commit time as sale time")


def check_manual_or_reconciliation(book):
    reconciliation = book["reconciliation"]
    if reconciliation is None:
        return
    tail = reconciliation["tail"]
    first_unused = book["end_number"] + 1 if tail["all_used"] else tail["first_unused_number"]
    voids = book["voided_receipts"]
    used = book["used_numbers"] + [slip["manual_or_number"] for slip in voids + book["resolved_exceptions"]]
    if (
        not book["start_number"] <= first_unused <= book["end_number"] + int(tail["all_used"])
        or len(used) != len(set(used))
        or any(not book["start_number"] <= number < first_unused for number in used)
        or reconciliation["reconciled_by"] in {
            book["allocated_by"], book["issued_to_user_id"], *(slip["voided_by"] for slip in voids)
        }
        or sorted(set(range(book["start_number"], first_unused)) - set(used)) != book["missing_numbers"]
    ):
        raise ValueError("manual OR reconciliation must keep an independent, disjoint and complete sequence")


def check_closeout_independence(before):
    if before["actor_id"] in before["custodian_user_ids"] + before["cashier_user_ids"]:
        raise ValueError("independence_required")


def check_cash_reconciliation(summary):
    amounts = {key.removesuffix("_php"): Decimal(value) for key, value in summary.items()}
    float_due = amounts["float_issued"] - amounts["prior_verified_float_returns"]
    sales_due = (
        amounts["verified_cash_sales"] - amounts["executed_booth_cash_refunds"]
        - amounts["prior_verified_sales_remittances"]
    )
    expected = float_due + sales_due
    if (
        amounts["float_still_due"] != float_due
        or amounts["sales_cash_still_due"] != sales_due
        or amounts["expected_cash_due"] != expected
        or amounts["cash_difference"] != amounts["actual_counted_cash"] - expected
        or amounts["gcash_difference"] != amounts["gcash_verified_total"] - amounts["gcash_expected_total"]
    ):
        raise ValueError("Cash must deduct each transfer once and reconcile GCash separately")


def check_return_movement(case):
    before, after = case["before"], case["after"]
    lines = case["response"]["body"]["data"]["material"]["lines"]
    returned = sum(Decimal(line["quantity"]) for line in lines)
    if (
        Decimal(after["stockroom_usable"]) != Decimal(before["stockroom_usable"]) + returned
        or Decimal(after["booth_custody"]) != Decimal(before["booth_custody"]) - returned
        or Decimal(after["stockroom_net"]) != Decimal(after["stockroom_usable"]) - Decimal(before["opening_stockroom_usable"])
        or Decimal(after["booth_custody"]) < Decimal(before["damaged_quantity"]) + Decimal(before["unexplained_quantity"])
        or after["booth_status"] != "closing_in_progress"
    ):
        raise ValueError("Return must restore usable stock once and preserve other booth custody")


def check_booth_closure(case, transitions):
    before = case["before"]
    body = case["response"]["body"]
    booth_id = case["request"]["path"]["booth_id"]
    cash = before["reconciliation"]
    check_cash_reconciliation(cash)
    blockers = set()
    for entry in before["custody"]:
        if Decimal(entry["quantity"]) > 0:
            blockers.add(("remaining_custody", entry["id"]))
    for book in before["manual_books"]:
        if book["status"] != "reconciled":
            blockers.add(("manual_or_unreconciled", book["id"]))
        if book["missing_numbers"]:
            blockers.add(("manual_or_missing_numbers", book["id"]))
    for adj in before["adjs"]:
        if adj["status"] != "resolved":
            blockers.add(("unresolved_" + adj["kind"].removeprefix("booth_") + "_adj", adj["id"]))
    for code, fields in {
        "float_unreconciled": ("float_still_due_php",),
        "cash_unreconciled": ("sales_cash_still_due_php", "cash_difference_php", "actual_counted_cash_php"),
        "gcash_unreconciled": ("gcash_difference_php",),
    }.items():
        if any(Decimal(cash[field]) != 0 for field in fields):
            blockers.add((code, booth_id))
    review = before["review"]
    if (
        not review or review["booth_id"] != booth_id or review["reviewed_booth_version"] != before["booth_version"]
        or review["reconciliation"] != cash
    ):
        blockers.add(("independent_review_missing", booth_id))
    if blockers:
        if case["response"]["status"] != "409" or body["error"]["code"] != "booth_closure_blocked":
            raise ValueError("booth_closure_blocked")
        reported = [(b["code"], b["resource_id"]) for b in body["closure_blockers"]]
        if sorted(reported) != sorted(blockers) or body["current"]["status"] != before["booth_status"]:
            raise ValueError("Closure rejection must itemize every open blocker and preserve booth status")
    elif case["response"]["status"] != "200" or body["data"]["status"] != transitions[before["booth_status"]]:
        raise ValueError("A reconciled booth must close from closing_in_progress")


def closeout_snapshot(purpose, record, material, *, target_id=None):
    canonical = json.dumps(material, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")
    return {
        "target": {"purpose": purpose, "record_id": target_id or record["id"]},
        "material_version": record["material_version"],
        "sha256": hashlib.sha256(canonical).hexdigest(),
    }


def check_closeout_examples(examples, rules):
    cases = [case for case in examples["cases"] if case["name"].startswith("stage4-04-")]
    results = {
        case["request"]["headers"]["X-Action-Key"]: case
        for case in cases
        if case["response"]["status"].startswith("2") and "X-Action-Key" in case["request"].get("headers", {})
    }
    matched_returns = {}
    reviews = {}
    bindings = {}
    counts = {}
    ack_modes = set()
    return_states = {}
    for case in cases:
        op, before = case["operationId"], case.get("before")
        request, response = case["request"], case["response"]
        body = request.get("body", {})
        if op == "closeBooth":
            check_booth_closure(case, rules["close_booth_states"])
            if response["status"] == "200" and reviews.get(request["path"]["booth_id"]) != before["review"]:
                raise ValueError("Closure must use the issued independent review")
        if op in {"recordBoothClosingCount", "recordBoothRemittance", "recordBoothCloseoutReview"}:
            if response["status"] == "403":
                try:
                    check_closeout_independence(before)
                except ValueError as denial:
                    if response["body"]["error"]["code"] != str(denial):
                        raise ValueError("Worked independence denial must use independence_required") from denial
                    continue
                raise ValueError("Independent actor incorrectly denied")
            check_closeout_independence(before)
        if not response["status"].startswith("2"):
            continue
        result = response["body"].get("data") if isinstance(response["body"], dict) else None
        if op == "recordBoothClosingCount":
            expected = Decimal(before["checked_out_quantity"]) - Decimal(before["sold_quantity"]) - Decimal(before["other_approved_outbound"])
            for supplied, line in zip(body["lines"], result["lines"], strict=True):
                usable, damaged, unexplained = (Decimal(line[key]) for key in ("usable_quantity", "damaged_quantity", "unexplained_quantity"))
                if (
                    any(line[key] != val for key, val in supplied.items())
                    or Decimal(line["expected_quantity"]) != expected
                    or unexplained != abs(expected - usable - damaged)
                    or bool(line["damage_adj_id"]) != bool(damaged)
                    or bool(line["variance_adj_id"]) != bool(unexplained)
                    or Decimal(case["after"]["held_damaged_quantity"]) != damaged
                    or Decimal(case["after"]["booth_custody_quantity"]) != expected
                ):
                    raise ValueError("Closing count must preserve expected custody and retain damage and variance links")
            if case["after"]["booth_status"] != rules["count_booth_states"][before["booth_status"]]:
                raise ValueError("Closing count must enter closing_in_progress")
            counts[result["id"]] = result
        if op in {"recordBoothClosingCount", "recordBoothRemittance"}:
            purpose, id_field = (
                ("booth_count_sheet", "count_id") if op == "recordBoothClosingCount"
                else ("booth_remittance_proof", "remittance_id")
            )
            material = {key: value for key, value in body.items() if key not in {"expected_booth_version", "evidence"}}
            material.update(request["path"], **{id_field: result["id"]})
            snapshot = closeout_snapshot(purpose, result, material, target_id=result["booth_id"])
            if result["snapshot"] != snapshot or result["evidence"] != body["evidence"]:
                raise ValueError("Close-out paper evidence must bind exact immutable material")
            bindings[snapshot["sha256"]] = (
                request["path"]["chapter_id"], before["actor_id"], snapshot, body["evidence"], None,
                result["evidence_confirmation_id"],
            )
        if op in rules["return_states"]:
            material = result["material"]
            snapshot = closeout_snapshot("booth_return_acknowledgment", result, material)
            if (
                result["status"] != rules["return_states"][op][before["return_status"]]
                or snapshot != result["snapshot"]
                or result["id"] != material["return_id"]
                or result["booth_id"] != material["booth_id"]
                or request["path"]["booth_id"] != result["booth_id"]
                or any(
                    Decimal(line["quantity"]) <= 0
                    or sum(Decimal(part["quantity"]) for part in line["ranges"]) != Decimal(line["quantity"])
                    or any(part["stock_lot_id"] != line["lot_id"] for part in line["ranges"])
                    for line in material["lines"]
                )
            ):
                raise ValueError("Return must preserve exact lot/ranges and signed material")
            if op == "prepareBoothReturn":
                count = counts[body["count_id"]]
                if (
                    count["booth_id"] != result["booth_id"]
                    or any(material[key] != body[key] for key in ("count_id", "stockroom_receiver_id", "lines"))
                    or any(
                        sum(Decimal(line["quantity"]) for line in material["lines"] if line["variant_id"] == variant)
                        > sum(Decimal(line["usable_quantity"]) for line in count["lines"] if line["variant_id"] == variant)
                        for variant in {line["variant_id"] for line in material["lines"]}
                    )
                ):
                    raise ValueError("Return preparation must use verified usable quantities from the bound count")
            if op == "matchBoothReturnAcknowledgment":
                ack = result["acknowledgment"]
                if (
                    return_states[result["id"]]["material"] != material
                    or any(ack[key] != body[key] for key in ("snapshot", "recipient_id", "acknowledged_at", "bytes"))
                    or ack["recipient_id"] != material["stockroom_receiver_id"]
                ):
                    raise ValueError("Return acknowledgment must match the prepared material and stockroom receiver")
                ack_modes.add(body["mode"])
                bindings[snapshot["sha256"]] = (
                    material["chapter_id"], ack["matched_by"], snapshot, ack["bytes"], ack, ack["acknowledgment_id"],
                )
            if op == "postBoothReturn":
                matched = return_states[result["id"]]
                if any(matched[key] != result[key] for key in ("material", "snapshot", "acknowledgment")):
                    raise ValueError("Return posting must use the committed acknowledgment")
                check_return_movement(case)
                matched_returns[result["id"]] = matched
            return_states[result["id"]] = result
        if op in {"recordBoothCloseoutReview", "listBoothRemittances"}:
            summary = result["reconciliation"] if op == "recordBoothCloseoutReview" else response["body"]["reconciliation"]
            check_cash_reconciliation(summary)
            if op == "recordBoothCloseoutReview":
                if (
                    summary["actual_counted_cash_php"] != body["actual_counted_cash_php"]
                    or result["reviewed_booth_version"] != body["expected_booth_version"]
                    or result["reviewed_by"] != before["actor_id"]
                ):
                    raise ValueError("Close-out review must retain the count, revision and independent actor")
                reviews[result["booth_id"]] = result
        if op in {"findBoothOperationByKey", "readBoothOperation"}:
            original = results[result["action_key"]]
            if (
                original["operationId"] != result["operation_name"]
                or original["response"]["body"]["data"] != result["result"]
                or int(original["response"]["status"]) != result["status_code"]
            ):
                raise ValueError("Close-out receipt must recover the original committed snapshot")
    if ack_modes != {"canvas_signature", "signed_paper_scan"}:
        raise ValueError("Both signed return acknowledgment modes must be worked")
    inventory_ids = set()
    for case in examples["participant_cases"]:
        if not case["name"].startswith("stage4-04-"):
            continue
        supplied, output = case["input"], case["output"]
        if case["participantId"] == "checkEvidenceBinding":
            chapter, actor, snapshot, evidence, ack, confirmation = bindings.pop(supplied["snapshot"]["sha256"])
            if supplied != {
                "chapter_id": chapter, "actor_id": actor, "snapshot": snapshot,
                "required_bytes": evidence, "acknowledgment": ack,
            } or output != {"outcome": "ready", "binding": evidence, "snapshot": snapshot, "acknowledgment_id": confirmation}:
                raise ValueError("Close-out participant evidence differs from the committed binding")
        elif case["participantId"] == "prepareBoothReturnInventory":
            matched = matched_returns[output["return_id"]]
            if (
                supplied != {"booth_id": matched["booth_id"], "return_record": matched}
                or output["booth_id"] != matched["booth_id"]
                or [movement["line"] for movement in output["movements"]] != matched["material"]["lines"]
                or output["return_id"] in inventory_ids
            ):
                raise ValueError("Internal return posting must restore the exact signed ranges once")
            inventory_ids.add(output["return_id"])
    if bindings or inventory_ids != matched_returns.keys():
        raise ValueError("Missing close-out evidence binding or stock movement")


ADJ_POST_OPERATIONS = {
    "postAdj": "post_adjustment",
    "postAdjReplacementHandover": "post_replacement",
    "recordAdjQuarantineDisposition": "dispose_quarantine",
}


def check_adj_route(adj, rules, policy):
    route = adj["approval_route"]
    approvals = {item["slot"]: item for item in route["approvals"]}
    if len(approvals) != len(route["approvals"]):
        raise ValueError("Duplicate ADJ approval slot")
    actors = {slot: item["actor"]["user_id"] for slot, item in approvals.items()}
    preparer = adj["prepared_by"]["user_id"]
    variance = adj["adj_kind"] in rules["variance"]["kinds"]
    blocked = {preparer} | (set(adj["affected_custodian_user_ids"]) if variance else set())
    if blocked & set(actors.values()):
        raise ValueError("independence_required")

    if variance:
        required = set(rules["variance"]["slots"])
        overlap = required <= actors.keys() and len({actors[slot] for slot in required}) == 1
        fallback = rules["variance"]["overlap_slot"]
        if overlap:
            required.add(fallback)
            if actors.get(fallback) == actors["chapter_head"]:
                raise ValueError("GOV-06 fallback must be a distinct person")
        if any(approvals[slot]["duty"] != slot.upper() for slot in actors.keys() & {"chapter_head", "finance"}):
            raise ValueError("Incorrect GOV-06 slot duty")
    else:
        required = {"ordinary_claim"}
        if adj["adj_kind"] in rules["ordinary_claim"]["finance_required_for"]:
            required.add("claim_finance")
        if "claim_finance" in approvals and (
            approvals["claim_finance"]["duty"] != "FINANCE"
            or actors["claim_finance"] == actors.get("ordinary_claim")
        ):
            raise ValueError("Finance claim approval requires distinct Finance authority")

    authority = {item["slot"]: item for item in route["slot_authority"]}
    if set(authority) != required or len(authority) != len(route["slot_authority"]):
        raise ValueError("ADJ slot authority must cover the required approval route")
    fixed_duties = {"chapter_head": ["CHAPTER_HEAD"], "finance": ["FINANCE"], "claim_finance": ["FINANCE"]}
    fixed_duties.update(ordinary_claim=policy["ordinary_claim_approving_duties"],
                        independent_co_approver=policy["variance_fallback_approving_duties"])
    if any(
        set(item["allowed_duties"]) != set(fixed_duties[slot])
        or item["approved_alternate_permitted"] != (slot == "independent_co_approver")
        for slot, item in authority.items()
    ):
        raise ValueError("ADJ slot authority differs from the effective policy")
    for slot, review in approvals.items():
        grant = review["alternate_authorization_id"]
        if slot not in authority or (
            grant is None and review["duty"] not in authority[slot]["allowed_duties"]
        ) or (grant is not None and not authority[slot]["approved_alternate_permitted"]):
            raise ValueError("ADJ approval requires eligible policy duty or an approved alternate grant")
    remaining = required - actors.keys()
    if adj["status"] in {"approved", "resolved", "posted_pending_followup"} and remaining:
        raise ValueError("dual_approval_incomplete" if variance else "Incomplete claim approval")
    if (
        actors.keys() - required
        or set(route["required_slots"]) != required
        or set(route["remaining_slots"]) != remaining
        or route["requires_independent_co_approver"] != ("independent_co_approver" in required)
        or any(item["material_version"] != adj["material_version"] for item in approvals.values())
    ):
        raise ValueError("ADJ approval route differs from current material and outstanding slots")


def check_adj_claim_limit(lines, facts):
    ids = [line["source_line_id"] for line in lines]
    if len(ids) != len(set(ids)):
        raise ValueError("Duplicate original source line")
    limits = facts.get("source_quantities")
    if limits is None or set(ids) != limits.keys():
        raise ValueError("ADJ claim limit facts must cover every selected source line")
    if not facts["within_return_window"]:
        raise ValueError("return_window_expired")
    if any(
        Decimal(line["claimed_quantity"]) + Decimal(limits[line["source_line_id"]]["prior_active_claim_quantity"])
        > Decimal(limits[line["source_line_id"]]["original_actual_quantity"])
        for line in lines
    ):
        raise ValueError("claim_quantity_exceeds_original")


def check_adj_inspection(adj):
    inspection = adj["inspection"]
    expected = {line["source_line_id"]: Decimal(line["claimed_quantity"]) for line in adj["lines"]}
    actual = {
        line["source_line_id"]: sum(Decimal(line[field]) for field in (
            "resalable_quantity", "unsalable_nondefective_quantity", "defective_quantity"
        ))
        for line in inspection["lines"]
    }
    if len(actual) != len(inspection["lines"]) or actual != expected:
        raise ValueError("ADJ inspection split must equal each claimed quantity")


def check_adj_claim_post(adj, facts):
    lines = adj["inspection"]["lines"]
    usable = sum(Decimal(line["resalable_quantity"]) for line in lines)
    quarantine = sum(Decimal(line[field]) for line in lines for field in (
        "unsalable_nondefective_quantity", "defective_quantity"
    ))
    if (
        Decimal(facts["stockroom_usable_delta"]) != usable
        or Decimal(facts["quarantine_delta"]) != quarantine
        or Decimal(facts["replacement_delta"]) != 0
        or adj["followups"]["quarantine_pending"] != (quarantine > 0)
    ):
        raise ValueError("ADJ claim posting differs from explicit inspection or posts replacement prematurely")


def check_adj_replacement_post(adj, facts):
    if Decimal(adj["buyer_balance_due_php"]) > 0 and not facts["additional_payment_verified"]:
        raise ValueError("additional_payment_unverified")
    handover = adj["replacement_handover"]
    if (
        facts["active_hold"] or not facts["sale_eligible"]
        or handover["status"] != "posted" or handover["acknowledgment"] is None
        or Decimal(facts["replacement_delta"]) != sum(Decimal(line["quantity"]) for line in handover["material"]["lines"])
        or adj["followups"]["replacement_pending"]
    ):
        raise ValueError("Replacement posting requires eligible stock and the exact signed handover")


def check_adj_case(case, before, rules, policy):
    name, operation = case["name"], case["operationId"]
    request = case["request"]["body"]
    response = case["response"]
    facts = case.get("facts", {})
    if not response["status"].startswith("2"):
        code = response["body"]["error"]["code"]
        if code in {"claim_quantity_exceeds_original", "return_window_expired"}:
            try:
                check_adj_claim_limit(request["lines"], facts)
            except ValueError as error:
                if str(error) == code:
                    return
            raise ValueError(f"{name}: claim rejection must match source facts")
        if code == "independence_required" and case["actor_id"] not in {
            before["prepared_by"]["user_id"], *before["affected_custodian_user_ids"]
        }:
            raise ValueError(f"{name}: independence rejection requires an excluded actor")
        if code == "dual_approval_incomplete" and not before["approval_route"]["remaining_slots"]:
            raise ValueError(f"{name}: incomplete approval example has all slots filled")
        if code == "additional_payment_unverified":
            handover = before["replacement_handover"]
            material = handover["material"]
            canonical = json.dumps(material, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")
            snapshot = handover["snapshot"]
            if (
                Decimal(before["buyer_balance_due_php"]) <= 0 or facts["additional_payment_verified"]
                or not facts["previously_verified_payment_became_ineligible"]
                or before["financial_resolution_id"] is None or handover["status"] != "matched"
                or before["version"] != request["expected_version"] or handover["id"] != request["handover_id"]
                or handover["acknowledgment"]["acknowledgment_id"] != request["acknowledgment_id"]
                or handover["acknowledgment"]["snapshot"] != snapshot
                or material["adj_id"] != before["id"] or material["adj_reference"] != before["reference_number"]
                or material["adj_material_version"] != before["material_version"]
                or snapshot["target"]["record_id"] != handover["id"]
                or snapshot["sha256"] != hashlib.sha256(canonical).hexdigest()
            ):
                raise ValueError(f"{name}: payment recheck must reject an otherwise valid matched handover")

        return

    adj = response["body"]["data"]
    transition = rules["operations"][operation]
    if adj["status"] not in transition["to_statuses"]:
        raise ValueError(f"{name}: ADJ output state diverges from transition table")
    if before is not None:
        if (
            before["status"] not in transition["from_statuses"]
            or adj["id"] != before["id"]
            or request["expected_version"] != before["version"]
            or adj["version"] <= before["version"]
            or (before["reference_number"] and adj["reference_number"] != before["reference_number"])
            or (operation not in ADJ_POST_OPERATIONS and adj["movement_ids"] != before["movement_ids"])
        ):
            raise ValueError(f"{name}: ADJ transition, reference allocation, version or movement mismatch")
    if operation == "submitAdj" and (
        not adj["reference_number"]
        or adj["status"] != ("pending_inspection" if "inspection" in adj else "pending_recount")
    ):
        raise ValueError(f"{name}: submission needs an ADJ number and the branch-specific gate")
    check_adj_route(adj, rules, policy)
    if operation in {"createAdj", "replaceAdj", "submitAdj"} and "inspection" in adj:
        check_adj_claim_limit(adj["lines"], facts)
    if operation == "recordAdjInspection":
        check_adj_inspection(adj)
        if any(request[key] != adj["inspection"][key] for key in ("lines", "evidence")):
            raise ValueError(f"{name}: inspection differs from recorded evidence or quantities")
    if operation == "recordAdjRecount":
        recount = adj["recount"]
        if (
            case["actor_id"] in {adj["prepared_by"]["user_id"], *adj["affected_custodian_user_ids"]}
            or recount["actor"]["user_id"] != case["actor_id"]
            or any(request[key] != recount[key] for key in ("lines", "evidence"))
            or sorted(line["source_line_id"] for line in recount["lines"])
            != sorted(line["source_line_id"] for line in adj["lines"])
        ):
            raise ValueError(f"{name}: recount must independently cover the original count and signed evidence")
    if operation == "approveAdj":
        review = adj["approval_route"]["approvals"][-1]
        verified = adj.get("inspection", adj.get("recount"))
        if (
            review["slot"] != request["slot"]
            or review["actor"]["user_id"] != case["actor_id"]
            or verified is None or verified["material_version"] != adj["material_version"]
        ):
            raise ValueError(f"{name}: approval requires current inspection or recount and the requested slot")
    if operation == "reviseAdj" and (
        adj["material_version"] <= before["material_version"]
        or adj.get("inspection", adj.get("recount")) is not None
        or adj["approval_route"]["approvals"]
    ):
        raise ValueError(f"{name}: revised material requires fresh verification and approval")
    if operation == "postAdj" and (
        before["approval_route"]["remaining_slots"]
        or adj.get("inspection", adj.get("recount")) is None
        or adj["posted_at"] is None
    ):
        raise ValueError(f"{name}: ADJ posting requires current verification and completed approval")
    if operation == "postAdj" and "inspection" in adj:
        check_adj_claim_post(adj, facts)
    if operation == "postAdj" and "recount" in adj:
        recounted = {line["source_line_id"]: Decimal(line["recounted_quantity"]) for line in adj["recount"]["lines"]}
        if Decimal(facts["approved_variance_delta"]) != sum(
            recounted[line["source_line_id"]] - Decimal(line["expected_quantity"]) for line in adj["lines"]
        ):
            raise ValueError(f"{name}: signed variance correction differs from recount")
    if operation == "prepareAdjReplacementHandover":
        handover = adj["replacement_handover"]
        material = handover["material"]
        entitlement = {line["source_line_id"]: line for line in before["replacement_entitlement"]}
        selected = {}
        if not before["followups"]["replacement_pending"] or not entitlement:
            raise ValueError(f"{name}: replacement requires an open approved entitlement")
        for line in request["lines"]:
            expected = entitlement.get(line["source_line_id"])
            if expected is None or any(expected[key] != line[key] for key in ("variant_id", "unit_value_php")):
                raise ValueError(f"{name}: replacement line differs from entitlement")
            line_id = line["source_line_id"]
            selected[line_id] = selected.get(line_id, Decimal("0")) + Decimal(line["quantity"])
        if (
            material["adj_id"] != adj["id"] or material["adj_reference"] != adj["reference_number"]
            or material["adj_material_version"] != adj["material_version"]
            or material["recipient_id"] != request["recipient_id"]
            or material["recipient_id"] != facts["authorized_recipient_id"]
            or material["lines"] != request["lines"]
            or any(amount != Decimal(entitlement[key]["quantity"]) for key, amount in selected.items())
            or selected.keys() != entitlement.keys()
            or handover["status"] != "prepared" or handover["acknowledgment"] is not None
        ):
            raise ValueError(f"{name}: replacement preparation must bind the authorized recipient and exact entitlement")
    if operation == "matchAdjReplacementAcknowledgment":
        handover = adj["replacement_handover"]
        if (
            before["replacement_handover"]["status"] != "prepared"
            or any(handover[key] != before["replacement_handover"][key] for key in ("id", "material", "snapshot"))
            or handover["id"] != request["handover_id"] or handover["mode"] != request["mode"]
            or handover["snapshot"] != request["snapshot"]
            or handover["material"]["recipient_id"] != request["recipient_id"]
            or any(handover["acknowledgment"][key] != request[key] for key in (
                "recipient_id", "snapshot", "bytes", "acknowledged_at"
            ))
        ):
            raise ValueError(f"{name}: replacement evidence does not bind the prepared material")
    if operation == "postAdjReplacementHandover":
        check_adj_replacement_post(adj, facts)
        handover, matched = adj["replacement_handover"], before["replacement_handover"]
        if (
            matched["status"] != "matched" or request["handover_id"] != matched["id"]
            or request["acknowledgment_id"] != matched["acknowledgment"]["acknowledgment_id"]
            or any(handover[key] != matched[key] for key in ("id", "material", "snapshot", "mode", "acknowledgment"))
        ):
            raise ValueError(f"{name}: posted replacement differs from matched material")

    if operation == "recordAdjQuarantineDisposition":
        disposition = adj["quarantine_dispositions"][-1]
        if (
            disposition["authorized_by"]["user_id"] != case["actor_id"]
            or case["actor_id"] in {adj["prepared_by"]["user_id"], *adj["affected_custodian_user_ids"]}
            or any(disposition[key] != request[key] for key in ("stock_lot_id", "quantity", "disposition", "reason", "evidence"))
            or Decimal(facts["quarantine_before"]) - Decimal(facts["quarantine_after"]) != Decimal(disposition["quantity"])
            or adj["followups"]["quarantine_pending"] != (Decimal(facts["quarantine_after"]) > 0)
        ):
            raise ValueError(f"{name}: quarantine disposition is not independently bound to the signed quantity")
    if adj["posted_at"] is not None and (
        (adj["status"] == "posted_pending_followup") != any(adj["followups"].values())
    ):
        raise ValueError(f"{name}: ADJ cannot close with open follow-ups")



def check_financial_action(case, prior, transitions, policy, http_cases):
    operation = case["operationId"]
    body = case["request"]["body"]
    result = case["response"]["body"]["data"]
    rule = transitions[operation]
    if (prior and prior["status"]) not in rule["from"] or result["status"] not in rule["to"]:
        raise ValueError("invalid_transition")
    financial = "resolution_mode" in result
    immutable = ("source_kind", "resolution_mode", "amount_php", "so_id", "booth_id") if financial else (
        "kind", "quarantine_lot_id", "repf_id", "po_id",
    )
    if prior:
        resource_id = case["request"]["path"].get("resolution_id", case["request"]["path"].get("followup_id"))
        if (
            prior["id"] != result["id"] or result["id"] != resource_id
            or body["expected_version"] != prior["version"] or result["version"] != prior["version"] + 1
            or any(result[key] != prior[key] for key in (
                "chapter_id", "material_version", "prepared_by", "adj_id", "obligation_id", "reason", *immutable,
            ))
        ):
            raise ValueError("Action must update the expected record version once")
    elif (
        result["version"] != 1 or result["prepared_by"] != case["actor_id"]
        or any(result[key] != value for key, value in body.items())
    ):
        raise ValueError("Creation must preserve the requested material and identify its preparer")
    if operation in {"approveFinancialResolution", "rejectFinancialResolution"}:
        if prior["prepared_by"] == case["actor_id"]:
            raise ValueError("independence_required")
        if operation == "approveFinancialResolution" and result["approved_by"] != case["actor_id"]:
            raise ValueError("Approval must record its independent Finance actor")
        if operation == "rejectFinancialResolution" and result["rejection_reason"] != body["reason"]:
            raise ValueError("Rejection must retain the required reason")
    if operation in {"executeFinancialResolution", "collectUnequalExchangePayment"}:
        if any(result[key] != prior[key] for key in (
            "approved_by", "approved_at", "source_kind", "resolution_mode", "amount_php",
        )) or result["executed_by"] != case["actor_id"]:
            raise ValueError("Execution must preserve the approved intent")
    facts = case.get("financial_facts", {})
    if operation == "executeFinancialResolution" and result["refund"]:
        refund = result["refund"]
        material = refund["material"]
        if (
            refund["refund_execution_proof"] != body.get("refund_execution_proof")
            or material != {"resolution_id": result["id"], "amount_php": result["amount_php"],
                            **{key: body[key] for key in ("disbursement_source", "disbursement_channel", "booth_id", "disbursed_at")}}
        ):
            raise ValueError("Refund execution requires proof of the actual disbursement")
        if Decimal(material["amount_php"]) > Decimal(facts["unconsumed_credit_php"]):
            raise ValueError("refund_exceeds_unconsumed_credit")
        if not facts["original_or_ids"] or facts["original_or_ids"] != facts["resulting_original_or_ids"]:
            raise ValueError("Original OR history must survive the refund")
        if material["disbursement_source"] not in policy["allowed_refund_disbursement_sources"]:
            raise ValueError("Refund disbursement source is disabled by policy")
        if material["disbursement_source"] == "booth_cash":
            reconciliation = http_cases[facts["reconciliation_case"]]
            summary = reconciliation["response"]["body"]["reconciliation"]
            if (
                not policy["allow_booth_cash_refunds"]
                or material["disbursement_channel"] != "cash"
                or material["booth_id"] != result["booth_id"]
                or facts["booth_status"] not in {"trading", "closing_in_progress"}
                or Decimal(material["amount_php"]) > min(
                    Decimal(policy["max_booth_cash_refund_php"]), Decimal(facts["open_booth_cash_php"])
                )
                or reconciliation["request"]["path"]["booth_id"] != material["booth_id"]
                or summary["executed_booth_cash_refunds_php"] != material["amount_php"]
            ):
                raise ValueError("Booth refund must be allowed, funded and counted once on its open booth")
            check_cash_reconciliation(summary)
    if operation == "executeFinancialResolution" and result["credit"]:
        if result["credit"]["target_so_id"] != body["target_so_id"]:
            raise ValueError("Credit reapplication must identify its committed target allocation")
    if operation == "collectUnequalExchangePayment":
        adj = http_cases[facts["adj_case"]]["before"]
        if (
            not facts["actual_payment_verified"] or not result["payment"]
            or adj["id"] != result["adj_id"] or adj["adj_kind"] != "claim_unequal_exchange"
            or body["amount_php"] != result["amount_php"] or body["amount_php"] != adj["buyer_balance_due_php"]
        ):
            raise ValueError("additional_payment_unverified")
        key = [body["payment_account_id"], body["channel_transaction_reference"]]
        if body["channel"] == "gcash" and key in facts["prior_global_references"]:
            raise ValueError("duplicate_payment_reference")
    if operation == "recordSupplierFollowupContact":
        if result["status"] != body["status"] or result["last_contact"] != body["notes"]:
            raise ValueError("Supplier contact result must preserve recorded status and notes")
    if operation == "resolveSupplierFollowup":
        resolution = result["resolution"]
        material = resolution["material"]
        if (
            resolution["resolved_by"] != case["actor_id"]
            or resolution["supplier_followup_evidence"] != body["supplier_followup_evidence"]
            or material["followup_id"] != result["id"]
            or any(material[key] != result[key] for key in (
                "kind", "adj_id", "quarantine_lot_id", "obligation_id", "repf_id", "po_id",
            ))
            or any(material[key] != body[key] for key in ("disposition", "rm_id", "reason"))
            or any(material[key] != facts["live_" + key] for key in ("disposition", "repf_id", "po_id", "rm_id"))
        ):
            raise ValueError("supplier_followup_pending")


def check_unequal_exchange_handover(case, http_cases):
    financial = http_cases[case["financial_case"]]["response"]["body"]["data"]
    adj = http_cases[case["adj_case"]]["before"]
    if (
        adj["id"] != financial["adj_id"] or adj["adj_kind"] != "claim_unequal_exchange"
        or financial["resolution_mode"] != "additional_payment_collection"
        or Decimal(adj["buyer_balance_due_php"]) <= 0
        or adj["buyer_balance_due_php"] != financial["amount_php"]
    ):
        raise ValueError("Payment must match the approved unequal-exchange balance")
    allowed = financial["status"] == "executed" and bool(financial["payment"])
    if case["prepare_allowed"] != allowed or case["post_allowed"] != allowed:
        raise ValueError("additional_payment_unverified")


def check_financial_settlement(case, http_cases):
    def record(name):
        return http_cases[name]["response"]["body"]["data"]

    settlement = case["result"]
    obligation_id = settlement["obligation_id"]
    financial = record(case["financial_case"])
    candidate = next(item for item in record(case["obligation_candidate_case"]) if item["obligation_id"] == obligation_id)
    commitment_required = candidate["kind"] == "funded_so_cancellation" and bool(candidate["repf_id"] or candidate["po_id"])
    suppliers = [record(name) for name in case["supplier_cases"]]
    if (
        financial["obligation_id"] != obligation_id
        or financial["chapter_id"] != candidate["chapter_id"]
        or financial["so_id"] != candidate["so_id"]
        or financial["amount_php"] != candidate["amount_php"]
        or any(
            followup["obligation_id"] != obligation_id or followup["chapter_id"] != financial["chapter_id"]
            or followup["kind"] != "funded_cancellation_commitment"
            or any(followup[key] != candidate[key] for key in ("repf_id", "po_id") if candidate[key] is not None)
            for followup in suppliers
        )
    ):
        raise ValueError("Settlement actions must all link to the same obligation")
    cleared = (
        financial["status"] == "executed"
        and all(followup["status"] == "resolved" for followup in suppliers)
        and (not commitment_required or bool(suppliers))
    )
    expected = ("resolved", False) if cleared else ("pending_stage4_resolution", True)
    if (settlement["status"], settlement["blocks_so_closure"]) != expected:
        raise ValueError("Money and every supplier commitment must settle before closure")


def check_financial_participant(case, http):
    record = http["response"]["body"]["data"]
    supplied, output = case["input"], case["output"]
    participant = case["participantId"]
    if supplied["chapter_id"] != record["chapter_id"]:
        raise ValueError("Participant calls must bind the committed chapter")
    if participant == "adjustPaymentCoverageForRefund":
        prior_credit = Decimal(http["financial_facts"]["unconsumed_credit_php"])
        amount = Decimal(record["amount_php"])
        if (
            supplied["resolution_id"] != record["id"] or supplied["amount_php"] != record["amount_php"]
            or Decimal(output["remaining_unconsumed_credit_php"]) != prior_credit - amount
        ):
            raise ValueError("Refund must reduce unconsumed coverage exactly once")
    elif participant == "checkAndLinkSupplierCommitment":
        if supplied["material"] != record["resolution"]["material"]:
            raise ValueError("Supplier participant must verify the committed disposition")
    else:
        refund = record.get("refund")
        purpose = "refund_execution_proof" if refund else "supplier_followup_evidence"
        evidence = refund or record["resolution"]
        canonical = json.dumps(evidence["material"], ensure_ascii=False, sort_keys=True, separators=(",", ":"))
        snapshot = {
            "target": {"purpose": purpose, "record_id": record["id"]},
            "material_version": record["material_version"],
            "sha256": hashlib.sha256(canonical.encode("utf-8")).hexdigest(),
        }
        if (
            supplied["actor_id"] != http["actor_id"] or supplied["snapshot"] != snapshot
            or supplied["acknowledgment"] is not None or supplied["required_bytes"] != evidence[purpose]
            or output["snapshot"] != snapshot or output["binding"] != evidence[purpose] or output["outcome"] != "ready"
        ):
            raise ValueError("Signed evidence must bind the immutable execution or disposition material")


REPORTS = ("Finance", "Booths", "Control")
REPORT_PATH = "/api/v1/chapters/{chapter_id}/reports/"


def check_report_dates(query):
    start = date.fromisoformat(query["date_from"])
    end = date.fromisoformat(query["date_to"])
    if not 0 <= (end - start).days < 366:
        raise ValueError("Report date range must cover 1 to 366 inclusive dates")


def business_date(instant):
    return datetime.fromisoformat(instant).astimezone(timezone(timedelta(hours=8))).date().isoformat()


def check_booth_report(report):
    chapter_gross = dict.fromkeys(("live_sales_php", "manual_sales_php", "gross_sales_php"), Decimal(0))
    sale_ids = set()
    for booth in report["booths"]:
        sale_totals = dict.fromkeys(("live", "manual_outage"), Decimal(0))
        for sale in booth["sales"]:
            if sale["id"] in sale_ids or sale["original_sold_at"] > sale["entered_at"]:
                raise ValueError("Booth report duplicated a sale or placed its entry before occurrence")
            sale_ids.add(sale["id"])
            day = business_date(sale["original_sold_at"])
            if report["date_from"] <= day <= report["date_to"]:
                sale_totals[sale["entry_mode"]] += Decimal(sale["total_php"])
        expected = {
            "live_sales_php": sale_totals["live"],
            "manual_sales_php": sale_totals["manual_outage"],
            "gross_sales_php": sum(sale_totals.values()),
        }
        if any(Decimal(booth["sales_totals"][key]) != total for key, total in expected.items()):
            raise ValueError("Booth sales revenue must total verified in-range sales, excluding float and custody")
        if booth["closure_ready"] != (not booth["closure_blockers"]):
            raise ValueError("Booth readiness disagrees with closure blockers")
        if booth["cash_reconciliation"] is not None:
            check_cash_reconciliation(booth["cash_reconciliation"])
        for key, total in expected.items():
            chapter_gross[key] += total
    return chapter_gross


def check_report_print(html):
    if re.search(r"<\\s*(img|script|iframe|object|embed)\\b|(?:https?://|/)(?:[^\\s<>]*?/)?(?:evidence|storage)(?:/|[?])", html, re.I):
        raise ValueError("Printable report exposes a raw evidence URL, signature image or executable content")


def require_print_values(html, *values):
    if any(escape(str(value)) not in html for value in values):
        raise ValueError("Printable worked report omits corresponding JSON values")


def check_finance_report(report, query):
    resolutions = {record["id"]: record for record in report["financial_resolutions"]}
    order_ids = {order["so_id"] for order in report["orders"]}
    for obligation in report["financial_obligations"]:
        if obligation["so_id"] not in order_ids:
            raise ValueError("Finance report obligation falls outside the selected SO cohort")
        if obligation["status"] == "resolved" and (
            obligation["financial_resolution_id"] not in resolutions
            or resolutions[obligation["financial_resolution_id"]]["status"] != "executed"
        ):
            raise ValueError("Resolved obligation requires an executed resolution")
    for record in resolutions.values():
        if record["so_id"] is not None and record["so_id"] not in order_ids:
            raise ValueError("Finance report resolution falls outside the selected SO cohort")
        coverage = record["refund_coverage_adjustment"]
        if coverage is not None and coverage["adjusted_amount_php"] != record["amount_php"]:
            raise ValueError("Refund amount differs from posted coverage adjustment")

    receipts = [
        receipt for order in report["orders"] for receipt in order["verified_official_receipts"]
        if query["date_from"] <= business_date(receipt["actual_received_at"]) <= query["date_to"]
        and receipt["channel"] == query.get("channel", receipt["channel"])
        and receipt["payment_account_id"] == query.get("payment_account_id", receipt["payment_account_id"])
    ]
    collected = sum(Decimal(receipt["amount_php"]) for receipt in receipts)
    for group in ("collections_by_channel", "collections_by_payment_account"):
        if collected != sum(Decimal(row["collected_php"]) for row in report[group]):
            raise ValueError("Track 1 collection totals differ from the selected verified OR set")


def check_reporting_examples(document, http_cases):
    paths = document["paths"]
    route_by_operation = {item["get"]["operationId"]: path for path, item in paths.items() if "get" in item}
    print_html = {}
    for report in REPORTS:
        data = paths[REPORT_PATH + report.lower()]["get"]
        printed = paths[REPORT_PATH + report.lower() + "/print"]["get"]
        selectors = [
            [param for param in operation["parameters"] if not param["$ref"].endswith(("/PageLimit", "/SnapshotCursor"))]
            for operation in (data, printed)
        ]
        if selectors[0] != selectors[1] or data["x-required-action"] != printed["x-required-action"]:
            raise ValueError(f"{report} JSON and print selectors or authorization differ")
        headers = printed["responses"]["200"]["headers"]
        for name, component in (("Cache-Control", "NoStore"), ("Content-Security-Policy", "PrintCsp"),
                                ("X-Content-Type-Options", "NoSniff")):
            if headers.get(name) != {"$ref": f"#/components/headers/{component}"}:
                raise ValueError(f"{report} print missing {component}")
        if set(printed["responses"]["200"]["content"]) != {"text/html"}:
            raise ValueError(f"{report} print must serve HTML only")
        json_case = http_cases[f"stage4-07-{report.lower()}-json"]
        print_case = http_cases[f"stage4-07-{report.lower()}-print"]
        query = json_case["request"]["query"]
        check_report_dates(query)
        if query != print_case["request"]["query"]:
            raise ValueError(f"{report} worked JSON and print filters differ")
        html = print_case["response"]["body"]
        check_report_print(html)
        payload = json_case["response"]["body"]
        scope = payload["metadata"]["filters"] if report == "Control" else payload
        metadata = payload.get("metadata", payload)
        require_print_values(html, query["date_from"], query["date_to"], metadata["chapter_id"],
                             metadata["generated_at"], "Asia/Manila", "PHP")
        if any(scope[key] != query[key] for key in ("date_from", "date_to")):
            raise ValueError(f"{report} JSON response echoes the wrong date range")
        print_html[report] = html

    booths = http_cases["stage4-07-booths-json"]["response"]["body"]
    finance = http_cases["stage4-07-finance-json"]["response"]["body"]
    if {k: Decimal(v) for k, v in finance["booth_sales_totals"].items()} != check_booth_report(booths):
        raise ValueError("Chapter booth revenue must reconcile to the same Booths report cohort")

    finance_case = http_cases["stage4-07-finance-json"]
    check_finance_report(finance, finance_case["request"]["query"])
    for resolution in finance["financial_resolutions"]:
        require_print_values(print_html["Finance"], resolution["status"], resolution["amount_php"])
    for obligation in finance["financial_obligations"]:
        require_print_values(print_html["Finance"], obligation["obligation_id"], obligation["status"])
    for booth in booths["booths"]:
        for sale in booth["sales"]:
            require_print_values(print_html["Booths"], sale["receipt_reference"], sale["original_sold_at"], sale["entered_at"])
        for remittance in booth["verified_remittances"]:
            require_print_values(print_html["Booths"], f'{remittance["channel"]} remittance PHP {remittance["amount_php"]}')
    control = http_cases["stage4-07-control-json"]["response"]["body"]
    for approval in control["gov06_approvals"]:
        require_print_values(print_html["Control"], approval["actor_id"], approval["approved_at"])
    for ipc in control["ipc_count_history"]:
        require_print_values(print_html["Control"], ipc["reference"])

    alerts = document["x-stage4-officer-alerts"]
    seen = set()
    for case in http_cases.values():
        if case["operationId"] != "listOfficerAlerts" or case["response"]["status"] != "200":
            continue
        response = case["response"]["body"]
        query = case["request"].get("query", {})
        keys = set()
        for alert in response["data"]:
            category = alert["alert_type"]
            duty = alert["responsible_duty"]
            if duty not in response["caller_matched_duties"] or duty != query.get("responsible_duty", duty):
                raise ValueError("Officer alert exceeds caller_matched_duties or requested duty")
            if category != query.get("alert_type", category):
                raise ValueError("Officer alert exceeds requested type")
            key = f"{category}:{alert['record_kind']}:{alert['record_id']}"
            if alert["alert_key"] != key or key in keys:
                raise ValueError("Officer alerts require one stable key per category and subject")
            keys.add(key)
            if category in alerts:
                rule = alerts[category]
                if alert["record_kind"] != rule["record_kind"] or duty not in rule["responsible_duties"]:
                    raise ValueError("Stage 4 officer alert violates its subject/duty rule")
                subject_route = route_by_operation[rule["read_operation"]].replace("{chapter_id}", case["request"]["path"]["chapter_id"])
                subject_target = re.sub(r"\{[^}]+\}", alert["record_id"], subject_route)
                if alert["target_route_hint"] != subject_target:
                    raise ValueError("Officer alert target is outside its authorized subject route")
                seen.add(category)
    if seen != set(alerts):
        raise ValueError("Every added officer alert requires a worked example")


def validate_notifications(root, agreement, document, operations, http_cases, dereference, invalid_example):
    schema = read_anchor_free_yaml(root / "events.schema.yaml")
    fields = {
        "event_name", "event_id", "committed_at", "chapter_id",
        "resource_kind", "resource_id", "resource_version", "material_version",
    }
    subjects = {
        "booth": "Booth", "booth-sale": "BoothSale", "adj": "Adj",
        "financial-resolution": "FinancialResolution", "supplier-followup": "SupplierFollowup",
    }
    definitions = agreement["definitions"]
    if definitions.keys() != {f"stage4.{kind}.changed.v1" for kind in subjects}:
        raise ValueError("Expected exactly five Stage 4 committed event definitions")
    stage3_events = read_anchor_free_yaml(root.parent / "stage3/events.yaml")
    if agreement["channel_conventions"] != stage3_events["channel_conventions"] or (
        agreement["channel_conventions"]["synthetic_alert_events_allowed"] is not False
    ):
        raise ValueError("Notification channel or synthetic alert policy differs from the inherited contract")
    standard = read_anchor_free_yaml(root.parent / "stage3/events.schema.yaml")
    if schema["$schema"] != Draft202012Validator.META_SCHEMA["$id"]:
        raise ValueError("Notification schemas must use Draft 2020-12")
    Draft202012Validator.check_schema(schema)
    expected_refs = {f"#/$defs/{kind}" for kind in subjects}
    if len(schema["oneOf"]) != len(subjects) or {item["$ref"] for item in schema["oneOf"]} != expected_refs:
        raise ValueError("Event union must contain exactly the five Stage 4 schemas")
    for name in ("uuid_v4", "utc_timestamp", "positive_int32"):
        if schema["$defs"][name] != standard["$defs"][name]:
            raise ValueError(f"Event scalar differs from inherited {name}")

    def canonical_operations(contract):
        return {
            op["operationId"]: (path, method)
            for path, item in contract["paths"].items()
            for method, op in item.items()
            if isinstance(op, dict) and "operationId" in op
        }

    stage4 = canonical_operations(document)
    inherited = {}
    inherited_events = {}
    compatibility = set()
    for stage in (1, 2, 3):
        prior = canonical_operations(read_anchor_free_yaml(root.parent / f"stage{stage}/openapi.yaml"))
        inherited.update(prior)
        registry_path = f"../stage{stage}/events.yaml"
        for event in read_anchor_free_yaml(root / registry_path)["definitions"]:
            inherited_events[event] = registry_path
        compatibility.update(prior.keys() & stage4.keys())
        compatibility.update(
            operation for operation, (path, _) in prior.items()
            if (stage == 1 and (
                path.partition("/{chapter_id}/")[2].split("/")[0] in {"evidence", "internal-rfs"}
                or operation == "postActualIssue"
            )) or operation == "readSalesOrderFinancialSummary"
        )
    methods = inherited | stage4

    def check_refresh(entry, label, *, required=False):
        refresh = entry["refresh_operations"]
        if (required and not refresh) or len(refresh) != len(set(refresh)) or any(
            methods.get(operation, (None, None))[1] != "get" for operation in refresh
        ):
            raise ValueError(f"{label}: refresh_operations must be distinct canonical safe GETs")

    for event, entry in agreement["inherited_events"].items():
        if inherited_events.get(event) != entry["registry"]:
            raise ValueError(f"{event}: missing owning inherited definition")
        check_refresh(entry, event)

    def check_dispositions(dispositions, expected, label):
        if dispositions.keys() != expected:
            raise ValueError(f"{label} disposition mismatch: {sorted(dispositions.keys() ^ expected)}")
        for operation, entry in dispositions.items():
            events = entry["events"]
            if len(events) != len(set(events)) or set(events) - (definitions.keys() | agreement["inherited_events"].keys()):
                raise ValueError(f"{operation}: unknown or duplicate notification event")
            if set(entry.get("co_emissions", {})) - set(events):
                raise ValueError(f"{operation}: undeclared co-emission")
            if methods.get(operation, (None, None))[1] == "get" and events:
                raise ValueError(f"{operation}: a safe GET cannot emit an event")
            if not entry.get("when" if events else "reason"):
                raise ValueError(f"{operation}: missing emission condition or zero-event reason")

    dispositions = agreement["operation_disposition"]
    check_dispositions(dispositions, operations.keys(), "HTTP operation")
    for operation, (_, method) in stage4.items():
        if method != "get" and not dispositions[operation]["events"]:
            raise ValueError(f"{operation}: missing committed mutation events")
    mandatory_co_emissions = {
        "postBoothCheckout": ("stage1.stock-lot.changed.v1", "stage1.internal-rf.changed.v1"),
        "postBoothReturn": ("stage1.stock-lot.changed.v1", "stage1.internal-rf.changed.v1"),
        "recordBoothLiveSale": ("stage4.booth-sale.changed.v1", "stage1.stock-lot.changed.v1"),
        "recordBoothManualSale": ("stage4.booth-sale.changed.v1", "stage1.stock-lot.changed.v1"),
        "postAdj": ("stage1.stock-lot.changed.v1",),
        "executeFinancialResolution": ("stage3.sales-order.changed.v1", "stage3.payment.changed.v1"),
        "resolveSupplierFollowup": ("stage3.sales-order.changed.v1", "stage2.purchase-order.changed.v1"),
    }
    for operation, events in mandatory_co_emissions.items():
        if not all(dispositions[operation].get("co_emissions", {}).get(event) for event in events):
            raise ValueError(f"{operation}: missing required conditional co-emission")
    compatibility_dispositions = agreement["compatibility_disposition"]
    check_dispositions(compatibility_dispositions, compatibility, "Compatibility operation")
    for operation in compatibility & dispositions.keys():
        if compatibility_dispositions[operation] != dispositions[operation]:
            raise ValueError(f"{operation}: conflicting HTTP and compatibility dispositions")
    check_dispositions(agreement["procedure_disposition"], document["x-controlled-procedures"].keys(), "Procedure")
    if set(stage4) & set(agreement["channel_conventions"]["authorization_operations"]):
        raise ValueError("Stage 4 must reuse inherited channel authorization operations")

    def resolved(node):
        return dereference(node["$ref"])[1] if "$ref" in node else node

    template = standard["$defs"]["buyer"]
    for event, entry in definitions.items():
        kind = event.split(".")[1]
        ref = f"#/$defs/{kind}"
        shape = schema["$defs"][kind]
        expected_shape = deepcopy(template)
        expected_shape["properties"]["event_name"]["const"] = event
        expected_shape["properties"]["resource_kind"]["const"] = kind.replace("-", "_")
        if entry["schema"] != ref or shape != expected_shape or set(shape["required"]) != fields:
            raise ValueError(f"{event}: expected the exact closed eight-field envelope")
        read = entry["read_operation"]
        check_refresh(entry, event, required=True)
        if read not in entry["refresh_operations"] or entry["channel"] != "chapter":
            raise ValueError(f"{event}: expected chapter subject read in refresh operations")
        _, operation = operations[read]
        response = resolved(operation["responses"]["200"])
        subject_ref = f"#/components/schemas/{subjects[kind]}"
        result = resolved(response["content"]["application/json"]["schema"])
        if (entry["subject_schema"] != subjects[kind]
                or entry["read_action"] != operation["x-required-action"]
                or result["properties"]["data"].get("$ref") != subject_ref):
            raise ValueError(f"{event}: subject read or authorization binding differs from OpenAPI")
        subject = dereference(subject_ref)[1]
        variants = [subject] if "properties" in subject else subject["oneOf"]
        for branch in variants:
            branch = resolved(branch)
            for wire, field, canonical in (
                ("resource_id", "id_field", "id"),
                ("resource_version", "resource_version_field", "version"),
                ("material_version", "material_version_field", "material_version"),
            ):
                properties = branch["properties"]
                if entry[field] != canonical or canonical not in branch["required"]:
                    raise ValueError(f"{event}: missing required subject field {canonical}")
                http_shape = resolved(properties[canonical])
                wire_shape = schema["$defs"][shape["properties"][wire]["$ref"].split("/")[-1]]
                # The inherited notice uses UUIDv4, a subset of HTTP's opaque UUID format.
                keys = wire_shape.keys() - {"pattern"} if canonical == "id" else wire_shape.keys()
                if any(http_shape.get(key) != wire_shape[key] for key in keys):
                    raise ValueError(f"{event}: incompatible subject field {canonical}")

    validator = Draft202012Validator(schema, format_checker=FormatChecker())

    def check_payload(payload):
        errors = list(validator.iter_errors(payload))
        if errors:
            raise ValueError("Payload violates closed Stage 4 notification schema")

    seen = set()
    for example in agreement["examples"]:
        payload = example["payload"]
        check_payload(payload)
        event = example["definition"]
        entry = definitions[event]
        case = http_cases[example["current_http_case"]]
        data = case["response"]["body"]["data"]
        if (payload["event_name"] != event or case["operationId"] != entry["read_operation"]
                or str(case["response"]["status"]) != "200"
                or payload["chapter_id"] != case["request"]["path"]["chapter_id"]
                or payload["resource_id"] != data[entry["id_field"]]
                or payload["resource_version"] != data[entry["resource_version_field"]]
                or payload["material_version"] != data[entry["material_version_field"]]
                or ("chapter_id" in data and payload["chapter_id"] != data["chapter_id"])):
            raise ValueError(f"{example['name']}: notice differs from its current HTTP subject")
        seen.add(event)
    if seen != definitions.keys():
        raise ValueError("Missing positive example for a Stage 4 event")

    rejections = []
    if invalid_example:
        base = agreement["examples"][0]["payload"]
        unmapped = dict(dispositions)
        unmapped.pop("readBooth")
        unsafe_refresh = {"refresh_operations": ["recordBoothLiveSale"]}
        for label, probe in (
            ("private amount in WebSocket notice", lambda: check_payload({**base, "amount_php": "50.00"})),
            ("private reference in WebSocket notice", lambda: check_payload({**base, "receipt_reference": "OR-1"})),
            ("synthetic alert event", lambda: check_payload({**base, "event_name": "stage4.alert.changed.v1"})),
            ("wrong subject version type", lambda: check_payload({**base, "resource_version": "1"})),
            ("unmapped Stage 4 operation", lambda: check_dispositions(unmapped, operations.keys(), "HTTP operation")),
            ("unsafe notification refresh", lambda: check_refresh(unsafe_refresh, "Probe")),
        ):
            try:
                probe()
            except ValueError as err:
                rejections.append(f"{label}: {err}")
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {label}")
    return len(agreement["examples"]), rejections


HANDOFF_REQUIREMENTS = {
    f"{prefix}-{number:02}"
    for prefix, numbers in {
        "BTH": range(1, 15), "ADJ": range(1, 11), "PAY": range(9, 13),
        "GOV": range(5, 8), "INV": (13, 14), "DOC": range(1, 12), "SEC": (1, 2, 3),
        "RPT": (1, 3, 5, 6), "ADD": (5, 6), "TR": (10, 11, 12, 15, 17),
        "AC": (5, 6, 13, 17, 18, 20), "ADD-AC": (7, 8, 10),
        "S2": range(8, 24), "S4": range(1, 17), "A": (4, 5, 9, 11, *range(14, 22)),
    }.items()
    for number in numbers
} | {f"Connector {letter}" for letter in "EFGAC"}

HANDOFF_SCENARIOS = {
    "booth-custody", "open-closeout", "manual-outage", "ordinary-and-defective-claims",
    "variance-independence", "financial-settlement", "authorized-queries-and-refresh",
}


def handoff_inventory(document, events, operations, participants):
    people = ("Efren", "Glenn", "Leader")
    public = {}
    for operation_id, (pointer, operation) in operations.items():
        encoded_path, method = pointer.removeprefix("#/paths/").rsplit("/", 1)
        path = encoded_path.replace("~1", "/").replace("~0", "~")
        resource = path.split("/{chapter_id}/", 1)[1]
        if resource.startswith("internal-rfs") or operation_id == "listBoothEligibleStock":
            owner = "Glenn"
        elif resource.startswith(("supplier-followups", "procurement-operations", "reports/control")) or resource in {
            "alerts", "candidates/evidence",
        }:
            owner = "Leader"
        else:
            owner = "Efren"
        public[operation_id] = {
            "method": method.upper(),
            "path": path,
            "owner": owner,
            "ui_consumer": "Glenn",
            "reviewers": [person for person in people if person != owner],
            "required_action": operation["x-required-action"],
            **{key.removeprefix("x-").replace("-", "_"): operation[key]
               for key in ("x-alternative-required-action",) if key in operation},
            "notification": events["operation_disposition"][operation_id],
        }
    return {
        "http_operations": public,
        "action_duties": document["x-stage4-action-duties"],
        "controlled_procedures": document["x-controlled-procedures"],
        "stage4_policies": document["x-stage4-policy-values"],
        "reused_policies": document["x-stage1-stage3-reused-policy-values"],
        "reference_series_policy_identity": document["x-reference-series-policy-identity"],
        "additive_evidence_purposes": sorted(STAGE4_DUAL_MODE_EVIDENCE_PURPOSES | STAGE4_STANDARD_EVIDENCE_PURPOSES),
        "internal_participants": participants,
        "compatibility": {key: value for key, value in document.items() if key.endswith("-compatibility")},
        "channel_conventions": events["channel_conventions"],
        "committed_events": events["definitions"],
        "inherited_events": events["inherited_events"],
        "compatibility_disposition": events["compatibility_disposition"],
        "procedure_disposition": events["procedure_disposition"],
        "derived_alerts": document["x-stage4-officer-alerts"],
        "reports": {key: value for key, value in public.items() if "/reports/" in value["path"]},
        "reporting_boundaries": document["x-stage4-deferred-reporting"],
        "human_review": dict.fromkeys(people, "Pending actual combined review"),
    }


def handoff_tables(manifest):
    return [
        "| Downstream scenario | Required runtime and browser evidence |",
        "| --- | --- |",
        *(f"| {name} | {entry['verification']} |" for name, entry in manifest["downstream_scenarios"].items()),
        "| Reviewer | Status |",
        "| --- | --- |",
        *(f"| {person} | {status} |" for person, status in manifest["human_review"].items()),
    ]


def agreement_requirement_trace(agreement):
    heading = "## Combined requirement trace\n"
    if heading not in agreement:
        raise ValueError("Missing combined requirement trace in the operation agreement")
    table = agreement.split(heading, 1)[1].split("\n## ", 1)[0]
    return [
        {"requirements": requirements.split(", "), "contracts": contracts.split(", "), "coverage": coverage}
        for line in table.splitlines()
        if line.startswith("|") and not line.startswith(("| Requirements |", "| --- |"))
        for requirements, contracts, coverage in [[cell.strip() for cell in line.split("|")[1:-1]]]
    ]


def check_handoff(manifest, summary, expected, case_names):
    if manifest.keys() != expected.keys() | {"downstream_scenarios"}:
        raise ValueError("Handoff sections differ from the combined inventory")
    for section, value in expected.items():
        if manifest[section] != value:
            raise ValueError(f"Handoff parity drift in {section}")
    targets = set().union(*(expected[key].keys() for key in (
        "http_operations", "internal_participants", "controlled_procedures", "stage4_policies",
        "reused_policies", "committed_events", "inherited_events", "derived_alerts", "compatibility",
    ))) | set(expected["additive_evidence_purposes"])
    traced = set()
    for row in manifest["requirement_trace"]:
        requirements = row["requirements"]
        if (not requirements or len(set(requirements)) != len(requirements) or traced.intersection(requirements)
                or not row["coverage"].strip() or not row["contracts"] or set(row["contracts"]) - targets):
            raise ValueError(f"Invalid requirement trace for {requirements}")
        traced.update(requirements)
    if traced != HANDOFF_REQUIREMENTS:
        raise ValueError(f"Handoff requirement coverage drift: {sorted(traced ^ HANDOFF_REQUIREMENTS)}")
    scenarios = manifest["downstream_scenarios"]
    if scenarios.keys() != HANDOFF_SCENARIOS:
        raise ValueError("Handoff downstream scenario coverage drift")
    for name, scenario in scenarios.items():
        if (not scenario["verification"].strip()
                or not scenario["requirements"] or set(scenario["requirements"]) - traced
                or not scenario["worked_cases"] or set(scenario["worked_cases"]) - case_names):
            raise ValueError(f"Unresolved downstream trace for {name}")
    if [line for line in summary.splitlines() if line.startswith("|")] != handoff_tables(manifest):
        raise ValueError("Handoff Markdown scenarios or review status drift")


def check_response_media(response, operation_id):
    if response.get("content", {}).keys() & {"application/pdf", "text/csv", "application/csv"}:
        raise ValueError(f"Binary export response outside Stage 4 scope: {operation_id}")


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

    # Verify exact Stage 1 + Stage 2 + Stage 3 + Stage 4 additive EvidencePurpose coverage
    purposes = set(document["components"]["schemas"]["EvidencePurpose"]["enum"])
    expected_purposes = (
        STAGE1_EVIDENCE_PURPOSES
        | STAGE2_EVIDENCE_PURPOSES
        | STAGE3_EVIDENCE_PURPOSES
        | STAGE4_DUAL_MODE_EVIDENCE_PURPOSES
        | STAGE4_STANDARD_EVIDENCE_PURPOSES
    )
    if purposes != expected_purposes:
        raise ValueError("EvidencePurpose must equal Stage 1-3 + 12 additive Stage 4 values")

    # Verify explicit Stage 1-3 compatibility & deferred RPT-07 declarations
    compat = document.get("x-stage1-stage2-stage3-compatibility", {})
    if compat.get("existing_operations_intact") is not True or not compat.get("additive_extensions_only") or not compat.get("forbidden_scope"):
        raise ValueError("Missing explicit Stage 1-3 compatibility and forbidden-scope declaration")
    deferred_rpt = document.get("x-stage4-deferred-reporting", {})
    if (
        deferred_rpt.get("binary_pdf_export_permitted") is not False
        or deferred_rpt.get("csv_export_permitted") is not False
        or deferred_rpt.get("deferred_requirement") != "RPT-07"
    ):
        raise ValueError("RPT-07 binary PDF and CSV exports must remain explicitly disabled")

    # Verify canonical 14-duty vocabulary and x-stage4-action-duties preservation
    duties_enum = set(document["components"]["schemas"]["Duty"]["enum"])
    if duties_enum != CANONICAL_14_DUTIES:
        raise ValueError("Duty enum must match Stage 1 canonical 14-duty vocabulary verbatim")
    action_duties = document.get("x-stage4-action-duties", {})
    missing_actions = REQUIRED_STAGE4_ACTIONS - action_duties.keys()
    if missing_actions:
        raise ValueError(f"Missing required x-stage4-action-duties entries: {sorted(missing_actions)}")
    for action, duties in action_duties.items():
        if not duties or not set(duties) <= duties_enum:
            raise ValueError(f"Action {action} references invalid or empty duties")
    if not INHERITED_STAGE3_EVIDENCE_READ_DUTIES <= set(action_duties["evidence.read"]):
        raise ValueError("evidence.read must preserve all Stage 1-3 duties including RF_APPROVER")
    if not INHERITED_STAGE3_FINANCE_OP_DUTIES <= set(action_duties["finance_operations.read"]):
        raise ValueError("finance_operations.read must preserve all Stage 3 duties")
    if not INHERITED_STAGE2_REPF_READ_DUTIES <= set(action_duties["repf.read"]):
        raise ValueError("repf.read must preserve all Stage 2 duties")

    # Verify reference_series family identity (Stage 1-3 + Stage 4 BOOTH/ADJ/RFND)
    ref_families = document.get("x-reference-series-policy-identity", {}).get("families", {})
    expected_ref_families = {
        "opening",
        "internal_rf",
        "actual_issue",
        "repf",
        "purchase_order",
        "donation_acknowledgment",
        "sales_order",
        "customer_dr",
        "sales_invoice",
        "official_receipt",
        "booth",
        "adj",
        "refund",
    }
    if set(ref_families.keys()) != expected_ref_families:
        raise ValueError("x-reference-series-policy-identity families mismatch")

    # Verify path safety, static /by-key ordering, security, Cache-Control, and operation registry
    path_keys = list(document["paths"].keys())
    check_forbidden_paths(document["paths"])
    for prefix in ("booth-operations", "adj-operations", "finance-operations", "procurement-operations"):
        by_key = f"/api/v1/chapters/{{chapter_id}}/{prefix}/by-key"
        by_id = f"/api/v1/chapters/{{chapter_id}}/{prefix}/{{operation_id}}"
        if path_keys.index(by_key) > path_keys.index(by_id):
            raise ValueError(f"Static route {by_key} must precede dynamic {by_id}")

    operations = {}
    for path, path_item in document["paths"].items():
        for method, operation in path_item.items():
            if method not in {"get", "post", "put", "patch", "delete", "options", "head", "trace"}:
                continue
            operation_id = operation["operationId"]
            if operation_id in operations:
                raise ValueError(f"Duplicate operation ID: {operation_id}")
            required_action = operation.get("x-required-action")
            alternative = operation.get("x-alternative-required-action")
            if not required_action or required_action not in action_duties or (
                alternative is not None and alternative not in action_duties
            ):
                raise ValueError(f"Operation {operation_id} action missing from x-stage4-action-duties")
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
                check_response_media(response, operation_id)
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
                required_headers = {
                    param["name"]
                    for idx in range(len(operation.get("parameters", [])))
                    for param in [dereference(pointer + f"/parameters/{idx}")[1]]
                    if param.get("in") == "header" and param.get("required") is True
                }
                if not {"Origin", "X-Action-Key"} <= required_headers:
                    raise ValueError(f"Unsafe operation {operation_id} must require Origin and X-Action-Key headers")
                if not sec_list or not all("browserSession" in sec and "csrfProof" in sec for sec in sec_list):
                    raise ValueError(f"Unsafe operation {operation_id} must require browserSession + csrfProof")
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

    # Verify required candidate & recovery routes
    ev_ptr, ev_def = operations["listEvidenceCandidates"]
    ev_params = {
        dereference(ev_ptr + f"/parameters/{i}")[1]["name"]
        for i in range(len(ev_def.get("parameters", [])))
    }
    if not {"chapter_id", "purpose", "record_id", "q", "limit", "cursor"} <= ev_params:
        raise ValueError("listEvidenceCandidates missing required selector parameters")
    if not {"200", "400", "401", "403", "404", "409", "429", "503"} <= set(ev_def["responses"]):
        raise ValueError("listEvidenceCandidates missing required response status branches")

    for by_key_op, read_op in (
        ("findBoothOperationByKey", "readBoothOperation"),
        ("findAdjOperationByKey", "readAdjOperation"),
        ("findFinanceOperationByKey", "readFinanceOperation"),
        ("findProcurementOperationByKey", "readProcurementOperation"),
    ):
        for op in (by_key_op, read_op):
            if not {"200", "400", "401", "403", "404", "429", "503"} <= set(operations[op][1]["responses"]):
                raise ValueError(f"Recovery operation {op} missing required status branches")

    booth_transitions = document["x-stage4-booth-transitions"]
    approval = booth_transitions["approval"]
    if (
        approval["required_duties"] != ["CHAPTER_HEAD", "FINANCE"]
        or not approval["preparer_excluded"]
        or not approval["distinct_approvers_required"]
        or (approval["denial_status"], approval["denial_code"]) != (403, "independence_required")
        or not booth_transitions["checkout_and_trading_require_both_approvals"]
        or not booth_transitions["checkout_requires_approved_prices"]
        or not booth_transitions["checkout_requires_approved_float"]
    ):
        raise ValueError("Booth setup approval duties, independence or checkout gate changed")
    for action, duty in (("approveBoothOperational", "CHAPTER_HEAD"), ("approveBoothFinancial", "FINANCE")):
        if action_duties[operations[action][1]["x-required-action"]] != [duty]:
            raise ValueError(f"{action}: approval action duty does not match its slot")
    rf_extension = document["x-stage1-compatibility"]["boothRfExtension"]
    check_booth_rf_funding(rf_extension)
    if (
        not rf_extension["same_chapter_approved_booth_required"]
        or not rf_extension["event_must_match"]
        or rf_extension["signed_fulfillment"] != "postBoothCheckout"
        or rf_extension["ordinary_actual_issue_permitted"]
    ):
        raise ValueError("Booth RF must use an approved same-chapter/event booth and signed checkout")

    # Validate standalone schema examples (including SetupBlocked, Stage4Conflict, ValidationError, CanvasStrokeMetadata)
    names = set()
    checkout_gate = None
    booth_approval = None
    expected_checkout_acknowledgments = {}
    for item in examples.get("schema_examples", []):
        name = item["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        check_value(item["schema"], item["value"], name)

    # Validate HTTP worked examples
    covered = set()
    recovery_by_key_ops = {
        "findBoothOperationByKey",
        "findAdjOperationByKey",
        "findFinanceOperationByKey",
        "findProcurementOperationByKey",
    }
    recovery_read_ops = {
        "readBoothOperation",
        "readAdjOperation",
        "readFinanceOperation",
        "readProcurementOperation",
    }
    adj_transitions = document["x-stage4-adj-transitions"]
    adj_actions = set(adj_transitions["operations"])
    adj_names = set(document["components"]["schemas"]["AdjOperationName"]["enum"])
    adj_http_writes = {name for name, (_, op) in operations.items()
                       if op["x-required-action"].startswith("adjs.") and "requestBody" in op}
    if adj_actions != adj_names or adj_actions != adj_http_writes:
        raise ValueError("ADJ HTTP mutation, transition and receipt coverage differ")
    http_cases = {case["name"]: case for case in examples["cases"]}
    adj_policy_example = next(case for case in examples["procedure_cases"]
                              if case["input"]["input"]["setting_key"] == "adj_operational_policy")
    adj_policy = json.loads(adj_policy_example["input"]["input"]["value"])
    financial_transitions = (
        document["x-stage4-financial-resolution-transitions"]["operations"]
        | document["x-stage4-supplier-followup-transitions"]["operations"]
    )
    financial_http_writes = {name for name, (_, op) in operations.items()
                             if op["x-required-action"].startswith(("financial_resolutions.", "supplier_followups."))
                             and "requestBody" in op}
    if set(financial_transitions) != financial_http_writes:
        raise ValueError("Financial resolution and supplier follow-up transition coverage differs from HTTP")
    for name in ("approveFinancialResolution", "rejectFinancialResolution", "executeFinancialResolution",
                 "collectUnequalExchangePayment"):
        if action_duties[operations[name][1]["x-required-action"]] != ["FINANCE"]:
            raise ValueError(f"{name}: action requires Finance")
    financial_policy_case = next(case for case in examples["procedure_cases"]
                                 if case["input"]["input"]["setting_key"] == "adj_financial_policy")
    financial_policy = json.loads(financial_policy_case["input"]["input"]["value"])
    financial_receipts = set()
    financial_bindings = set()
    financial_references = set()
    adj_receipts = set()
    adj_modes = set()
    trading_transitions = document["x-stage4-booth-trading-transitions"]
    booth_sales = {}
    manual_evidence = {}
    expected_manual_bindings = {}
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
        if case["operationId"] in adj_actions:
            before = case.get("before")
            if isinstance(before, str):
                before = http_cases[before]["response"]["body"]["data"]
            elif before is not None:
                check_value("#/components/schemas/Adj", before, name + " prior ADJ")
            check_adj_case(case, before, adj_transitions, adj_policy)
            if case["operationId"] == "matchAdjReplacementAcknowledgment" and status == "200":
                adj_modes.add(request["body"]["mode"])

        if case["operationId"] == "executeFinancialResolution" and status == "409":
            if response["body"]["error"]["code"] == "evidence_missing":
                prior = http_cases[case["before"]]["response"]["body"]["data"]
                if (
                    prior["status"] != "approved_pending_execution" or prior["resolution_mode"] != "refund_disbursement"
                    or request["body"]["expected_version"] != prior["version"]
                    or "refund_execution_proof" in request["body"]
                ):
                    raise ValueError("Missing-proof example must reach refund execution with a valid approval")
        if status.startswith("2") and case["operationId"] in financial_transitions:
            prior = http_cases[case["before"]]["response"]["body"]["data"] if "before" in case else None
            check_financial_action(case, prior, financial_transitions, financial_policy, http_cases)
            committed = response["body"]["data"]
            for field, key in (("refund", "refund_reference"), ("payment", "official_receipt_reference")):
                if committed.get(field):
                    reference = committed[field][key]
                    if reference in financial_references:
                        raise ValueError(f"Reference allocated twice: {reference}")
                    financial_references.add(reference)
        if status.startswith("2"):
            covered.add(case["operationId"])
        if status.startswith("2") and case["operationId"] in (booth_transitions["setup"] | booth_transitions["checkout"]):
            check_booth_transition(case, booth_transitions)
        if status.startswith("2") and case["operationId"] in ("prepareBoothCheckout", "postBoothCheckout"):
            checkout_gate = case["before"]
            check_booth_checkout_gate(checkout_gate)
        if status.startswith("2") and case["operationId"] in ("approveBoothOperational", "approveBoothFinancial"):
            booth = response["body"]["data"]
            slots = ("operational_approval", "financial_approval")
            slot, other = slots if case["operationId"] == "approveBoothOperational" else slots[::-1]
            booth_approval = (booth[slot]["actor_id"], booth["prepared_by"],
                              booth[other]["actor_id"] if booth[other] is not None else None)
            check_booth_approver(*booth_approval)
            if booth[slot]["material_version"] != booth["material_version"]:
                raise ValueError(f"{name}: approval must bind the current material version")
        if status.startswith("2") and case["operationId"] == "prepareBoothCheckout":
            signed_lines = response["body"]["data"]["material"]["lines"]
            selections = request["body"]["lines"]
            if len(selections) != len(signed_lines) or any(
                selection["reservation_id"] != line["reservation_id"]
                or selection["rf_line_id"] != line["rf_line_id"]
                or selection["expected_reservation_material_version"] != line["reservation_material_version"]
                or [
                    {key: target[key] for key in ("stock_lot_id", "basis_segment_id", "offset_quantity", "quantity")}
                    for target in selection["targets"]
                ] != line["ranges"]
                for selection, line in zip(selections, signed_lines, strict=True)
            ):
                raise ValueError(f"{name}: signed checkout material differs from the exact selected RF targets")
        if status.startswith("2") and case["operationId"] == "matchBoothCheckoutAcknowledgment":
            body = request["body"]
            acknowledgment = response["body"]["data"]["acknowledgment"]
            if any(body[key] != acknowledgment[key] for key in ("snapshot", "bytes", "recipient_id", "acknowledged_at")):
                raise ValueError(f"{name}: returned acknowledgment differs from selected evidence")
            expected_checkout_acknowledgments[body["mode"]] = acknowledgment
        if status.startswith("2") and case["operationId"] == "postBoothCheckout":
            before, after = case["before"], case["after"]
            checkout = response["body"]["data"]
            quantities = sum(Decimal(line["actual_quantity"]) for line in checkout["material"]["lines"])
            if (
                before["event_id"] != checkout["material"]["event_id"]
                or Decimal(before["stockroom_usable"]) - Decimal(after["stockroom_usable"]) != quantities
                or Decimal(after["booth_usable"]) - Decimal(before["booth_usable"]) != quantities
                or before["other_event_booth_usable"] != after["other_event_booth_usable"]
                or after["booth_status"] != booth_transitions["post_checkout_booth_status"]
                or after["revenue_php"] != "0.00"
            ):
                raise ValueError(f"{name}: checkout quantities, event isolation or revenue diverged")
        if status.startswith("2") and case["operationId"] == "recordBoothFloatMovement":
            before, movement = case["before"], response["body"]["data"]
            amount = Decimal(movement["amount_php"])
            outstanding = Decimal(before["outstanding_php"])
            expected = outstanding + amount if movement["direction"] == "issue" else outstanding - amount
            if not 0 < amount or not 0 <= expected <= min(
                Decimal(before["authorized_float_php"]), Decimal(before["policy_ceiling_php"])
            ) or Decimal(movement["float_outstanding_php"]) != expected:
                raise ValueError(f"{name}: float movement, authorization or policy ceiling diverged")
        if case["operationId"] in BOOTH_SALE_OPERATIONS:
            if status == "201":
                check_booth_sale(case)
                sale = response["body"]["data"]
                booth_sales[sale["id"]] = case
                transitions = trading_transitions["sale_booth_states"][case["operationId"]]
                if transitions[case["before"]["booth_status"]] != case["after"]["booth_status"]:
                    raise ValueError(f"{name}: booth trading transition diverges")
            elif case.get("before") != case.get("after"):
                raise ValueError(f"{name}: rejected sale changed custody")
        if "book_state_before" in case:
            book = response["body"]["data"]
            state = "open" if book["reconciliation"] is None else (
                "missing_slips" if book["missing_numbers"] else "reconciled"
            )
            action = request["body"].get("action", case["operationId"])
            allowed = trading_transitions["manual_books"][action][case["book_state_before"]]
            if state not in allowed:
                raise ValueError(f"{name}: booklet transition diverges")
            check_manual_or_reconciliation(book)
            manual_evidence[book["id"]] = book
        if status.startswith("2") and case["operationId"] in {
            "recordBoothManualSale", "voidBoothManualOrReceipt", "reconcileBoothManualOrBook"
        } and "evidence" in request["body"]:
            body = request["body"]
            book_id = body.get("manual_or_book_id", request["path"].get("book_id"))
            expected_manual_bindings[case["operationId"]] = (request["path"], book_id, body)
        if "content" in definition:
            response_media = response.get("media_type", "application/json")
            check_value(
                response_pointer + "/content/" + pointer_part(response_media) + "/schema",
                response["body"],
                name + " response",
            )
            if case["operationId"] in (recovery_by_key_ops | recovery_read_ops) and status == "200":
                receipt = response["body"]["data"]
                result = receipt["result"]
                if (
                    receipt["resource_id"] != result.get("id", result.get("resource_id"))
                    or receipt["committed_version"] != result["version"]
                    or receipt["committed_material_version"] != result["material_version"]
                ):
                    raise ValueError(f"{name}: operation receipt metadata diverges from result")
                if receipt["operation_name"] in financial_transitions:
                    committed = http_cases[case["committed_case"]]
                    if (
                        committed["operationId"] != receipt["operation_name"]
                        or committed["actor_id"] != receipt["actor_id"]
                        or committed["request"]["path"]["chapter_id"] != receipt["chapter_id"]
                        or committed["request"]["headers"]["X-Action-Key"] != receipt["action_key"]
                        or committed["response"]["body"]["data"] != result
                        or int(committed["response"]["status"]) != receipt["status_code"]
                        or (case["operationId"] in recovery_read_ops
                            and request["path"]["operation_id"] != receipt["operation_id"])
                    ):
                        raise ValueError(f"{name}: recovery receipt diverges from the financial or supplier commit")
                    financial_receipts.add((receipt["operation_name"], case["operationId"] in recovery_by_key_ops))
                if case["operationId"] in {"findAdjOperationByKey", "readAdjOperation"}:
                    committed = http_cases[case["committed_case"]]
                    if (
                        committed["operationId"] != receipt["operation_name"]
                        or committed["actor_id"] != receipt["actor_id"]
                        or committed["request"]["path"]["chapter_id"] != receipt["chapter_id"]
                        or committed["request"]["headers"]["X-Action-Key"] != receipt["action_key"]
                        or committed["response"]["body"]["data"] != result
                        or int(committed["response"]["status"]) != receipt["status_code"]
                        or (case["operationId"] == "readAdjOperation"
                            and request["path"]["operation_id"] != receipt["operation_id"])
                    ):
                        raise ValueError(f"{name}: ADJ receipt diverges from committed snapshot")
                    adj_receipts.add(receipt["operation_name"])
                if receipt["operation_name"] in ("approveBoothOperational", "approveBoothFinancial"):
                    approval_slot = "operational_approval" if receipt["operation_name"] == "approveBoothOperational" else "financial_approval"
                    if receipt["actor_id"] != result[approval_slot]["actor_id"]:
                        raise ValueError(f"{name}: receipt actor differs from booth approver")
                if receipt["operation_name"] in BOOTH_SALE_OPERATIONS:
                    posted = booth_sales[result["id"]]
                    if (
                        result != posted["response"]["body"]["data"]
                        or receipt["action_key"] != posted["request"]["headers"]["X-Action-Key"]
                        or receipt["actor_id"] != result["recorded_by"]
                    ):
                        raise ValueError(f"{name}: recovery must resolve the original sale")
                if receipt["operation_name"] == "recordBoothFloatMovement" and receipt["actor_id"] != result["verified_by"]:
                    raise ValueError(f"{name}: receipt actor differs from Finance verifier")
                if case["operationId"] in recovery_by_key_ops:
                    if receipt["operation_name"] != request["query"]["operation_name"] or receipt["action_key"] != request["query"]["action_key"]:
                        raise ValueError(f"{name}: by-key recovery receipt diverges from query selectors")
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

    check_reporting_examples(document, http_cases)

    closeout_rules = booth_transitions | document["x-stage4-booth-closeout"]
    check_closeout_examples(examples, closeout_rules)

    if adj_receipts != adj_actions or adj_modes != {"canvas_signature", "signed_paper_scan"}:
        raise ValueError("ADJ receipt or replacement acknowledgment mode coverage incomplete")

    if financial_receipts != {
        (operation, by_key) for operation in financial_transitions for by_key in (True, False)
    }:
        raise ValueError("Both recovery selectors must cover every financial and supplier mutation")
    handover_cases = examples["unequal_exchange_handover_cases"]
    for case in handover_cases:
        if case["name"] in names:
            raise ValueError(f"Duplicate example case: {case['name']}")
        names.add(case["name"])
        check_unequal_exchange_handover(case, http_cases)
    settlements = examples["financial_settlement_cases"]
    for case in settlements:
        if case["name"] in names:
            raise ValueError(f"Duplicate example case: {case['name']}")
        names.add(case["name"])
        check_value("#/components/schemas/FinancialObligationSettlement", case["result"], case["name"])
        check_financial_settlement(case, http_cases)
    if covered != operations.keys():
        raise ValueError(f"Missing worked success: {sorted(operations.keys() - covered)}")

    # Validate controlled CLI-only Stage 4 + reused policy procedures
    procedures = document.get("x-controlled-procedures", {})
    stage4_policies = document.get("x-stage4-policy-values", {})
    reused_policies = document.get("x-stage1-stage3-reused-policy-values", {})
    policy_lookup = {
        (entry.get("setting_key", key), entry["schema"]["$ref"]): (key, entry)
        for key, entry in (stage4_policies | reused_policies).items()
    }
    procedure_coverage = set()
    stage4_policy_coverage = set()
    reused_policy_coverage = set()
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
                raise ValueError(f"{name}: unrecognized Stage 4 or reused policy setting/schema")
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
                if policy_name in stage4_policies:
                    stage4_policy_coverage.add(policy_name)
                elif policy_name in reused_policies:
                    reused_policy_coverage.add(policy_name)
        check_value(procedure["output"]["$ref"], case["output"], name + " output")
        if case["input"]["procedure_id"] != procedure_id or case["output"]["procedure_id"] != procedure_id:
            raise ValueError(f"{name}: procedure identity mismatch")
        if case["output"]["outcome"] == "committed" and input_valid:
            procedure_coverage.add(procedure_id)
    if procedure_coverage != procedures.keys():
        raise ValueError(f"Missing worked controlled success: {sorted(procedures.keys() - procedure_coverage)}")
    if stage4_policy_coverage != stage4_policies.keys():
        raise ValueError(f"Missing committed Stage 4 policy example: {sorted(stage4_policies.keys() - stage4_policy_coverage)}")
    if reused_policy_coverage != reused_policies.keys():
        raise ValueError(f"Missing committed reused Stage 1-3 policy example: {sorted(reused_policies.keys() - reused_policy_coverage)}")

    # Validate internal synchronous participants & controlled procedures (zero public HTTP routes or readiness tokens)
    finance_participants = document["x-stage4-financial-participants"]
    if any(participant["public_http_route_permitted"] for participant in finance_participants.values()):
        raise ValueError("Financial and supplier posting participants must be internal")
    participants = (document["x-stage4-evidence-participants"] | document["x-stage4-inventory-participants"]
                    | finance_participants)
    booth_inventory = participants["prepareBoothCheckoutInventory"]
    if booth_inventory["public_http_route_permitted"] or booth_inventory["source_free_posting_permitted"]:
        raise ValueError("Booth checkout inventory must be internal and source-bound")
    if (participants.keys() | procedures.keys()) & operations.keys():
        raise ValueError("Internal participant or controlled procedure exposed as public HTTP operationId")
    ceb = participants.get("checkEvidenceBinding", {})
    if ceb.get("public_http_route_permitted") is not False or ceb.get("public_readiness_token_route_permitted") is not False:
        raise ValueError("checkEvidenceBinding must explicitly forbid public HTTP and readiness-token routes")
    sale_inventory = participants["postBoothSaleInventory"]
    if (
        sale_inventory["public_http_route_permitted"] is not False
        or sale_inventory["source_free_posting_permitted"] is not False
        or set(sale_inventory["callers"]) != BOOTH_SALE_OPERATIONS
    ):
        raise ValueError("Booth sale inventory must be internal and source-bound")
    adj_inventory = participants["prepareAdjInventory"]
    if (
        adj_inventory["public_http_route_permitted"] is not False
        or adj_inventory["source_free_posting_permitted"] is not False
        or set(adj_inventory["callers"]) != ADJ_POST_OPERATIONS.keys()
    ):
        raise ValueError("ADJ inventory must be internal and source-bound")
    adj_inventory_cases = set()
    adj_evidence_cases = set()
    adj_evidence_rules = document["x-stage4-adj-evidence"]["operations"]
    participant_coverage = set()
    checkout_evidence_bindings = {}
    manual_bound_versions = set()
    manual_confirmations = set()
    for case in examples.get("participant_cases", []):
        name = case["name"]
        if name in names:
            raise ValueError(f"Duplicate example case: {name}")
        names.add(name)
        participant_id = case["participantId"]
        participant = participants[participant_id]
        check_value(participant["input"]["$ref"], case["input"], name + " input", case.get("input_valid", True))
        check_value(participant["output"]["$ref"], case["output"], name + " output")
        if "financial_case" in case:
            check_financial_participant(case, http_cases[case["financial_case"]])
            financial_bindings.add((case["financial_case"], participant_id))
        if participant_id == "prepareAdjInventory":
            http = http_cases[case["http_case"]]
            operation = http["operationId"]
            prior = http["before"]
            if isinstance(prior, str):
                prior = http_cases[prior]["response"]["body"]["data"]
            adj = http["response"]["body"]["data"]
            intent = case["input"]
            movements = [movement for movement in adj["movement_ids"] if movement not in prior["movement_ids"]]
            source = (adj["replacement_handover"]["id"] if operation == "postAdjReplacementHandover"
                      else adj["quarantine_dispositions"][-1]["id"] if operation == "recordAdjQuarantineDisposition"
                      else adj["id"])
            if (
                http["name"] in adj_inventory_cases or not movements or len(set(movements)) != len(movements)
                or not set(prior["movement_ids"]) <= set(adj["movement_ids"])
                or intent["adj_id"] != adj["id"] or intent["material_version"] != adj["material_version"]
                or intent["source_id"] != source or intent["participant_action"] != ADJ_POST_OPERATIONS[operation]
                or case["output"]["movement_ids"] != movements
            ):
                raise ValueError(f"{name}: ADJ inventory posting must commit one source-bound movement set")
            adj_inventory_cases.add(http["name"])
        if participant_id == "postBoothSaleInventory":
            intent, output = case["input"], case["output"]
            posted = booth_sales[intent["sale_id"]]
            sale = posted["response"]["body"]["data"]
            if (
                intent["lines"] != posted["request"]["body"]["lines"]
                or intent["lines"] != output["booth_debits"]
                or intent["chapter_id"] != posted["request"]["path"]["chapter_id"]
                or any(intent[key] != output[key] for key in ("sale_id", "booth_id", "event_id"))
                or any(intent[key] != sale[key] for key in ("booth_id", "event_id"))
            ):
                raise ValueError(f"{name}: booth debits must match the committed sale in the same event")
        if participant_id == "prepareBoothCheckoutInventory":
            checkout = case["input"]["checkout"]
            material = checkout["material"]
            snapshot = checkout["snapshot"]
            canonical = json.dumps(material, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")
            digest = hashlib.sha256(canonical).hexdigest()
            output = case["output"]
            if (
                snapshot["sha256"] != digest
                or snapshot["target"] != {"purpose": "booth_checkout_acknowledgment", "record_id": checkout["id"]}
                or snapshot != checkout["acknowledgment"]["snapshot"]
                or checkout["acknowledgment"]["recipient_id"] != material["custodian_id"]
                or snapshot["material_version"] != checkout["material_version"]
                or output["event_id"] != material["event_id"]
                or output["booth_id"] != material["booth_id"]
                or len(material["lines"]) != len(output["movements"])
                or any(
                    any(movement[key] != line[key] for key in (
                        "reservation_id", "reservation_material_version", "lot_id", "ranges", "actual_quantity"
                    ))
                    or sum(Decimal(interval["quantity"]) for interval in line["ranges"]) != Decimal(line["actual_quantity"])
                    or any(interval["stock_lot_id"] != line["lot_id"] for interval in line["ranges"])
                    for line, movement in zip(material["lines"], output["movements"], strict=True)
                )
            ):
                raise ValueError(f"{name}: movement must match the current signed RF reservation material")
        if participant_id == "checkEvidenceBinding" and "adj_http_case" in case:
            http = http_cases[case["adj_http_case"]]
            rule = adj_evidence_rules[http["operationId"]]
            request, adj = http["request"]["body"], http["response"]["body"]["data"]
            material, supplied, output = case["adj_material"], case["input"], case["output"]
            check_value(rule["material"]["$ref"], material, name + " ADJ evidence material")
            acknowledgment = None
            target = adj["id"]
            material_version = adj["material_version"]
            if http["operationId"] == "matchAdjReplacementAcknowledgment":
                handover = adj["replacement_handover"]
                expected = handover["material"]
                target = handover["id"]
                proof = request
                acknowledgment = handover["acknowledgment"]
            else:
                expected = {"adj_id": target, "material_version": material_version}
                expected.update({field: request[field] for field in material.keys() - expected.keys()})
                proof = request["evidence"]
            canonical = json.dumps(material, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")
            snapshot = {"target": {"purpose": rule["purpose"], "record_id": target}, "material_version": material_version,
                        "sha256": hashlib.sha256(canonical).hexdigest()}
            if (
                material != expected or supplied["chapter_id"] != http["request"]["path"]["chapter_id"]
                or supplied["actor_id"] != http["actor_id"] or supplied["snapshot"] != snapshot
                or proof["snapshot"] != snapshot or supplied["required_bytes"] != proof["bytes"]
                or supplied["acknowledgment"] != acknowledgment or output["outcome"] != "ready"
                or output["snapshot"] != snapshot or output["binding"] != proof["bytes"]
                or (acknowledgment is not None and output["acknowledgment_id"] != acknowledgment["acknowledgment_id"])
            ):
                raise ValueError(f"{name}: ADJ evidence binding does not match immutable material")
            adj_evidence_cases.add(http["name"])
        if participant_id == "checkEvidenceBinding" and "material" in case:
            rules = document["x-stage4-manual-or-evidence"]
            material, supplied, result = case["material"], case["input"], case["output"]
            check_value(rules["material"]["$ref"], material, name + " immutable slip material")
            route, book_id, body = expected_manual_bindings.pop(case["operation"])
            booklet = manual_evidence[book_id]
            expected_material = {
                "chapter_id": route["chapter_id"], "booth_id": route["booth_id"], "book_id": book_id,
                "series_prefix": booklet["series_prefix"], "manual_or_number": body["manual_or_number"],
            }
            canonical = json.dumps(material, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")
            snapshot = {
                "target": {"purpose": rules["target_purpose"], "record_id": book_id},
                "sha256": hashlib.sha256(canonical).hexdigest(), "material_version": booklet["material_version"],
            }
            evidence_version = body["evidence"]["version_id"]
            if (
                material != expected_material
                or supplied["chapter_id"] != route["chapter_id"]
                or supplied["snapshot"] != snapshot
                or supplied["required_bytes"] != body["evidence"]
                or supplied["acknowledgment"] is not None
                or result["outcome"] != "ready"
                or result["binding"] != body["evidence"]
                or result["snapshot"] != snapshot
                or result["acknowledgment_id"] in manual_confirmations
                or evidence_version in manual_bound_versions
            ):
                raise ValueError(f"{name}: stale, reused or mismatched manual slip binding")
            manual_bound_versions.add(evidence_version)
            manual_confirmations.add(result["acknowledgment_id"])
        if participant_id == "checkEvidenceBinding" and name.startswith("stage4-02-checkout-binding-"):
            mode = name.removeprefix("stage4-02-checkout-binding-")
            binding_input, binding_output = case["input"], case["output"]
            acknowledgment = binding_input["acknowledgment"]
            if (
                binding_output["outcome"] != "ready"
                or binding_input["snapshot"] != acknowledgment["snapshot"]
                or binding_output["snapshot"] != acknowledgment["snapshot"]
                or binding_input["required_bytes"] != acknowledgment["bytes"]
                or binding_output["binding"] != acknowledgment["bytes"]
                or binding_output["acknowledgment_id"] != acknowledgment["acknowledgment_id"]
            ):
                raise ValueError(f"{name}: current evidence binding does not match the checkout acknowledgment")
            checkout_evidence_bindings[mode] = acknowledgment
        if case["output"]["outcome"] == "ready" and case.get("input_valid", True):
            participant_coverage.add(participant_id)
    evidence_modes = {"canvas_signature", "signed_paper_scan"}
    if (
        checkout_evidence_bindings != expected_checkout_acknowledgments
        or checkout_evidence_bindings.keys() != evidence_modes
        or len({ack["bytes"]["evidence_id"] for ack in checkout_evidence_bindings.values()}) != len(evidence_modes)
    ):
        raise ValueError("Both checkout signature modes require distinct, worked evidence bindings")
    if expected_manual_bindings:
        raise ValueError("Missing worked paper binding for a manual OR action")
    if adj_inventory_cases != {case["name"] for case in examples["cases"]
                                if case["operationId"] in ADJ_POST_OPERATIONS and case["response"]["status"] == "200"}:
        raise ValueError("A committed ADJ stock action lacks its inventory participant result")
    if adj_evidence_cases != {case["name"] for case in examples["cases"]
                               if case["operationId"] in adj_evidence_rules and case["response"]["status"] == "200"}:
        raise ValueError("A committed ADJ evidence action lacks its evidence binding participant result")
    for case in examples["cases"]:
        operation = case["operationId"]
        if operation not in {"executeFinancialResolution", "resolveSupplierFollowup"} or case["response"]["status"] != "200":
            continue
        if operation == "executeFinancialResolution" and not case["response"]["body"]["data"]["refund"]:
            continue
        posting = "adjustPaymentCoverageForRefund" if operation == "executeFinancialResolution" else "checkAndLinkSupplierCommitment"
        if any((case["name"], participant) not in financial_bindings for participant in (posting, "checkEvidenceBinding")):
            raise ValueError(f"{case['name']}: signed proof and posting participant examples are required")
    if participant_coverage != participants.keys():
        raise ValueError(f"Missing worked participant success: {sorted(participants.keys() - participant_coverage)}")

    events = read_anchor_free_yaml(root / "events.yaml")
    notification_examples, notification_rejections = validate_notifications(
        root, events, document, operations, http_cases, dereference, args.invalid_example
    )
    checked += notification_examples
    manifest = read_anchor_free_yaml(root / "handoff.yaml")
    summary = (root / "handoff.md").read_text(encoding="utf-8")
    inventory = handoff_inventory(document, events, operations, participants)
    agreement = (root / "agreement.md").read_text(encoding="utf-8")
    inventory["requirement_trace"] = agreement_requirement_trace(agreement)
    case_names = names | {case["name"] for case in events["examples"]}
    check_handoff(manifest, summary, inventory, case_names)
    print(
        "Versions: "
        + ", ".join(
            f"{pkg}={version(pkg)}" for pkg in ("openapi-spec-validator", "jsonschema", "PyYAML", "referencing")
        )
    )
    print(
        f"PASS OpenAPI 3.1.1; local references; {len(operations)} operations; "
        f"{len(procedures)} controlled procedures; {len(stage4_policies)} Stage 4 policies; "
        f"{len(reused_policies)} reused policies; {len(participants)} internal participants; "
        f"{len(names)} worked cases; {checked} schema/example checks; handoff parity"
    )

    if args.invalid_example:
        rejections = notification_rejections

        def run_structural_probe(fn, probe_label):
            try:
                fn()
            except ValueError as err:
                rejections.append(f"{probe_label}: {err}")
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {probe_label}")

        for section in ("http_operations", "internal_participants", "stage4_policies", "committed_events",
                        "derived_alerts", "reports", "requirement_trace", "downstream_scenarios", "human_review"):
            run_structural_probe(
                lambda: check_handoff(dict(manifest, **{section: {}}), summary, inventory, case_names),
                f"missing handoff {section}",
            )
        run_structural_probe(
            lambda: check_handoff(manifest, summary.replace("Pending actual combined review", "Approved"),
                                  inventory, case_names),
            "unverified human sign-off",
        )
        mismapped_trace = deepcopy(manifest)
        mismapped_trace["requirement_trace"][0]["contracts"] = ["readBooth"]
        run_structural_probe(
            lambda: check_handoff(mismapped_trace, summary, inventory, case_names),
            "requirement linked to an unrelated operation",
        )
        for path in ("inventory/post", "financial-resolutions/execute", "adjs/post"):
            run_structural_probe(
                lambda: check_forbidden_paths([f"/api/v1/chapters/{{chapter_id}}/{path}"]),
                f"source-free {path}",
            )
        run_structural_probe(
            lambda: check_response_media({"content": {"text/csv": {}}}, "readFinanceReport"),
            "CSV response on a canonical report path",
        )

        booth_report = deepcopy(http_cases["stage4-07-booths-json"]["response"]["body"])
        booth = booth_report["booths"][0]
        totals = booth["sales_totals"]
        totals["gross_sales_php"] = str(Decimal(totals["gross_sales_php"]) + Decimal(booth["float_movements"][0]["amount_php"]))
        for check, value, label in (
            (check_forbidden_paths, {"/api/v1/chapters/{chapter_id}/alerts/ack": {"post": {}}}, "persisted alert ack"),
            (check_booth_report, booth_report, "float counted as sales revenue"),
            (check_forbidden_paths, {REPORT_PATH + "booths.pdf": {"get": {}}}, "RPT-07 binary PDF export"),
            (check_report_dates, {"date_from": "2026-12-06", "date_to": "2026-12-05"}, "inverted report dates"),
            (check_report_print, '<a href="/api/v1/chapters/60000000-0000-4000-8000-000000000001/evidence/95000000-0000-4000-8000-000000000001/versions/95000000-0000-4000-8000-000000000002/attachments/95000000-0000-4000-8000-000000000003/content">proof</a>', "raw evidence URL in report print"),
        ):
            run_structural_probe(lambda: check(value), label)

        resolutions = http_cases["stage4-07-finance-json"]["response"]["body"]["financial_resolutions"]
        executed = next(record for record in resolutions if record["refund"] is not None)
        pending = next(record for record in resolutions if record["status"] == "approved_pending_execution")
        for record, label in (
            (pending | {"refund": executed["refund"], "executed_at": executed["executed_at"]},
             "pending report refund with disbursement"),
            (executed | {"refund": None, "executed_at": None}, "executed report refund without disbursement"),
        ):
            run_structural_probe(
                lambda: check_value("#/components/schemas/FinanceReportResolution", record, label), label
            )

        booth_refund = http_cases["stage4-06-booth-execute"]["request"]["body"]
        for changes, label in (
            ({"disbursement_channel": "gcash"}, "GCash debited from booth cash"),
            ({"booth_id": None}, "booth cash refund without a booth"),
        ):
            run_structural_probe(
                lambda: check_value("#/components/schemas/RefundExecutionInput", booth_refund | changes, label),
                label,
            )
        refund_case = http_cases["stage4-06-AC-20-execute"]
        pending_financial = http_cases["stage4-06-AC-20-create"]["response"]["body"]["data"]
        approved_financial = http_cases[refund_case["before"]]["response"]["body"]["data"]
        run_structural_probe(
            lambda: check_financial_action(refund_case, pending_financial, financial_transitions, financial_policy, http_cases),
            "refund execution before Finance approval",
        )
        over_refund = refund_case | {"financial_facts": refund_case["financial_facts"] | {"unconsumed_credit_php": "749.99"}}
        run_structural_probe(
            lambda: check_financial_action(over_refund, approved_financial, financial_transitions, financial_policy, http_cases),
            "refund exceeds unconsumed credit",
        )
        forfeited = http_cases["stage4-06-AC-20-create"]["request"]["body"] | {"resolution_mode": "silent_forfeiture"}
        run_structural_probe(
            lambda: check_value("#/components/schemas/FinancialResolutionCreateInput", forfeited, "silent forfeiture"),
            "silent forfeiture mode",
        )
        open_supplier = next(case for case in settlements if case["name"] == "stage4-06-only-money-complete")
        premature = open_supplier | {"result": open_supplier["result"] | {"status": "resolved", "blocks_so_closure": False}}
        run_structural_probe(
            lambda: check_financial_settlement(premature, http_cases),
            "closure with supplier follow-up open",
        )
        complete = next(case for case in settlements if case["result"]["status"] == "resolved")
        run_structural_probe(
            lambda: check_financial_settlement(complete | {"supplier_cases": []}, http_cases),
            "closure with a required supplier commitment missing",
        )
        unpaid_handover = next(case for case in handover_cases if not case["prepare_allowed"])
        run_structural_probe(
            lambda: check_unequal_exchange_handover(unpaid_handover | {"prepare_allowed": True, "post_allowed": True}, http_cases),
            "unverified unequal-exchange replacement handover",
        )
        payment_case = http_cases["stage4-06-unequal-collected"]
        unverified = payment_case | {"financial_facts": payment_case["financial_facts"] | {"actual_payment_verified": False}}
        approved_exchange = http_cases[payment_case["before"]]["response"]["body"]["data"]
        run_structural_probe(
            lambda: check_financial_action(unverified, approved_exchange, financial_transitions, financial_policy, http_cases),
            "unverified unequal-exchange collection",
        )
        run_structural_probe(
            lambda: check_forbidden_paths(["/api/v1/chapters/{chapter_id}/policies"]),
            "public policy-mutation route",
        )
        run_structural_probe(
            lambda: check_forbidden_paths(["/api/v1/chapters/{chapter_id}/reports/booths/export"]),
            "forbidden RPT-07 export route",
        )
        run_structural_probe(
            lambda: check_forbidden_paths(["/api/v1/chapters/{chapter_id}/prepare-booth-checkout-inventory"]),
            "source-free public booth checkout posting route",
        )
        run_structural_probe(
            lambda: check_closed_objects({"Broken": {"type": "object", "properties": {"x": {"type": "string"}}}}),
            "unclosed object schema missing additionalProperties: false",
        )

        for field in ("prices_approved", "float_approved"):
            run_structural_probe(
                lambda: check_booth_checkout_gate(checkout_gate | {field: False}),
                f"checkout with unapproved {field.removesuffix('_approved')}",
            )
        run_structural_probe(
            lambda: check_booth_approver(booth_approval[1], booth_approval[1], booth_approval[2]),
            "booth preparer self-approval",
        )
        run_structural_probe(
            lambda: check_booth_rf_funding(
                rf_extension | {"shortage": rf_extension["shortage"] | {"funding": "buyer_deposit", "buyer_deposit_permitted": True}}
            ),
            "buyer-deposit procurement for a booth RF",
        )

        live_case = next(c for c in booth_sales.values() if c["operationId"] == "recordBoothLiveSale")
        manual_case = next(c for c in booth_sales.values() if c["operationId"] == "recordBoothManualSale")
        manual_sale = manual_case["response"]["body"]["data"]
        run_structural_probe(
            lambda: check_booth_sale(live_case | {"after": live_case["after"] | {"stockroom_usable": "470"}}),
            "second stockroom deduction on booth sale",
        )
        run_structural_probe(
            lambda: check_sale_references(manual_case | {
                "prior_manual_receipts": [[manual_sale["manual_or_book_id"], manual_sale["manual_or_number"]]]
            }),
            "duplicate manual OR reference",
        )
        cross_chapter = next(c for c in examples["cases"] if c["name"] == "stage4-03-duplicate-gcash")
        run_structural_probe(
            lambda: check_sale_references(manual_case | {
                "prior_payment_references": cross_chapter["prior_payment_references"]
            }),
            "duplicate cross-chapter GCash reference",
        )

        closeout = {case["name"]: case for case in examples["cases"] if case["name"].startswith("stage4-04-")}
        review = closeout["stage4-04-AC-05-independent-review"]["before"]
        for assignment in ("custodian", "cashier"):
            run_structural_probe(
                lambda: check_closeout_independence(review | {"actor_id": review[assignment + "_user_ids"][0]}),
                f"{assignment} performing independent close-out review",
            )
        blocked = closeout["stage4-04-AC-06-close-blocked"]
        success = closeout["stage4-04-AC-05-close"]["response"]
        run_structural_probe(
            lambda: check_booth_closure(blocked | {"response": success}, closeout_rules["close_booth_states"]),
            "premature closure with open ADJ, missing manual OR and unremitted cash",
        )
        summary = closeout["stage4-04-ADD-AC-10-reconciliation"]["response"]["body"]["reconciliation"]
        run_structural_probe(
            lambda: check_cash_reconciliation(summary | {"expected_cash_due_php": "1000.00"}),
            "double-subtracted float return",
        )
        good_return = closeout["stage4-04-AC-05-post-return"]
        run_structural_probe(
            lambda: check_return_movement(good_return | {"after": good_return["after"] | {"stockroom_usable": "330"}}),
            "second stockroom deduction on usable return",
        )

        unposted = closeout["stage4-04-AC-05-prepare-return"]["response"]["body"]["data"]

        overlap = http_cases["stage4-05-ADD-AC-08-overlap-approve-independent_co_approver"]["response"]["body"]["data"]
        for index, slot in enumerate(overlap["approval_route"]["required_slots"]):
            for role, actor_id in (
                ("preparer", overlap["prepared_by"]["user_id"]),
                ("affected custodian", overlap["affected_custodian_user_ids"][0]),
            ):
                invalid = deepcopy(overlap)
                invalid["approval_route"]["approvals"][index]["actor"]["user_id"] = actor_id
                run_structural_probe(lambda: check_adj_route(invalid, adj_transitions, adj_policy), f"{role} in {slot}")
        incomplete = deepcopy(overlap)
        incomplete["approval_route"]["approvals"].pop()
        run_structural_probe(lambda: check_adj_route(incomplete, adj_transitions, adj_policy), "posting before overlap fallback")
        unsalable = http_cases["stage4-05-AC-13-track1-defect-post"]["response"]["body"]["data"]
        unsalable = deepcopy(unsalable)
        unsalable["inspection"]["lines"][0]["defective_quantity"] = "0"
        unsalable["inspection"]["lines"][0]["unsalable_nondefective_quantity"] = "1"
        run_structural_probe(
            lambda: check_adj_claim_post(unsalable, {"stockroom_usable_delta": "1", "quarantine_delta": "0", "replacement_delta": "0"}),
            "auto-resalable nondefective bypass",
        )
        create = http_cases["stage4-05-AC-13-track1-defect-create"]["request"]["body"]
        missing_dr = deepcopy(create)
        del missing_dr["source"]["signed_customer_dr_evidence_id"]
        run_structural_probe(
            lambda: check_value("#/components/schemas/AdjDraftInput", missing_dr, "Track 1 missing signed DR"),
            "Track 1 without signed Customer DR",
        )
        run_structural_probe(
            lambda: check_adj_claim_limit(create["lines"], {"within_return_window": True,
                "source_quantities": {create["lines"][0]["source_line_id"]: {
                    "original_actual_quantity": "3", "prior_active_claim_quantity": "3"}}}),
            "duplicate claim exceeds original sale",
        )
        run_structural_probe(
            lambda: check_adj_claim_limit(create["lines"] * 2, {"within_return_window": True}),
            "duplicate original claim line",
        )
        unequal = http_cases["stage4-05-additional-payment-missing"]["before"]
        run_structural_probe(
            lambda: check_adj_replacement_post(unequal, {"additional_payment_verified": False}),
            "unverified unequal-exchange buyer balance",
        )
        run_structural_probe(
            lambda: check_forbidden_paths(["/api/v1/chapters/{chapter_id}/adjs/post"]),
            "source-free public ADJ posting route",
        )
        schema_probes = [
            (
                "#/components/schemas/BoothReturnInventoryInput",
                {"booth_id": unposted["booth_id"], "return_record": unposted},
                "posting an unacknowledged prepared return",
            ),
            (
                "#/components/schemas/BoothManualSaleResult",
                live_case["response"]["body"],
                "live sale success returned from the outage endpoint",
            ),
            (
                "#/components/schemas/BoothManualSale",
                manual_sale | {"electronic_or_issued": True},
                "second electronic OR on manual sale",
            ),
            (
                "#/components/schemas/BoothSale",
                manual_sale | {"payment": manual_sale["payment"] | {"verified": False}},
                "unverified GCash treated as paid",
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
                                "pointer": "max_float_php",
                                "code": "bad_value",
                                "message": "Non-RFC-6901 pointer and bad field code.",
                            }
                        ],
                    },
                },
                "invalid 422 ValidationError pointer and code",
            ),
            (
                "#/components/schemas/RecordPolicyProcedure",
                {
                    "procedure_id": "recordPolicy",
                    "action_key": "41000000-0000-4000-8000-000000000991",
                    "operator_id": "10000000-0000-4000-8000-000000000001",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target_id": "74000000-0000-4000-8000-000000000991",
                    "expected_version": 0,
                    "reason": "Financial booth_policy with only CHAPTER_HEAD approval",
                    "approvals": [
                        {
                            "id": "74100000-0000-4000-8000-000000000991",
                            "approver_id": "10000000-0000-4000-8000-000000000002",
                            "authority": "CHAPTER_HEAD",
                            "approved_at": "2026-12-04T05:00:00.000000Z",
                            "evidence_reference": "HEAD-MEMO-991",
                        }
                    ],
                    "input": {
                        "setting_key": "booth_policy",
                        "subject_id": None,
                        "ownership": "financial",
                        "value": "{\"allow_event_price_override\":false,\"allow_manual_or_booklets\":true,\"default_remittance_window_hours\":24,\"max_float_php\":\"2000.00\",\"max_manual_or_booklet_size\":100,\"require_finance_approval_for_price_override\":true,\"require_independent_closeout_review\":true}",
                        "value_schema_reference": "#/components/schemas/BoothPolicyValue",
                        "effective_from": "2026-12-04T05:05:00.000000Z",
                        "effective_until": None,
                    },
                },
                "financial booth_policy lacking FINANCE approval",
            ),
            (
                "#/components/schemas/RecordPolicyProcedure",
                {
                    "procedure_id": "recordPolicy",
                    "action_key": "41000000-0000-4000-8000-000000000992",
                    "operator_id": "10000000-0000-4000-8000-000000000001",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target_id": "74000000-0000-4000-8000-000000000992",
                    "expected_version": 0,
                    "reason": "Operational adj_operational_policy with only FINANCE approval",
                    "approvals": [
                        {
                            "id": "74100000-0000-4000-8000-000000000992",
                            "approver_id": "10000000-0000-4000-8000-000000000003",
                            "authority": "FINANCE",
                            "approved_at": "2026-12-04T05:00:00.000000Z",
                            "evidence_reference": "FIN-MEMO-992",
                        }
                    ],
                    "input": {
                        "setting_key": "adj_operational_policy",
                        "subject_id": None,
                        "ownership": "operational",
                        "value": "{\"ordinary_claim_approving_duties\":[\"SALES_REVIEWER\"],\"require_inspection_before_claim_approval\":true,\"require_recount_before_variance_approval\":true,\"return_window_days\":14,\"variance_fallback_approving_duties\":[\"INDEPENDENT_REVIEWER\"]}",
                        "value_schema_reference": "#/components/schemas/AdjOperationalPolicyValue",
                        "effective_from": "2026-12-04T05:05:00.000000Z",
                        "effective_until": None,
                    },
                },
                "operational adj_operational_policy lacking CHAPTER_HEAD approval",
            ),
            (
                "#/components/schemas/AdjOperationalPolicyValue",
                {
                    "return_window_days": 14,
                    "ordinary_claim_approving_duties": ["SALES_REVIEWER"],
                    "variance_fallback_approving_duties": ["CHAPTER_HEAD", "FINANCE"],
                    "require_inspection_before_claim_approval": True,
                    "require_recount_before_variance_approval": True,
                },
                "adj_operational_policy fallback duties lacking duty outside CHAPTER_HEAD/FINANCE",
            ),
            (
                "#/components/schemas/AdjFinancialPolicyValue",
                {
                    "allow_booth_cash_refunds": False,
                    "max_booth_cash_refund_php": "500.00",
                    "require_separate_refund_execution": True,
                    "require_refund_execution_proof": True,
                    "allowed_refund_disbursement_sources": ["chapter_treasury"],
                },
                "adj_financial_policy with non-zero booth cash max while booth cash refunds disabled",
            ),
            (
                "#/components/schemas/EvidenceCandidate",
                {
                    "evidence_id": "c4000000-0000-4000-8000-000000000999",
                    "chapter_id": "60000000-0000-4000-8000-000000000001",
                    "target": {
                        "purpose": "booth_checkout_acknowledgment",
                        "record_id": "d1000000-0000-4000-8000-000000000999",
                    },
                    "version_id": "c4000000-0000-4000-8000-000000000998",
                    "version": 1,
                    "technical_state": "invalid",
                    "uploaded_by": "10000000-0000-4000-8000-000000000012",
                    "uploaded_by_name": "Efren Booth Lead",
                    "uploaded_by_public_id": "efren.booth@ysp.invalid",
                    "uploaded_at": "2026-12-04T06:15:00.000000Z",
                    "replacement_reason": None,
                    "attachments": [
                        {
                            "attachment_id": "c4000000-0000-4000-8000-000000000997",
                            "position": 1,
                            "media_type": "image/png",
                            "byte_length": 1024,
                            "sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                        }
                    ],
                },
                "EvidenceCandidate exposing non-ready manifest",
            ),
            (
                "#/components/schemas/Stage4Conflict",
                {
                    "request_id": "55000000-0000-4000-8000-000000000998",
                    "error": {
                        "code": "booth_closure_blocked",
                        "message": "Conflict claiming intent committed.",
                    },
                    "failed_intent_committed": True,
                    "current": None,
                    "setup_blockers": [],
                },
                "Stage4Conflict claiming failed_intent_committed: true",
            ),
        ]
        for schema_ptr, payload, probe_label in schema_probes:
            try:
                check_value(schema_ptr, payload, probe_label)
            except ValueError as err:
                rejections.append(str(err))
            else:
                raise ValueError(f"Invalid-example probe unexpectedly passed: {probe_label}")
        raise ValueError("; ".join(rejections))


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"FAIL {type(error).__name__}: {error}" if isinstance(error, ValueError) else f"FAIL {type(error).__name__}")
        raise SystemExit(1) from None
