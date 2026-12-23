# OEP: Optional author avatar URL

**Identifier:** `OEP-author-avatar-url` (provisional; number assigned during review)  
**Status:** `accepted`  
**Discussion:** [#11](https://github.com/rafapedroche/oncf-protocol/discussions/11)  
**Baseline:** ONCF `1.0.0-draft.3`  
**Target:** A future explicitly identified draft, subject to acceptance  
**License:** [CC BY 4.0](../LICENSE); original protocol author: Rafael Pastor

## Problem

Receivers displaying federated and local comments have no standard field
for the remote author's avatar. KillBait currently uses
[`comment.x_ext.author_avatar_url`](../extensions/killbait-author-avatar.md).
A shared optional field would allow independent implementations to offer
consistent visual attribution while retaining control over presentation.

This proposal does not change the current specification or imply acceptance.
The normative language below applies only if incorporated into a future draft.

## Proposed field

Add optional `author_avatar_url` to the comment object. On creation its
value MUST be a non-empty HTTPS URL string of at most 2,048 characters.
It MUST have a valid host and MUST NOT contain URL credentials. Binary
image data MUST NOT be embedded. An omitted field means that no avatar
URL was supplied for this comment; `null` MUST NOT be sent on creation.

The avatar is per-comment presentation metadata, separate from `images`
and profile links. It does not count toward the ten-image attachment limit
and does not require `supports_images` or any `links_to_*` permission.
It grants no profile-link permission and is not proof of author identity.
No additional avatar capability is introduced: receivers MAY ignore the
field, suppress it locally, or display a default avatar.

## Update and removal semantics

Add `author_avatar_url` to the content-update mutable fields in section 7.3
and to the content-related fields tracked by `updated_at` in section 4.8.

| Context | Supplied value | Effect |
| --- | --- | --- |
| Create | Omitted | No supplied avatar; receiver may use a default. |
| Create | Valid URL string | Supply this comment's avatar URL. |
| Content update | Omitted | Preserve the previously supplied avatar URL. |
| Content update | Valid URL string | Replace this comment's avatar URL. |
| Content update | `null` | Remove this comment's avatar URL. |

An avatar change or removal MUST use `operation: "update"` and
`update_type: "content"`, and MUST be sent only when the receiver supports
`supports_edits: true`. It MUST include `id` and `updated_at`; the avatar
field, including a `null` removal, counts as the required mutable field,
so changing the text is unnecessary. The existing timestamp and sequence
rules apply. Avatar fields MUST NOT be included in vote updates, deletes,
or skips. Other standard comment fields retain their existing null rules.

An update affects only the identified comment. Sharing an `author_id`
MUST NOT cause other comments' stored avatar metadata to be changed.
Changing a profile avatar does not require updating historical comments.
An origin MAY send separate content updates for selected comments, subject
to the usual capabilities and operation rules. With edits unsupported,
there is no protocol operation to change or remove this metadata alone;
receivers retain their local suppression controls.

Retaining the original URL does not guarantee an immutable snapshot:
the host may change the image at that URL without an ONCF operation.
This proposal defines neither image versioning nor cache freshness.

Removal MUST stop use of that comment's previously supplied URL and
detach any cached avatar association for that comment. A receiver MAY
display a local default. Shared cached resources may remain while
required by other comments; removal does not alter those comments or
guarantee erasure from external hosts or readers' caches. Comment deletion
continues to remove attribution and associated resources under section 7.4.

## Validation, security, and privacy

Senders MUST supply conforming values. A receiver MUST disregard an
unusable avatar value (including the wrong field type, a forbidden `null`
on creation, an overlong URL, or an unsafe URL) without rejecting an
otherwise valid comment operation solely for that metadata. On creation
this is treated as absence; on a content update it leaves the previous
avatar metadata unchanged. Only an explicit `null` on a content update
requests removal. This is a field-specific tolerance rule; it does not
relax strict JSON, overall request limits, update-type restrictions, or
other operation validation. An unusable avatar does not prevent otherwise
valid text changes or timestamps from being processed.

The field is untrusted image-location data. Section 5.1's applicable
image-fetching safeguards MUST apply, including HTTPS checks and validation
of every followed redirect destination and its resolved addresses. Fetchers
MUST NOT automatically access private, loopback, link-local, or other
non-public addresses. A proxy or cache MUST apply the same protections.
Receivers MUST NOT trust a filename extension alone to establish the image
type, and SHOULD validate the returned image MIME type and bound download
size, duration, and decoded image dimensions.

Fetch failures, timeouts, redirects rejected by policy, unsupported image
types, and unavailable or changed images MUST NOT reject or delete the
comment. Receivers MAY use a default avatar or omit the image.

Receivers MUST be free to avoid direct remote image loading to protect
readers' privacy, including by disabling avatars, using local defaults,
or serving authorized cached/proxied images. Direct loading can disclose
readers' IP addresses and request metadata; a no-referrer policy alone
does not conceal their IP addresses. Avatar URLs SHOULD NOT contain secrets
or unnecessary personal identifiers. Image copying remains subject to
applicable rights and authorization.

## Compatibility and migration

This is optional presentation data, but adding an unnamespaced standard
field is not automatically wire-compatible with existing strict validators.
Senders MUST NOT send `comment.author_avatar_url` to peers negotiating
`1.0.0-draft.3`. Its inclusion requires a future protocol identifier that
defines this field and its update rules. Support for edits alone does
not establish support for this new standard field.

Until then, implementations may continue using the documented optional
extension where its meaning is agreed, or omit avatar metadata. They MUST
NOT assume the extension supports avatar-only edits or explicit removal.

For peers negotiating a future version that adopts this proposal, senders
SHOULD use the standard field and omit the legacy avatar member. A receiver
implementing both forms MUST give the standard member precedence whenever
it is present, including an explicit removal or an unusable standard value;
it MUST NOT fall back to the legacy value in that operation. Removal MUST
also clear any legacy avatar fallback associated with that comment so the
avatar cannot reappear on a later update that omits both fields. An omitted
standard member alone is never a removal. No migration rewrites operations
already queued or transmitted, and no global historical-avatar backfill
is required.

## Examples

These are comment fragments inside otherwise valid operations using the
future negotiated protocol version; they are not valid standalone envelopes.
The updates target `c1@origin.example` in sequence order and require edits.

Creation, inside `operation: "create"`, alongside all required comment fields:

```json
{
  "id": "c1@origin.example",
  "author_avatar_url": "https://cdn.example/avatars/alice.png"
}
```

Avatar-only replacement, inside an update with `update_type: "content"`:

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:00:00Z",
  "author_avatar_url": "https://cdn.example/avatars/alice-v2.png"
}
```

Text update preserving the supplied avatar URL:

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:01:00Z",
  "content": "An edited comment."
}
```

Explicit removal, inside an update with `update_type: "content"`:

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:02:00Z",
  "author_avatar_url": null
}
```

## Incorporation and conformance checklist

If accepted, update specification sections 4.2, 4.8, 5.1, and 7.3, the
implementation guidance, and the new draft's changelog and version metadata.
Reference validators and receivers need the new optional field, tolerant
avatar validation, avatar-only content edits, explicit removal, and deletion
cleanup. Publish examples and conformance cases under the new version.

Conformance cases should cover omitted/create/set/replace/remove values;
preservation on unrelated edits; invalid values without loss of text;
unsupported edits; prohibited vote-update placement; two comments sharing
an author with only one updated; standard/legacy precedence and no fallback
after removal; and failed or unsafe fetching without comment rejection.
Historical specifications and current-version fixtures remain unchanged.
