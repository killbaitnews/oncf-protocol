# ONCF Conformance

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

**Version:** 1.0.0-draft.3\
**Status:** Working draft

## 1. Purpose

[SPECIFICATION.md](SPECIFICATION.md) defines normative behavior.
These levels apply only to the explicitly negotiated version; they are
not certification of interoperability. Historical levels are preserved
in [versions/0.2.0/CONFORMANCE.md](versions/0.2.0/CONFORMANCE.md).

## 2. Conformance levels

### ONCF Core

Core MUST support domain discovery, bilateral authorization, Ed25519
request and response signatures, request-ID correlation, health,
create, delete, skip recovery, individual and batch endpoints, control
messages, idempotency, ordered processing, permanent tombstones, local
blocking, and the standard response rules. It MUST advertise
supports_new_comments and supports_deletions as true and every optional
capability accurately as a boolean. Skip has no optional capability flag.
Core MUST advertise global capabilities and supports_automatic_federation;
false is conformant when only manual setup is implemented. Configured
source-IP allowlists and manually agreed link rules MUST be enforced.

### ONCF Extended

Extended supports Core plus one or more optional capabilities: edits,
vote updates, media, explicit links, original-content navigation, or the
automated request workflow with mandatory manual approval.
Only supported capabilities may be advertised as true.

### ONCF Full

Full supports Core, every optional comment capability, and the automated
request workflow with mandatory manual approval. Administrative policy may
disable new requests, in which case supports_automatic_federation is false.
Every capability field MUST be advertised accurately.

## 3. Required behavior to verify

A conformance suite SHOULD exercise these independent scenarios:

1. Discovery domain, endpoint, version, and key consistency; reject relayed
   operations from an authenticated domain other than the comment origin.
2. Exact request/response bytes and Ed25519 signatures, including changed
   HTTP status, path, domain, body, or request ID causing verification failure.
3. Timestamp windows, nonce reuse, malformed or duplicate headers, and
   signed application errors versus unsigned transport failures.
4. Distinct authorization and authentication failures; a pause changes neither.
5. Equal semantic operation data with different whitespace or object-key
   order, including moving between a batch and an individual request.
6. Same-ID changed data returning duplicate_operation_conflict before
   sequence checks, including after deletion.
7. Pending 202 becoming a final outcome after the missing sequence arrives;
   retrying final results returns the stored outcome with a fresh signature.
8. Different IDs claiming an admitted sequence returning sequence_conflict;
   an unknown ID in a skipped range returning stale_operation.
9. A valid delete bypassing missing create or update sequences, author
   blocks, and pauses; deletion finalizes all pending operations.
10. Permanent unknown-comment tombstones rejecting delayed creates;
    exact historical final retries preserve their original outcomes.
11. Seven-day pending expiry discarding content but retaining reservations;
    exact re-supply, recovery skip, and deletion all make progress. A 503
    pending_expired result is not subject to the 202 retry_after requirement.
12. Skip abandoning a range without changing content; recovery_requires_create
    when create was not consumed; skipped pending outcomes becoming final.
13. Pre-admission permanent rejection reserving no sequence; correction under
    a new ID at that sequence; post-admission rejection consuming its sequence.
14. Blocking returning accepted/success without disposition, consuming
    sequences, suppressing updates, and never preventing delete or skip.
15. Reply behavior for unknown and deleted parents, including suppressed
    streams and preservation of existing replies after deletion.
16. Per-comment 413 failures, unknown/missing operation types, and inner
    version mismatches isolated in HTTP-200 batches; whole-batch 413 for
    size/count limits and 400 for malformed wrappers or the explicitly
    forbidden control/negotiation operation values. A health-shaped entry
    without an operation remains an individual error, never a health check.
    Per-result 202/429 timing has no per-result HTTP header.
17. Update allowlists, immutable in_reply_to, omission preservation,
    empty-array replacement, comment_url null removal, and updated_at rules.
