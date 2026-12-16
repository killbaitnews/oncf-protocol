# ONCF for Go

A server, client, delivery worker and embedded library implementing
**ONCF 1.0.0-draft.3**. The shared [specification](../../SPECIFICATION.md) and
[conformance requirements](../../CONFORMANCE.md) define the wire behavior.
This protocol version is a working draft.

## Requirements and quick start

Use **Go 1.26 or newer**. The implementation uses Go's HTTP and Ed25519 APIs,
`golang.org/x/net/idna` for internationalized hosts, and the pure Go
`modernc.org/sqlite` driver. A C compiler is not required for normal builds.
`go.mod` and `go.sum` pin and checksum the dependencies.

From `implementations/go`:

```sh
go mod download
go mod verify
go test ./...
go vet ./...
go build -trimpath -o bin/oncf ./cmd/oncf
```

Set the same environment variables in the API and worker terminals:

```sh
export ONCF_DOMAIN=go.example
export ONCF_DATABASE="$PWD/data/oncf.sqlite"
export ONCF_ADMIN_TOKEN='<long-random-secret>'
./bin/oncf serve --host 127.0.0.1 --port 8080
```

```sh
export ONCF_DOMAIN=go.example
export ONCF_DATABASE="$PWD/data/oncf.sqlite"
export ONCF_ADMIN_TOKEN='<long-random-secret>'
./bin/oncf worker
```

PowerShell equivalent:

```powershell
go build -trimpath -o bin/oncf.exe ./cmd/oncf
$env:ONCF_DOMAIN = 'go.example'
$env:ONCF_DATABASE = Join-Path $PWD 'data/oncf.sqlite'
$env:ONCF_ADMIN_TOKEN = '<long-random-secret>'
.\bin\oncf.exe serve --host 127.0.0.1 --port 8080
```

Run `.\bin\oncf.exe worker` in another terminal with the same configuration.
The API persists delivery intents; the worker delivers them. `worker-once`
executes one pass. `expire` performs pending-payload and negotiation maintenance
without sending traffic. Stop long-running commands with Ctrl+C.

Terminate public HTTPS at a reverse proxy. Forward the original request URI,
headers and body bytes for `/.well-known/oncf.json` and `/oncf/v1/*`.
Restrict `/admin/oncf/*` to trusted application callers. The native server binds
to loopback by default and supports graceful shutdown.

## Configuration

| Environment variable        | Default / meaning                                                             |
| --------------------------- | ----------------------------------------------------------------------------- |
| `ONCF_DOMAIN`               | `localhost.example`; lowercase ASCII/IDNA domain without scheme, port or path |
| `ONCF_DATABASE`             | `data/oncf.sqlite`, relative to the process working directory                 |
| `ONCF_ADMIN_TOKEN`          | Empty; disables the integration API                                           |
| `ONCF_KEY_ID`               | `ed25519-1`                                                                   |
| `ONCF_SECRET_KEY`           | Unpadded Base64URL Ed25519 seed, Sodium secret or DER PKCS#8 private key      |
| `ONCF_PUBLIC_KEY`           | Matching Base64URL 32-byte public key, required with an external secret       |
| `ONCF_ADDITIONAL_KEYS`      | `[]`; JSON array of other discovery key records                               |
| `ONCF_AUTOMATIC_FEDERATION` | `true`; accepts `true`, `false`, `1` or `0`                                   |
| `ONCF_CONTACT_EMAILS`       | `[]`; JSON string array of up to five coordination addresses                  |
| `ONCF_LANGUAGES`            | `["und"]`; JSON string array of supported comment languages                   |
| `ONCF_CAPABILITIES`         | JSON object overriding advertised default capabilities                        |
| `ONCF_TRUSTED_PROXIES`      | `[]`; JSON string array of explicitly trusted proxy IPs or CIDRs              |
| `ONCF_REQUESTS_PER_MINUTE`  | `600`; signed requests per authenticated domain per minute                    |

Defaults enable comments, deletions, edits, vote updates, images, videos, links,
original comment links and original website links. Original author profile links
default to false. Mandatory comment and deletion capabilities cannot be disabled.
Link capabilities are offers; each relationship still requires a manually agreed
rule record. Incoming acceptance automatically stops if required agreed links
can no longer be supported.

Without external keys, an Ed25519 identity is generated once and retained in
SQLite. Preserve the database and protect its directory. API and worker must use
the same domain, keys, capabilities and database. Reusing an existing database
for a different domain is rejected. External secret keys are loaded from
configuration and are not copied into the database.

## Protocol endpoints

`GET /.well-known/oncf.json` advertises the version, capabilities, public keys
and endpoints. Every protocol POST needs an ONCF signature, including health and
federation requests before authorization.

