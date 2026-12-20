# ONCF PHP Implementation

> This copy of the engine documentation serves as an API reference. This
> project's adapted engine lives exclusively in `protocol/` and does not depend
> on the repository's standard PHP implementation. To install this site with
> MySQL and PHP 8.2+, follow [the project guide](../README.md). The standalone
> SQLite server commands below describe the original engine.

An implementation of **ONCF 1.0.0-draft.3** for **64-bit PHP 8.6 or newer**.
It includes a federation receiver, signed HTTPS client, durable delivery queue,
manual administration API, and the optional negotiation workflow with mandatory
manual approval. No PHP framework or third-party runtime package is required.

The protocol was authored by Rafael Pastor
([oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)). The protocol documents
retain their [CC BY 4.0 license](LICENSE). The normative source is
[SPECIFICATION.md](SPECIFICATION.md); this implementation targets its draft
version explicitly and does not claim independent interoperability certification.

## Requirements

- PHP 8.6 or newer on a 64-bit platform.
- Extensions: `curl`, `intl`, `json`, `mbstring`, `pdo`, `pdo_sqlite`, and `sodium`.
- A local filesystem suitable for SQLite WAL, including writable database,
  journal, and worker-lock files.
- HTTPS at the public boundary, a CA trust store for cURL, and outbound DNS/HTTPS.

Composer is optional. `bootstrap.php` supplies the package autoloader; the
`composer.json` file declares platform requirements and convenient scripts.
Composer itself normally requires the OpenSSL extension as well.

## Quick start

From the repository root:

```sh
cd implementations/php
php bin/oncf lint
php tests/run.php
export ONCF_DOMAIN=php.example
export ONCF_ADMIN_TOKEN='<long-random-secret>'
php -S 127.0.0.1:8080 -t public public/index.php
```

Run the delivery worker in a separate terminal with the same environment:

```sh
cd implementations/php
export ONCF_DOMAIN=php.example
export ONCF_ADMIN_TOKEN='<long-random-secret>'
php bin/oncf worker
```

On PowerShell, set environment variables with
`$env:ONCF_DOMAIN = 'php.example'` and
`$env:ONCF_ADMIN_TOKEN = '<long-random-secret>'` before running the PHP commands.
The built-in PHP server is for local development. Use Apache or PHP-FPM with a
reverse proxy for deployment. Route all requests to `public/index.php` and expose
only `public/` as the web root. Keep source files, state, and CLI tools outside it.

The public discovery URL must be
`https://<ONCF_DOMAIN>/.well-known/oncf.json`. All outgoing federation requests use
HTTPS with certificate verification; local HTTP does not change those rules.
Restrict `/admin/oncf/**` to administrative network access as well as a strong token.

With Composer, equivalent commands are `composer test`, `composer lint`,
`composer serve`, and `composer worker`.

## Configuration

| Environment variable | Purpose |
| --- | --- |
| `ONCF_DOMAIN` | Local lowercase IDNA ASCII domain, without a scheme, port, or path; defaults to `localhost.example` |
| `ONCF_ADMIN_TOKEN` | Bearer token for the local integration API; empty disables it with HTTP 404 |
| `ONCF_DATABASE` | SQLite filename; defaults to `implementations/php/data/oncf.sqlite`, independently of the current directory |
| `ONCF_KEY_ID` | Signing key ID; defaults to `ed25519-1` |
| `ONCF_SECRET_KEY` | Unpadded Base64URL Ed25519 secret: a 64-byte Sodium secret key or a 32-byte seed |
| `ONCF_PUBLIC_KEY` | Matching 32-byte Ed25519 public key, encoded as unpadded Base64URL |
| `ONCF_AUTOMATIC_FEDERATION` | Whether to accept new negotiation requests; defaults to `true`; approval remains manual |
| `ONCF_REQUESTS_PER_MINUTE` | Nonnegative per-domain authenticated request limit; defaults to 600 |
| `ONCF_CONTACT_EMAILS` | JSON array of up to five coordination email addresses |
| `ONCF_LANGUAGES` | JSON array of advisory language tags; defaults to `["und"]` |
| `ONCF_CAPABILITIES` | JSON object overriding optional capability booleans |
| `ONCF_TRUSTED_PROXIES` | JSON array of trusted proxy IPs/CIDRs; defaults to `[]` |
| `ONCF_ADDITIONAL_KEYS` | JSON array of additional public-key records for rotation/revocation |

