# Open News Comment Federation (ONCF)

**Draft version:** 1.0.0-draft.3\
**Status:** Working draft; not a stable release\
**Protocol author:** Rafael Pastor\
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)\
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](LICENSE))

## Introduction

Independent websites often publish or aggregate the same news while
keeping their discussions isolated. Smaller and emerging websites can
have difficulty attracting readers and sustaining active comment
communities because each discussion is confined to one platform.

The Open News Comment Federation (ONCF) is an open protocol that allows
participating websites to exchange comments associated with the same
original news article. It also helps readers discover other
participating websites through shared discussions.

ONCF is designed for independent implementations. It does not require a
central service, a common software platform, a shared user account
system, or a particular business model.

## Goals

-   Federate comments about the same original news article across
    participating websites.
-   Preserve attribution to the platform and author that originated each
    comment.
-   Support comment creation, updates, deletion, recovery, replies, and optional
    votes and media.
-   Allow each platform to retain control over authorization and local
    moderation.
-   Use domain-based identity and Ed25519 signatures to authenticate
    federation traffic.
-   Support incremental adoption through advertised capabilities.
-   Remain open to free, commercial, and proprietary implementations.

## Non-goals

ONCF does not define: - A common user-account or identity-provider
system. - A shared moderation policy or a central moderation
authority. - A common ranking, recommendation, or voting system. - A
common privacy policy, legal basis for processing, or application
data-retention policy; minimal protocol-state retention is specified. - A mandatory logging or audit policy. - A payment, licensing,
or revenue-sharing system between participants. - A central directory as
a technical dependency for federation.

## How it works

1.  A platform publishes its ONCF discovery document at
    `https://<domain>/.well-known/oncf.json`.
2.  Platforms discover one another and verify their published public
    keys and endpoints.
3.  Federation is enabled only after both platforms have consented and
    manually agreed their bilateral rules. An optional signed request
    workflow supports submission and manual approval.
4.  A sender transmits signed operations to a receiver.
5.  The receiver authenticates the sender, checks authorization, applies
    local moderation and capability rules, and processes operations
    using idempotency and per-comment sequences.
6.  Each platform remains responsible for its own content presentation,
    moderation, privacy, and operations.

## Privacy and comment-sharing notices

As a recommended practice, platforms should place a clear notice near their
comment form explaining that comments may be shared with other websites or
networks. The notice may link to a page listing the websites with which comments
may be shared, helping users understand the possible audience before posting.

Platforms may also choose to offer an opt-in control when a user submits a
comment, or a sharing preference in the user's profile. Each platform decides
which approach to use and how to implement and honor those preferences.

These are platform-level recommendations outside the ONCF protocol. ONCF does
not prescribe notice wording, recipient-list pages, user-interface controls or
consent-management mechanisms. They do not replace the bilateral authorization
and authentication required for federation.

## Federation setup and per-peer rules

Administrators agree link-display rules separately for each bilateral
relationship. The three links_to_* flags in discovery describe the
website's global offers; authenticated health reports the effective
rules agreed with the requesting peer. An optional source-IP allowlist
can also be configured manually for each direction, in addition to
signature and domain authorization checks.

A site may advertise supports_automatic_federation and an endpoint for
signed federation requests. This automates submission and retrieval of
the decision, with mandatory manual approval by the receiving site's
administrators. The initiating site's administrator approves starting negotiation, then
both sides manually agree the exact rules. Receiving-site approval is
provisional until a signed confirmation binds the shared agreement_id.
Current health identifies the authorized relationship; historical approvals
do not restore revoked authorization. IP restrictions remain optional.

Contact emails are recommended in discovery, requests, and decisions
to support that coordination. Administrator notifications and email
delivery remain internal and outside ONCF. See
[SPECIFICATION.md](SPECIFICATION.md) Section 13 and the
[implementation examples](IMPLEMENTATION.md).

## Participating websites directory

The directory is informational and is not required for protocol
discovery or federation. Inclusion does not grant authorization to
exchange comments. Federation still requires discovery through
`.well-known/oncf.json` and bilateral authorization.

