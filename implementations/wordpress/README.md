# ONCF Federation for WordPress

An installable plugin implementing **ONCF 1.0.0-draft.3**, including comment
federation and an English WordPress backoffice. It follows the shared
[specification](../../SPECIFICATION.md) and [conformance requirements](../../CONFORMANCE.md).
The protocol is a working draft.

## Install

Use WordPress 6.6+ and 64-bit PHP 8.2+ with `curl`, `intl`, `mbstring`, and `sodium`.
State uses the WordPress database; production does not require PDO SQLite or a
separate federation service. A namespaced protocol snapshot is bundled in the ZIP.

Build the installable package from this directory:

```sh
php scripts/build.php
```

Upload `dist/oncf-federation.zip` through **Plugins → Add New Plugin → Upload
Plugin**, then activate it. Alternatively, copy `oncf-federation/` into
`wp-content/plugins/` and activate **ONCF Federation**.

Open **ONCF Federation → General**. Check the public domain, configure capabilities,
and enable federation after the public WordPress home URL uses HTTPS. A persistent
Ed25519 identity is generated automatically. The managed secret never appears in
the backoffice. External signing keys and overlapping public key records can also
be configured. The saved identity is bound to the domain.

Network-wide activation is rejected. Activate separately on sites with distinct
public domains; sites sharing a hostname cannot each own that domain's discovery
and protocol paths.

## The article nexus

The field name is exactly **`ONFC_news_url`**. It is available on both posts and
pages through the **ONCF federation** editor box, WordPress custom fields, and
authenticated REST meta updates. For example:

```php
update_post_meta($post_id, 'ONFC_news_url', 'https://news.example/article/123');
```

When the field is empty or absent, the post or page permalink is used. The plugin
normalizes scheme and host, converts internationalized hosts, removes fragments
and known tracking parameters, and preserves other query parameters and trailing
slashes. `ONCF_news_url` is a different field and is not used.

An incoming comment appears on every enabled public post/page with the same
normalized news URL. No matching article means the protocol record is retained
for later projection; it does not create an arbitrary WordPress post. The worker
indexes existing content in batches and content/meta saves refresh the index.

The news URL of a comment is frozen at first export. Changing an article's field
affects future origin comments; existing origin comments keep their original URL.
Imported comments whose article no longer matches are held locally and can return
when the match is restored. Private, draft and password-protected content is never
eligible for new exports. Withdrawing a public post queues origin deletes for its
previously exported comments.

## Backoffice

All configuration and operational actions require `manage_options`. POST actions
also require WordPress nonces. The integration API of the standalone server is
not exposed as an external WordPress administration endpoint.

| Tab                  | Controls                                                                                                                                                                                   |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| General              | Service enablement, domain, signing keys, rotation records, automatic requests, rate limits, batch size, contacts, languages, trusted proxies, post/page types and advertised capabilities |
| Peers and agreements | Shared rule records, allowed links, source IP/CIDR restrictions, IP scopes, manual activation, outgoing pause/resume, incoming acceptance and revocation                                   |
| Federation requests  | Incoming review, provisional approval/rejection, outgoing submission/confirmation/cancellation and terminal resolution                                                                     |
| Delivery queue       | Recent outcomes, attempts, delays, explicit recovery, verified pre-admission replacement, gap skips and worker scheduling                                                                  |
| Moderation           | Opaque origin-author blocking and received author identifiers                                                                                                                              |
| Diagnostics          | Public identity, discovery URL, worker results, reindexing and optional history backfill                                                                                                   |

JSON fields include contacts, language tags, trusted proxies, source IP lists,
IP scopes and additional public keys. Errors are shown without displaying private
keys. Profile links are not offered because opaque foreign author IDs do not define
profile URLs. Optional media appears as explicit attachment links without server
or browser automatic resource downloads.

Capabilities describe incoming support. Outgoing update eligibility follows each
receiver's current signed health. Native WordPress vote plugins can supply
nonnegative integer comment meta `ONCF_upvotes` and `ONCF_downvotes`; omitted totals
remain unknown. `ONCF_language` overrides the configured default for an origin
comment. Only origin votes are transmitted, never a receiver's local votes.

### Imported comment languages