| Endpoint                       | Operation                                                       |
| ------------------------------ | --------------------------------------------------------------- |
| `/oncf/v1/comments`            | `create`                                                        |
| `/oncf/v1/updates`             | `update`, with `content` or `votes` update type                 |
| `/oncf/v1/deletions`           | `delete`                                                        |
| `/oncf/v1/skips`               | `skip` recovery                                                 |
| `/oncf/v1/control`             | `federation.pause`, `federation.resume`                         |
| `/oncf/v1/batch`               | Up to 100 ordinary operations                                   |
| `/oncf/v1/health`              | Authenticated relationship status                               |
| `/oncf/v1/federation-requests` | `federation.request`, `federation.confirm`, `federation.cancel` |

Operations retain permanent canonical fingerprints, historical terminal outcomes
and sequence reservations. Updates drain in order. Deletes cross gaps, remove
payloads and install permanent tombstones. Skips require a consumed create.
Pending payloads expire after seven days; exact retries can supply them again
without losing their reservations. Batches isolate individual errors and return
current results after ordered processing.

Blocked authors receive protocol-equivalent success while their content is
silently suppressed. Unknown reply targets suppress the reply; known deleted
targets remain valid. Updates preserve immutable attribution and enforce
nondecreasing edit timestamps. Omitted vote totals stay unknown. Optional media
can be ignored without disabling core comment reception. Article normalization
removes fragments and the documented tracking names `utm_source`, `utm_medium`,
`utm_campaign`, `utm_term`, `utm_content`, `utm_id`, `fbclid`, `gclid` and `msclkid`,
preserving other query details and trailing slashes.

This library supplies protocol and persistence behavior. The integrating
application renders plain comment content safely and displays the attribution,
agreed navigation links and deleted-parent indicators required by ONCF.

## Local integration API

These routes are integration conveniences, separate from the ONCF wire protocol.
Every request requires `Authorization: Bearer <ONCF_ADMIN_TOKEN>`. POST bodies
are JSON; an empty body means `{}`. Collection responses can include local payload
data and must remain protected.

| Method and route under `/admin/oncf/`                                                        | Purpose                                                                      |
| -------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `GET peers`, `rules`, `negotiations`, `outgoing_intents`, `outbox`, `operations`, `comments` | Inspect a collection                                                         |
| `POST peers/{domain}/rules`                                                                  | Save the manually coordinated rule record                                    |
| `POST peers/{domain}/activate`                                                               | Activate incoming authorization with relationship and agreement UUIDs        |
| `POST peers/{domain}/enable-outgoing`                                                        | Check matching signed health and enable local outgoing traffic               |
| `POST peers/{domain}/pause`                                                                  | Pause local outgoing traffic and queue a signed control                      |
| `POST peers/{domain}/acceptance`                                                             | Set local incoming `accepting` boolean                                       |
| `POST peers/{domain}/revoke`                                                                 | Revoke consent and invalidate the rule record                                |
| `POST negotiations/{domain}/{request-id}/accept`                                             | Approve a provisional request with `agreement_id`                            |
| `POST negotiations/{domain}/{request-id}/reject`                                             | Reject a provisional request                                                 |
| `POST requests/{domain}/start`                                                               | Queue an automatic federation request                                        |
| `POST requests/{domain}/confirm`                                                             | Prepare incoming authorization and queue confirmation                        |
| `POST requests/{domain}/cancel`                                                              | Withdraw an unconfirmed request                                              |
| `POST requests/{domain}/resolve`                                                             | Clear a terminal outgoing intent after explicit review                       |
| `POST outbox/{domain}`                                                                       | Queue an origin operation without a sequence                                 |
| `POST outbox/{domain}/{operation-id}/recover`                                                | Explicitly resume retained delivery                                          |
| `POST outbox/{domain}/{operation-id}/replace`                                                | Replace a confirmed pre-admission rejection at its unreserved sequence       |
| `POST blocks`                                                                                | Set `{ "domain": "origin.example", "author_id": "opaque", "blocked": true }` |

Save the same manually coordinated rules at both platforms, using one shared
agreement UUID for that exact record:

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

Use new agreement and relationship UUIDs when renewing consent after revocation.
An agreement amendment also requires a new agreement UUID. Nonempty `source_ips`
restrict ordinary operations; `ip_scope` can additionally include `health`,
`control` and `federation-requests`. An allowed source never substitutes for a
valid signature.

For manual activation, POST the coordinated `relationship_id` and `agreement_id`
to `peers/{domain}/activate` on both sides. Then call `enable-outgoing` on each
side once its peer is ready. Both calls verify fresh signed health.

For automatic negotiation, call `requests/{domain}/start` and run the worker.
The recipient manually reviews the request, records agreed rules and accepts it.
The origin polls with the original operation UUID and obeys the returned delay.
Once accepted, record matching origin-side rules and call `confirm`. Incoming
authorization is durably prepared before confirmation is transmitted. The worker
verifies the confirmation and matching signed health before clearing preparation.
Finally, explicitly enable outgoing traffic. Approval alone never grants access;
provisional requests expire after thirty days. Crossed or duplicate outstanding
requests require manual resolution.

