# ONCF Python Implementation

An implementation of **ONCF 1.0.0-draft.3** for **Python 3.12 or newer**. It
includes an ASGI server, an Ed25519-signed HTTPS client, SQLite persistence,
ordered comment processing, a durable delivery worker, and the optional
negotiation workflow with mandatory manual approval.

The protocol was authored by Rafael Pastor
([oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)). The protocol documents
retain their [CC BY 4.0 license](../../LICENSE). See
[SPECIFICATION.md](../../SPECIFICATION.md) for normative behavior. This package
targets the draft version explicitly and does not claim interoperability certification.
Its Python package version, `1.0.0.dev3`, follows PEP 440; the wire version remains
`1.0.0-draft.3`.

## Install and run

From the repository root:

```sh
cd implementations/python
python -m venv .venv
. .venv/bin/activate
python -m pip install -r requirements-dev.txt
python -m pip install -e .
python -m unittest discover -s tests -t . -v
python -m ruff check .
python -m ruff format --check .
```

On PowerShell, activate with `.\.venv\Scripts\Activate.ps1`. The SQLite module
must be available in the Python installation. Dependencies provide Ed25519
cryptography, IDNA handling, and Uvicorn; no web framework is required. Runtime
versions are pinned in `requirements.txt`. Development tooling is pinned separately.

Set a public domain and a strong administrative token, then start the server:

```sh
export ONCF_DOMAIN=python.example
export ONCF_ADMIN_TOKEN='<long-random-secret>'
export ONCF_DATABASE=/absolute/private/path/oncf.sqlite
python -m oncf serve --host 127.0.0.1 --port 8080
```

Run the worker in another terminal with the same environment and database:

```sh
python -m oncf worker
```

On PowerShell, use `$env:ONCF_DOMAIN = 'python.example'` and equivalent assignments
for the other variables. The installed `oncf` command is equivalent to
`python -m oncf`. Without an explicit database filename, both processes must use
the same working directory: the default is `./data/oncf.sqlite`.

Expose public traffic through an HTTPS reverse proxy. Discovery must be reachable
at `https://<ONCF_DOMAIN>/.well-known/oncf.json`. Restrict `/admin/oncf/**` to the
administrative network in addition to requiring its Bearer token. Local HTTP does
not weaken outgoing HTTPS or certificate verification.

For an external ASGI deployment, use
`uvicorn oncf.asgi:create_app --factory --no-proxy-headers`. The ASGI server must
provide `raw_path` and preserve repeated headers. Application-controlled proxy
trust requires disabling the server's own implicit forwarding-header rewriting.
The built-in CLI already does this.

## Configuration

| Environment variable | Purpose |
| --- | --- |
| `ONCF_DOMAIN` | Local lowercase IDNA ASCII domain, without scheme, path, or port; defaults to `localhost.example` |
| `ONCF_DATABASE` | SQLite filename; defaults to `./data/oncf.sqlite` relative to the working directory |
| `ONCF_ADMIN_TOKEN` | Integration API Bearer token; empty disables administration with HTTP 404 |
| `ONCF_KEY_ID` | Header-safe signing key identifier; defaults to `ed25519-1` |
| `ONCF_SECRET_KEY` | Unpadded Base64URL Ed25519 seed, Sodium secret, or DER PKCS#8 private key |
| `ONCF_PUBLIC_KEY` | Matching 32-byte public key, encoded as unpadded Base64URL |
| `ONCF_AUTOMATIC_FEDERATION` | Accept new negotiation submissions; defaults to `true`; approval remains manual |
| `ONCF_REQUESTS_PER_MINUTE` | Nonnegative authenticated per-domain request limit; defaults to 600 |
| `ONCF_CONTACT_EMAILS` | JSON array of up to five coordination email addresses |
| `ONCF_LANGUAGES` | JSON array of advisory language tags; defaults to `["und"]` |
| `ONCF_CAPABILITIES` | JSON object overriding optional capability booleans |
| `ONCF_TRUSTED_PROXIES` | JSON array of trusted proxy IPs/CIDRs; defaults to `[]` |
| `ONCF_ADDITIONAL_KEYS` | JSON array of public-key records used during rotation and revocation |

Example optional configuration:

```sh
export ONCF_CAPABILITIES='{"supports_images":false,"supports_vote_updates":false}'
export ONCF_CONTACT_EMAILS='["federation@python.example"]'
export ONCF_LANGUAGES='["en","fr"]'
```

If no keys are supplied, a pair is generated once and stored in the database.
Restarting preserves it. External secrets are not copied into protocol state.
Keep the API and worker on the same identity and configuration. The database is
bound to its domain; changing domains requires a separate identity and database.
Protect and back up the database because it contains comment data and generated
private keys. Do not use fixture keys to operate a real node.