[Submit your website](https://github.com/rafapedroche/oncf-protocol/issues/new?template=directory-registration.yml)
to request a listing, update or removal. The automation validates the public
discovery document and HTTPS endpoints, verifies domain control using an
issue-bound file, and prepares a draft pull request for manual maintainer review.
See the [registration instructions](directory/README.md).

<!-- ONCF-DIRECTORY:START -->

| Website | Domain | ONCF versions | Supported languages | Discovery endpoint |
| --- | --- | --- | --- | --- |
| [KillBait News](https://killbait.com) | killbait\.com | 1.0.0-draft.3 | en, es | [Discovery JSON](https://killbait.com/.well-known/oncf.json) |
| [Renegados](https://renegados.es/) | renegados\.es | 1.0.0-draft.3 | es | [Discovery JSON](https://renegados.es/.well-known/oncf.json) |

<!-- ONCF-DIRECTORY:END -->

Directory inclusion is voluntary. A site may request inclusion or
removal. Directory maintainers should verify domain control, the
discovery document, supported versions, and HTTPS endpoint availability
before listing a participant. Listing is not a security or reliability
certification.

## Implementations

The [PHP + MySQL news demo](examples/news-mysql/README.md) provides a small
installable website with anonymous session identities, news links and federated
comments. Its test-node policy automatically approves valid linking requests,
an explicit deviation from ONCF's mandatory manual approval requirement.

The [ONCF sandbox](sandbox/README.md) replays signed test exchanges in a
browser and checks captures from your implementation. It also provides a
temporary reference peer for live interoperability tests.

This repository includes implementations of 1.0.0-draft.3:

- [Java 21 / Spring Boot](implementations/java/README.md): build with `./mvnw verify`
  (`.\mvnw.cmd verify` on Windows) from `implementations/java`.
- [PHP 8.6](implementations/php/README.md): run `php tests/run.php` from
  `implementations/php`.
- [Python 3.12+](implementations/python/README.md): install with `python -m pip install -e .`
  and run `python -m unittest discover -s tests -t .` from `implementations/python`.
- [TypeScript / Node.js 24.14+](implementations/typescript/README.md): run `npm ci`
  and `npm test` from `implementations/typescript`.
- [Go 1.26+](implementations/go/README.md): run `go test ./...` and
  `go build -o bin/oncf ./cmd/oncf` from `implementations/go`.
- [WordPress plugin](implementations/wordpress/README.md): run `php scripts/build.php`
  from `implementations/wordpress` to create the installable plugin ZIP.

Each implementation documents its configuration, bilateral setup, local integration
API, deployment, and tests.
Language implementations live under [implementations/](implementations/README.md),
each in its own subdirectory.

## Protocol documents

| Document | Purpose |
| --- | --- |
| [SPECIFICATION.md](SPECIFICATION.md) | Normative protocol specification |
| [CHANGELOG.md](CHANGELOG.md) | Version history |
| [CONFORMANCE.md](CONFORMANCE.md) | Conformance levels and testing |
| [IMPLEMENTATION.md](IMPLEMENTATION.md) | Implementation guidance and examples |
| [EXTENSIONS.md](EXTENSIONS.md) | Extension mechanism |
| [OEP.md](OEP.md) | ONCF Enhancement Proposal process |
| [LICENSE](LICENSE) | Documentation licensing terms |

## Versioning and compatibility

Implementations advertise supported protocol versions. Federation
requires at least one mutually supported version. Incompatible changes
require a new major version; compatible additions and corrections may be
released as minor or patch versions.

Published versions remain available for reference. A version may be
marked current, obsolete, or withdrawn. Implementations are not required
to support old versions indefinitely, but should communicate support
changes to their federation partners.

The previous 0.2.0 draft is preserved unchanged under
[versions/0.2.0](versions/0.2.0/README.md). This working draft targets
version 1.0.0 because its wire behavior is incompatible with 0.2.0.
It defines skip recovery, immediate terminal deletion, exact response
signatures, and independent outgoing and incoming pause states. It has
not been published as a stable release.

See [CHANGELOG.md](CHANGELOG.md) for migration notes,
[TEST_VECTORS.json](TEST_VECTORS.json) for signed fixtures, and
[CONFORMANCE.md](CONFORMANCE.md) for verification requirements.

## Governance

ONCF is an open protocol. Anyone may implement it without permission or
fees. Public improvement proposals are handled through the ONCF
Enhancement Proposal (OEP) process described in `OEP.md`.

## License

The protocol documentation is licensed under Creative Commons
Attribution 4.0 International (CC BY 4.0).

Copyright (c) 2026 Rafael Pastor. When sharing the documentation, including
adaptations, credit Rafael Pastor as the original protocol author, retain
the supplied notices, identify changes, and link the license as required
by CC BY 4.0. Attribution may be supplied in a reasonable manner appropriate
to the medium and context. Contact:
[oncfprotocol@proton.me](mailto:oncfprotocol@proton.me).

The documentation license adds no requirement for an implementing website
to display an ONCF credit or contact email on every page. It imposes no
software license merely for implementing the protocol; reproduced
documentation retains its applicable license. Actual federated comments
and media are not automatically licensed by this documentation notice.
See [LICENSE](LICENSE) for the attribution information and full license reference.