Queue an origin comment without a sequence:

```sh
curl -X POST http://127.0.0.1:8080/admin/oncf/outbox/peer.example \
  -H "Authorization: Bearer $ONCF_ADMIN_TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{
    "operation":"create",
    "comment_id":"comment-1@go.example",
    "comment":{
      "id":"comment-1@go.example",
      "original_domain":"go.example",
      "news_url":"https://news.example/article/1",
      "author_id":"opaque-author-1",
      "author_name":"Example Author",
      "content":"An example comment.",
      "published_at":"2026-12-15T10:00:00Z",
      "language":"en"
    }
  }'
```

The service generates an operation UUID when omitted and returns it. Explicit
IDs must be lowercase UUID v4. Queue updates with `update_type: "content"` or
`"votes"`, and deletes/skips with the same origin `comment_id`. Republishing after
deletion requires a new opaque comment ID. Each receiver has an independent
sequence stream.

The worker preserves queue order and assigns a sequence at the first eligible
transmission. It obtains signed current health before every ordinary attempt and
stops later changes behind unresolved gaps. Deletes remain eligible during pause;
a skip cannot abandon an unresolved transmitted delete. Retries retain operation
data, UUID and sequence, using fresh transport authentication each time.
Verified HTTP 429 responses impose a durable peer-wide cooldown covering health,
control and negotiation. Polls obey `retry_after`; transient failures back off
up to an hour. Routine retries stop after seven days with `recovery_required`.
Explicit recovery preserves an existing polling deadline.

For a verified pre-admission rejection, POST
`{ "pre_admission_rejection": true, "operation": { ...corrected unsequenced operation... } }`
to the replacement route. It allocates a new UUID at the old unreserved sequence.
Make that assertion only after confirming the old operation was never admitted.
Completed and superseded queue payloads are removed; technical outcomes remain.

## Embedded use

The module path is `oncf.local/go` for local development. To use it from another
module in this checkout, add a local replacement, adjusting the directory:

```sh
go mod edit -require=oncf.local/go@v0.0.0
go mod edit -replace=oncf.local/go=../ONCF/implementations/go
go mod tidy
```

```go
package main

import (
    "log"
    "oncf.local/go/oncf"
)

func main() {
    config, err := oncf.ConfigFromEnv()
    if err != nil { log.Fatal(err) }
    app, err := oncf.New(config, nil, nil)
    if err != nil { log.Fatal(err) }
    defer app.Close()
    // A worker process can call app.Tick(ctx) every five seconds.
    // Each pass automatically acquires and renews the database worker lease.
    if err := app.HTTPServer("127.0.0.1:8080").ListenAndServe(); err != nil {
        log.Print(err)
    }
}
```

`Application` implements `http.Handler`. `Send`, `Health`, `Tick`, `Expire` and
`LocalDiscovery` support integration without the CLI. Supply a custom `Transport`
and `Clock` to `New` for deterministic tests. Production transports must retain
the public HTTPS and signature requirements. `StrictJSON`, `Canonical` and
`Fingerprint` preserve JSON types and numeric rules; standard `json.Unmarshal`
alone does not enforce ONCF's duplicate-key or surrogate rules.

`Store.Update` executes an atomic synchronous transition. Keep network calls
outside its callback and wait for active HTTP requests and workers before closing
the application. Treat configuration as immutable while serving concurrent work.

## Transport and persistence

Raw request URIs, repeated headers and exact body bytes are retained for signing.
Bodies and responses are bounded to 1 MiB. Duplicate decoded JSON keys, malformed
UTF-8, unpaired surrogates, fractional numeric tokens and unsafe integers are
rejected. Canonicalization uses Unicode scalar ordering without normalization.
Optional namespaced extension data participates in fingerprints. Nonces remain
durable for ten minutes. Application errors receive fresh response signatures;
HTTP parsing and connection failures can remain unsigned transport failures.

The client checks status/code combinations, requester and responder identities,
request correlation, timestamps, hashes, signatures, retry intervals and workflow
metadata before recording outcomes. Discovery is cached durably for fifteen
minutes and refreshed for unknown key IDs. An observed key ID cannot change its
material; observed revocation cannot be reversed locally.

Forwarding headers are ignored by default. When the immediate proxy is explicitly
trusted by `ONCF_TRUSTED_PROXIES`, `X-Forwarded-For` is walked from right to left
until the first untrusted hop. Configure the proxy to sanitize that header.