When keys are omitted, a new pair is generated once and stored in the database.
Restarting preserves that identity. External secrets are not copied into protocol
state. The database is bound to the configured domain; changing it requires a
separate database and identity. Back up the database securely: generated signing
secrets and comment data are stored there.

Images, videos, explicit links, edits, and vote updates are enabled by default.
Profile links are disabled. The two mandatory capabilities cannot be disabled.
Unsupported media is omitted without rejecting core comment content. The server
does not download any media or link destinations.

Example optional configuration:

```sh
export ONCF_CAPABILITIES='{"supports_images":false,"supports_vote_updates":false}'
export ONCF_CONTACT_EMAILS='["federation@php.example"]'
export ONCF_LANGUAGES='["en","fr"]'
```

Use the native `Config` object when embedding the implementation in another PHP
application. Do not copy production keys into the repository or use fixture keys.
Java's PKCS#8 private-key encoding is different from the Sodium format accepted
here; public keys and all wire signatures use the same ONCF format.

## Manual bilateral setup

Administrative calls use `Authorization: Bearer <ONCF_ADMIN_TOKEN>` and
`Content-Type: application/json`. They are local integration APIs, not additional
ONCF wire operations. Domain names in routes identify the peer.

Both administrators first verify discovery and agree on display rules for both
directions, optional network restrictions, and other local policies. Choose a new
shared UUID v4 `agreement_id` for that exact rule record. Each site registers its
own display obligations under that same agreement ID:

```http
POST /admin/oncf/peers/peer.example/rules

{
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070",
  "links": {
    "links_to_original_comment": false,
    "links_to_original_website": true,
    "links_to_original_author_profile": false
  },
  "source_ips": [],
  "ip_scope": []
}
```

All three link flags are required. They describe what this site will display and
cannot exceed its global offers. An empty `source_ips` array imposes no IP
restriction. Otherwise, addresses/CIDRs apply to comments, updates, deletes, skips,
and batches. `ip_scope` can also include `health`, `control`, and
`federation-requests`. Such restrictions are locally configured and never learned
from an untrusted request. Explicit scopes can apply during negotiation as well.

For a fully manual relationship, both sites record the same new relationship ID:

```http
POST /admin/oncf/peers/peer.example/activate

{
  "relationship_id": "550e8400-e29b-41d4-a716-446655440071",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070"
}
```

This enables reception and keeps outgoing traffic paused. After both sides have
activated, call `POST /admin/oncf/peers/peer.example/enable-outgoing` with `{}` on
each site. The service verifies fresh signed peer health with matching current
relationship and agreement IDs before enabling sending. A peer's outgoing pause
does not pause our incoming or outgoing streams.

Manual activation closes conflicting provisional incoming negotiations. Outgoing
negotiations must be resolved with their authoritative peer first. Rule changes
on an active relationship require revocation and renewal with new identifiers.
An amended or revoked agreement ID cannot be reused to change its meaning.
Relationship changes never reset comment, control, tombstone, or idempotency state.

## Negotiation with manual approval

1. A's administrator calls `POST /admin/oncf/requests/b.example/start` with `{}`.
   A verifies B's discovery and durably stores its outgoing intent and original
   request before the worker transmits it.
2. B reviews `GET /admin/oncf/negotiations`. Both administrators agree on and
   register their rule records with the same new agreement UUID.
3. B calls `POST /admin/oncf/negotiations/a.example/<request-id>/accept`, body
   `{"agreement_id":"<agreed-UUID>"}`. `/reject` with `{}` declines a pending
   request or withdraws provisional approval. Approval alone authorizes no traffic.
