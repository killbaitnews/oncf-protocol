# KillBait author-avatar extension

**Identifier:** `killbait-author-avatar`  
**Status:** Existing implementation extension; informational documentation  
**Wire field:** `comment.x_ext.author_avatar_url`  
**Documentation revision:** 1  
**Protocol context:** ONCF `1.0.0-draft.3`  
**Maintainer:** KillBait (proposal contact: [discussion #11](https://github.com/rafapedroche/oncf-protocol/discussions/11))  
**License:** [CC BY 4.0](../LICENSE); original protocol author: Rafael Pastor

## Purpose and scope

KillBait uses this optional extension to provide an avatar for a federated
comment's author. This document records the implementation inspected in
`backend_killbait/src/main/java/killbait/service/oncf/OncfAvatars.java`,
`OncfComments.java`, and `OncfIncomingComments.java`, and the corresponding
`ONCF.md` documentation. It does not add a standard ONCF field or claim
that other implementations support this extension.

`x_ext` is the existing namespace container. The leaf name is not a
top-level standard field, and this document does not reserve the generic
`x_ext` prefix for KillBait. Peers must agree on this specific field's
meaning before relying on it, as required by [EXTENSIONS.md](../EXTENSIONS.md).

## Field and sending behaviour

Inside a create comment or a content-update comment:

```json
{
  "x_ext": {
    "author_avatar_url": "https://cdn.example/avatars/alice.png"
  }
}
```

This is a comment fragment, not a complete operation. The value is a URL
string, separate from `images`, author-profile links, and attachment capabilities.

For newly constructed creates and content edits, KillBait selects the first
valid URL from the author's current avatar and the avatar stored with the
comment. If neither is usable, it sends
`https://cdn.killbait.com/static/default_avatar.png`.
Candidates must use HTTPS, have a valid host, contain no URL credentials,
and be at most 2,048 characters long.

A profile-avatar change alone does not generate an ONCF update. A later
content edit can carry a different URL when edits are supported. Already
queued or transmitted operations retain their original data on retries.
There is no automatic update of all previously federated comments.
Keeping a URL does not preserve an immutable copy of its image bytes.

## Receiving, updates, and removal

KillBait reads the field from the stored ONCF comment state and saves its
presentation value on the local comment replica. A missing, non-string,
or unusable value in that state selects KillBait's default avatar without
rejecting the otherwise valid comment. The federation importer does not
fetch the image. Synchronization can refresh existing local replicas
whose stored ONCF state contains the extension.

Partial updates preserve an omitted `x_ext` in the current backend.
A supplied `x_ext` object replaces that container rather than recursively
merging its members. Consequently, omission from an update must not be
described as an avatar-removal signal. Replacing the container can affect
other extension members as well.

The current sender has no dedicated avatar-removal operation and does
not emit an explicit removal marker. Default-avatar fallback is not a
portable removal contract. The proposed standard field's explicit `null`
removal semantics are defined separately in the
[draft OEP](../proposals/OEP-author-avatar-url.md); they are not a claim
about existing extension support.

## Compatibility, security, and privacy

Unaware receivers can ignore this optional metadata. Core processing must
not depend on it. Existing capability, sequencing, retry, deletion, and
strict JSON rules still apply. Content updates must contain the mutable
standard fields required by the current protocol; this extension does
not make avatar-only updates valid in `1.0.0-draft.3`.

The URL is untrusted metadata, not HTML or proof of author identity.
Receivers decide whether to display it, use a default, or ignore it.
Loading failures must not reject or delete the comment. The importer's
lack of fetching does not itself protect readers if the presentation
layer subsequently loads the image remotely.

Any fetching must follow [SPECIFICATION.md section 5.1](../SPECIFICATION.md#51-common-rules),
including SSRF protection, public-address checks, redirect-destination
and resolved-address validation, and image-type checks. Implementations
may disable remote loading, use a local default, or use an appropriately
protected proxy/cache where authorized. Direct browser loading can expose
the reader's IP address and request metadata to the image host.
