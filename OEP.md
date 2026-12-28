# ONCF Enhancement Proposals (OEP)

**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

**Version:** 1.0.0-draft.3\
**Status:** Draft

## 1. Purpose

The ONCF Enhancement Proposal process provides a public way to propose
changes to the protocol.

Anyone may submit an OEP, including implementers, participating
websites, researchers, and members of the public.

## 2. Proposal contents

An OEP should include: - A concise title and unique identifier. - The
problem or opportunity being addressed. - The proposed change. -
Compatibility and migration considerations. - Security and privacy
considerations. - Examples where useful.

## 3. Public discussion and decision

Draft proposals prepared for review:

- [Optional author avatar URL](proposals/OEP-author-avatar-url.md)
  (`OEP-author-avatar-url`, provisional identifier; status: `accepted`).
- [Optional cross-origin replies](proposals/OEP-cross-origin-replies.md)
  (`OEP-cross-origin-replies`, provisional identifier; status: `proposed`;
  [reference cases](proposals/OEP-cross-origin-replies.vectors.json)).

Proposals are discussed publicly. Acceptance means that a proposal is
approved for consideration in a future protocol release; it does not
change the current published specification by itself.

An accepted proposal becomes part of ONCF only when its changes are
incorporated into a new official protocol version and published.

## 4. Proposal states

An OEP may have one of these states:

  State           Meaning
  --------------- --------------------------------------------------
  `draft`         Being prepared by its author
  `proposed`      Published for public discussion
  `accepted`      Approved for incorporation into a future version
  `rejected`      Considered and not accepted
  `withdrawn`     Withdrawn by its author
  `implemented`   Incorporated into a published protocol version

## 5. Version publication

Official releases include a version number, publication date, complete
specification, changelog, release status, and links to previous
versions. Published versions MUST NOT be silently modified. Corrections
are published as a new version.

A release may be marked: - `current` - `obsolete` - `withdrawn`

A new release SHOULD identify earlier versions it obsoletes.
Implementations may discontinue support for older versions after
notifying their federation partners. Old specifications remain publicly
available for reference.

## 6. Working drafts and historical documents

The root documents currently describe 1.0.0-draft.3, an unpublished working
draft targeting a new major version after the 0.2.0 consistency review.
This does not declare an OEP accepted or a stable release published.
The previous draft is preserved unchanged in
[versions/0.2.0](versions/0.2.0/OEP.md). Later incompatible drafts MUST use
a distinct version identifier and negotiate that identifier explicitly.
The current/obsolete/withdrawn labels apply to published releases; a
working draft MUST identify itself as draft.
