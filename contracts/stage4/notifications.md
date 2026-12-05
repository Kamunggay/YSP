# Stage 4 committed WebSocket notifications and authorized resynchronization

Candidate contract for [specification #51](https://github.com/Kamunggay/YSP/issues/51).
The [event schema](events.schema.yaml) owns the Stage 4 wire envelope. The
[event registry](events.yaml) owns emission and refresh mappings.
[OpenAPI](openapi.yaml) owns the HTTP operations. The [Stage 1 notification agreement](../stage1/notifications.md)
governs authorization and delivery. Preserve Stage 1–3 event contracts and refresh mappings.

## Commit and delivery

Persist one outbox intent per affected event kind and subject in the same transaction as the
business change, with final committed IDs and versions. Co-emissions use the same commit and
their owning stage's envelope. A nested write can change an authorized projection at the same
parent version. Use the parent ID and its actual versions. Each resulting notice has its own
event ID, stable on delivery retry. Rejection, rollback, no-op and identical action-key replay
produce zero new intents. Synchronous participants rely on their caller to persist intents.

Leader owns Reverb, outbox dispatch and supplier follow-up notices. Efren owns the other Stage 4
intents. Glenn owns client resynchronization. Use the existing logical chapter and per-user
delivery channels and existing session/chapter authorization operations. The chapter channel
has no shared subscriber payload. Dispatch rechecks the recipient's enabled account, full MFA
session, active URL-chapter membership and current authorization for the specific subject GET.
Recipient scope is checked even when the user could read a related record. Use the inherited
uniform denial responses. Skip revoked recipients, disconnect affected sockets on authority loss,
and deny reauthorization without revealing record existence. A stale subscription confers no
read access. Each refresh repeats its own HTTP authorization.

The payload contains only the eight schema fields. Amounts, receipt references, notes, evidence,
payer details and recipient information are absent. Alert rows are derived by the authorized
alerts GET. Time evaluation and viewing reports or alerts emit zero notices. Refresh mounted
alerts at applicable deadline boundaries, on focus and on reconnect.

## Consumer refresh and recovery

Scope mounted data and event deduplication to the current user and chapter. Ignore duplicate
event IDs and versions strictly below the latest successful current subject GET. An unseen ID
at equal parent version still invalidates affected mounted queries. This covers float, count,
remittance and approval entries, quarantine disposition, supplier contacts and other nested
changes. Reconcile through the listed safe GETs with existing selectors and authorized cached
links. When a related ID is unavailable, invalidate the mounted projection without guessing an
ID. Combine inherited-event additions with prior refresh mappings. Coalesce concurrent
invalidations and refresh again if a notice arrives during the read. Drop stale request
generations and restart expired snapshots. Refresh an HTML print preview only when mounted
and leave physical printing to the officer.

On disconnect, mark live projections stale and hold consequential submissions. On initial
connection, reconnect or focus following disconnect, call `readCurrentSession`,
`listMyChapterMemberships`, `readChapterContext` and `readChapterAccess`. Reauthorize the
owned subscription through the inherited routes, await acknowledgment and buffer hints
while current permitted GETs refresh mounted
subjects, lists, alerts and reports. Drain buffered hints through current reads. Delivery
provides no replay cursor or cross-subject ordering guarantee.

For an uncertain submission, keep its original actor, operation name and action key. Use the
authorized booth, ADJ, finance or procurement GET /by-key lookup, or the corresponding GET
receipt by operation ID. A failed or absent lookup leaves the outcome unknown. A notice,
disconnect, reconnect or lookup never automatically retries an unsafe request or authorizes
another fulfillment. Resume consequential actions only after authority and relevant current
material have been checked.

Keep dirty edits in memory under the user, chapter, subject and base material version. Stage
incoming server data alongside the draft. Require explicit comparison and reconfirmation when
material changes. Chapter switch leaves the old subscription, abandons old requests and parks
still-permitted drafts under their original chapter. Duty or membership loss, account disable,
sign-out or identity replacement clears forbidden projections, drafts and local action keys.
An expired session may suspend access to drafts pending same-user reauthentication.