Edits, votes, images, videos, explicit links, original-comment links, and
origin-website links are offered by default. Profile links are disabled. The two
mandatory capabilities must remain true. Unsupported media is omitted without
rejecting the comment. The application does not download media or link destinations.

## Manual bilateral setup

All administrative calls use `Authorization: Bearer <ONCF_ADMIN_TOKEN>` and
`Content-Type: application/json`. They are local integration APIs, outside the
ONCF wire protocol. Each site's administrators control them independently.

Both administrators verify discovery and manually agree the display obligations
in each direction, optional source-IP restrictions, and other local conditions.
Choose a fresh shared UUID v4 `agreement_id` for that exact rule record. Each
site registers its own obligations under the shared ID:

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

All three link flags are required. They describe this site's display behavior and
cannot exceed its global offers. An empty `source_ips` array imposes no IP
restriction. Otherwise, IP addresses/CIDRs apply to creates, updates, deletes,
skips, and batches. `ip_scope` can also include `health`, `control`, and
`federation-requests`, including during manual review. Remote messages never
install or change these rules.

For a fully manual relationship, register the same fresh relationship ID at both sites:

```http
POST /admin/oncf/peers/peer.example/activate

{
  "relationship_id": "550e8400-e29b-41d4-a716-446655440071",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070"
}
```

Reception is enabled and outgoing traffic stays paused. After both sides have
activated, call `POST /admin/oncf/peers/peer.example/enable-outgoing` with `{}` on
each site. Fresh signed health must confirm authorization and both matching IDs
before sending is enabled. A peer's outgoing pause does not pause our streams;
its incoming acceptance controls whether it receives our new operations.

Manual activation closes conflicting provisional incoming negotiations.
Outstanding outgoing negotiations must first be resolved with their authoritative
peer. Amendments and renewal after revocation use new IDs. Relationship changes
never reset comment sequences, control watermarks, tombstones, or idempotency history.

## Negotiation with manual approval

1. A's administrator calls `POST /admin/oncf/requests/b.example/start` with `{}`.
   A verifies discovery and records its intent and original request durably before sending.
2. B reviews `GET /admin/oncf/negotiations`. Both administrators agree on and
   register their rules with the same new agreement UUID.
3. B calls `POST /admin/oncf/negotiations/a.example/<request-id>/accept`, with
   `{"agreement_id":"<agreed-UUID>"}`. `/reject` with `{}` declines a pending
   request or withdraws provisional approval. Approval alone authorizes no traffic.
4. A's worker polls the original unchanged request. Once verified acceptance
   appears in `GET /admin/oncf/outgoing_intents`, A's administrator calls
   `POST /admin/oncf/requests/b.example/confirm`. A durably prepares incoming
   authorization before queuing confirmation; outgoing traffic remains paused.
5. B atomically verifies confirmation and activates the relationship. A verifies
   the signed confirmation and current matching health. A's administrator can
   then call `enable-outgoing`. Every ordinary delivery also checks current signed health.

The worker must be running to transmit messages and poll requests. Original polls
respect signed `retry_after`; an administrator-approved confirmation need not wait
for the polling delay. Requests expire thirty days after admission. Approval,
confirmation, or cancellation at the exact deadline is too late.

Use `POST /admin/oncf/requests/<peer>/cancel` to withdraw a still-unconfirmed
request. Confirmation and cancellation are not issued concurrently. If a
confirmation is already in progress, withdraw local consent with
`/peers/<peer>/revoke` and reconcile the authoritative outcome administratively.
A lost confirmation response is retried using the original ID. Historical
outcomes never restore withdrawn consent. Prepared reception expires at the
original deadline unless confirmation has been verified; uncertain delivery
after that deadline also requires matching current health and still-valid local rules.

`POST /admin/oncf/requests/<peer>/resolve` clears a local outgoing intent only
when a signed terminal state is known. Disabling new submissions leaves existing
polls, confirmations, and cancellations available. Crossed negotiations require
manual resolution; the worker does not invent replacement IDs or peer terminal states.

## Integrate local comments

Queue an operation for each receiver using `POST /admin/oncf/outbox/<peer>`:

```json
{
  "operation": "create",
  "comment_id": "comment-1@python.example",
  "comment": {
    "id": "comment-1@python.example",
    "original_domain": "python.example",
    "news_url": "https://news.example/article?utm_source=web",
    "author_id": "opaque-author-id",
    "author_name": "Author",
    "content": "A comment.\nLine breaks are preserved.",
    "published_at": "2026-12-15T10:00:00Z",
    "language": "en"
  }
}
```

