# ONCF Implementation Guide

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

**Version:** 1.0.0-draft.3\
**Status:** Informative working draft

This guide does not override [SPECIFICATION.md](SPECIFICATION.md).
The unchanged [0.2.0 guide](versions/0.2.0/IMPLEMENTATION.md) is historical.

## 1. Suggested architecture

Use a discovery client, peer registry, per-peer outbound queue, signing
layer, inbound gateway, authorization layer, atomic operation processor,
comment store, and response signer. Keep application logs separate from
the permanent minimal idempotency, admitted-sequence, suppression, and
tombstone state. Never retain comment content in these technical records.

## 2. Processing pipeline

This pipeline is for comment operations. Route federation.request, federation.confirm, and federation.cancel to the
separate Section 11 administrative handler after signature verification,
without requiring prior comment-federation authorization. Authenticated
health also has its own pre-authorization response under Section 15.1 of
SPECIFICATION.md; do not route it through comment authorization.

1. Enforce body limits, parse strict JSON, and validate version and batch wrapper.
2. Resolve the sender key; verify timestamp, nonce, exact body hash, and signature.
3. Check authorization and origin ownership.
4. Follow the exact idempotency, tombstone, validation, acceptance, collision,
   and watermark precedence in Section 7.5. Serialize changes per comment.
5. Apply delete immediately across gaps; validate skip prerequisites before admission.
6. Otherwise admit, buffer, or process in sequence. Check mutable fields
   and resulting comment state when an update reaches the head.
7. Apply content moderation without revealing a block. Consume ignored
   creates and updates; delete and skip bypass content moderation.
8. Atomically update protocol records and finalize newly unblocked operations.
9. Return current outcomes with a fresh response timestamp and signature.

An exact pending retry must report its current result, or re-supply an
expired payload. It must not be handled as an immutable cached 202 response.

## 3. Discovery example

```json
{
  "protocol": "ONCF",
  "protocol_versions": [
    "1.0.0-draft.3"
  ],
  "domain": "origin.example",
  "endpoints": {
    "federation": "https://origin.example/oncf/v1/comments",
    "health": "https://origin.example/oncf/v1/health",
    "updates": "https://origin.example/oncf/v1/updates",
    "deletions": "https://origin.example/oncf/v1/deletions",
    "skips": "https://origin.example/oncf/v1/skips",
    "control": "https://origin.example/oncf/v1/control",
    "batch": "https://origin.example/oncf/v1/batch",
    "federation_requests": "https://origin.example/oncf/v1/federation-requests"
  },
  "public_keys": [
    {
      "key_id": "example-ed25519-2026",
      "algorithm": "Ed25519",
      "public_key": "BASE64URL_PUBLIC_KEY",
      "status": "active",
      "created_at": "2026-12-01T00:00:00Z"
    }
  ],
  "updated_at": "2026-12-15T10:00:00Z",
  "supports_automatic_federation": true,
  "capabilities": {
    "supports_new_comments": true,
    "supports_deletions": true,
    "supports_edits": true,
    "supports_vote_updates": false,
    "supports_images": true,
    "supports_videos": true,
    "supports_links": true,
    "links_to_original_comment": true,
    "links_to_original_website": true,
    "links_to_original_author_profile": false
  },
  "contact_emails": [
    "federation@origin.example"
  ]
}
```

The public key above is a placeholder, not a valid test key. Real keys,
hashes, canonical bytes, and signatures are in [TEST_VECTORS.json](TEST_VECTORS.json).