4. A's worker polls the original request with its unchanged ID/body. Once verified
   acceptance appears in `GET /admin/oncf/outgoing_intents`, A's administrator calls
   `POST /admin/oncf/requests/b.example/confirm` with `{}`. Incoming authorization
   is durably prepared before confirmation is queued; A's outgoing traffic stays paused.
5. B atomically verifies confirmation and activates the agreed relationship.
   A verifies the signed confirmation and current matching health. A's
   administrator then calls `enable-outgoing`. Every ordinary delivery also
   obtains fresh signed health.

The worker must be running to transmit messages and poll requests. Original
request polls obey the signed `retry_after`; confirmation does not wait for that
polling delay. Request expiry is fixed at admission plus thirty days, and equality
with the deadline is too late for approval, confirmation, or cancellation.

Use `POST /admin/oncf/requests/<peer>/cancel` to withdraw a still-unconfirmed
request. Confirmation and cancellation are not issued concurrently. If a
confirmation is already in progress, withdraw local consent with `/peers/<peer>/revoke`
and reconcile the peer's authoritative outcome administratively. A lost response
is retried with the same confirmation ID; it never becomes a new authorization
grant after local revocation. Preparation expires at the original deadline.
An uncertain confirmation after that deadline requires a verified historical
outcome, matching current health, and still-valid local consent before restoration.

`POST /admin/oncf/requests/<peer>/resolve` clears a local outgoing intent only
when a signed terminal state is known. Disabling new requests does not block
existing polls, confirmations, or cancellations. Crossed negotiations require
manual resolution; the worker does not invent replacement IDs or terminal states.

## Publish and update local comments

Queue an operation for each receiver through `POST /admin/oncf/outbox/<peer>`:

```json
{
  "operation": "create",
  "comment_id": "comment-1@php.example",
  "comment": {
    "id": "comment-1@php.example",
    "original_domain": "php.example",
    "news_url": "https://news.example/article?utm_source=web",
    "author_id": "opaque-author-id",
    "author_name": "Author",
    "content": "A comment.\nLine breaks are preserved.",
    "published_at": "2026-12-15T10:00:00Z",
    "language": "en"
  }
}
```

Do not supply `sequence`. The worker assigns it atomically at the first
transmission, independently per comment and receiver. A UUID v4 `operation_id` is
generated if omitted; save the returned ID. The protocol version is set by the
integration API. Transmitted operation data and IDs remain unchanged on retry.

For content edits, use `operation: update`, `update_type: content`, and a partial
`comment` with `id`, `updated_at`, and at least one mutable field. For votes, use
`update_type: votes` with `id` and `upvotes` and/or `downvotes`. Omitted values are
preserved. Arrays replace prior arrays, including empty arrays. A null
`comment_url` removes that optional URL; other standard nulls are rejected.
For deletion or recovery, use `operation: delete` or `skip` with `comment_id`
and no comment object.

The receiver applies the specification's exact idempotency, tombstone, admission,
reservation, and watermark precedence. Delete applies immediately across gaps,
including for an unknown comment. Skip abandons a range only after create has
been consumed. It leaves content unchanged. Already final results remain final;
pending results change as gaps close, expire, or are covered by deletion/skip.

## Delivery and recovery

`php bin/oncf worker` loops every five seconds. `worker-once` performs one pass,
which is also suitable for a scheduler. `expire` only performs pending-payload
and administrative deadline maintenance. The worker holds a nonblocking file
lock so two CLI workers cannot run against the same local database concurrently.
Do not call `Outbox::tick()` concurrently from an embedding application.

The worker checks current signed health and IDs before every ordinary attempt,
respects incoming acceptance, outgoing pause, optional capabilities, and signed
202/429 timing, and backs off after transient failures. Active idle peers are
checked every fifteen minutes. Health failures stop new sending without losing
queued changes. A sequence gap stops subsequent new changes to that comment.
Delete stays eligible during either pause. A pending transmitted delete cannot
be abandoned by skip.

After seven days from first transmission, routine delivery becomes
`recovery_required`. The original payload and sequence remain available.
`POST /admin/oncf/outbox/<peer>/<operation-id>/recover` explicitly retries it.
Alternatively, queue skip for an initialized stream or delete when the origin
comment is gone. Successful skip/delete removes abandoned payloads it covers.