Do not supply `sequence`; it is assigned atomically immediately before the first
transmission, independently per comment and receiver. A UUID v4 `operation_id` is
generated if omitted. Keep the returned ID to inspect delivery. The integration
API sets the protocol version. Transmitted IDs, sequences, and data remain unchanged.

For edits, use `operation: update`, `update_type: content`, and a partial `comment`
with `id`, `updated_at`, and at least one mutable field. For votes, use
`update_type: votes` with `id` and `upvotes` and/or `downvotes`. Omitted values are
preserved. Arrays replace prior arrays, including empty arrays. A null
`comment_url` removes that optional URL; other standard nulls are rejected.
Use `operation: delete` or `skip` with `comment_id` and no comment object to delete
or recover a stream.

The receiver applies the specification's exact idempotency, tombstone, validation,
admission, reservation, and watermark precedence. Delete applies immediately
across gaps, including for an unknown comment. Skip leaves content unchanged and
requires a consumed create. Pending results change as gaps close, expire, or are
covered by skip/delete. Already final results remain unchanged on exact retries.

## Worker and recovery

`python -m oncf worker` loops every five seconds. `worker-once` performs one pass,
which is also suitable for a scheduler. `expire` only performs pending-payload
and administrative deadline maintenance. The CLI holds a nonblocking file lock
to prevent multiple workers for the same local database. Use one worker; a
process-local lock on `Outbox.tick()` alone is not a distributed lease.

Current signed health and matching IDs are required before every ordinary
attempt. The worker respects incoming acceptance, outgoing pause, optional
capabilities, signed 202/429 timing, and exponential backoff. A verified HTTP 429
imposes a durable peer-wide cooldown; this also delays
health, control, and negotiation requests. Explicit recovery preserves signed
polling and rate deadlines. Active idle peers
are checked every fifteen minutes. Health failure preserves queued changes and
stops new sending. A pending gap blocks subsequent new changes to that comment.
Delete remains eligible during either pause. A transmitted pending delete cannot
be abandoned by skip.

After seven days from first transmission, routine delivery becomes
`recovery_required`; unresolved data and reservations remain. Explicitly retry
through `POST /admin/oncf/outbox/<peer>/<operation-id>/recover`, or queue skip for
an initialized stream or delete when the origin comment is gone. Successful
skip/delete removes the abandoned payloads it covers.

For a permanent rejection known to have occurred **before admission**, use
`POST /admin/oncf/outbox/<peer>/<operation-id>/replace`. Supply
`pre_admission_rejection: true` and an `operation` object containing the corrected
operation without `sequence`. A new ID is generated at the old unreserved
sequence. This administrative flag requires knowledge of the rejection's stage;
do not use it to replace a reserved sequence after a state-dependent rejection.
Post-admission rejection consumes its sequence. Transmitted operations are never
silently renumbered.

## Administration and presentation

| Action | Route and body |
| --- | --- |
| Inspect local state | `GET /admin/oncf/{peers,rules,negotiations,outgoing_intents,outbox,operations,comments}` |
| Pause outgoing traffic | `POST /admin/oncf/peers/<peer>/pause`, `{}` |
| Resume outgoing traffic | `POST /admin/oncf/peers/<peer>/enable-outgoing`, `{}` |
| Change incoming acceptance | `POST /admin/oncf/peers/<peer>/acceptance`, `{"accepting":false}` |
| Block or unblock an author | `POST /admin/oncf/blocks`, `{"domain":"peer.example","author_id":"opaque","blocked":true}` |
| Withdraw consent | `POST /admin/oncf/peers/<peer>/revoke`, `{}` |

Blocking is scoped to origin domain and opaque author ID. Suppressed creates and
updates return the same accepted/success result as visible content. No remote
response reveals moderation decisions. A suppressed stream stays suppressed
after unblocking. Blocking an already visible author's later updates preserves
existing content. Delete and skip bypass content moderation.

The host website consumes received comments through the local API or `Store`.
Render escaped plain text, preserve line breaks and attribution including the
origin domain, honor manually agreed links when destinations exist, and show a
deleted-parent indicator when needed. Profile links require an agreed resolver;
never infer a public profile from author_id. There is no frontend, shared user
directory, HTML/Markdown renderer, or administrative email sender in this package.

## Transport and persistence

ASGI raw paths, repeated-header lists, exact body bytes, HTTP status, domains,
timestamps, and request correlation are preserved for signing. Duplicate JSON
keys, unsafe or fractional protocol numbers, invalid Unicode, malformed
envelopes, and oversized bodies are rejected. Unknown optional namespaced
extensions participate in fingerprints even when ignored semantically.
Nonces are durably retained for ten minutes. Error responses are signed too.