18. Capability changes before admission versus already buffered operations;
    media omission or removal without disabling core comment reception.
19. Independent outgoing federation_status and incoming accepting_operations;
    health/control/delete remaining eligible during pause; monotonic control
    sequences preventing delayed pause from overriding resume.
20. Exact required fields, consistent status/code/HTTP combinations, origin
    URL normalization, strict JSON, collection limits, and SSRF protections.

21. Global discovery links_to_* offers versus manually approved per-peer
    rule records and effective health flags; matching shared agreement_id
    and a new ID when the manual agreement changes.
22. Optional source-IP allowlists, trusted proxy source handling, IPv4/IPv6
    normalization, and signature verification even for allowed IPs.
    Denial consumes no sequence and may retry after manual correction.
23. Discovery supports_automatic_federation false permitting manual setup;
    true requiring all three negotiation message types at the advertised endpoint.
24. Signed request, confirmation, cancellation, and health before comment
    authorization, without permitting comment or control operations.
25. B's manual approval remaining provisional (202 accepted) without
    activation; A's confirmation identifying the same manually approved agreement.
26. A's durable incoming preparation before confirmation, paused outgoing
    traffic until verified confirmation and matching signed current health.
27. Lost confirmation response retried using the same operation ID; final
    historical results never reapplied as new authorization after revocation.
28. Pending and accepted requests expiring at the fixed 30-day deadline;
    deadline checked before approval/confirmation/cancellation, including equality.
29. Confirmation/cancellation serialization, premature confirmation,
    wrong agreements, terminal rejection, and no new action reopening a final state.
30. Crossed submissions and concurrent versions limited to one negotiation
    per pair; manual conflict resolution without automatic new-ID loops.
31. Disabling new submissions while allowing existing polls, confirmations,
    and cancellations; version withdrawal closes outstanding negotiations first.
32. Optional contact_emails; omission accepted, changed request contacts
    conflicting with the fingerprint, response metadata excluded from final records.
33. Signed body retry_after matching Retry-After for all 202 and 429 responses.
34. Matching current health IDs before first sending, false/null fields before
    authorization, and stale approval never restoring revoked local consent.
35. Administrator notification, mail delivery, manual rule records and IP
    configuration outside ONCF; remote messages cannot install them implicitly.
36. Manual activation or rule withdrawal closing conflicting negotiations;
    a late confirmation cannot replace a different current relationship.
37. Health requesting_domain bound to the authenticated sender; optional
    link targets do not remove attribution or become required fields.
38. Manual replacement respecting which platform is authoritative for
    each outstanding request; no local fabrication of a peer's terminal state.
39. Migration preserving comment history, fingerprints, and ID scopes;
    a prior draft's acceptance is never reinterpreted as current confirmation.

## 4. Test vectors and document checks

[TEST_VECTORS.json](TEST_VECTORS.json) contains fixed request and response
bodies, SHA-256 hashes, canonical input bytes, test-only Ed25519 public
keys, signatures, operation fingerprint equivalence cases, and alternative
pending, provisional acceptance, confirmation, cancellation, rejection,
and expiry exchanges. [FEDERATION_SCENARIOS.json](FEDERATION_SCENARIOS.json)
provides ordered boundary and race cases checked against the normative tables.
Fixture timestamps require a frozen test clock. Keys MUST NOT be used in
production. No production private key is included.

Run `node scripts/verify-docs.mjs` to validate authorship and license
references, examples, links, archived file and manifest integrity,
fingerprint fixtures, and signatures. These checks do not
implement or test a federation server's state machine. Implementations
SHOULD publish additional vectors and run the scenario suite against an
independent peer before making production interoperability claims.

## 5. Claims

An implementation MAY claim a level only if it meets that level and all
applicable normative requirements. Claims MUST identify 1.0.0-draft.3
explicitly and its draft status. Claims remain self-declared; no central
certification authority is defined.
