# ONCF for TypeScript and Node.js

An ONCF **1.0.0-draft.3** server, client, delivery worker, and embedded library.
It implements the current [specification](../../SPECIFICATION.md) and
[conformance requirements](../../CONFORMANCE.md). All wire messages use the
shared protocol version; this remains a working draft.

## Requirements and quick start

Use **Node.js 24.14 or newer** and npm. This implementation uses native Node.js
HTTP, Ed25519, and SQLite APIs. `ipaddr.js` handles IP ranges; TypeScript and
Prettier are development dependencies. The committed lockfile fixes dependency
versions for reproducible installation.

From `implementations/typescript`:

```sh
npm ci
npm run check
npm test
npm run format:check
```

Start the API and worker in separate terminals with the same configuration:

```sh
export ONCF_DOMAIN=typescript.example
export ONCF_DATABASE="$PWD/data/oncf.sqlite"
export ONCF_ADMIN_TOKEN='<long-random-secret>'
npm run build
npm start -- --host 127.0.0.1 --port 8080
```

```sh
export ONCF_DOMAIN=typescript.example
export ONCF_DATABASE="$PWD/data/oncf.sqlite"
export ONCF_ADMIN_TOKEN='<long-random-secret>'
npm run worker
```

PowerShell equivalent for setting configuration:

```powershell
$env:ONCF_DOMAIN = 'typescript.example'
$env:ONCF_DATABASE = Join-Path $PWD 'data/oncf.sqlite'
$env:ONCF_ADMIN_TOKEN = '<long-random-secret>'
npm run build
npm start -- --host 127.0.0.1 --port 8080
```

Run `npm run worker` in another terminal with those same environment variables.
The API persists delivery intents; the worker performs network delivery.
`node dist/src/cli.js worker-once` executes one delivery pass.
`node dist/src/cli.js expire` expires pending payloads and provisional requests.
Stop long-running processes with Ctrl+C.

Terminate public HTTPS at a reverse proxy and forward the original paths,
headers, and body bytes. Expose discovery and `/oncf/v1/*` on the configured
domain. Keep `/admin/oncf/*` restricted to trusted application callers.
The native server binds to loopback by default.

## Configuration

| Environment variable        | Default / meaning                                                                |
| --------------------------- | -------------------------------------------------------------------------------- |
| `ONCF_DOMAIN`               | `localhost.example`; lowercase ASCII/IDNA domain without a scheme, port, or path |
| `ONCF_DATABASE`             | `data/oncf.sqlite`, resolved from the process working directory                  |
| `ONCF_ADMIN_TOKEN`          | Empty; disables the administration API                                           |
| `ONCF_KEY_ID`               | `ed25519-1`                                                                      |
| `ONCF_SECRET_KEY`           | Base64URL Ed25519 seed, Sodium secret, or DER PKCS#8 private key                 |
| `ONCF_PUBLIC_KEY`           | Matching Base64URL 32-byte public key, required with an external secret          |
| `ONCF_ADDITIONAL_KEYS`      | `[]`; JSON array of other discovery key records                                  |
| `ONCF_AUTOMATIC_FEDERATION` | `true`; accepts `true`, `false`, `1`, or `0`                                     |
| `ONCF_CONTACT_EMAILS`       | `[]`; JSON array, at most five coordination addresses                            |
| `ONCF_LANGUAGES`            | `["und"]`; JSON array of supported comment languages                             |
| `ONCF_CAPABILITIES`         | JSON object overriding advertised default capabilities                           |
| `ONCF_TRUSTED_PROXIES`      | `[]`; JSON array of trusted proxy IPs or CIDRs                                   |
| `ONCF_REQUESTS_PER_MINUTE`  | `600`; signed requests per authenticated domain per minute                       |

The default capabilities support comments, deletions, edits, vote updates,
images, videos, links, original comment links, and original website links.
Original author profile links default to false. Mandatory comment and deletion
support cannot be disabled. Advertising a link capability does not grant consent
to a particular peer: every relationship needs an explicit manual rule record.

Without external keys, an Ed25519 identity is generated once and retained in
SQLite. Preserve that database, protect its directory, and use the same domain,
keys, capabilities, and rules for the API and worker. Changing the domain of an
existing database is rejected. External keys are loaded from configuration and
are not copied into the database.

## Protocol endpoints

Discovery is available at `GET /.well-known/oncf.json`.
All protocol POST endpoints require ONCF signatures, including health and
federation requests before authorization.

