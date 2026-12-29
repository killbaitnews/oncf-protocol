# Open News Comment Federation (ONCF) Specification

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)

**Version:** 1.0.0-draft.4\
**Status:** Integration draft — not published\
**Last updated:** 2026-12-15\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

## 1. Conventions and terminology

> This document is being prepared for ONCF 1.0.0-draft.4.
> It is not a published protocol version and does not change draft.3.
> The draft.3 baseline is preserved under the
> [1.0.0-draft.3 tag](https://github.com/rafapedroche/oncf-protocol/tree/1.0.0-draft.3).
> Repository-wide version metadata, negotiation, implementation support,
> and conformance testing remain subject to the integration work in #17.

The key words **MUST**, **MUST NOT**, **REQUIRED**, **SHALL**, **SHALL
NOT**, **SHOULD**, **SHOULD NOT**, **RECOMMENDED**, **NOT RECOMMENDED**,
**MAY**, and **OPTIONAL** in this document are to be interpreted as
normative requirements.

A **platform** is a website implementing ONCF. A **sender** transmits an
operation; a **receiver** accepts and processes it. A **participant** is
a platform configured to federate with another participant.

An **operation** is a create, update, delete, or skip action. A **comment** is
the federated content record. A **local representation** is a receiver's
own page or rendering of a federated item.

## 2. Scope and principles

ONCF enables independent websites to exchange comments associated with
the same original news article. It is decentralized: there is no
mandatory central server, user account provider, directory, or
moderation authority.

Each platform: - Controls which domains it authorizes. - Applies its own
moderation and presentation rules. - Is responsible for its own privacy
and legal compliance. - May implement optional capabilities
independently. - May pause its own outgoing federation.

ONCF does not prescribe application logging or audit policy. The minimal
protocol state required by Sections 7 and 8 MUST be retained for the
periods specified there; it is separate from application logs.

## 3. Identifiers and URL semantics

### 3.1 `news_url`

`news_url` is the canonical URL of the original news article discussed
by the comment. It is not the URL of an aggregator's local article page.
Multiple platforms discussing the same original article use the same
canonical `news_url`; it is the federation linkage key.

`news_url` is REQUIRED, MUST use HTTPS, and MUST remain immutable for
the lifetime of a comment. A receiver MUST NOT replace it with a local
URL.

URL normalization MUST: - Remove the fragment. - Remove known tracking
parameters, including common parameters such as `utm_source`,
`utm_medium`, `utm_campaign`, and `fbclid`. - Preserve other query
parameters and their order. - Normalize the scheme and domain (including
lowercase host and IDNA ASCII form where applicable). - NOT
automatically remove trailing slashes. - NOT assume that two URLs
identify the same article unless that equivalence can be established
unambiguously.

Implementations SHOULD maintain a documented, conservative list of
tracking parameters. They MUST NOT remove arbitrary query parameters
merely because they are unfamiliar.

### 3.2 Local URLs

`local_news_url` is an OPTIONAL URL for the receiver's local page
representing the news article. `local_comment_url` is an OPTIONAL URL
for the receiver's local representation of a federated comment.

These fields are response-only metadata. They MUST NOT appear in a
federated comment object and MUST NOT be forwarded to other platforms.

### 3.3 `comment_url`

`comment_url` is an OPTIONAL public HTTPS URL of the comment on its
origin platform. It is distinct from `local_comment_url`. It SHOULD be
omitted when the origin platform has no public page for the comment.

### 3.4 Domain values

Domain identifiers MUST contain a domain name only: no scheme, path, or
port. They MUST be lowercase and use IDNA ASCII form where applicable.

## 4. Comment data model

### 4.1 Required fields

A complete create comment object MUST contain the fields below.
Updates carry a partial object governed by Section 7.3.

  Field               Type     Meaning
  ------------------- -------- -----------------------------------------------
  `id`                string   Immutable globally scoped comment identifier
  `original_domain`   string   Origin platform domain
  `news_url`          string   Canonical original article URL
  `author_id`         string   Stable opaque origin-scoped author identifier
  `author_name`       string   Public display attribution
  `content`           string   Plain text comment content
  `published_at`      string   Original publication timestamp
  `language`          string   BCP 47 language tag

### 4.2 Optional fields

  -----------------------------------------------------------------------
  Field                   Type                    Meaning
  ----------------------- ----------------------- -----------------------
  `comment_url`           string                  Public origin comment
                                                  URL

  `in_reply_to`           string                  Parent comment ID

  `bot`                   boolean                 Whether the comment was
                                                  published by an
                                                  automated bot

  `updated_at`            string                  Timestamp of the latest
                                                  content modification

  `upvotes`               integer                 Origin platform's
                                                  upvote count

  `downvotes`             integer                 Origin platform's
                                                  downvote count

  `images`                array                   Image metadata and URLs

  `videos`                array                   Video metadata and URLs

  `links`                 array                   Explicit link metadata

  `author_avatar_url`     string                  Author avatar URL

  -----------------------------------------------------------------------


`author_avatar_url` is OPTIONAL presentation metadata associated with
an individual comment.

When supplied on creation, it MUST be a non-empty HTTPS URL with a
valid host, without embedded credentials, and with a maximum length
of 2,048 characters. Senders MUST NOT supply null or embed binary
image data. An omitted field on creation means that no avatar URL was supplied
for this comment.

The avatar is independent of image attachments and author profile
links. It does not contribute to the image attachment limit and
requires neither `supports_images` nor `links_to_*` permissions.

No separate avatar capability is defined. Receivers MAY ignore the
avatar, suppress its display, or use a local default. An avatar
does not establish author identity or authorize profile linking.

Avatar validation and fetching are governed by Section 5.1.
Updates and removal are governed by Section 7.3.


### 4.3 Comment ID

`id` MUST use the form `<unique-comment-id>@<original-domain>`. The
unique portion MUST be unique within the origin domain. UUIDs are
RECOMMENDED; other opaque identifiers are permitted.

An ID MUST never be reused, including after deletion. It is immutable.
The domain portion MUST match `original_domain`.

### 4.4 Author identity and attribution

`author_id` MUST be stable and opaque within `original_domain`. It MUST
NOT be an email address or other direct personal identifier. It MUST
remain the same for comments by the same author on the origin platform,
within the scope of that platform.

Receivers MUST NOT map `author_id` to local accounts. Blocking is keyed
by `(original_domain, author_id)`. Attribution MUST use `author_name`
together with the origin domain.

`author_name` MUST be UTF-8 text of at most 200 Unicode characters.
Receivers MUST preserve it as supplied and MUST NOT interpret it as
HTML. If the origin has no public display name, it MUST send
`Anonymous`. The visible attribution MUST include the origin domain.

### 4.5 Content

`content` MUST be plain UTF-8 text. HTML and Markdown MUST NOT be
interpreted. Line breaks MUST be preserved. URLs appearing in `content`
MUST NOT automatically be converted into `links` objects.

An origin platform MUST convert HTML content to plain text before
federation. Rich elements MUST be represented separately using the
appropriate fields.

The content limit is 20,000 Unicode scalar values after JSON decoding.
A content-limit violation rejects only that operation with `payload_too_large`:
HTTP `413` individually, or `http_status: 413` in its batch result.
The complete JSON request body MUST NOT exceed 1 MiB (1,048,576 bytes);
exceeding that limit rejects the entire request with HTTP `413`.

### 4.6 Language

`language` MUST be a BCP 47 language tag, such as `es`, `en`, `ca`,
`eu`, or `pt-BR`. If unknown, the value MUST be `und`.

A receiver MUST NOT reject a comment solely because its language is
absent from `supported_comment_languages`. That list is advisory
information about language support, not an acceptance allowlist.

### 4.7 Bot marker

`bot` is OPTIONAL. If omitted, it is treated as `false`. It indicates
that the comment was published by an automated bot. It MUST NOT be
changed after creation. Receivers MAY display a bot indicator.

### 4.8 Timestamps

`published_at` MUST be an ISO 8601 UTC timestamp ending in `Z`. It is
mandatory and immutable.

`updated_at` MUST be present in a create if its content-related fields
have changed since publication, and in every content update. It MUST use
the same UTC format as `published_at`, be no earlier than `published_at`,
and never decrease relative to the stored value. It records changes to
`content`, `language`, `comment_url`, `images`, `videos`, `links`, or
`author_avatar_url`, not vote-only changes.


Receivers MUST preserve origin timestamps and MUST NOT replace them with
receipt time. Comment-operation ordering is determined by `sequence`, never
by timestamps; the administrative deadlines in Section 13.3 are separate.

### 4.9 Votes

`upvotes` and `downvotes`, when present, MUST be non-negative integers
and represent counts from the origin platform only. Receiver-local votes
MUST NOT be included.

When omitted on creation, a vote count is unknown, not zero. When
omitted from an update, the previous value is preserved. Vote-only
updates MUST be sent only when the receiver advertises
`supports_vote_updates: true`.

## 5. Media and links

### 5.1 Common rules

Media and link URLs MUST use HTTPS and MUST be no longer than 2,048
characters. Binary media MUST NOT be embedded in ONCF messages; only
URLs and metadata are transmitted.

Per comment, the maximums are: - 10 images. - 5 videos. - 10 links.

Exceeding a per-comment count limit rejects only that operation with
`payload_too_large`, following Section 4.5 for individual and batch results.
Exceeding the overall request-size limit rejects the entire request.

Receivers MAY choose whether to download, store, display, or ignore
media. They MUST NOT automatically download resources from private,
loopback, link-local, or otherwise non-public IP addresses. Receivers
that fetch resources MUST apply SSRF protections, including validation
of redirect destinations and resolved addresses.

Receivers MUST NOT trust a file extension alone to establish a
resource's media type. They SHOULD validate declared MIME types. A
receiver MAY reject an individual unsafe or unsupported resource without
rejecting the entire comment. Inaccessible resources MUST NOT cause the
comment itself to be deleted.

Origin platforms SHOULD endeavor to keep referenced resources available
while the comment remains published, but do not guarantee permanent
availability. Receivers MAY keep local copies only where authorized and
consistent with applicable rights.

#### Author avatar validation and fetching

Senders MUST provide conforming `author_avatar_url` values.
Receivers MUST treat unusable avatar metadata as absent on creation
and preserve the existing avatar on update. This includes invalid
types, malformed or unsafe URLs, excessive URL length, and null
values on creation.

An otherwise valid operation MUST NOT be rejected solely because
its avatar value is unusable. This exception does not override
JSON validation, request-size limits, operation field restrictions,
capability requirements, or other protocol validation rules.

The resource-fetching safeguards in this section MUST also apply
to avatars, including HTTPS validation, SSRF protection, redirect
validation, and resolved IP address checks. Proxies and caches MUST
apply equivalent safeguards. Fetchers MUST NOT automatically access private, loopback,
link-local, or otherwise non-public IP addresses when
retrieving author avatars.

Receivers MUST NOT rely solely on a filename extension to
determine the image type.

Receivers SHOULD verify the returned image MIME type and impose
limits on download size, fetching duration, and decoded image
dimensions.

An unsuccessful or unsafe avatar fetch MUST NOT cause rejection
or deletion of the comment. Receivers MAY omit the avatar or
display a local default.

Receivers MAY disable remote avatar loading or serve authorized
cached or proxied images to protect reader privacy. Direct remote
loading may expose reader IP addresses and request metadata.
A no-referrer policy alone does not prevent IP address disclosure.

Avatar URLs SHOULD NOT contain secrets or unnecessary personal
identifiers. Image storage and copying remain subject to applicable
rights and authorization.


### 5.2 Images

Each image object MUST contain: - `url`: public HTTPS URL. -
`mime_type`: declared MIME type.

It MAY contain: - `title`: descriptive title. - `alt`: alternative text.

### 5.3 Videos

Each video object MUST contain: - `url`: public HTTPS URL. -
`mime_type`: declared MIME type.

It MAY contain `title`.

### 5.4 Links

Each link object MUST contain `url` and MAY contain `title` and
`description`. Link destinations MUST be displayed separately from the
comment's plain text. Receivers MUST NOT automatically download link
destinations.

## 6. Replies

`in_reply_to` contains the ID of the parent comment. A reply MUST refer
only to a parent comment originating from the same `original_domain`. A
platform MUST NOT create an origin reply to a federated comment from
another domain.

If a known parent is deleted, existing replies remain. New replies to
that known deleted parent MAY be accepted and MUST be displayed with an
indication such as `Original comment deleted`. The receiver MUST NOT
reveal the deleted parent's content or personal identity. It MAY retain
the technical parent ID for thread structure.

If the parent has never been received and is not known to be deleted,
the reply MUST be ignored with code `reply_target_unknown`.

## 7. Operations and envelopes

The precedence in Section 7.5 governs per-operation rules throughout this
document. In particular, an exact final retry or a tombstone outcome can
return without revalidating content limits or current capabilities.
Request-level syntax, version, endpoint, and body-size validation still
apply before this precedence, as do authentication and authorization.

### 7.1 Operation types

ONCF defines four operation types:

- `create`: publish a new comment.
- `update`: modify permitted fields of an existing comment.
- `delete`: irreversibly delete a comment, including across a gap.
- `skip`: close abandoned sequence gaps without changing comment content.

Every operation MUST contain `protocol_version` (the negotiated version),
`operation_id` (UUID v4), `operation`, `sequence` (positive integer), and
`comment_id`. Create and update also MUST contain `comment` whose `id` MUST
equal `comment_id`. Delete and skip MUST NOT contain `comment`.

Sequences are scoped to (sender domain, comment ID, receiver domain).
Create MUST use sequence 1. Subsequent first transmissions MUST use
consecutive sequences, assigned atomically per receiver, except replacement
of a pre-admission rejection at its unreserved sequence under Section 7.8.
Unsent changes
remain unsequenced. A transmitted operation's ID, sequence, and data MUST
NOT change on retry. Only the authenticated origin domain may operate on
a comment; third-party origin relaying is forbidden for every operation.
The allowed standard operation fields are those listed here plus
`update_type` for updates. Other added fields MUST use an extension namespace.
The operation type MUST match the individual endpoint: create on federation,
update on updates, delete on deletions, and skip on skips. A mismatch returns
400 invalid_request before operation admission.

The comment-operation envelope and sequence rules in this section do not
apply to the administrative federation-request messages in Section 13.3.

All protocol numbers MUST be integers in the range 0 through
9,007,199,254,740,991; sequences MUST be at least 1. Receivers MUST reject
duplicate JSON member names, unpaired surrogates, and numbers outside
that range as `invalid_request`. Extension data follows this rule too.

### 7.2 Create

A create operation MUST contain the complete required comment object.
The receiver MUST verify that `comment.id` and `original_domain` agree
and that the ID domain matches the sender's authorized origin domain,
as required by Section 7.1.

### 7.3 Update

An update MUST contain `update_type`, either `content` or `votes`. Content
updates require `supports_edits: true`; vote updates require
`supports_vote_updates: true`. A sender MUST NOT send an unsupported type.
A receiver MUST return 400 rejected/unsupported_capability if that type is
unsupported at first admission. This final rejection does not reserve a
sequence. Already admitted pending operations retain their capability
decision and MUST be processed after a gap closes.

The partial `comment` MUST include `id`. A content update may include only
`content`, `language`, `comment_url`, `images`, `videos`, `links`,
`author_avatar_url`, and `updated_at` in addition to `id`.
It MUST include `updated_at` and at least
one other mutable field. A vote update may include only `id`, `upvotes`,
and `downvotes` and MUST include at least one vote count. Other standard
fields MUST be rejected even when equal to their stored values.

Omitted fields are preserved. Arrays replace the previous array; an empty
array removes all entries. `comment_url: null` removes that optional field.
In a content update, `author_avatar_url: null` removes the supplied
avatar metadata. Null is otherwise forbidden for standard comment
fields, including votes.

Create objects MUST NOT contain null standard fields.
Receivers MUST apply the field-specific tolerance rule in
Section 5.1 when `author_avatar_url` is null on creation. Fields not listed
as mutable, including `in_reply_to`, are immutable. Extension fields follow
EXTENSIONS.md.

Validate the resulting comment, including limits and `updated_at`, when
the update reaches the head of the sequence. A final state-dependent
rejection consumes its sequence so later operations can proceed. If the
create was consumed but ignored, updates are silently ignored under
Section 10 rather than creating a comment.

#### Author avatar updates

An avatar-only update is a content update and requires
`supports_edits: true`. It MUST include `id`, `updated_at`, and
`author_avatar_url`. No change to the comment text is required.

Omitting `author_avatar_url` preserves the previously supplied
avatar. A conforming URL replaces it. An explicit null removes it.
An unusable value is handled according to Section 5.1.

The avatar field counts as a mutable field for content updates,
including when its value is null. It MUST NOT appear in vote
updates, delete operations, or skip operations.

Avatar changes apply exclusively to the identified comment.
Receivers MUST NOT propagate them to other comments sharing
the same `author_id`.

Origins are not required to update historical comments when an
author changes their profile avatar. Where edits are supported,
origins MAY update individual comments through separate operations.

When edits are unsupported, no avatar-only change or removal
operation is available. Receivers retain their local presentation
and suppression controls.

Removal MUST discontinue use of the previously supplied URL and
detach the cached avatar association for that comment. Shared
cached resources MAY remain while needed by other comments.

Removal does not guarantee deletion from external hosts or reader
caches. Retaining an avatar URL does not guarantee that the image
at that URL remains unchanged.

This protocol defines neither avatar image versioning nor cache
freshness.

Comment deletion remains governed by Section 7.4.


### 7.4 Delete

A delete MUST contain `comment_id` and MUST NOT include original content
or author personal data. Deletion is irreversible. After authentication,
authorization, idempotency, and sequence-collision checks, a valid delete
MUST apply immediately even across a gap or if create has never arrived.
This is an explicit exception to ordered processing.

The receiver MUST remove local content, attribution, and associated local
resources, retaining only the minimal protocol state required by Sections
7.5, 7.6, and 8. Existing replies remain. Author blocking, unsupported
optional capabilities, incoming acceptance pause, and outgoing federation
pause MUST NOT prevent deletion. An explicitly agreed source-IP allowlist
still applies under Section 13.2. Resources shared with other comments may
remain while still required by those comments.

### 7.5 Sequence processing and precedence

After transport validation, authentication, and authorization, receivers
MUST apply these checks atomically in the following order per comment:

1. Validate minimum envelope identity and origin ownership: a syntactically
   valid `operation_id`, `comment_id`, and positive `sequence` are required;
   the ID domain MUST equal the authenticated sender domain.
2. Check operation ID and fingerprint (Section 8). Return a stored final
   result for an exact retry; reject changed data as
   `duplicate_operation_conflict`. An exact pending retry reports its
   current state without restarting its timer, except for re-supply after expiry.
3. If a permanent deletion tombstone exists, finalize a new operation as
   200 ignored/comment_deleted. No operation may resurrect the comment.
4. Validate the rest of the envelope, field types, static limits, and
   capabilities, applying the field-specific avatar tolerance rule in
   Section 5.1. A final rejection here does not reserve or consume a
   sequence. If incoming acceptance is paused, new create, update, and
   skip operations receive retryable 503 federation_paused without admission.
5. If another admitted operation owns the sequence, reject with
   409 rejected/sequence_conflict. Retain admitted ownership permanently,
   including after expiry or rejection at processing time.
6. If the sequence is at or below the consumed watermark and no operation
   owns it (it was skipped), return 200 ignored/stale_operation.
7. For skip, verify Section 7.8 prerequisites before admission. Then admit
   and reserve the sequence. Apply delete immediately under Section 7.4,
   or skip under Section 7.8. For create or update, process the next
   expected sequence; buffer future sequences and return
   202 pending/sequence_gap with `details.expected_sequence`, signed integer
   `retry_after` of at least 60 seconds, and a matching Retry-After header.

The watermark starts at 0. Processing advances it whether an admitted
operation changes content or is finally ignored or rejected. A valid
create ignored for moderation or an unknown reply parent still consumes
sequence 1 and initializes the stream without storing content. Never use
timestamps to select between competing operations.

When a gap closes, process buffered operations in order and update their
idempotency results. After 7 days from admission, discard an unresolved
pending payload and change its record to retryable 503 pending/pending_expired.
Keep its ID, fingerprint, reservation, and admission time. An exact retry
may re-supply the payload, resume normal processing, and start a new
7-day buffering window only if still awaiting a gap; retries
while buffered MUST NOT extend that window. Expiry MUST NOT advance the
watermark. An expired reservation at the head must be re-supplied,
skipped, or superseded by deletion before successors proceed.

A delete MUST finalize all pending or expired operations for the comment,
including those with sequences above the delete sequence. A skip finalizes
only pending or expired operations below its sequence. Their results are
200 ignored/comment_deleted for deletion,
or 200 ignored/sequence_skipped for skip. Already final results remain
unchanged. An exact retry of a finalized operation returns that result
even after deletion. A new ID after deletion gets comment_deleted before
sequence checks. These rules define precedence over stale and conflict outcomes.

### 7.6 Tombstones

Every applied delete, including for an unknown comment, MUST create a
permanent minimal tombstone. There are no provisional deletion tombstones.
It contains origin domain, comment ID, consumed watermark, and delete
sequence; it MUST NOT contain content or author attribution. The watermark
becomes the greater of its prior value and delete sequence. Idempotency
and admitted-sequence records are retained separately. Delayed create or
update operations with new IDs receive comment_deleted. An origin ID
MUST never be reused.

### 7.7 Unknown reply parent

If a reply references a parent that has never been received and is not
covered by a known deletion tombstone, the receiver MUST ignore the
reply with `reply_target_unknown`. If the parent is known deleted, the
receiver MAY accept the reply under Section 6.

### 7.8 Gap recovery with skip

Skip is mandatory Core functionality, sent to POST /oncf/v1/skips or in a
batch. It carries no content and depends on no optional capability.
The origin SHOULD first retransmit missing operations using their original
IDs. If an operation cannot be delivered, has a permanent failure, or is
incompatible with current capabilities, it MAY abandon it and send a new
skip using its next unused sequence.

A skip at sequence N advances the watermark to N and abandons every
unconsumed sequence below N, including buffered and expired operations.
It MUST NOT change stored comment fields. Before admission, the receiver
MUST verify that a create at sequence 1 has been consumed, including an
ignored create. Otherwise return 409 rejected/recovery_requires_create
without reserving the skip sequence. The origin must recover the original
create or send delete. The origin MUST NOT skip a delete. An admitted
delete takes effect immediately, so no pending delete can be skipped.

Senders MUST retain unresolved transmitted operations until a final
result, a successful skip covering them, or a successful delete. After
7 days, stop routine retries and initiate recovery: an explicit retry of
the missing operation, skip for an initialized stream, or delete if the
origin comment is deleted. Explicit recovery retries may occur after the
routine 7-day limit and MUST respect backoff, authorization, pause, and
rate limits. Permanently rejected pre-admission data may be corrected
under a new ID at the unreserved sequence; reserved sequences MUST NOT
be reassigned. Silent renumbering is forbidden.

## 8. Idempotency

Every operation MUST have a UUID v4 `operation_id`. Its scope is
(sender_domain, operation_id), including control and federation-request messages. Changed data
under the same ID MUST return 409 rejected/duplicate_operation_conflict.

The operation fingerprint is lowercase hexadecimal SHA-256 of UTF-8 JSON
serialized recursively as follows: object keys sorted by Unicode scalar
value, arrays in order, no whitespace, strings enclosed in quotation marks,
with quotation mark escaped as
backslash plus quotation mark, backslash doubled, and U+0000 through
U+001F escaped as lowercase six-character backslash-u escapes;
other scalar values emitted literally,
booleans and null lowercase, integers in base 10 without leading zeros
(negative zero becomes 0). No Unicode normalization is applied.
Numbers outside the integer range in Section 7.1 are invalid. Include all
operation fields, including extensions; exclude the batch wrapper and
transport headers. The transport body hash uses exact bytes (Section 17).

An exact retry MUST return the current pending result or the stored final
result, with a freshly signed HTTP response. Pending results may become
accepted, processed, ignored, or rejected; they MUST NOT be frozen as final.
Operation outcomes finalized by delete or skip follow Section 7.5.

Receivers MUST permanently retain the operation ID, fingerprint, current
or final result, sequence reservation if any, and processing date. Results
stored permanently MUST contain only technical status, code, identifiers,
decision/deadline timestamps, agreement and relationship IDs, and sequence information; content, attribution, and local presentation
URLs MUST NOT be stored in these records. Application logs are outside
this requirement. Transient transport, authentication, authorization,
rate-limit, and availability errors MUST NOT be stored as final outcomes.
A transient failure before admission MUST NOT reserve a sequence.
The immutable outcome is the technical result, not exact response bytes.
Response-only metadata such as current contact information or local
presentation URLs may be refreshed or omitted on a retry and MUST NOT
be copied into the permanent minimal record. Polling advice may be
regenerated; it remains authenticated by the fresh response signature.
Retries MUST NOT expose deleted content or a local moderation decision.

Retries MUST reuse operation_id and operation data but use a fresh request
ID, nonce, timestamp, and signature. Rebatching or JSON whitespace and key
order changes MUST NOT cause an operation fingerprint conflict.

## 9. Batch operations

POST /oncf/v1/batch accepts a JSON object with `protocol_version` and an
`operations` array containing 1 through 100 create, update, delete, or skip
objects. Each operation MUST carry its own matching protocol_version,
operation_id, comment_id, and sequence. Health and control messages are
forbidden. Duplicate valid operation IDs within one batch are invalid_request
for the whole request. An invalid wrapper, empty array, non-object entry,
or an operation value naming federation.pause, federation.resume,
federation.request, federation.confirm, or federation.cancel also rejects
the whole request with 400. Unknown operation types, or objects
with missing or invalid comment-operation fields, are individual errors;
each result uses its zero-based index even if no valid ID is available.
An operation version differing from a supported wrapper version is an
individual invalid_request; an unsupported wrapper version rejects the
whole request with unsupported_version before operation admission.
Health has no batch operation value: a health-shaped object without an
operation is an individual invalid_request, never a health check. Receivers
MUST NOT infer a message type merely from other fields in an invalid entry.

More than 100 entries or more than 1 MiB rejects the whole request with
413 payload_too_large. After wrapper validation, every operation is isolated:
per-comment limits, malformed fields, capability errors, and conflicts
MUST NOT invalidate other operations. Per-comment sequence rules still
apply; array order cannot override them. Different comments may be
processed in parallel.

A structurally valid batch returns HTTP 200 and a signed common envelope
with status: processed, code: batch_processed, and a `results` array in input
order. Each result contains `index`, `http_status` (the status an individual
request would use), `status`, `code`, and `operation_id` when valid. Optional
`details` may contain technical sequence information. Results MUST NOT
contain content, author data, or local presentation URLs. The outer batch
has no operation_id; ONCF-Request-Id identifies the HTTP exchange.
An individual 202 or 429 result MUST include retry_after in that result
using its normal signed-body rules. There are no per-operation HTTP
headers: a batch returned with HTTP 200 needs no outer Retry-After header
for those virtual statuses. A whole-request HTTP 429 follows Section 20.
Pending results are snapshots at response assembly time; senders retrieve
the latest result by retrying the affected operation individually or in a
new batch. HTTP 200 for a batch does not mean all operations succeeded.

## 10. Moderation and blocking

Each platform is autonomous in local moderation. Blocking is keyed by
(original_domain, author_id). A valid create from a blocked author is
consumed in sequence but MUST NOT be stored or published as content.
The receiver retains only the minimal protocol state, including an opaque
suppressed-stream marker, and returns 200 accepted/success. It MUST NOT
include disposition or reveal the block in any response. A success response
acknowledges protocol handling and does not guarantee public display.

Updates to a suppressed stream are consumed and silently ignored with the
same 200 accepted/success result; they MUST NOT recreate content, including
after the author is unblocked. For an existing visible comment whose author
is subsequently blocked, updates are similarly ignored but existing content
remains. When an author is unblocked, future updates to that existing visible
comment may be applied. Blocking MUST NOT intercept delete or skip; both
follow Section 7 before content moderation. A local block does not itself
delete previously received comments or affect other origin domains.

The unknown-reply-parent rule is checked for non-blocked creates. Such an
ignored create initializes a suppressed stream too, but returns the explicit
reply_target_unknown outcome required by Section 6.

## 11. Discovery

Each platform MUST publish a JSON discovery document at:

`https://<domain>/.well-known/oncf.json`

The document MUST be served over HTTPS. It contains: - `protocol`: the
string `ONCF`. - `protocol_versions`: supported protocol versions. -
`domain`: the platform domain. - `endpoints`: federation endpoint URLs. - `public_keys`: published public key records. -
`updated_at`: UTC update timestamp. It also MUST contain
`capabilities` (the complete global capability object from Section 15.2)
and `supports_automatic_federation` (boolean).

The three `links_to_original_comment`, `links_to_original_website`, and
`links_to_original_author_profile` booleans advertise what the website
offers globally. They do not establish link-display obligations for a
specific peer. Each bilateral relationship MUST agree its link rules
manually, including which links each platform will display (Section 13.1).
The health capability object reports the effective rules for that peer.

`supports_automatic_federation: true` means that the website accepts signed
federation requests through the automated submission workflow with mandatory
manual approval in Section 13.3. It does not mean automatic authorization.
When true, `endpoints.federation_requests` MUST name an HTTPS POST endpoint
without query or fragment. When false, peers MUST use manual coordination
for new negotiations; this MUST NOT block an admitted negotiation from
completing under Section 13.3. The endpoint MAY remain advertised to finish
or retrieve existing requests. This flag is independent of comment capabilities.
Discovery SHOULD also publish optional `contact_emails` under Section 13.4.

The endpoints object MUST contain `federation`, `health`, `updates`,
`deletions`, `skips`, `control`, and `batch`, each with an HTTPS URL
without query or fragment. `federation` names the create endpoint.
The paths in Section 14 are the standard paths; discovery MAY advertise
other paths. Sign the actual advertised request path. Discovery fetching,
including key lookup for an unaffiliated requester, MUST apply the
public-address and redirect safeguards in Section 5.1.

Public key records contain: - `key_id`. - `algorithm`, which MUST be
`Ed25519`. - `public_key`, encoded as Base64URL without padding. -
`status`: `active`, `rotating`, or `revoked`. - `created_at`.

A `key_id` MUST be unique for its domain and MUST never be reused for a
different key. A revoked key MUST never be accepted, even if a signature
verifies cryptographically.

## 12. Key management and rotation

Each domain uses an Ed25519 key pair. The private key MUST be kept
secret. The public key is published in the discovery document.

For planned rotation: 1. Generate a new key pair and a new `key_id`. 2.
Publish the old and new public keys concurrently. 3. Publish a
transition declaration signed by the old key. It identifies the domain,
old key ID, new key ID, new public key, issue date, activation date, and
expiration date. 4. Accept both keys during a 7-day transition period.
5. After 7 days, mark the old key revoked and stop accepting it.

Receivers SHOULD periodically refresh discovery documents. If an unknown
key ID is encountered, the receiver MUST refresh the sender's discovery
document before definitively rejecting the request.

If an old key is lost or compromised, a transition signed by that key
cannot be trusted. Peers MUST independently revalidate the domain
identity through an out-of-band or administrative process before
trusting a replacement key. A key MUST NOT be silently replaced under
the same `key_id`.

## 13. Authentication and authorization

Authentication verifies that a request signature is valid under a public
key published by its sender domain. Authorization checks whether the
receiver has independently authorized that domain. A sender may be
authenticated but unauthorized. IP restrictions, when configured, add a
separate check and never replace either requirement.

### 13.1 Manual bilateral setup and relationship rules

Federation is bilateral: A and B discover and verify each other, exchange
an authorization request through their chosen administrative process,
agree their relationship rules manually, and each record authorization
for the other. Comment exchange MUST NOT start before both have consented.
Pausing federation does not revoke authorization. Before manual activation
of a different relationship, resolve outstanding negotiations with that peer.
For a request this platform received, it is authoritative and finalizes an
unconfirmed request as rejected. For a request it initiated, it asks the
authoritative peer to cancel or reject it and clears local intent only
after resolving the outcome, using manual coordination if delivery is
uncertain. It MUST NOT fabricate a terminal state at the other platform.
Manual activation and automated confirmation serialize on the same local
peer record; neither may overwrite a different current relationship.

Administrators MUST manually agree the link-display rules in both
directions, using the three global discovery offers as available options.
They assign a shared UUID v4 agreement_id to the exact approved rule
record. Manual activation also assigns a shared UUID v4 relationship_id.
Each identifier MUST be replaced on renewal after revocation; an agreement
amendment uses a new agreement_id. IDs reference manual records; they do
not encode rules or permit a peer to supply new configuration implicitly.
They MAY negotiate an optional source-IP allowlist independently for
each direction (Section 13.2). These rules are per relationship; no
discovery flag or automated request replaces manual agreement. Local
configuration formats and administrator communication channels are outside
ONCF. A signed automated submission under Section 13.3 is an optional
way to initiate the same manual approval process.

### 13.2 Optional source-IP allowlists

During manual setup or manual review, each receiver MAY configure an
allowlist of IP addresses or CIDR networks from which that peer may send
create, update, delete, skip, and batch operations. It MAY explicitly
extend the restriction to health, control, and federation-request traffic;
its agreed scope MUST be documented in local relationship configuration.
No IP restriction exists by default. Allowlist entries, scope, and later
changes MUST be coordinated manually; ONCF defines no IP-claim field or
automatic rule to trust addresses declared by the sender.

A receiver enforcing a list MUST compare the actual network source against
the configured addresses, accounting for IPv4/IPv6 normalization. A reverse
proxy deployment MUST obtain the source from its trusted proxy configuration
and MUST NOT trust forwarding headers from arbitrary clients. A valid
signature alone MUST NOT bypass the allowlist, and an allowed IP MUST NOT
bypass signature verification, origin ownership, or domain authorization.
A source mismatch returns 403 rejected/source_ip_not_allowed and MUST NOT
reserve sequences or become a final operation idempotency outcome.
After administrators correct the network or list, the sender may retry the
same operation data and ID with fresh transport authentication.

The delete exemptions from moderation and pause do not exempt deletion
from an explicitly agreed IP restriction, authentication, rate limiting,
or availability checks. These restrictions MUST be checked before the
operation precedence in Section 7.5. Sites SHOULD coordinate address
changes so unresolved operations, particularly deletions, remain deliverable.

### 13.3 Automated negotiation with mandatory manual approval

This OPTIONAL workflow uses authenticated signed POST messages at
`endpoints.federation_requests`. It supports `federation.request`,
`federation.confirm`, and `federation.cancel`. All three, and polls made
by retrying them, MUST be accepted for authentication without requiring
prior comment authorization. Configured network restrictions and rate
limits still apply. They MUST NOT be included in a batch.

A request expresses interest approved by A's administrator, not an
authorization grant. Approval by B is provisional until A confirms the
same manually agreed rules. Neither discovery nor a pending or accepted
request authorizes ordinary sending. Administrator notifications and the
communication used to agree rules remain entirely internal and outside ONCF.

#### 13.3.1 Consent, agreement identity, and activation

1. A discovers B, verifies its domain, keys, versions, global offers, and
   automatic-submission flag. A's administrator approves initiating a request.
   A durably records its outgoing intent before sending federation.request,
   retaining the original body and ID.
2. B authenticates A through A's discovery keys and admits a pending request.
   Its administrators review it. Both parties manually agree both directions'
   link rules, optional IP restrictions, and other local conditions. They
   assign a shared UUID v4 `agreement_id` to that exact agreement. Each side
   MUST map that ID to its own manually approved rule record. An ID is a
   reference, not a way to infer or install rules supplied by a peer.
3. B's administrator accepts that agreement. B records `accepted` and
   returns a signed provisional acceptance on A's next poll. B MUST NOT
   send comment operations or grant incoming comment authorization yet.
4. A verifies B's signed acceptance, its domains, original request ID,
   unexpired deadline, and agreement_id. A's administrator MUST approve
   that same rule record before confirmation. A durably prepares its own
   incoming authorization for B and records the request ID as relationship_id
   before transmitting federation.confirm. A remains paused for outgoing
   comment operations until it verifies the confirmation response.
5. B atomically verifies the confirmation against its accepted, unexpired
   request and still-current manually approved agreement. It MUST recheck
   that no different relationship has been activated or approved rules
   withdrawn in the meantime. It finalizes the request as confirmed,
   records incoming authorization and the relationship/agreement IDs, and
   returns a signed federation_confirmed response. B may now send, subject
   to current peer health. Preparing A before confirmation prevents a lost
   response from leaving B authorized to send into an unprepared receiver.
6. A verifies the confirmation response and current peer health before
   enabling its own outgoing stream. Both sides MUST obtain a fresh signed
   health result with authorized: true and matching relationship_id and
   agreement_id before their first ordinary transmission. Pause, incoming
   acceptance, IP rules, and capabilities still apply.

Here `relationship_id` is the original request's operation_id. All ordinary
comment operations remain domain/comment/receiver scoped; creating a new
relationship MUST NOT reset comment sequences, tombstones, control sequence
watermarks, or idempotency records.

An approval or confirmation response is evidence of a past transition,
not proof that authorization remains current. If either side has locally
cancelled preparation, revoked authorization, or replaced the agreement,
an old response or exact confirmation retry MUST NOT undo that local action.
An exact retry returns a historical result without applying its transition
again. A new relationship after revocation requires renewed manual consent,
a new request ID, and a new agreement_id. Agreement amendments are manual,
use a new shared agreement_id, and never occur implicitly from discovery.
Once B provisionally accepts, that request's agreement_id is fixed. If its
approved rules change or are withdrawn before confirmation, B MUST reject
that request. A new negotiation requires a new request ID and agreement_id;
a matching historical UUID alone is not evidence of still-current approval.

If a confirmation response is lost, A MUST retry that same confirmation
ID and body. It MUST NOT create another confirmation merely to retry.
A may receive traffic from B after B confirms while A is awaiting the
response, since A already prepared incoming authorization. A still must
not transmit until it has verified the response and matching current health.
Prepared incoming permission expires at expires_at unless A has verified
confirmation. After an uncertain delivery at that deadline, A remains
paused and reconciles the stored confirmation with matching current health
and still-valid local consent before re-enabling permission. This does not
expire an already confirmed request at B or renew withdrawn local consent.

#### 13.3.2 Administrative message envelopes

Every message MUST contain `protocol_version`, `operation`,
`operation_id` (UUID v4), `requesting_domain`, and `target_domain`.
The requesting domain MUST equal the authenticated ONCF-Domain and the
target MUST equal the receiver's discovery domain.

- federation.request may additionally include contact_emails. It MUST NOT
  contain request_operation_id or agreement_id, because the agreement may
  not yet exist when negotiation starts.
- federation.confirm MUST additionally contain request_operation_id
  (the original request UUID) and agreement_id (the manually agreed UUID).
- federation.cancel MUST additionally contain request_operation_id.
  It withdraws the requester's still-unconfirmed negotiation.

Other standard fields, including comment_id, sequence, control_sequence,
comment, and callback URLs, MUST be rejected as invalid_request. Optional
namespaced extensions follow EXTENSIONS.md. References are resolved by
(authenticated requesting domain, request_operation_id), never by UUID alone.
Only the original requester
may confirm, cancel, or poll its request. Unknown request references return
404 not_found; a reference belonging to another authenticated domain returns
403 unauthorized without disclosing its rule record.

Validate transport, domain identity, and minimum message identity first;
then check the shared operation-ID scope for exact retries or changed data
before making any new state transition. Before returning a provisional
original-request result, apply the deadline check in Section 13.3.3.
Validate type-specific fields before admitting new messages. Unknown fields
are invalid_request except documented ignorable namespaced extensions.

The shared sender/operation-ID scope and fingerprints in Section 8 apply
to every administrative message. Retries reuse their original body and ID
with fresh transport authentication. Confirm and cancel use new IDs,
distinct from the original request and from each other. A changed body
under any existing ID returns duplicate_operation_conflict.
Comment sequencing, skip, and seven-day pending-payload expiry do not apply.

#### 13.3.3 Request states, deadlines, and response fields

B is authoritative for the request state. The original request's response
envelope contains operation_id, requesting_domain, responding_domain,
`request_state`, `expires_at`, and the common status/code fields.
expires_at is fixed at first admission plus 30 days, using B's UTC clock.
Timestamps in this workflow use YYYY-MM-DDTHH:mm:ssZ.

| request_state | HTTP | status | code | Final? |
| --- | --- | --- | --- | --- |
| pending | 202 | pending | federation_pending | no |
| accepted | 202 | pending | federation_accepted | no |
| confirmed | 200 | processed | federation_confirmed | yes |
| rejected | 200 | rejected | federation_rejected | yes |
| expired | 200 | rejected | federation_expired | yes |
| cancelled | 200 | rejected | federation_cancelled | yes |

There is no separate decision field. accepted and confirmed responses MUST
include agreement_id and approved_at (B's manual approval time).
Final states MUST include decided_at (the terminal transition time).
Confirmed responses also MUST include relationship_id equal to the original
request ID. Optional current contact_emails is response metadata under
Section 13.4. No response transmits the manually configured rule record.

The original request's pending and accepted results are provisional and
MUST change when the state changes. They MUST NOT be stored as immutable
final decisions. Original-request polls use its original body and ID.
Every administrative 202 response MUST include `retry_after`, an integer of at least 60
seconds, in the signed JSON body, and a matching Retry-After header.
Clients MUST obey the signed value; the header alone is not authenticated.
A may confirm as soon as its administrator has approved the agreement;
retry_after delays polling, not confirmation.

A successful confirm has its own final 200 processed/federation_confirmed
result, with operation_id identifying the confirmation, request_operation_id
identifying the request, and the same confirmed-state fields.
A successful cancel has its own final 200 processed/federation_cancelled
result, with both IDs and request_state: cancelled. Polling the original
request after cancellation instead uses 200 rejected/federation_cancelled.
For original-request responses, operation_id itself identifies the request;
request_operation_id is not repeated. Error responses identify the failed
message ID and MAY include its request_operation_id, but MUST NOT fabricate
a request_state for an unknown request.

The first final request state wins. All local decisions, deadline checks,
confirmations, and cancellations MUST serialize atomically per domain pair.
Before any new state-changing event or pending poll, if B's current time
is at or beyond expires_at, a pending or accepted request MUST become
expired. Approval and confirmation at the deadline are too late.
Polls, approval, disabling the feature, and transport failures MUST NOT
extend the deadline. The original request's terminal result is immutable.

The following table defines transitions; guards above still apply. For
manual/deadline events, HTTP and code describe the next original-request
poll, not an internal administrator API. For confirm/cancel they describe
the response to that message:

| From | Event | To | Event HTTP | Event code |
| --- | --- | --- | --- | --- |
| pending | manual_accept | accepted | 202 | federation_accepted |
| pending | manual_reject | rejected | 200 | federation_rejected |
| accepted | manual_reject | rejected | 200 | federation_rejected |
| pending | cancel | cancelled | 200 | federation_cancelled |
| accepted | cancel | cancelled | 200 | federation_cancelled |
| pending | deadline | expired | 200 | federation_expired |
| accepted | deadline | expired | 200 | federation_expired |
| accepted | confirm | confirmed | 200 | federation_confirmed |
| pending | confirm | pending | 409 | federation_not_accepted |
| accepted | confirm_wrong_agreement | accepted | 409 | agreement_mismatch |

For a new confirm or cancel after any terminal state, return
409 federation_request_closed without changing the state. Exact retries
of already successful messages return their stored outcomes first and
MUST NOT reapply authorization. A premature or mismatched confirmation
rejected with 409 is final for that message ID; correcting it requires
a new confirmation ID after the underlying condition has changed.

B may manually reject a provisional acceptance before confirmation.
A MUST NOT issue confirm and cancel concurrently; after a confirmed result,
revocation is a manual authorization action, not cancellation of negotiation.
If cancellation and confirmation nevertheless arrive concurrently, the
first atomic terminal transition wins; the other new message receives
federation_request_closed. Local withdrawal immediately stops A's own
sending and preparation; A MUST NOT restore them from a delayed response.
If confirmation had already won at B, administrators revoke the established
relationship manually. A revoked local domain authorization rejects traffic
even if the other party still holds an old confirmation.

#### 13.3.4 Concurrent requests, feature withdrawal, and lifecycle

A site MUST allow at most one outstanding negotiation with a peer across
both directions and all versions. Before admitting a new request, check
incoming pending/accepted records and locally initiated outstanding requests.
A conflicting new ID returns 409 federation_request_conflict without
altering the existing negotiation. If permitted to disclose the reference
to that peer, details contains existing_requesting_domain and
existing_operation_id. Crossed submissions may both receive conflicts;
administrators MUST choose one direction, cancel any admitted losing
request, and submit a fresh ID after clearing local intent. Clients MUST
NOT loop automatically with new IDs. No global domain ordering is required.

A new request MUST NOT amend an existing authorized relationship.
Return 409 federation_request_closed and coordinate any rule change or
renewal manually. Prepared authorization belonging to this same outstanding
request does not count as a separate relationship when processing confirm.

supports_automatic_federation: false refuses new submissions with retryable
503 federation_requests_disabled, but MUST NOT block polling, confirmation,
or cancellation of an existing admitted request. Existing messages remain
retrievable at their saved endpoint under Section 8. Flag changes alone
do not decide requests or revoke relationships. To withdraw protocol-version
support, first reject or expire outstanding negotiations, notify peers,
and preserve minimal final records. Requests using a withdrawn version
receive unsupported_version at transport validation; records MUST NOT be
silently relabelled to a different version. The permanent-record requirement
does not require indefinitely supporting a withdrawn wire version.

A SHOULD poll until a final request state and then stop routine polling.
Explicit retries to resolve uncertain delivery remain allowed. Following
rejection, expiry, or cancellation, a later proposal uses a new ID and
renewed local consent. An initial submission whose response was lost MUST
be retried with the original ID, even after 30 days: a stored request may
return its final state, while an unadmitted request might otherwise be
created at that time. A MUST NOT retry an unacknowledged initial request
after withdrawing its intent; first use manual coordination to resolve
whether B received it.

Administrative rejection, cancellation, and expiry create no authorization
and MUST NOT revoke an independently established relationship. Minimal
request and message records, including agreement and relationship IDs,
are retained under Section 8. A recorded confirmed negotiation is historical;
current authorization and rule validity are reported by health and local
configuration, not by rewriting its final response.

### 13.4 Contact emails and internal notifications

Discovery documents, federation requests, and decision responses SHOULD
include optional contact_emails, an array of up to five mailbox-address
strings, preferably monitored role accounts. Each string MUST be plain
text, contain no CR or LF, and contain at most 254 Unicode scalar values.
The addresses are coordination contacts for manual rule agreement, such
as which origin links to display; they are not author identities,
authentication credentials, allowlist entries, or proof of authorization.
Omission or an empty array MUST NOT by itself reject a request.

ONCF does not prescribe how administrators are notified, which mail system
they use, or how they communicate. Implementations MUST treat addresses as
untrusted data, not HTML or executable instructions. Contact information
in discovery is public; contacts in a signed request or response are
shared only with that peer. The parties decide retention and appropriate
use of these optional contacts.

The initial request's contacts participate in its fingerprint and MUST remain
unchanged when polling. Confirmation and cancellation reference the request
ID without repeating contacts. Contacts may be stored separately while needed
for coordination; they MUST NOT be copied into permanent minimal
idempotency records. Response contact_emails is optional current contact
metadata, separate from the immutable terminal technical outcome, and may change
between polls without changing that outcome.

## 14. HTTP endpoints

All federation endpoints in the following table use HTTPS and HTTP POST.
Discovery is retrieved separately over HTTPS using GET.

| Endpoint | Purpose |
| --- | --- |
| /oncf/v1/federation-requests | Optional request submission and decision polling |
| /oncf/v1/health | Health and capability check |
| /oncf/v1/comments | Individual create |
| /oncf/v1/updates | Individual update |
| /oncf/v1/deletions | Individual delete |
| /oncf/v1/skips | Individual gap recovery |
| /oncf/v1/control | Pause/resume control |
| /oncf/v1/batch | Batch create, update, delete, and skip |

All endpoints use the ONCF authentication and signature mechanism.
Health, control, and administrative negotiation messages are excluded
from batch requests. Authenticated health and all three administrative
negotiation message types are exempt from prior comment authorization
under Sections 13.3 and 15.1. Control and comment operations are not exempt.

## 15. Health check and capabilities

The health check is a signed POST request. A request body contains:

``` json
{
  "protocol_version": "1.0.0-draft.3",
  "requesting_domain": "sender.example"
}
```

The response identifies the responding and requesting domains, the
protocol version, authentication and authorization result, federation
status, supported languages, and capabilities. requesting_domain in the
body MUST equal the authenticated ONCF-Domain; a mismatch is invalid_request.
The signed response MUST echo that domain as requesting_domain and use the
responder's discovery domain as responding_domain.

### 15.1 Federation status

A health response reports two independent, relationship-specific fields:

- `federation_status`: `active` or `paused`, describing only the responder's
  outgoing comment-operation traffic to the requesting peer.
- `accepting_operations`: boolean, describing whether the responder currently
  accepts new incoming comment operations from that peer.

A successful authenticated health response MUST include `authorized`,
`relationship_id`, and `agreement_id`. IDs are UUIDs for current prepared
or active authorization and null when unauthorized. The prepared state
in Section 13.3 permits incoming traffic only; its outgoing federation_status
MUST be paused until confirmation is verified. For manual relationships,
the IDs are those agreed during setup.

Authenticated health requests MUST be answerable before comment
authorization with HTTP 200, authenticated: true, authorized: false,
null IDs, federation_status: paused, and accepting_operations: false.
Its capability object remains complete; mandatory support flags stay true,
optional non-link support may reflect global offers, and all three link
flags MUST be false because no relationship rules are effective yet.
This health exception grants neither comment nor control authorization.
Invalid signatures still receive 401 rather than an authenticated result.

An outgoing pause MUST NOT change accepting_operations or stop the other
platform's outgoing stream. For an authorized peer, if accepting_operations
is false, new incoming
create, update, and skip operations receive retryable 503 federation_paused.
Authenticated authorized deletes MUST still be accepted, subject to normal
rate and availability limits. Exact retries of already final operations
MUST remain answerable. Health and control remain available during either
kind of pause. A health response does not itself alter peer authorization.

### 15.2 Capabilities

The `capabilities` object contains boolean fields. Every field MUST be
present as `true` or `false`.

Mandatory capabilities: - `supports_new_comments` - `supports_deletions`

A platform participating in ONCF federation MUST advertise both as
`true`.

Optional capabilities: - `supports_edits` - `supports_vote_updates` -
`supports_images` - `supports_videos` - `supports_links` -
`links_to_original_comment` - `links_to_original_website` -
`links_to_original_author_profile`

The three `links_to_*` fields describe link-display offers in global
discovery, and effective link-display behavior in the authenticated
peer-specific health response. A link flag alone does not accept or reject
an operation. Inability to honor a manually agreed display rule may
instead suspend incoming acceptance as specified below.

Global offers MUST NOT be interpreted as a completed bilateral agreement.
During manual setup or manual review of an automated request, administrators
MUST agree each direction's effective link rules, including an explicit
agreement if no links are required. No fixed protocol-wide combination is
mandatory. The agreement MUST be recorded locally before activation.
A peer-specific link flag may be false when the global offer is true; it
MUST NOT be true if the platform does not globally offer that link.
Effective flags MUST reflect the manual agreement and actual behavior.
A true link flag means linking when a valid public destination is available;
it does not itself make comment_url or a profile URL mandatory. Missing
optional destinations MUST NOT by themselves cause a protocol rejection.
Profile-link resolution is agreed manually; receivers MUST NOT infer a
public profile URL from author_id without an agreed resolver. Attribution
under Section 4.4 remains mandatory even when all link flags are false.
A capability refresh MUST NOT silently alter agreed link obligations.
If a platform can no longer display the links it has agreed to show, it
MUST set accepting_operations to false for that peer and coordinate a
manual amendment before accepting ordinary incoming traffic again.
While suspended, health reports actual capabilities; this does not amend
the agreement. Delete, health, and control keep their pause exemptions.

Example:

``` json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "processed",
  "code": "success",
  "responding_domain": "receiver.example",
  "requesting_domain": "sender.example",
  "authenticated": true,
  "authorized": true,
  "relationship_id": "550e8400-e29b-41d4-a716-446655440070",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440071",
  "federation_status": "active",
  "accepting_operations": true,
  "supported_comment_languages": ["es", "en", "ca", "eu", "fr"],
  "capabilities": {
    "supports_new_comments": true,
    "supports_deletions": true,
    "supports_edits": true,
    "supports_vote_updates": false,
    "supports_images": true,
    "supports_videos": true,
    "supports_links": true,
    "links_to_original_comment": false,
    "links_to_original_website": true,
    "links_to_original_author_profile": false
  }
}
```

`supported_comment_languages` is an array at the same level as
`capabilities`, not inside it. The list is advisory and may change
dynamically. Changes apply to future operations, not retroactively. A
language not listed MUST NOT by itself cause rejection.

### 15.3 Polling and capability changes

While active, implementations SHOULD poll health at least every 15
minutes. They SHOULD also check health before resuming after a prolonged
communication interruption.

If a health check fails, the sender MUST stop sending new operations,
queue them, and verify status and capabilities after recovery. If a valid
health result reports authorized: false or unexpected relationship/agreement
IDs, stop ordinary sending and resolve the relationship manually. A health
response never authorizes or reinstates a relationship by itself.
Changing acceptance does not retroactively revoke previously admitted
comment operations; their processing follows Sections 7.3 and 7.5.

Capability changes apply at first receiver admission, not retroactively
to buffered operations. If a capability becomes false, stop first
transmissions of that update type. Unsent incompatible changes remain
unsequenced and may expire after 7 days. Previously transmitted operations
keep their IDs and sequences; after rejection or expiry the sender MUST
use Section 7.8 recovery rather than silently discard them.
Media capabilities describe use or display; unsupported resources may be
ignored under Section 5 without rejecting an otherwise valid create.
Removals by empty array remain valid. If accepting_operations is false,
queue new create, update, and skip operations; deletion remains eligible.
A peer outgoing pause alone MUST NOT cause the sender to pause.

## 16. Pause and resume

Control messages contain `operation` (`federation.pause` or
`federation.resume`), `protocol_version`, `operation_id` (UUID v4),
`control_sequence` (positive integer), `reason` (plain text), and `timestamp`
(UTC ending in Z). They contain no comment_id or comment sequence.
control_sequence increases per sender/receiver relationship, starting at 1;
gaps are allowed. The receiver permanently stores the highest accepted
control_sequence. After idempotency checks, a lower or equal new control
sequence is finalized as 200 ignored/stale_operation. A greater value
updates the sender's announced outgoing status and returns 200 processed/success.
Control messages follow Section 8, including fresh transport IDs.
This prevents a delayed pause from overriding a newer resume.

Pausing stops the sender's new create, update, and skip transmissions to
that peer. Queued operations retain assigned IDs and sequences if already
sent; unsent changes stay unsequenced. Delete, health, control, and queries
by retry for already final outcomes are exempt from the outgoing pause.
Resuming continues the queue, recovering gaps under Section 7.8 as needed.
The sender's health response reports its own outgoing status, never the
status received in the peer's control messages. Incoming acceptance is
controlled independently through accepting_operations (Section 15.1).
Pausing does not revoke authorization or suspend pending-operation expiry.

## 17. Request authentication and signatures

### 17.1 Request headers

Every signed request MUST include `ONCF-Domain`, `ONCF-Key-Id`,
`ONCF-Request-Id` (a fresh UUID v4 for each HTTP attempt), `ONCF-Timestamp`,
`ONCF-Nonce`, `ONCF-Content-Hash`, and `ONCF-Signature`.
ONCF-Operation-Id is not used. Persistent operation IDs belong in the body,
including in batches and control messages. Request IDs identify attempts.

Bodies MUST be UTF-8 application/json without content encoding. Every
request body includes `protocol_version`. An unsupported version returns
400 unsupported_version; operations in a batch MUST match its wrapper
version. Exactly one value is allowed for each required ONCF header.
Canonical header values MUST NOT contain CR, LF, or leading or trailing
whitespace.

### 17.2 Replay protection

`ONCF-Timestamp` MUST use YYYY-MM-DDTHH:mm:ssZ UTC format. `ONCF-Nonce` MUST be generated using a
cryptographically secure random generator and contain at least 128 bits
of entropy, encoded as Base64URL.

Receivers MUST reject requests older than 5 minutes or more than 1
minute in the future. Used nonces MUST be retained for at least 10
minutes. A retry uses the same operation ID but a new request ID, nonce, timestamp,
and signature. Reusing an unexpired nonce MUST return 401 replay_detected.

### 17.3 Canonical request signature

The body hash is SHA-256 of the exact HTTP body bytes, represented as
lowercase hexadecimal. The HTTP method is uppercase. The path is the
exact percent-encoded request path; query parameters are forbidden on
ONCF endpoints.

The canonical signature input is UTF-8 text with fields in this exact
order, separated by a single LF (`\n`), with no extra spaces and no
trailing newline:

``` text
ONCF-SIGNATURE-V1
1.0.0-draft.3
POST
/oncf/v1/comments
sender.example
receiver.example
key-2026-01
2026-12-15T10:00:00Z
BASE64URL_NONCE
LOWERCASE_SHA256_BODY_HASH
550e8400-e29b-41d4-a716-446655440010
```

The lines represent prefix, protocol version, method, request path,
sender domain, receiver domain, key ID, timestamp, nonce, body hash, and
request ID, respectively. The receiver domain is its configured discovery
domain, independent of endpoint hosting. The version is the request body
version. The prefix remains ONCF-SIGNATURE-V1 for this transport format.

The signature is Ed25519 over the exact canonical bytes and is encoded
as Base64URL without padding. The `ONCF-Content-Hash` header MUST match
the body hash.

### 17.4 Response signatures

All ONCF application responses, including errors and health responses,
MUST be signed with a currently accepted responder key. Transport failures
before the ONCF application can respond may be unsigned; senders MUST NOT
trust their body as a protocol outcome. They are retryable transport errors.
A sender MUST verify the response signature, body hash, timestamp freshness
(the request window in Section 17.2), responder domain, and echoed request
ID before accepting any result. Response signatures do not use a nonce.

Required response headers are `ONCF-Domain`, `ONCF-Key-Id`, `ONCF-Timestamp`,
`ONCF-Request-Id`, `ONCF-Content-Hash`, and `ONCF-Signature`. The request ID
MUST echo the request header. For an absent or invalid request ID, an error
response uses the literal `invalid` in its request-ID header and canonical
input; it MUST NOT be accepted as a correlated operation outcome.

Timing advice required for 202 and 429 responses is carried as retry_after
in the signed JSON body; Retry-After duplicates that value for HTTP clients.
Other HTTP headers are not implicitly signed.

The exact response canonical input is UTF-8, separated by single LF bytes,
without spaces or a trailing newline, in the following order:

1. Literal `ONCF-RESPONSE-V1`.
2. Protocol version (the response body's `protocol_version`).
3. HTTP status as three decimal digits.
4. Request method in uppercase.
5. Exact percent-encoded request path, excluding any forbidden query.
6. Responder domain, from `ONCF-Domain`.
7. Requester domain from the authenticated request, or literal `unknown`
   if the request could not be authenticated.
8. Responder key ID, from `ONCF-Key-Id`.
9. Response timestamp, from `ONCF-Timestamp`.
10. Request ID, from `ONCF-Request-Id`.
11. Lowercase SHA-256 hash of exact response body bytes.

Example canonical input (placeholder hash):

```text
ONCF-RESPONSE-V1
1.0.0-draft.3
200
POST
/oncf/v1/comments
receiver.example
sender.example
key-2026-01
2026-12-15T10:00:01Z
550e8400-e29b-41d4-a716-446655440010
LOWERCASE_SHA256_RESPONSE_BODY_HASH
```

Sign these bytes with Ed25519 and encode the signature as Base64URL
without padding. Response bodies MUST be UTF-8 application/json without
content encoding. For unsupported-version or unparseable requests, the
response uses the responder's highest supported version; its signature
format remains this version-independent transport format. Errors before
authentication use unknown as requester, even if ONCF-Domain was supplied.
Malformed paths or query-bearing requests receive invalid_request; sign
the actual path without its query. Status, path, domains, and request ID
are all bound by the signature.

## 18. HTTP responses and error codes

A response body uses this common structure:

``` json
{
  "protocol_version": "1.0.0-draft.3",
  "status": "accepted",
  "operation_id": "550e8400-e29b-41d4-a716-446655440000",
  "code": "success",
  "message": "Operation handled successfully",
  "details": {}
}
```

`protocol_version`, `status`, and `code` are REQUIRED. `operation_id` is
REQUIRED when the response relates to a specific operation. `message`
and `details` are OPTIONAL.

Allowed status values are: - `accepted` - `processed` - `pending` -
`ignored` - `rejected`

A response code provides the specific result. Accepted means handled
without a promise of public display; it is used
for silently suppressed content as well as visible creates and updates.
Receivers MUST NOT expose a moderation disposition.

  -----------------------------------------------------------------------------------
  Code                                              HTTP status Meaning
  -------------------------------- ---------------------------- ---------------------
  `success`                                                 200 Operation handled
                                                                successfully

  `invalid_request`                                         400 Malformed or invalid
                                                                request

  `unsupported_version`                                     400 No supported protocol
                                                                version

  `invalid_signature`                                       401 Signature
                                                                verification failed

  `unauthorized`                                            403 Sender is not
                                                                authorized

  `not_found`                                               404 Endpoint or required
                                                                resource not found

  `duplicate_operation_conflict`                            409 Same operation ID
                                                                used with different
                                                                data

  `sequence_conflict`                                       409 Different operation
                                                                claims an
                                                                already-used sequence

  `payload_too_large`                                       413 Body or batch exceeds
                                                                a defined limit

  `sequence_gap`                                            202 Operation accepted
                                                                and pending a missing
                                                                sequence

  `stale_operation`                                         200 Operation ignored
                                                                because its sequence
                                                                is stale

  `comment_deleted`                                         200 Comment is already
                                                                deleted; no
                                                                resurrection

  `reply_target_unknown`                                    200 Reply ignored because
                                                                parent is unknown

  `federation_paused`                                       503 Federation is
                                                                temporarily paused

  `rate_limited`                                            429 Rate limit exceeded;
                                                                include `Retry-After`

  `internal_error`                                          500 Internal processing
                                                                error

  `service_unavailable`                                     503 Temporary service
                                                                unavailability
  -----------------------------------------------------------------------------------

Additional standard codes:

| Code | HTTP status | status | Meaning |
| --- | --- | --- | --- |
| unsupported_capability | 400 | rejected | Update type unsupported at admission |
| recovery_requires_create | 409 | rejected | Skip cannot bypass an unconsumed create |
| pending_expired | 503 | pending | Payload expired; retry can re-supply it |
| sequence_skipped | 200 | ignored | Pending operation abandoned by skip |
| replay_detected | 401 | rejected | Nonce already used |
| batch_processed | 200 | processed | Individual batch results available |
| federation_pending | 202 | pending | Request awaits manual review |
| federation_accepted | 202 | pending | B approved; A's confirmation is still required |
| federation_confirmed | 200 | processed | Confirmation completed; current health still governs sending |
| federation_rejected | 200 | rejected | Administrator declined or withdrew provisional approval |
| federation_expired | 200 | rejected | Unconfirmed request reached its deadline |
| federation_cancelled | 200 | rejected or processed | Original request rejected; cancel command processed |
| federation_not_accepted | 409 | rejected | Confirmation arrived before B approved |
| agreement_mismatch | 409 | rejected | Confirmation does not match the manually approved record |
| federation_request_closed | 409 | rejected | New action targets a terminal request or existing relationship |
| federation_request_conflict | 409 | rejected | Outstanding negotiation exists in either direction |
| federation_requests_disabled | 503 | rejected | New automated requests are disabled |
| source_ip_not_allowed | 403 | rejected | Source outside a configured peer allowlist |

success uses accepted for create/update and processed for delete, skip,
control, and health. sequence_gap uses pending. stale_operation,
comment_deleted, and reply_target_unknown use ignored. Other 4xx/5xx
codes use rejected, except pending_expired. A malformed batch entry with
no valid operation_id omits that field from its indexed result.

Federation-request decisions use the explicit status/code combinations
above; an administrative rejection is a completed HTTP-200 exchange, not
a transport error. federation_cancelled uses processed for a successful
cancel command and rejected when polling the original cancelled request. Federation-request polling and expiry follow Section 13.3,
not the seven-day comment-operation retry or sequence rules.

Permanent errors MUST NOT be retried unchanged. They may require a new
ID for corrected data or Section 7.8 recovery. 429, 500, 502, 503, and 504
are retryable and MUST NOT be frozen as final outcomes. pending_expired
retains its reservation under Section 7.5. A final rejection after
admission consumes its sequence; a pre-admission rejection does not.

## 19. Retry behavior

Senders MUST reuse the same `operation_id` when retrying an operation.
Each retry MUST use a new request ID, nonce, timestamp, and signature.
A 202 sequence_gap is provisional: retrieve its current outcome by retry
and recover details.expected_sequence before sending further changes.

Senders SHOULD use exponential backoff. The maximum routine retry period is 7
days from first transmission; explicit recovery under Section 7.8 is
allowed afterward. For HTTP `429`, senders MUST respect `Retry-After`. Senders SHOULD
retry transient HTTP `500`, `502`, `503`, and `504` responses. Permanent
errors MUST NOT be retried without correcting the underlying issue.

## 20. Rate limiting

Receivers MAY apply rate limits per sender domain. Limits apply to
individual requests and batch requests. When a limit is exceeded, the
receiver MUST return HTTP `429` with code `rate_limited`, include signed
JSON `retry_after` as a positive integer number of seconds, and a matching
delta-seconds Retry-After header. Clients MUST use the signed body value.
The header alone is not bound by the response signature.

Limits SHOULD be reasonable and non-discriminatory. Receivers MAY apply
additional protective limits to prevent abuse.

## 21. Privacy and personal data

Each platform is responsible for the processing of personal data it
controls and for compliance with applicable law. ONCF does not establish
a common privacy policy or determine the legal basis for any
participant's processing.

The protocol SHOULD avoid requiring personal data that is unnecessary
for federation. The `author_id` field is intended to be opaque and MUST
NOT contain direct personal identifiers.

## 22. Version compatibility

Each implementation MUST advertise the protocol versions it supports.
Federation requires at least one mutually supported version.

Incompatible changes require a new major version. Compatible additions
and corrections MAY be published as minor or patch versions. Unknown
fields and extensions MUST be ignored where this specification says they
are ignorable. An implementation MUST NOT silently process an operation
according to an incompatible version.

A published version remains available for reference. Each new version
SHOULD state which earlier versions it obsoletes. Implementations MAY
withdraw support for an older version after notifying their federation
partners. Withdrawal of protocol support MUST NOT itself delete comments
already federated.

## 23. Extensions

Extensions are governed by `EXTENSIONS.md`. An extension MUST use its
own namespace or prefix, MUST NOT change the semantics of standard
fields, and MUST be safely ignorable by implementations that do not
support it. Lack of support for an extension does not violate core
conformance.

### 23.1 Author avatar extension compatibility

The standard `comment.author_avatar_url` field is available only
under protocol versions that define it. Senders MUST NOT include
this field in operations negotiated under `1.0.0-draft.3`.

Support for content edits does not imply support for the standard
avatar field.

For versions supporting the standard avatar field, senders SHOULD
use it and omit the legacy `comment.x_ext.author_avatar_url`
extension member.

Receivers supporting both representations MUST prioritize the
standard member whenever it is present, even if its value is
unusable or explicitly null. They MUST NOT use the legacy value
as a fallback in the same operation.

Explicit removal of the standard avatar MUST also clear any
legacy avatar fallback associated with that comment. Subsequent
updates omitting both members MUST NOT restore the removed avatar.

Omission of the standard member does not itself request removal.


## 24. Governance and conformance

ONCF is an open protocol. Commercial and non-commercial implementations
are permitted. No fee or permission is required to implement it.

Conformance levels and test recommendations are defined in
`CONFORMANCE.md`. Public improvement proposals are handled through
`OEP.md`.

## 25. Draft status and migration

This 1.0.0-draft.3 working draft incorporates a consistency review of the
0.2.0 draft. It also defines global link offers, manual relationship rules, optional
source-IP allowlists, and optional automated submission with mandatory
manual approval, explicit confirmation, cancellation, and agreement-bound
activation. It is not a published stable release or evidence of tested
interoperability. The unchanged historical documents are available in
[versions/0.2.0](versions/0.2.0/SPECIFICATION.md).

This draft targets a new major version because mandatory skip recovery,
delete precedence, permanent unknown-comment tombstones, request IDs,
response signatures, moderation responses, and update envelopes change
observable behavior. Peers MUST explicitly negotiate 1.0.0-draft.3 and
MUST NOT exchange its messages with a peer supporting only older drafts.
The /oncf/v1 path and
signature-format prefixes identify transport formats, not the negotiated
document version. Streams from any earlier draft require an agreed
administrative migration of watermarks, tombstones, and idempotency records,
or must stay on their original version. Implementers MUST NOT reset
sequences, reuse IDs, relabel fingerprints, or reinterpret an earlier
draft's acceptance as a draft.3 confirmation. Old administrative negotiations
must close under their original version; renewed draft.3 negotiations use
new IDs and explicit consent. Established relationships may instead undergo
a coordinated manual migration that records current shared relationship
and agreement IDs. Their comment-operation history is still preserved. Independent implementations and shared signature
test vectors are still required before a stable release.