In **General → Imported comment languages**, choose **Selected languages** or
**All languages**. New installations and existing settings without this option
initially use the WordPress site's base language: `es_ES` selects **Spanish (es)**.
Once saved, this selection remains explicit even if the WordPress language changes.

The selector lists one entry per base language, without regional or script
variants. Selecting `es` includes `es`, `es-ES`, `es-MX` and other Spanish tags;
selecting `zh` likewise includes its script and regional variants. The filter uses
the origin comment's `language` field, not the news URL or automatic detection.
Content is not translated. Unknown (`und`) and private-use languages have a
separate checkbox in selected mode, initially off. **All languages** includes them.

This setting only controls the native WordPress projection. Signed creates,
edits, votes and deletions still follow the normal protocol rules regardless of
language. Excluded comments remain in protocol state without creating new native
comments. Previously displayed imports are held, and become visible with the same
native ID when selected again. Locally moderated/deleted imports remain suppressed.
Workers reconcile changes in batches; saving resets the projection cursor and
schedules a worker pass. Comments excluded by the current policy also render no
content while reconciliation is pending.

Visible replies to filtered or moderated parents appear as top-level comments;
their origin reply IDs remain intact. Native threading is restored when the
parent becomes visible again. Permanent deletes still clear payload and
attribution, including for hidden imports, and changing the filter never restores
deleted origin content. Local comment exports and advertised comment languages
are independent of this display filter.

The [language filter verification report](tests/LANGUAGE_FILTER.md) records the
WordPress, federation and directory regression results.

Existing approved comments are not automatically broadcast during initial setup.
Enable **Include existing approved comments when outgoing federation is enabled**,
or explicitly use **Diagnostics → Queue existing approved comments**. Work proceeds
in bounded batches and imported comments are always excluded.

## Set up a peer

First coordinate display/attribution obligations and any source IP policy outside
the protocol. Save exactly the same rule record and shared agreement UUID on both
sides. A UUID identifies one exact approved record. Amendments and renewal after
revocation require new agreement IDs; renewal also requires a new relationship ID.

For manual activation, coordinate a shared relationship UUID, activate incoming
authorization on both sides, then use **Verify health and enable outgoing** on
each side. Fresh signed health must confirm matching relationship and agreement
IDs before sending.

For the request workflow:

1. Save the coordinated rules and start a request to the peer domain.
2. The recipient reviews it and approves it against the agreed rule record.
3. The sender's worker polls the original request until accepted.
4. The sender chooses **Prepare incoming and confirm agreement**.
5. The worker verifies confirmation and matching signed health.
6. Explicitly enable outgoing delivery after reconciliation.

Approval remains provisional and grants no traffic permission by itself. Unconfirmed
requests expire after thirty days, including equality at the deadline. The plugin
keeps confirmation retries stable and never treats historical approval as fresh
local consent. Existing polls/confirmations/cancellations remain available if new
automatic submissions are disabled.

Outgoing pause, incoming acceptance, source policy and authorization are distinct
controls. Deletes remain eligible during ordinary pauses while the relationship
is still authorized. Blocking an author silently suppresses content; it never
discloses a moderation decision in a protocol success response.

## WordPress comment lifecycle

Only approved ordinary comments on eligible posts/pages are exported. Approval,
editing, vote meta updates, holds, spam transitions and deletion are integrated
with WordPress hooks. Author IDs are site-keyed opaque identifiers; author email
and IP are never placed in ONCF envelopes. A reply to a foreign-origin comment
stays local because ONCF forbids origin relaying across domains.

The export journal deduplicates overlapping WordPress hooks. Changes to previously
exported comments while the service is offline are journaled for reconciliation,
including deletion before a later restart. Re-approving a withdrawn origin comment
uses a fresh opaque comment ID, preserving irreversible remote tombstones.

Received comments are native WordPress comments, with origin metadata and mappings.
They never re-enter the origin outbox, including crash recovery between insertion
and metadata persistence. Native author/content fields are escaped before storage
so disabling the rendering filters does not expose remote HTML. Rendering adds
origin attribution and manually agreed navigation links, and avoids Gravatar/email
lookup for imported comments. Updates preserve native threading and origin timestamps.