## 4. Create

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "create",
  "operation_id": "550e8400-e29b-41d4-a716-446655440000",
  "sequence": 1,
  "comment_id": "comment-123@origin.example",
  "comment": {
    "id": "comment-123@origin.example",
    "original_domain": "origin.example",
    "news_url": "https://news.example/article/123",
    "comment_url": "https://origin.example/comments/123",
    "author_id": "user-opaque-456",
    "author_name": "Example Author",
    "content": "An example comment.",
    "published_at": "2026-12-15T10:00:00Z",
    "language": "en",
    "bot": false
  }
}
```

## 5. Updates and removal of optional fields

These examples assume that the receiver advertises edits and vote updates.
The content update removes the origin URL and all images; omitted videos,
links, and votes remain unchanged.

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "update",
  "operation_id": "550e8400-e29b-41d4-a716-446655440001",
  "sequence": 2,
  "comment_id": "comment-123@origin.example",
  "update_type": "content",
  "comment": {
    "id": "comment-123@origin.example",
    "content": "The corrected comment text.",
    "comment_url": null,
    "images": [],
    "updated_at": "2026-12-15T10:15:00Z"
  }
}
```

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "update",
  "operation_id": "550e8400-e29b-41d4-a716-446655440002",
  "sequence": 3,
  "comment_id": "comment-123@origin.example",
  "update_type": "votes",
  "comment": {
    "id": "comment-123@origin.example",
    "upvotes": 12,
    "downvotes": 1
  }
}
```

### 5.1 Author avatars and migration

Implementations should treat author avatars as optional
presentation metadata belonging to individual comments rather
than as a synchronized author profile.

When negotiating `1.0.0-draft.3`, implementations may continue
using the documented [KillBait avatar extension](extensions/killbait-author-avatar.md)
where its semantics are agreed by both peers. Otherwise, avatar
metadata should be omitted.

Implementations MUST NOT assume that the legacy extension supports
avatar-only updates or explicit removal.

When negotiating a version that defines the standard avatar
field, prefer `comment.author_avatar_url` and omit the legacy
avatar member. Apply the precedence and removal rules in
Section 23.1 of SPECIFICATION.md.

Keep avatar metadata separate from local user accounts, author
identity, profile links, and image attachments.

A receiver may retain the supplied URL without fetching the
image. Local defaults, privacy-preserving proxies, and authorized
caching are possible presentation strategies, subject to the
security requirements in Section 5.1 of SPECIFICATION.md.

Migration does not rewrite queued or previously transmitted
operations. Existing operation identifiers, sequence numbers,
and fingerprints remain subject to the negotiated version's
rules.

There is no requirement to backfill avatars or update all
historical comments by the same author.


## 6. Recovery and deletion

Suppose sequence 2 was consumed, sequence 3 was transmitted but cannot
complete, and the sender abandons it after retry/recovery assessment.
Send a new skip at sequence 4. This preserves the receiver's current
content and votes, consumes 4, and abandons the unconsumed sequence 3.

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "skip",
  "operation_id": "550e8400-e29b-41d4-a716-446655440003",
  "sequence": 4,
  "comment_id": "comment-123@origin.example"
}
```

An already final sequence-3 result remains unchanged. A pending sequence-3
result becomes 200 ignored/sequence_skipped. If create was never consumed,
skip is rejected with recovery_requires_create; resend the original create
or delete the origin comment. Skipping deliberately loses abandoned updates,
so later content updates should carry all mutable values that need correction.

If the origin comment is deleted, send this operation. It applies even
when sequences 3 and 4 never arrived, the author is blocked, or either
direction is paused. Its tombstone is permanent, even for an unknown comment.

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "delete",
  "operation_id": "550e8400-e29b-41d4-a716-446655440004",
  "sequence": 5,
  "comment_id": "comment-123@origin.example"
}
```

## 7. Responses and batch isolation

A create or update handled visibly or silently suppressed uses the same
public response, without a moderation disposition:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "accepted",
  "operation_id": "550e8400-e29b-41d4-a716-446655440000",
  "code": "success"
}
```

For sequence 3 received while 2 is missing:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "pending",
  "operation_id": "550e8400-e29b-41d4-a716-446655440002",
  "code": "sequence_gap",
  "retry_after": 60,
  "details": { "expected_sequence": 2 }
}
```

While the payload remains buffered, arrival of 2 lets the receiver finalize
3; its retry returns that final outcome instead of the old pending response.
If buffering expires after seven days, the receiver may instead return
HTTP 503 with this non-final result:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "pending",
  "operation_id": "550e8400-e29b-41d4-a716-446655440002",
  "code": "pending_expired"
}
```