Forwarding headers are ignored by default. `ONCF_TRUSTED_PROXIES` explicitly
trusts the immediate proxy and walks `X-Forwarded-For` from right to left until
the first untrusted hop. Configure the proxy to sanitize that header and leave
Uvicorn's proxy rewriting disabled. No IP allowlist substitutes for a signature.

`PublicHTTP` resolves and validates every destination address, then connects to
those exact addresses without resolving again. TLS still verifies the original
hostname. Private/special-use destinations, redirects, and query-bearing
endpoints are rejected. There are connection/read deadlines and a 1 MiB response
limit. System HTTP proxy variables are not used. No media or link target is fetched.

SQLite WAL, full synchronization, `BEGIN IMMEDIATE`, and a thread lock serialize
local transitions across API threads/processes. The store uses a single state
document as an auditable reference; its write cost grows with retained history.
Large deployments should replace `Store` with indexed per-stream/per-operation
tables while preserving the same transaction boundaries. Multiple hosts or
network filesystems require a different persistence and lease design.

Visible content, pending payloads, and optional coordination contacts are kept
separate from permanent technical records. Deletion removes current content and
covered pending payloads while retaining minimal tombstones, reservations,
fingerprints, and technical outcomes. Those outcomes exclude content,
attribution, contacts, and local presentation URLs. Logical deletion and SQLite
secure deletion do not guarantee erasure from WAL history, backups, logs, or
filesystem snapshots; physical retention policy belongs to the operator.

## Keys and rotation

`python -m oncf keygen` generates an offline key pair. Its output contains the
private secret; store it securely. The emitted secret is a 32-byte Ed25519 seed.
The loader also accepts a consistent 64-byte Sodium secret or an Ed25519 DER
PKCS#8 private key, allowing administrative migration from the PHP/Java encodings.
Only public keys are advertised through discovery.

Publish other keys in `ONCF_ADDITIONAL_KEYS` using `key_id`, `algorithm`,
`public_key`, `status`, and `created_at`. During rotation, publish both keys, keep
the previous one `rotating` for seven days, then publish it as `revoked`. Change
the active key ID, secret, and public key together and restart both API and worker.
Observed key IDs cannot change material; revoked keys cannot be reactivated locally.
Discovery is refreshed every fifteen minutes and on unknown key IDs.

`python -m oncf key-transition <domain> <old-key-id> <new-key-id> <new-public-key>`
signs a declaration using the old `ONCF_SECRET_KEY`. The specification leaves
its container and serialization unspecified. This utility uses
`ONCF-KEY-TRANSITION-V1`, LF, and canonical ONCF JSON without `signature`, matching
the Java and PHP administrative utilities. Coordinate it with each peer; it is
not an extra standard federation endpoint. Lost or compromised keys require
independent administrative revalidation of the domain before trusting replacements.

## Docker

From `implementations/python`:

```sh
ONCF_DOMAIN=python.example ONCF_ADMIN_TOKEN='<long-random-secret>' docker compose up --build
```

Compose starts an API and a separate worker sharing a database volume. The image
runs as UID 10001, uses Python 3.13, and executes the Python suite during its
build. Only localhost port 8080 is published; terminate public HTTPS at the proxy.
The build context remains the repository root for shared fixtures.
`Dockerfile.dockerignore` includes only this implementation and those fixtures.
From the repository root, build directly with
`docker build -f implementations/python/Dockerfile -t oncf-python:local .`.
Validate deployment on a host with Docker available; local tests alone are not
evidence of a successful image build.

## Verification

Run the unittest and Ruff commands above. Tests use the root
[TEST_VECTORS.json](../../TEST_VECTORS.json) and
[FEDERATION_SCENARIOS.json](../../FEDERATION_SCENARIOS.json) with frozen clocks.
They cover every official fingerprint and signed exchange, all sixteen
negotiation scenarios, strict JSON, ordering, expiry, skip/delete precedence,
moderation, capabilities, batches, authorization, IP restrictions, nonce replay,
signed errors, transport tampering, concurrent sequence claims, persistence,
delivery recovery, and a complete signed two-node negotiation and comment exchange.

The in-process network changes only routing; real discovery and Ed25519
request/response verification still run. Optional checks against the repository's
PHP implementation can be enabled with `ONCF_TEST_PHP=/path/to/php`. They require
PHP 8.6 and its required extensions. The test-only subprocess bridge validates
Python-to-PHP operations and PHP-to-Python signatures without adding a loopback
exception to production transports. These checks do not certify interoperability
with an independently maintained implementation.

CI lives in `../../.github/workflows/python.yml`, checks Python 3.12 and 3.13,
and enables PHP interoperability checks. The protocol documentation checker,
`node ../../scripts/verify-docs.mjs`, is separate; this checkout's pre-existing
missing `versions/0.2.0` directory prevents that documentation check from completing.