| Endpoint                       | Operation                                                       |
| ------------------------------ | --------------------------------------------------------------- |
| `/oncf/v1/comments`            | `create`                                                        |
| `/oncf/v1/updates`             | `update`, with `content` or `votes` update type                 |
| `/oncf/v1/deletions`           | `delete`                                                        |
| `/oncf/v1/skips`               | `skip` recovery                                                 |
| `/oncf/v1/control`             | `federation.pause`, `federation.resume`                         |
| `/oncf/v1/batch`               | Up to 100 ordinary operations                                   |
| `/oncf/v1/health`              | Authenticated, relationship-specific status                     |
| `/oncf/v1/federation-requests` | `federation.request`, `federation.confirm`, `federation.cancel` |

Admission and processing retain permanent operation fingerprints and sequence
reservations. Updates drain in sequence. Deletes cross gaps and install permanent
tombstones; skips require a consumed create. Pending payloads expire after seven
days while exact retries can supply them again. Historical terminal results stay
stable after deletion, capability changes, and revocation.

Blocked authors are silently suppressed with protocol-equivalent success.
Unknown reply targets suppress the reply; deleted targets remain valid.
Updates preserve immutable attribution and enforce nondecreasing content edit
timestamps. Vote totals remain unknown until supplied, including explicit zero.
Unsupported optional media is ignored. Article URL normalization removes known
tracking parameters and fragments while preserving other query and path details.
Application integrators render plain comment content safely and display the
agreed attribution and links; this service does not provide a comment UI.

## Local integration API

These routes are local integration conveniences, separate from ONCF. Supply
`Authorization: Bearer <ONCF_ADMIN_TOKEN>` on every request. POST bodies are JSON;
an empty body is treated as `{}`. GET collections include local payload data
where applicable and must be protected accordingly.

| Method and route under `/admin/oncf/`                                                        | Purpose                                                                        |
| -------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| `GET peers`, `rules`, `negotiations`, `outgoing_intents`, `outbox`, `operations`, `comments` | Inspect a collection                                                           |
| `POST peers/{domain}/rules`                                                                  | Save an agreed rule record                                                     |
| `POST peers/{domain}/activate`                                                               | Manually activate incoming authorization with relationship and agreement UUIDs |
| `POST peers/{domain}/enable-outgoing`                                                        | Check fresh signed health and enable local outgoing delivery                   |
| `POST peers/{domain}/pause`                                                                  | Pause local outgoing delivery and queue a signed control                       |
| `POST peers/{domain}/acceptance`                                                             | Set local incoming `accepting` boolean                                         |
| `POST peers/{domain}/revoke`                                                                 | Revoke consent and invalidate the rule record                                  |
| `POST negotiations/{domain}/{request-id}/accept`                                             | Approve a pending request with an `agreement_id`                               |
| `POST negotiations/{domain}/{request-id}/reject`                                             | Reject a provisional request                                                   |
| `POST requests/{domain}/start`                                                               | Queue an automatic federation request                                          |
| `POST requests/{domain}/confirm`                                                             | Prepare incoming authorization and queue confirmation                          |
| `POST requests/{domain}/cancel`                                                              | Withdraw a request before confirmation                                         |
| `POST requests/{domain}/resolve`                                                             | Clear a terminal outgoing intent after explicit review                         |
| `POST outbox/{domain}`                                                                       | Queue an origin operation                                                      |
| `POST outbox/{domain}/{operation-id}/recover`                                                | Explicitly resume retained delivery after interruption                         |
| `POST outbox/{domain}/{operation-id}/replace`                                                | Replace a confirmed pre-admission rejection at its unreserved sequence         |
| `POST blocks`                                                                                | Set `{ "domain": "origin.example", "author_id": "opaque", "blocked": true }`   |

For example, save the same manually coordinated rule record on both platforms:

```sh
curl -X POST http://127.0.0.1:8080/admin/oncf/peers/peer.example/rules \
  -H "Authorization: Bearer $ONCF_ADMIN_TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{
    "agreement_id":"550e8400-e29b-41d4-a716-446655440071",
    "links":{
      "links_to_original_comment":false,
      "links_to_original_website":false,
      "links_to_original_author_profile":false
    },
    "source_ips":[],
    "ip_scope":[]
  }'
```

An agreement UUID identifies the exact rule record. Use a new agreement UUID
when amending rules or renewing consent after revocation. Nonempty `source_ips`
restrict ordinary operations; `ip_scope` can additionally include `health`,
`control`, and `federation-requests`. Signatures remain mandatory.

For manual activation, POST the coordinated `relationship_id` and `agreement_id`
to `peers/{domain}/activate` on both sides. Then call `enable-outgoing` on each
side after its peer is ready. Both calls verify matching signed health.