MySQL's native author and content columns are limited to 255 and 65,535 bytes,
respectively. ONCF permits 200 Unicode scalars for author names and 20,000 for
content; valid Unicode or HTML escaping can exceed those byte limits. The plugin
stores bounded escaped previews in native fields, while payload metadata and the
public renderer retain the complete original author and content. No core WordPress
schema changes are required.

Remote deletion clears content, author data and payload metadata. A neutral
**Original comment deleted.** placeholder preserves reply structure. Local spam,
hold or deletion of an imported representation stays local and is not overwritten
by subsequent projection. Origin-side deletion still removes retained attribution.

Deactivation clears the scheduled worker and holds imported comments so they are
not displayed without the attribution renderer. Database history, keys and mappings
remain; the projector can restore eligible comments after reactivation. No uninstall
routine automatically destroys permanent ONCF state.
Backups, caches and other plugins' audit histories require their own retention
policy; logical deletion cannot remove copies held by those systems.

## Privacy and comment-sharing notices

As a recommended practice, show a clear notice near the comment form explaining
that comments may be shared with other websites or networks. The notice may link
to a page listing the websites with which this platform may share comments.

Operators may choose to implement a per-comment opt-in checkbox or a sharing
preference in the user's profile. The platform decides how to present these
choices and honor them in its own integration. Notices, recipient-list pages and
user preference mechanisms are outside the ONCF protocol; they do not replace
bilateral peer authorization. See the repository's
[privacy recommendations](../../README.md#privacy-and-comment-sharing-notices).

## Public routing and scheduling

Route these domain-root paths to the WordPress front controller:

```text
GET  /.well-known/oncf.json
POST /oncf/v1/comments
POST /oncf/v1/updates
POST /oncf/v1/deletions
POST /oncf/v1/skips
POST /oncf/v1/control
POST /oncf/v1/batch
POST /oncf/v1/health
POST /oncf/v1/federation-requests
```

For Apache, normal WordPress front-controller rewrite rules usually cover these
paths; activation flushes rewrite rules once. For Nginx or a subdirectory install,
explicitly route domain-root discovery and `/oncf/v1/*` to the same WordPress
`index.php`. Preserve raw request URIs, signed headers and exact body bytes.
Exclude these endpoints from page caching, login redirects, HTML error rewriting
and request-body transformations. JSON requests and batches are limited to 1 MiB.

Forwarding headers are ignored unless the immediate proxy is explicitly trusted.
Configure the proxy to sanitize `X-Forwarded-For`. A source allowlist never replaces
signature verification. Outbound HTTPS validates and pins public DNS addresses,
checks TLS hostnames, rejects redirects and ignores proxy environment variables.

WP-Cron's one-minute event runs on site traffic. For regular delivery, configure
a real scheduler, for example:

```sh
* * * * * cd /path/to/wordpress && wp oncf worker --quiet
```

Alternatively run `wp cron event run oncf_worker`. The backoffice can schedule an
extra pass. Workers serialize with a database lease; a crashed pass may hold its
lease for up to five minutes. Passes bound indexing, projection, backfill and delivery
work. Successful queue payloads are discarded while technical outcomes remain.
Unsigned/tampered responses cannot complete deliveries. Verified 429 responses
impose a durable peer-wide cooldown, and 202 polls preserve their signed delays.
After seven days, routine deliveries require explicit recovery.

The database adapter uses an atomic revision comparison for each state commit,
retrying pure state transitions after contention. WordPress projections are
replayable and indexed independently. The reference protocol state is one JSON
document, whose write cost grows with retained history. Large deployments should
use indexed protocol tables preserving the same admission and transaction rules.

## Keys and extension points

Keep database backups and active keys consistent. The General tab supports a
Base64URL Ed25519 seed, consistent Sodium secret, or DER PKCS#8 private key together
with its matching public key. An empty password field retains the configured
external secret. Additional records use `key_id`, `algorithm: "Ed25519"`,
`public_key`, `status`, and `created_at`; exclude the active key ID from that array.
Keep overlapping old keys `rotating` for seven days before marking them `revoked`.
Observed key IDs cannot change material and observed revocations cannot be undone.

Extensions can provide `oncf_comment_attachments` with `images`, `videos` and `links`
arrays following the protocol metadata schema. These are validated and hashed as
part of the comment. The `oncf_transport` and `oncf_clock` filters support controlled
integrations and deterministic tests. Custom production transports must preserve
the protocol's HTTPS, public-address and signature requirements.

## Participating websites directory

The **General** tab includes **Submit to the ONCF directory**, opening the public
GitHub registration form with your website name, saved federation domain, public
URL and saved imported-comment language selection prefilled. A selected language
uses its base code (`es`), unknown-language support adds `und`, and **All languages**
sends `*`. Save language changes before opening the form. No private keys, WordPress credentials or GitHub credentials are
included. The issue automation supplies a domain verification JSON file to publish
through your hosting configuration. A maintainer must review and merge the
resulting PR before the website is listed. See the
[directory instructions](../../directory/README.md#wordpress).

## Verification

Lint and package from this directory:

```sh
find oncf-federation tests scripts -name '*.php' -exec php -l {} \;
php scripts/build.php
```

The integration suite requires a **disposable** real WordPress installation with
its database configured. It creates test users, posts, comments and plugin state;
it is never intended for a live site's database:

```sh
ONCF_WP_ROOT=/path/to/disposable/wordpress \
ONCF_WP_TEST_ALLOW_INSTALL=1 php tests/run.php
```

Tests cover field fallback, REST validation, privacy, lifecycle hooks, projection,
threading, local moderation, escaping, administration permissions/nonces, persistent
rollback, every official fingerprint and signed exchange, and all sixteen
negotiation scenarios. They also send signed traffic bidirectionally with the
repository's separate PHP implementation. Test mail is intercepted and never sent.

Local verification includes PHP 8.2.36 with MySQL Community Server 8.4.13 on both
WordPress 6.6 and 7.2, plus the earlier PHP 8.6/WordPress 7.2 SQLite-adapter run.
Unicode and escaped-text regressions exercise native MySQL column byte limits
while checking that full protocol values survive in metadata and frontend output.
Set `ONCF_WP_TEST_REQUIRE_MYSQL=1` to reject a test run backed by a substitute
database; the suite prints the actual runtime and database versions.
The [compatibility report](tests/COMPATIBILITY.md) records the completed runs and
the reproduced failures. After building, `php tests/package.php` checks activation
of the extracted ZIP against the same disposable installation.

### Two WordPress federation test

`tests/federation.php` installs the generated ZIP into two **fresh disposable**
WordPress roots with independent, empty MySQL databases. Configure their public
`WP_HOME` and `WP_SITEURL` as `https://node-a.example` and
`https://node-b.example`, respectively, and set `DISABLE_WP_CRON` and `WP_DEBUG`
to `true`. Each root needs its own `wp-config.php` and database credentials.

```sh
php scripts/build.php
ONCF_WP_NODE_A_ROOT=/path/to/node-a/wordpress \
ONCF_WP_NODE_B_ROOT=/path/to/node-b/wordpress \
ONCF_WP_TEST_ALLOW_INSTALL=1 php tests/federation.php
```

The harness requires native MySQL/mysqli and starts two PHP development HTTP
servers on temporary loopback ports. A test-only MU plugin routes the advertised
HTTPS identities to those HTTP servers; request bodies, paths, Ed25519 signatures
and signed responses still pass through the installed plugins' public endpoints.
This verifies the WordPress HTTP integration, not TLS certificates or public DNS.
Production transport protections remain unchanged. Core update/cron HTTP calls
and mail are disabled in these disposable sites.

Workers execute in separate CLI processes, allowing each HTTP server to answer
reciprocal discovery requests. The harness stops its servers on completion and
prints the location of its request/status trace and server logs. Test users,
articles, comments, plugin state and the test MU loader remain in the disposable
roots/databases; use fresh databases for each run. See the
[federation report](tests/FEDERATION.md) for verified behavior and corrections.

CI at [../../.github/workflows/wordpress.yml](../../.github/workflows/wordpress.yml)
covers PHP 8.2 with both the minimum and current WordPress versions, using MySQL
8.0 and 8.4, and newer PHP/current WordPress pairs on MySQL 8.4. GitHub Actions
execution remains separate from the local runs. Repository peers do not provide
independent interoperability certification.