The operation keeps its sequence reservation. An explicit recovery retry
re-supplies the original data under the same ID; it may still be pending
if the gap remains. A 503 pending_expired response does not require the
202 polling delay field. Administrative requests use their separate
30-day deadline in Section 11. A batch wraps complete operation objects
in an operations array with the same protocol_version. A valid batch
containing an oversized comment and an independent valid create returns
HTTP 200, for example:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "processed",
  "code": "batch_processed",
  "results": [
    {
      "index": 0,
      "operation_id": "550e8400-e29b-41d4-a716-446655440020",
      "http_status": 413,
      "status": "rejected",
      "code": "payload_too_large"
    },
    {
      "index": 1,
      "operation_id": "550e8400-e29b-41d4-a716-446655440021",
      "http_status": 200,
      "status": "accepted",
      "code": "success"
    }
  ]
}
```

The 1 MiB or 100-operation limits reject the entire batch with HTTP 413.
A known control or negotiation operation value is a whole-batch structure
error. A health-shaped object without an operation is an individual error;
it must never be treated as a health check.
Unknown or missing comment-operation types and mismatching per-operation
versions are individual errors in an otherwise valid wrapper.
For an individual 202 or 429 result, retry_after belongs inside that signed
result; it has no separate HTTP header. A top-level HTTP 200 must never
hide an individual error from the sender.

## 8. Signature implementation notes

Hash exact HTTP bytes for ONCF-Content-Hash. Independently fingerprint
each operation using Section 8's canonical JSON, so whitespace, object-key
order, or rebatching does not change its identity. Do not confuse these hashes.

For each HTTP attempt, generate a fresh UUID v4 ONCF-Request-Id, nonce,
timestamp, and signature. Request signatures bind the request ID.
Response signatures bind the echoed ID, HTTP status, method, path, domains,
version, timestamp, key ID, and body hash in the exact Section 17.4 order.
Verify the response before recording any operation outcome.

[TEST_VECTORS.json](TEST_VECTORS.json) contains test-only public keys and
valid signatures over exact bodies. The timestamps are fixed fixtures:
freeze the clock when testing freshness. No private production key is used.

## 9. Queues, capabilities, and pause

Assign sequences at first transmission. Never silently discard an operation
that has been sent. Retain its exact semantic data until a final result,
covering skip, or delete. Stop routine retries after 7 days and initiate
Section 7.8 recovery. Respect Retry-After, including during recovery.
A skip cannot recover an unconsumed create, and cannot abandon deletion.

Do not revalidate capability support for operations already admitted to the
receiver's pending queue. If an update is rejected before admission, repair
it with a new operation ID at the unreserved sequence or recover with skip.
Do not change the body under its old operation ID.

A responder's federation_status describes its outgoing stream; consult
accepting_operations before sending to it. An outgoing pause does not
block incoming operations. Health, control, and delete remain eligible
during pauses. For example, an outgoing pause announcement is:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation": "federation.pause",
  "operation_id": "550e8400-e29b-41d4-a716-446655440030",
  "control_sequence": 1,
  "reason": "Maintenance",
  "timestamp": "2026-12-15T10:30:00Z"
}
```

A later resume uses a new operation ID and a greater control_sequence;
a delayed pause must not override it.

## 10. Security and validation

Keep private keys secret, reject revoked keys, refresh unknown keys,
validate origin ownership on every operation, enforce replay and size
limits, protect media fetchers against SSRF, and interpret neither content
nor names as HTML. Do not expose moderation decisions in response fields.
Use atomic updates for content, watermarks, idempotency, and tombstones.

Run `node scripts/verify-docs.mjs` to check documentation examples,
links, frozen historical files, canonical fingerprints, and signed fixtures.
This validates the documentation and cryptographic examples; it does not
replace interoperability tests of an actual implementation. Attribution
under documentation_attribution at the root of a JSON fixture describes
the documentation file only. It is not an ONCF message field or extension
and is not part of an operation fingerprint or signature input. Replay
only the specified body_utf8 and headers when using a signed fixture.

## 11. Manual rules and automatic negotiation

Discovery capabilities are global offers. The three links_to_* flags do
not impose identical rules on every peer. For example, a website may
offer comment and website links globally but manually agree to show only
website links for web-a.example. Its health response to that peer sets
the effective comment-link flag to false.