For automatic negotiation, call `requests/{domain}/start` and run the worker.
The recipient manually reviews the request, records the agreed rules, and
accepts it. The origin worker polls the original request UUID at the returned
interval. Once accepted, record matching rules at the origin and call
`requests/{domain}/confirm`. Incoming authorization is prepared before that
confirmation is sent. The worker verifies the confirmed result and matching
health before removing preparation status. Finally, explicitly enable outgoing
delivery. Approval alone never grants authorization. Requests expire after thirty
days; one open negotiation per domain pair is allowed.

Queue an origin comment without a sequence; the worker assigns it at the first
eligible transmission:

```sh
curl -X POST http://127.0.0.1:8080/admin/oncf/outbox/peer.example \
  -H "Authorization: Bearer $ONCF_ADMIN_TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{
    "operation":"create",
    "comment_id":"comment-1@typescript.example",
    "comment":{
      "id":"comment-1@typescript.example",
      "original_domain":"typescript.example",
      "news_url":"https://news.example/article/1",
      "author_id":"opaque-author-1",
      "author_name":"Example Author",
      "content":"An example comment.",
      "published_at":"2026-12-15T10:00:00Z",
      "language":"en"
    }
  }'
```

An optional `operation_id` must be a lowercase UUID v4. The service generates one
when omitted and returns it. Queue updates with `update_type: "content"` or
`"votes"`, and deletes/skips with the same origin `comment_id`. The origin must
create a fresh opaque ID if republishing after deletion. Each receiver has an
independent outbound sequence stream.

The worker checks current signed health before each ordinary attempt, stops new
updates behind unresolved gaps, and permits deletes during pauses. Attempts retain
the exact operation body, UUID, and sequence while using fresh transport IDs,
nonces, timestamps, and signatures. Verified HTTP 429 responses impose a durable
peer-wide cooldown covering health, control, and negotiation too. HTTP 202 polls
respect `retry_after`; transient failures back off up to an hour. Routine retries
stop after seven days with `recovery_required`. Explicit recovery preserves any
existing polling deadline. A skip cannot replace an unresolved transmitted delete.

For a confirmed pre-admission rejection, POST
`{ "pre_admission_rejection": true, "operation": { ...corrected origin operation... } }`
to the replacement route. It creates a new UUID at the same unreserved sequence.
Only use that assertion after verifying the peer did not admit the old operation.
Completed and superseded queue payloads are removed; technical outcomes remain.

## Embedded use

`npm run build` emits ESM JavaScript, declarations, and source maps under `dist/`.
The package exports its application, configuration, transport interface, native
HTTP adapter, strict JSON helpers, state types, and worker lease.

```typescript
import {
  Application,
  Config,
  WorkerLease,
  createHttpServer,
} from "oncf-typescript";

const config = Config.environment();
const app = new Application(config);
const server = createHttpServer(app);
server.listen(8080, "127.0.0.1");

// Run delivery in a dedicated process, or use one lease for an embedded loop.
const lease = new WorkerLease(app.store, app.clock);
lease.acquire();
try {
  lease.assertOwned();
  await app.outbox.tick(() => lease.assertOwned());
} finally {
  lease.release();
}
// On shutdown, close the server, wait for in-flight work, then app.close().
```

Install a local build using `npm pack` and install the generated tarball in the
consumer project. No package publication is required. `Transport` and `Clock`
can be supplied to `Application` for deterministic tests and custom integrations.
Production transports must retain the public HTTPS and signature requirements.
Store transactions are synchronous; never perform an asynchronous network call
inside a transaction callback.

## Transport and persistence

The HTTP adapter retains raw paths, repeated headers, and body bytes for exact
signature verification. Bodies and responses are bounded to 1 MiB. Duplicate
decoded JSON member names, unpaired surrogates, invalid UTF-8, fractional numeric
tokens, and integers outside the safe nonnegative range are rejected. Canonical
JSON sorts keys by Unicode scalar value and escapes controls as specified. Unknown
optional namespaced extensions participate in fingerprints.

All protocol responses, including application errors, are signed. Nonces remain
durable for ten minutes. Response validation checks status, code, sender, request
correlation, timestamp, hash, signature, retry intervals, and negotiation metadata
before recording a delivery outcome.

Forwarding headers are ignored by default. When `ONCF_TRUSTED_PROXIES` explicitly
trusts the immediate proxy, `X-Forwarded-For` is walked from right to left until
the first untrusted hop. Configure the proxy to sanitize that header.

