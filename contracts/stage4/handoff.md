# Stage 4 combined contract handoff

Use the [OpenAPI contract](openapi.yaml) for HTTP wire behavior, the [operation agreement](agreement.md) for authority and transactions, and the [worked examples](examples.yaml) for expected results. The [event registry](events.yaml), [event schemas](events.schema.yaml) and [notification agreement](notifications.md) define committed delivery and recovery. The [handoff manifest](handoff.yaml) records ownership, requirement links and inventories. The [Stage 4 implementation plan](../../docs/MVP-IMPLEMENTATION-PLAN.md#9-stage-4--booths-adj-and-complete-stockmoney-close-out) defines the runtime gate.

## Review checklist

- Efren verifies booth and ADJ stock posting, reconciliation and reporting, and separate Finance approval and refund execution. Check signed material, independent approvals and atomic source-linked writes.
- Glenn verifies the additive RF and scoped eligible-stock seams and owns the Stage 4 UI. Use server-filtered pickers, preserve entered values and field errors, support both acknowledgment modes, use browser sessions and CSRF, and recover interrupted writes through authorized receipts. Officers use searchable labels in place of entering internal IDs, versions or evidence hashes.
- Leader verifies controlled CLI setup, evidence binding, supplier commitments, Alerts and Control, private subscriptions and authorized refresh. Coordinate the combined review and check inherited Stage 1?3 seams.

Install pinned dependencies with `python -m pip install -r contracts/stage4/validation-requirements.txt` in an isolated Python environment. Run `python -B contracts/stage4/validate.py --invalid-example` and expect exit 1 with named rejections, then run `python -B contracts/stage4/validate.py` and expect exit 0.

## Downstream acceptance

Provision approved setup with the CLI and collect authenticated HTTP/MySQL and multi-laptop HTTPS/WSS browser evidence during runtime implementation.

| Downstream scenario | Required runtime and browser evidence |
| --- | --- |
| booth-custody | Check out 100, sell 30 and return 70 so booth custody is zero and stockroom is down 30. Exercise RF and stock pickers and hand oversale to Track 1. |
| open-closeout | Post good returns while damage, variance or unremitted cash blocks closure. Reconcile float and sales cash separately from GCash and link each blocker. |
| manual-outage | Use separate paper receipt entry, retain original and entry times, reject duplicate receipts and cross-chapter payment reuse, and reconcile void, missing and unused numbers. |
| ordinary-and-defective-claims | Exercise both source types and reject duplicate or excess claims. Inspect before approval, quarantine unsalable units and post signed replacements using both evidence modes. |
| variance-independence | Recount and post once. Reject preparer and custodian in every slot and require a second eligible actor under duty overlap. |
| financial-settlement | Verify separate refund approval/execution, extra payment before replacement, and funded cancellation staying open until money and linked supplier disposition settle. |
| authorized-queries-and-refresh | On authorized laptops compare filtered reports and print, refresh on reconnect, recover writes as original actor and verify revoked access and searchable inputs. |

## Human review

| Reviewer | Status |
| --- | --- |
| Efren | Pending actual combined review |
| Glenn | Pending actual combined review |
| Leader | Pending actual combined review |