Record both directions' manual rules and the same shared UUID agreement_id
before confirming. To replace a relationship manually, reject unconfirmed
requests received locally or resolve cancellation of requests initiated
locally at the authoritative peer. Do not invent a peer's final decision.
The ID references the locally approved record; it
does not encode link rules or permit installing rules from a remote message.
Agree profile-link destinations manually; do not infer them from author_id.
A true link flag links available public destinations; it does not make an
optional comment URL mandatory or remove plain-text attribution when the
target is absent. A change of rules needs a new shared agreement_id. A renewal after
revocation needs a new relationship_id too. Comment sequence and tombstone
history survives either change.

Administrators may agree a source-IP allowlist independently per direction.
This is illustrative local configuration, not an ONCF wire field:

```json
{
  "peer_domain": "web-a.example",
  "source_ip_allowlist": [
    "198.51.100.10/32",
    "2001:db8:40::/48"
  ],
  "restricted_operations": [
    "create",
    "update",
    "delete",
    "skip",
    "batch"
  ]
}
```

Validate the observed source or a trusted proxy's validated source.
Never trust arbitrary forwarding headers or request-supplied addresses.
Signatures and authorization still apply, even for an allowed source.
source_ip_not_allowed reserves no sequence and may be retried after manual
correction with the same operation ID. Deletions remain subject to the list.
The list's optional extension to administrative messages must be agreed.

### 11.1 Submit and obtain provisional approval

After A's administrator approves starting a negotiation and B advertises
supports_automatic_federation: true, A sends this signed request:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "requesting_domain": "web-a.example",
  "target_domain": "web-b.example",
  "operation": "federation.request",
  "operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "contact_emails": [
    "federation@web-a.example"
  ]
}
```

This expresses interest; it does not authorize B. B authenticates A before
comment authorization exists and returns signed HTTP 202:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "requesting_domain": "web-a.example",
  "responding_domain": "web-b.example",
  "expires_at": "2027-01-14T10:00:00Z",
  "contact_emails": [
    "federation@web-b.example"
  ],
  "status": "pending",
  "code": "federation_pending",
  "request_state": "pending",
  "retry_after": 300
}
```

The Retry-After header also equals 300. Clients use the signed body value.
The 30-day deadline is fixed by B at first admission. Poll the identical
semantic request and original operation ID, including contacts, with fresh
transport credentials. B's administrators manually review and coordinate
rules with A. Their notifications and mail systems are outside ONCF.

After manual approval of agreement 550e8400-e29b-41d4-a716-446655440071, B returns HTTP 202:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "requesting_domain": "web-a.example",
  "responding_domain": "web-b.example",
  "expires_at": "2027-01-14T10:00:00Z",
  "contact_emails": [
    "federation@web-b.example"
  ],
  "status": "pending",
  "code": "federation_accepted",
  "request_state": "accepted",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440071",
  "approved_at": "2026-12-15T11:00:00Z",
  "retry_after": 300
}
```

Acceptance remains provisional. B must not send yet; A may still reject
the negotiated rules or cancel. This response is not a permanent final
idempotency outcome, and polling may later report a different request state.

### 11.2 Confirm the exact approved agreement

A verifies the signed acceptance, IDs, deadline, and its own administrator's
approval of the same agreement. It durably prepares incoming authorization
for B with relationship_id 550e8400-e29b-41d4-a716-446655440040, while keeping outgoing transmission
paused. Then it sends this distinct signed message:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "requesting_domain": "web-a.example",
  "target_domain": "web-b.example",
  "operation": "federation.confirm",
  "operation_id": "550e8400-e29b-41d4-a716-446655440041",
  "request_operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440071"
}
```

