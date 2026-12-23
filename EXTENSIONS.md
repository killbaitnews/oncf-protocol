# ONCF Extensions

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

**Version:** 1.0.0-draft.3\
**Status:** Draft

## 1. Purpose

Extensions allow ONCF implementations to experiment and interoperate
beyond the core protocol without changing the meaning of standard
fields.

## 2. Requirements

An extension: - MUST use its own namespace or prefix to avoid naming
collisions. - MUST NOT change the semantics of standard ONCF fields. -
MUST document its fields, behavior, security considerations, and
compatibility requirements. - MUST be safely ignorable by
implementations that do not support it. - MUST NOT make a Core
implementation non-conformant merely because that implementation does
not support it.

An implementation MUST NOT assume that a peer supports an extension
unless support has been established through an agreed mechanism.

## 3. Unknown extensions

Implementations that do not recognize an extension MUST ignore it when
the extension is defined as optional and safely ignorable. An extension
MUST NOT redefine a required field or make correct processing of a core
operation depend on an unknown extension.

## 4. Public registry

ONCF may maintain a public extension registry. Registry entries should
include: - Extension name and prefix. - Maintainer or contact. -
Specification URL. - Current status. - Version. - Security and privacy
considerations.

Registry inclusion is informational and does not imply endorsement or
security certification.

### Documented implementation extensions

- [KillBait author avatar](extensions/killbait-author-avatar.md): existing
  optional `comment.x_ext.author_avatar_url` metadata. This is informational
  documentation, not adoption of a standard field. See also the
  [draft OEP](proposals/OEP-author-avatar-url.md) for a future standard field.

## 5. Proposing an extension

Authors should publish an extension specification and submit it for
public registry consideration. Changes to the core protocol itself
should follow the OEP process in `OEP.md`.

## 6. Transport and operation identity

Extension fields MUST use a documented namespace or prefix, such as x_example.
They MUST obey the strict JSON and integer constraints in Section 7.1 of
SPECIFICATION.md. All fields, including ignored extension fields, participate
in the canonical operation fingerprint. A retry MUST preserve them. Unknown
optional extension fields are ignored semantically, not removed before
fingerprinting. An extension MUST NOT bypass origin ownership, sequence,
delete, capability, or idempotency rules.

Federation requests and contact_emails are standard administrative fields,
not extensions. Extensions MUST NOT remove manual approval, infer bilateral
link agreements from global offers, or install IP allowlist entries from
request-supplied values. Administrator notifications remain outside ONCF.

Extensions MUST NOT bypass confirmation, expire/replace agreement IDs
implicitly, reopen a terminal request, or turn a historical successful
message into a new authorization grant. Request, confirm, and cancel
share the standard operation-ID namespace.