`PublicHTTPS` resolves and validates every destination address, then pins those
addresses to the actual connection while TLS checks the original hostname.
Private and special-use destinations are rejected. Redirects are not followed,
proxy environment variables are ignored, compression is disabled and DNS/network
work is bounded by a request context and deadlines. Endpoints must use absolute
HTTPS URLs without queries or fragments. The service never fetches article,
media or link URLs.

SQLite WAL, full synchronization and `BEGIN IMMEDIATE` serialize API and worker
transitions across processes. Delivery passes acquire a durable worker lease,
renewed every thirty seconds with a three-minute timeout and checked before
transmission and state updates. A crashed worker's lease must expire before a
replacement can proceed. Use local disk and one worker process per database.

This auditable reference store keeps one state document; its write cost grows
with retained history. Larger deployments should use indexed per-operation and
per-stream tables while preserving the same transaction boundaries. Multi-host
coordination and network filesystems need a different persistence/lease design.

Visible comments, pending payloads and optional coordination contacts remain
separate from permanent technical history. Deletes remove visible content and
pending payloads while retaining minimal tombstones, reservations, fingerprints
and historical outcomes. Technical outcomes exclude comment text and attribution.
Logical deletion and SQLite secure deletion do not erase WAL history, backups,
logs or filesystem snapshots; configure their physical retention separately.

## Keys and rotation

`oncf keygen` emits an offline Ed25519 pair. Its secret is DER PKCS#8 encoded as
unpadded Base64URL. Keep that output secret. The loader also accepts a 32-byte
seed and a consistent 64-byte Sodium secret, supporting administrative migration
from the other repository implementations. Only public keys appear in discovery.

Publish overlapping keys through `ONCF_ADDITIONAL_KEYS`, with `key_id`,
`algorithm: "Ed25519"`, `public_key`, `status` and `created_at`. Keep the old key
`rotating` for seven days, then publish it as `revoked`. Change the active key ID,
secret and matching public key together, restarting API and worker.

`oncf key-transition DOMAIN OLD_KEY_ID NEW_KEY_ID NEW_PUBLIC_KEY` signs an
administrative declaration using the old `ONCF_SECRET_KEY`. Its format matches
the other repository utilities: `ONCF-KEY-TRANSITION-V1`, LF, then canonical JSON
without `signature`. ONCF leaves its container and serialization unspecified.
Coordinate the declaration with peers; it is not an extra standard endpoint.
Lost or compromised keys require independent administrative domain revalidation.

## Docker

From this directory:

```sh
ONCF_DOMAIN=go.example ONCF_ADMIN_TOKEN='<long-random-secret>' docker compose up --build
```

Compose runs an API and a separate worker sharing a database volume. The image
build executes the suite and `go vet`, then creates a binary without CGo. The
runtime contains CA certificates and runs as UID 10001. Only localhost port 8080
is published; terminate public HTTPS at the proxy. The Docker context stays at
the repository root for shared fixtures; `Dockerfile.dockerignore` limits it.

From the repository root:

```sh
docker build -f implementations/go/Dockerfile -t oncf-go:local .
```

The Docker build requires verification on a machine with Docker available.

## Verification

`go test ./...` covers every official fingerprint, all sixteen signed exchanges
and all sixteen federation scenarios, plus strict JSON, Unicode, limits,
moderation, ordering, expiry, skip/delete precedence, capability changes, batches,
source policy, nonce replay, signed errors, tampering, key continuity, concurrent
sequence claims, persistence, delivery recovery, worker exclusion and a complete
signed two-node negotiation and comment exchange. CLI tests exercise server
startup, graceful shutdown, restart, maintenance and offline key commands.

Set `ONCF_TEST_PHP` to a PHP 8.6 executable with the PHP implementation's required
extensions to enable bidirectional checks against `../php`. The subprocess bridge
changes only routing; discovery and Ed25519 verification remain real. These peers
are maintained in the same repository and do not provide independent
interoperability certification.

Transport regressions additionally exercise a real local HTTP/TLS server through
private test dependencies: malformed URLs are rejected before DNS, mixed public
and private DNS answers never reach the dialer, DNS is pinned once per request,
and redirects cannot replay a request to another destination. Tests verify TLS
trust and hostname checks, proxy isolation, response limits, public-address
failover and preservation of signed body bytes, escaped paths and the HTTP Host.
Production `PublicHTTPS` exposes no resolver, dialer or trust-store overrides.

Run `go vet ./...` and check `gofmt -l cmd oncf`. On a platform with a supported
race detector and C compiler, also run `go test -race ./...`. CI at
[../../.github/workflows/go.yml](../../.github/workflows/go.yml) checks Go 1.26 and
1.27 on Linux, enables PHP checks and runs the race detector. Language-specific
ignore files live here; GitHub workflows stay at the repository root.

The separate documentation checker, `node ../../scripts/verify-docs.mjs`, is
currently blocked by the checkout's pre-existing missing `versions/0.2.0` directory.