B atomically checks the unexpired accepted state, original requester, and
still-current agreement_id before granting authorization. A manual activation
of a different relationship or withdrawal of the approved rules must reject
the outstanding request rather than let a late confirmation overwrite it.
Its successful HTTP-200 response identifies the confirmation attempt:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation_id": "550e8400-e29b-41d4-a716-446655440041",
  "requesting_domain": "web-a.example",
  "responding_domain": "web-b.example",
  "expires_at": "2027-01-14T10:00:00Z",
  "contact_emails": [
    "federation@web-b.example"
  ],
  "request_operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "status": "processed",
  "code": "federation_confirmed",
  "request_state": "confirmed",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440071",
  "relationship_id": "550e8400-e29b-41d4-a716-446655440040",
  "approved_at": "2026-12-15T11:00:00Z",
  "decided_at": "2026-12-15T11:05:00Z"
}
```

A poll of the original request instead uses operation_id 550e8400-e29b-41d4-a716-446655440040, omits
request_operation_id, and otherwise returns the same confirmed outcome.
B may send after confirmation and matching signed peer health; A is already
prepared to receive. A must verify this response and matching current peer
health before it begins ordinary sending. Health includes authorized,
relationship_id, and agreement_id; all must match local current records.

If the confirmation response is lost, retry the same confirmation ID and
body. Never create a new confirmation just to retry. A cached confirmation
is historical and does not restore authorization after local revocation.
Revoked relationship IDs and old agreement IDs must not be reinstalled.
Authenticated health is available before authorization with false/null
authorization fields, so setup never depends on sending a comment as a probe.

### 11.3 Cancellation, expiry, races, and crossed requests

As an alternative before confirmation, A can withdraw with:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "requesting_domain": "web-a.example",
  "target_domain": "web-b.example",
  "operation": "federation.cancel",
  "operation_id": "550e8400-e29b-41d4-a716-446655440042",
  "request_operation_id": "550e8400-e29b-41d4-a716-446655440040"
}
```

For a pending or accepted request, cancellation succeeds with its own
HTTP-200 processed/federation_cancelled result identifying the cancel ID
and request_operation_id. Polling the original request then returns:

```json
{
  "protocol_version": "1.0.0-draft.3",
  "operation_id": "550e8400-e29b-41d4-a716-446655440040",
  "requesting_domain": "web-a.example",
  "responding_domain": "web-b.example",
  "expires_at": "2027-01-14T10:00:00Z",
  "contact_emails": [
    "federation@web-b.example"
  ],
  "status": "rejected",
  "code": "federation_cancelled",
  "request_state": "cancelled",
  "decided_at": "2026-12-15T11:02:00Z"
}
```

Confirmed, rejected, expired, and cancelled are terminal request states.
A new confirm or cancel targeting any terminal state gets 409
federation_request_closed. Exact retries of successful messages return
their historical results without executing the transition again.

A must not send confirm and cancel concurrently. If they race anyway,
the first atomic terminal transition wins. A losing cancellation cannot
undo a confirmed relationship; administrators revoke it manually. Local
withdrawal immediately stops A's own preparation/sending and a delayed
response must not restore them.

At or beyond expires_at, an unconfirmed request becomes expired before a
new approval, confirmation, cancellation, or pending poll is processed.
Acceptance and polling do not extend the deadline. The 30-day lifecycle
is independent of the seven-day routine retry period for comment operations.

Only one negotiation per pair may be outstanding across both directions
and versions. Crossed submissions may both receive conflicts; administrators
choose a direction, cancel any admitted losing request, clear local intent,
and submit a fresh request ID. Clients do not loop automatically with new IDs.
A new request cannot change an already active relationship.

Disabling automatic submissions blocks new requests, but existing polls,
confirmations, and cancellations remain available. Requests using a version
withdrawn after outstanding negotiations close receive unsupported_version;
retained records are never silently moved to another version.

Contact emails are optional coordination metadata, preferably monitored
role accounts. They are not identity credentials or author fields.
Request contacts are fingerprinted and stay unchanged on polls; confirm
and cancel reference the original request without repeating contacts.
Response contacts may change without changing a terminal technical outcome.
Contacts needed for coordination are stored separately from permanent
minimal idempotency records.

The [federation scenarios](FEDERATION_SCENARIOS.json) cover successful
setup, lost responses, deadline boundaries, cancellations, wrong agreements,
and terminal-state races. They complement signed fixtures and conformance
scenarios; no live federation server is implemented here.