For a permanent rejection known to have occurred **before admission**, use
`POST /admin/oncf/outbox/<peer>/<operation-id>/replace`. Supply a body with
`pre_admission_rejection: true` and an `operation` object containing the corrected
operation without `sequence`. A new ID is generated at the old unreserved
sequence. This administrative flag requires knowledge of the rejection's stage;
do not use it to replace a reserved sequence after a state-dependent rejection.
Post-admission rejections consume their sequence; recover or continue accordingly.
The sender never silently renumbers transmitted operations.

## Administration and presentation

| Action | Route and body |
| --- | --- |
| Inspect local state | `GET /admin/oncf/{peers,rules,negotiations,outgoing_intents,outbox,operations,comments}` |
| Pause outgoing traffic | `POST /admin/oncf/peers/<peer>/pause`, `{}` |
| Resume outgoing traffic | `POST /admin/oncf/peers/<peer>/enable-outgoing`, `{}` |
| Change incoming acceptance | `POST /admin/oncf/peers/<peer>/acceptance`, `{"accepting":false}` |
| Block or unblock an author | `POST /admin/oncf/blocks`, `{"domain":"peer.example","author_id":"opaque","blocked":true}` |
| Withdraw local consent | `POST /admin/oncf/peers/<peer>/revoke`, `{}` |

Blocking is keyed by origin domain and opaque author ID. Suppressed creates and
updates return the same accepted/success response as visible content; no remote
response reveals the block. A suppressed stream stays suppressed after unblocking.
For an already visible comment, later blocking ignores updates without deleting
existing content. Delete and skip bypass content moderation.

The host website consumes received comments through the local API or `Store`.
Render escaped plain text, preserve line breaks and attribution with the origin
domain, honor the manually agreed links when destinations exist, and show a
deleted-parent indicator when needed. Profile links require an agreed resolver;
never infer a public profile from author_id. There is no frontend, shared user
directory, automatic email sender, or HTML/Markdown renderer in this package.

## Transport security and deployment

All application responses, including protocol errors, are freshly signed over
their exact bytes and correlated request IDs. Request bodies are UTF-8 JSON with
no content encoding. Duplicate decoded JSON keys, invalid Unicode, fractional or
unsafe protocol numbers, excessive bodies, and malformed envelopes are rejected.
Canonical operation fingerprints include ignored namespaced extensions.

Serve requests through a proxy/SAPI that rejects duplicate singleton ONCF headers.
The request adapter preserves header lists when available and rejects ambiguous
comma-joined ONCF values when a SAPI combines repeated fields. Use header-safe
opaque key IDs without commas. Rate limits apply per authenticated domain.
Nonces are durably retained for ten minutes; timestamp windows follow the spec.

Forwarding headers are ignored by default. `ONCF_TRUSTED_PROXIES` explicitly
trusts the immediate proxy and walks `X-Forwarded-For` from right to left until
the first untrusted hop. Configure the proxy to sanitize that header. Never use
a blanket allowlist of all proxies.

`PublicHttp` validates all resolved addresses, rejects private/special-use
destinations, and pins validated addresses using `CURLOPT_RESOLVE` while retaining
hostname certificate verification. It disables implicit proxies and redirects,
uses finite connection/request timeouts, and limits response bodies to 1 MiB.
Correct discovery and endpoint URLs rather than relying on redirects.

## Keys and rotation

Generate a key pair offline with `php bin/oncf keygen`. The JSON output contains
the private secret; store it securely. Use the same keys in the API and worker.
The public discovery record contains only the public key.

`ONCF_ADDITIONAL_KEYS` publishes other keys using standard `key_id`, `algorithm`,
`public_key`, `status`, and `created_at` fields. Publish old and new keys during
the seven-day rotation period; use `rotating` for the previous key and then
`revoked`. Update `ONCF_KEY_ID`, `ONCF_SECRET_KEY`, and `ONCF_PUBLIC_KEY` together
when activating a replacement, and restart both API and worker.

