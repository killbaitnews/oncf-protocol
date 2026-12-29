# Changelog

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

All notable changes to ONCF are documented here.

Entries for earlier drafts describe their historical behavior and do not
override the current SPECIFICATION.md.


## [1.0.0-draft.4] - Unreleased

### Added

- Optional standard `comment.author_avatar_url` for per-comment
  author avatar presentation.
- Avatar-only content updates and explicit removal, subject to
  existing edit capabilities and operation requirements.
- Field-specific tolerance for unusable avatar metadata.
- Avatar fetching safeguards, privacy guidance, and cache
  association cleanup requirements.
- Standard and legacy avatar precedence and migration rules.
- Author avatar examples and implementation guidance.

### Compatibility

- The standard author avatar field requires a negotiated protocol
  version defining its semantics and MUST NOT be sent under draft.3.
- No additional avatar capability is introduced.
- Historical draft.3 documentation and fixtures remain unchanged.


## [1.0.0-draft.3] - 2026-12-15

### Status

Unpublished working draft correcting the second consistency review.
Its handshake is incompatible with draft.2: negotiate draft.3 explicitly.
The 0.2.0 historical archive remains unchanged.

### Corrected

- Treat B's acceptance as provisional HTTP 202 rather than unilateral activation.
- Add signed federation.confirm bound to the exact manually approved agreement_id.
- Prepare A's incoming authorization durably before confirmation, and require
  verified confirmation plus matching current health before A sends.
- Define request_state and terminal outcomes, cancellation, fixed deadlines,
  boundary/race precedence, crossed submissions, and conflict recovery.
- Prevent historical acceptance or confirmation retries from reapplying grants
  after revocation; keep relationship identity distinct from comment sequence history.
- Make authenticated health available before authorization with false/null
  grant fields; report current relationship_id and agreement_id when authorized.
- Put retry_after in signed JSON, matching the HTTP header for 202 and 429.
- Keep existing confirmation/cancellation available when new submissions are
  disabled, and close outstanding negotiations before withdrawing a version.
- Align manual agreement identity, contact retention, examples, extensions,
  conformance scenarios, signed fixtures, and reproducible transition checks.

### Final documentation consistency review

- Preserve Rafael Pastor's original protocol attribution and contact in
  every current document, with a direct CC BY 4.0 reference.
- Clarify reasonable attribution for shared documentation without adding
  software licensing or website-display requirements to CC BY 4.0.
- Distinguish documentation metadata from actual federation payloads.
- Clarify request-state authority during manual replacement, batch error
  isolation and per-result retry timing, and non-final HTTP-503 payload expiry.
- Verify all current attribution metadata and the historical manifest itself.
- These are documentation clarifications; the draft version and signed
  wire fixtures remain unchanged. The historical archive is untouched.

## [1.0.0-draft.2] - 2026-12-15

### Status

Unpublished working draft extending draft.1. Peers must negotiate the
distinct draft.2 version; the new discovery fields and administrative
messages must not be sent as draft.1. The original 0.2.0 archive is unchanged.

### Added

- Global discovery capabilities, including the three link-display offers.
- Manual per-relationship, per-direction link agreements, reflected by
  effective health flags rather than inferred from global offers.
- Optional manually configured source-IP/CIDR allowlists in addition to
  signature verification and domain authorization.
- supports_automatic_federation and an optional federation_requests endpoint.
- Authenticated request submission before comment authorization, with
  mandatory manual review, signed decision polling, and 30-day expiry.
- Recommended optional contact_emails for coordination in discovery,
  requests, and decisions; notifications and email delivery remain internal.
- Updated discovery, request, pending and accepted decision examples,
  conformance scenarios, cryptographic fixtures, and document checks.

### Clarified

An automated request represents prior consent from the initiating site's
administrator. Human approval and manual relationship-rule agreement remain
required on the receiving side before activation. Pending requests,
discovery flags, addresses, and contact emails never grant authorization.
The automated workflow and IP restrictions are optional; manual setup remains valid.

## [1.0.0-draft.1] - 2026-12-15

### Status and compatibility

Unpublished working draft targeting a new major version. This is not a
stable release or evidence of independent interoperability.
The unchanged 0.2.0 draft is retained in
[versions/0.2.0](versions/0.2.0/SPECIFICATION.md).
The version is explicitly negotiated as `1.0.0-draft.1`; no automatic
wire compatibility with 0.2.0 is claimed. Existing streams need an agreed
migration of technical state; sequences and IDs must not be reset.

### Changed

- Define precedence among idempotency, deletion, sequence collisions, and stale operations.
- Distinguish current pending results from immutable final outcomes.
- Specify operation fingerprints independent of JSON layout and batching.
- Require explicit comment_id and protocol_version on comment operations.
- Enumerate mutable update fields and removal semantics for URLs and arrays.
- Apply authenticated authorized delete immediately across gaps and blocks.
- Retain permanent tombstones even for unknown comments.
- Add mandatory Core skip recovery and /oncf/v1/skips, including batch support.
- Define pending expiry, payload re-supply, retained sequence reservations,
  and explicit recovery beyond the routine seven-day retry window.
- Keep blocking private through accepted/success responses shared with visible content.
- Separate outgoing federation_status from incoming accepting_operations.
- Exempt delete, health, and control from outgoing pause; order control
  announcements with control_sequence.
- Replace ONCF-Operation-Id with a unique per-attempt ONCF-Request-Id,
  binding that identifier into request and response signatures.
- Fully specify response canonical bytes, including HTTP status.
- Isolate per-comment limit errors in batches and define indexed results.
- Align discovery, examples, extensions, governance, and conformance.

### Added

- Test-only Ed25519 signatures and canonical fingerprint fixtures.
- Reproducible checks in scripts/verify-docs.mjs.
- Hash manifest for the preserved 0.2.0 files.

## \[0.2.0\] - 2026-12-15

### Added

-   Consolidated protocol model for federated comments.
-   Canonical original-news URL semantics and response-only local URLs.
-   Comment identity, attribution, language, timestamps, media, links,
    and replies.
-   Create, content-update, vote-update, and delete operation model.
-   Per-comment sequence processing, pending gaps, tombstones, and
    idempotency.
-   Individual and batch operation endpoints.
-   Domain discovery through `/.well-known/oncf.json`.
-   Ed25519 authentication, signatures, replay protection, and key
    rotation.
-   Health checks, capabilities, pause/resume controls, and bilateral
    authorization.
-   Standard response envelope and HTTP error-code table.
-   Retry and rate-limiting guidance.
-   Participating website directory policy.
-   Privacy responsibility statement; logging and audit policy
    explicitly left to each platform.
-   OEP governance, conformance levels, implementation guidance, and
    documentation licensing.

### Status

Historical draft. The review was pending at the time of this entry;
its findings are addressed by 1.0.0-draft.1 above.