`PublicHttpsTransport` validates every resolved address, pins a validated address
to the actual connection, and retains TLS hostname verification. It rejects
private and special-use IPs, does not follow redirects, ignores proxy environment
variables, and applies DNS and request deadlines. Protocol endpoints must use
absolute HTTPS URLs without queries or fragments. The service never fetches media
or article URLs. Signed discovery is not required by ONCF; normal HTTPS trust and
durable observed-key continuity protect key discovery.

SQLite WAL, full synchronization, and `BEGIN IMMEDIATE` serialize API and worker
transitions. The auditable reference store keeps one state document; its write
cost grows with retained history. Larger deployments should substitute indexed
tables while preserving the transaction boundaries. Use a local disk and one
worker per database. The CLI acquires a durable worker lease, renewed every thirty
seconds with a three-minute timeout; after an unclean exit, wait for expiry before
starting a replacement. Embedded worker loops must acquire `WorkerLease` too.
Multi-host coordination and network filesystems need a different persistence and
lease design.

Visible comments, pending payloads, and optional coordination contacts remain
separate from permanent technical records. Deletion removes visible content and
pending payloads while retaining minimal tombstones, reservations, fingerprints,
and historical outcomes. Technical outcomes exclude comment text and attribution.
SQLite secure deletion and logical deletion do not erase WAL history, backups,
logs, or filesystem snapshots; operators must configure their retention policy.

## Keys and rotation

`node dist/src/cli.js keygen` emits an offline Ed25519 pair. Its `secret_key` is a
DER PKCS#8 private key encoded as unpadded Base64URL. Keep that output secret.
The loader also accepts a 32-byte seed or a consistent 64-byte Sodium secret,
allowing administrative migration from the Python and PHP encodings. Only public
keys appear in discovery.

Publish overlapping keys through `ONCF_ADDITIONAL_KEYS`, with `key_id`,
`algorithm: "Ed25519"`, `public_key`, `status`, and `created_at`. Keep the old key
`rotating` for seven days before publishing it as `revoked`. Change active key ID,
secret, and matching public key together, restarting API and worker. Key IDs cannot
change observed material, and revoked keys cannot be resurrected locally. Remote
discovery is cached durably for fifteen minutes and refreshed on unknown key IDs.

`node dist/src/cli.js key-transition DOMAIN OLD_KEY_ID NEW_KEY_ID NEW_PUBLIC_KEY`
signs an administrative transition using the old `ONCF_SECRET_KEY`. Its format
matches the other repository utilities: `ONCF-KEY-TRANSITION-V1`, LF, then
canonical JSON without `signature`. ONCF leaves the transition container and
serialization unspecified. Coordinate this declaration with peers; it is an
administrative utility, not an additional standard endpoint. Lost or compromised
keys require independent administrative domain revalidation.

## Docker

From this directory:

```sh
ONCF_DOMAIN=typescript.example ONCF_ADMIN_TOKEN='<long-random-secret>' docker compose up --build
```

Compose runs an API and a separate worker sharing a database volume. The Node.js
24 image runs as the non-root `node` user. The build executes the TypeScript suite,
then keeps only runtime dependencies and compiled application code. It publishes
localhost port 8080; terminate public HTTPS at the proxy. The Docker context stays
at the repository root for shared fixtures; `Dockerfile.dockerignore` limits its
contents. From the repository root, build directly with:

```sh
docker build -f implementations/typescript/Dockerfile -t oncf-typescript:local .
```

The Docker build requires verification on a machine with Docker available.

## Verification

`npm test` builds and runs Node.js's native test runner. Tests exercise every
official fingerprint, all sixteen signed exchanges, all sixteen federation
scenarios, strict JSON and Unicode handling, ordered processing, moderation,
deletion/skip precedence, expiry, batches, signed errors, replay, source policy,
key continuity, durable recovery, peer-wide cooldowns, native HTTP, and a complete
signed two-node negotiation.

Timestamp normalization removes trailing fractional zeros with a single reverse
scan, preserving arbitrary decimal precision without a backtracking suffix regex.
Regression tests cover exact ordering, seconds-only validation and million-digit
adversarial fractions in a subprocess with a bounded timeout.

Set `ONCF_TEST_PHP` to a PHP 8.6 executable with the PHP implementation's required
extensions to enable bidirectional checks against `../php`. The test-only
subprocess bridge retains real discovery and signature verification without adding
local-network exceptions to production transport. The other node implementation
is maintained in this same repository; these checks are not independent
interoperability certification.

CI stays at [../../.github/workflows/typescript.yml](../../.github/workflows/typescript.yml)
and enables PHP interoperability checks. Language-specific ignore files stay here.
The separate documentation checker, `node ../../scripts/verify-docs.mjs`, is
currently blocked by the checkout's pre-existing missing `versions/0.2.0` directory.