The `key-transition <domain> <old-key-id> <new-key-id> <new-public-key>` command
signs a declaration using the old `ONCF_SECRET_KEY`. The specification leaves
the declaration's container and serialization unspecified. This tool uses
`ONCF-KEY-TRANSITION-V1`, LF, and ONCF canonical JSON without `signature`, matching
the Java utility's administrative format. Coordinate it with each peer; it is
not a standard extra federation endpoint. A lost or compromised key requires
independent administrative revalidation of the domain before trusting a replacement.

Discovery is cached for fifteen minutes and refreshed on unknown key IDs.
Observed key IDs cannot change public-key material. Revoked keys remain revoked
locally even if a later document tries to mark them active again.

## Persistence and scaling

Embedding applications can supply a PDO MySQL connection through
`new Store('', $pdo)` and pass that store as the fourth `Application` constructor
argument. This uses an InnoDB `oncf_state` row locked with `SELECT ... FOR UPDATE`,
preserving the same transactional state transitions. The standalone server and
CLI still use SQLite. The [news demo](../README.md)
documents MySQL deployment, worker locking and its separate PHP 8.2+ bootstrap.
`Config::testingAutoApprove` defaults to false; the demo enables this deliberately
nonconformant approval policy while retaining signed confirmation and authorization.

SQLite WAL with `BEGIN IMMEDIATE` and full synchronization serializes all local
state transitions across API processes. Permanent technical outcomes are kept
separate from visible content, pending payloads, and temporary coordination data.
Deleting content removes current copies and pending payloads while retaining
only the required tombstones, reservations, fingerprints, and technical outcomes.
Historical results never store comment content, attribution, contacts, or local
presentation URLs. Optional request contacts are stored separately for coordination.

The store uses a single transactional state document as an auditable reference
implementation. Its write cost grows with retained history. For large deployments,
replace `Store` with indexed per-stream/per-operation tables while preserving the
same atomic transitions. Use one worker and local SQLite storage; multiple hosts
or network filesystems need a different persistence and distributed-lease design.
SQLite secure deletion does not guarantee erasure from WAL history, backups,
filesystem snapshots, or logs. Physical data-retention policy belongs to the operator.

## Docker

From `implementations/php`:

```sh
ONCF_DOMAIN=php.example ONCF_ADMIN_TOKEN='<long-random-secret>' docker compose up --build
```

The image uses PHP 8.6 with Apache, installs missing required extensions, and runs
lint and the protocol suite during its build. Compose starts the API and a
separate worker sharing a database volume. The worker runs as `www-data`; Apache
uses its normal unprivileged request workers. Only localhost port 8080 is
published; terminate public HTTPS at the deployment proxy.

The build context remains the repository root so shared fixtures are available.
`Dockerfile.dockerignore` includes only the PHP implementation and those fixtures.
To build from the repository root:

```sh
docker build -f implementations/php/Dockerfile -t oncf-php:local .
```

Docker deployment must be checked on a host with Docker available. Local PHP
tests do not constitute a successful Docker image build.

## Verification

Run `php tests/run.php` and `php bin/oncf lint`. Tests use the root
[TEST_VECTORS.json](TEST_VECTORS.json) and
[FEDERATION_SCENARIOS.json](FEDERATION_SCENARIOS.json), with a frozen clock.
Coverage includes all official fingerprints and request/response signatures,
the sixteen negotiation state scenarios, strict JSON, sequencing, expiry,
skip/delete precedence, silent moderation, batches, capabilities, authorization,
IP restrictions, nonce replay, transport tampering, persistence, delivery recovery,
and a complete signed two-node negotiation and comment exchange.

The in-process network changes only routing: both nodes still perform real
discovery and Ed25519 request/response verification. It does not weaken the
production SSRF checks or add an insecure transport setting. Run interoperability
checks against an independently maintained peer before making production claims.

The GitHub workflow is at `.github/workflows/php.yml`; commands execute in
this directory. The repository documentation checker
`node scripts/verify-docs.mjs` is separate from the PHP suite. This checkout
has a pre-existing missing historical `versions/0.2.0` directory, which prevents
that documentation check from completing.
