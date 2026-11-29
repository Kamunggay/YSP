# Stage 3 committed WebSocket notifications and authorized resynchronization

Candidate contract for [specification #38](https://github.com/Kamunggay/YSP/issues/38), ticket 07.
[Events schema](events.schema.yaml) defines the closed wire envelope. The [event registry](events.yaml)
binds its subjects to current HTTP versions, authorized refreshes, and event dispositions.
[OpenAPI](openapi.yaml) governs HTTP reads and writes. The [Stage 1 agreement](../stage1/notifications.md)
governs inherited transport and authorization. The [Stage 2 registry](../stage2/events.yaml) governs its
existing event dispositions.

## Commit and delivery

Leader owns the existing Reverb outbox, channel authorization, and revocation fencing. Glenn owns Buyer and
Sales Order notices and the UI refresh handlers. Efren owns Sales Invoice, Payment, and Customer Release notices.
The committing transaction persists the corresponding outbox intents with domain state, histories, and action receipts.
Internal participants contribute to that transaction. Persist one intent per affected event subject per commit.
Deliver after commit and retain the same `event_id` across retries and recipients. A rejected or rolled-back
transaction, a no-op, an identical `X-Action-Key` replay, and all safe GETs emit zero committed notices.

Store chapter intents on `private-stage1.chapter.{chapter_id}`. Deliver them only on
`private-stage1.chapter.{chapter_id}.user.{user_id}` after the existing `authorizeChapterNotifications` admission.
Use `authorizeSessionNotifications` and `private-stage1.user.{user_id}` for existing Stage 1 session notices.
Before each recipient dispatch, recheck the enabled account, owned live socket and current full MFA session,
active membership of the event chapter, and the subject-level read authorization in the registry.
Apply inherited audience rules independently to each Stage 1 or Stage 2 co-emission. A recipient can qualify
for one notice from a transaction and be ineligible for another. Fence subsequent dispatch and disconnect or
unsubscribe affected sockets when membership, duty, account or MFA access is revoked. Each refresh GET
independently applies current authorization and the existing uniform denial and recovery responses.

Each Stage 3 notice carries exactly `event_name`, `event_id`, `committed_at`, `chapter_id`, `resource_kind`,
`resource_id`, `resource_version`, and `material_version`. Use lower-case UUIDv4s, UTC RFC 3339 commit
time with six fractional digits, and the subject's committed integer versions. The envelope excludes buyer
identity and contact details, human references, amounts, account and transaction information, stock quantities,
status, evidence metadata or bytes, action keys, and recipient information. Clients learn current domain
details through authorized HTTP reads.

## Cross-stage changes

| Commit | Notices and conditions |
| --- | --- |
| `postCustomerRelease` | Customer Release, its updated Sales Order, and one Stage 1 stock-lot notice per physically changed lot. The same SO and release notices invalidate affected line coverage reads. |
| `postReceivingReport` | Preserve all Stage 2 dispositions, including stock-lot notices and conditional PO, DA and discrepancy notices. Add one SO notice per funded SO with newly committed `backorder_replenished_protected` reservations from the accepted PO-RM. |
| `cancelSalesOrder` | Sales Order and one Stage 2 RepF or Purchase Order notice per linked open record actually flagged `linked_demand_canceled`. These RepF/PO updates leave their material versions unchanged. |
| `processDueSoDeadlines` | Sales Order per committed SO transition and Sales Invoice per committed automatic SI adjustment, for both inline processing and scheduled catch-up. An inline transition persists its notices only if the enclosing transaction commits. |

RepF funding-gate validation and evidence binding checks retain their caller's existing dispositions.
Policy commits reuse Stage 1 chapter setup notices and deliver private session notices to affected users
when their effective authority policy or limits change. Paper evidence creation or
supersession retains the Stage 1 paper-evidence notice. Related writes should use the exact dispositions in
the registry, including the Stage 3 additions to inherited operations.

`listOfficerAlerts` derives the caller's feed from current authorized state. Committed contact records
can clear an expiry alert at the same SO version. A pure clock observation, such as an overdue paid pickup
without a committed state change, creates no outbox intent. Refresh the mounted alert feed on reconnect,
focus, and at known deadline boundaries through its authorized GET. Stage 3 defines zero synthetic alert events.

## Refresh and recovery

- Scope reconciliation to the active user, chapter and subject. Deduplicate by `event_id` and ignore a subject
  version strictly older than the last successful current GET. An unseen `event_id` at the same version still
  invalidates affected mounted reads. For example, a new Sales Order communication can change the
  communications collection and alert feed while leaving the SO at version 9. Track one follow-up GET for
  a subject dirtied while its read is in flight and discard responses from abandoned request generations.
- Revalidate only affected, mounted queries from `refresh_operations`. For inherited notices, combine these
  additions with the Stage 1 or Stage 2 owning registry and any Stage 2 co-emission refreshes. For example,
  a Stage 1 stock-lot notice after a Customer Release retains the Stage 2 alert and inventory refreshes
  and adds the Customer Release related-record view. Use the current selectors and cached,
  authorized relationships already known to those queries. If the notice omits a related ID, invalidate the
  applicable mounted list or projection without using a guessed ID. Restart expired pagination at
  `409 snapshot_stale`. Treat print endpoints as mounted previews, with printing initiated by the user.
- On initial connection, reconnect, or focus after a disconnect, mark mounted state stale and hold consequential
  submissions. Recheck `readCurrentSession`, `listMyChapterMemberships`, `readChapterContext`, and
  `readChapterAccess`. Reauthorize the owned socket through the existing Stage 1 routes, await subscription
  acknowledgment, and buffer hints while refreshing mounted permitted GETs, including scoped alerts and Finance
  report views. Drain buffered hints with current reads and resume permitted submissions after reviewing any
  changed material. Delivery has no replay cursor or cross-subject ordering guarantee.
- Recover pending same-person intents using the original local action key with `findSalesOperationByKey`,
  `findFinanceOperationByKey`, or `findCustomerReleaseOperationByKey`, or use the corresponding
  `readSalesOperation`, `readFinanceOperation`, or `readCustomerReleaseOperation` receipt. Recovery uses
  safe GETs only. A missing receipt or notice leaves the commit outcome unknown. A notice, reconnect, or
  receipt refresh never resubmits a mutation or authorizes another handover.
- Keep dirty forms in memory under the current user, origin chapter, subject and base material version.
  Stage refreshed server data alongside the draft and require explicit comparison and reconfirmation for
  changed material. Never overwrite dirty edits, silently merge signed material, or auto-submit. When
  changing chapters, leave the old subscription, abandon its requests, clear its rendered state, and
  park permitted drafts under the origin chapter. Membership or duty revocation, account disable, sign-out,
  and verified identity replacement purge forbidden projections, local action keys and draft buffers.
  Session expiry may suspend access to an in-memory draft until verified same-user reauthentication.

## Validation and acceptance

Run the [pinned validator](validate.py) normally and with `--invalid-example` using
[`validation-requirements.txt`](validation-requirements.txt). It checks closure, canonical subject and version
bindings, safe-GET refreshes, disposition coverage and worked wire cases. Negative examples exercise private
fields, invalid kinds, and malformed envelope values. The later Stage 3 runtime acceptance must exercise
delivery and revocation, lost or duplicate messages, deadline and receiving co-emissions, and recovery with
preserved edits on connected laptops over HTTPS/WSS.
