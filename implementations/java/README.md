# ONCF Java Implementation

Implementation of **1.0.0-draft.3** using Java 21, Spring Boot 3.5.16, and Maven
Wrapper. The protocol was authored by Rafael Pastor
([oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)); its specifications
remain under [CC BY 4.0](../../LICENSE). This document describes the implementation.

## Build and run

Set `JAVA_HOME` to a JDK 21 installation. The wrapper downloads Maven 3.9.9 when
needed. From the repository root, enter `implementations/java`, then run the
remaining commands from that directory:

```powershell
cd implementations/java
.\mvnw.cmd verify
$env:ONCF_DOMAIN = 'my-site.example'
$env:ONCF_ADMIN_TOKEN = '<long-random-secret>'
java -jar target/oncf-server-1.0.0-draft.3.jar
```

On Linux/macOS, use `sh mvnw verify`. For development, you can also use
`mvn spring-boot:run`. The service listens on port 8080. Discovery and the eight
ONCF endpoints use the standard paths in [SPECIFICATION.md](../../SPECIFICATION.md).

In production, expose the service over HTTPS through a reverse proxy. The public
discovery URL must be `https://<ONCF_DOMAIN>/.well-known/oncf.json`.
Protect `/admin/oncf/**` with the token and administrative network access controls.
Localhost HTTP is available for development; outgoing peer requests always use
HTTPS with certificate validation. Images, videos, and link destinations are not
downloaded.

A `Dockerfile` and `compose.yml` are also included:

```sh
ONCF_DOMAIN=my-site.example ONCF_ADMIN_TOKEN='<secret>' docker compose up --build
```

The container runs the JAR without root privileges and keeps the database in a
volume. The Docker build runs the tests; deployment still requires an HTTPS proxy.
Compose uses the repository root as its build context to include the shared test
vectors. To build directly from the repository root, run
`docker build -f implementations/java/Dockerfile .`.

Java-specific Git exclusions are in `.gitignore`. Image build exclusions are in
`Dockerfile.dockerignore`, alongside the Dockerfile. This filename applies those
exclusions even though the build context is the repository root.
The CI workflow is in `../../.github/workflows/java.yml`, as required by GitHub
Actions; its commands run inside `implementations/java`.

## Configuration

| Variable / property | Purpose |
| --- | --- |
| `ONCF_DOMAIN` | Local domain in lowercase IDNA ASCII form, without a port |
| `ONCF_ADMIN_TOKEN` | Integration Bearer token; an empty value disables administration with HTTP 404 |
| `ONCF_KEY_ID` | Signing key identifier; defaults to `ed25519-1` |
| `ONCF_PRIVATE_KEY` | Ed25519 PKCS#8 private key, encoded as unpadded Base64URL |
| `ONCF_PUBLIC_KEY` | 32-byte Ed25519 public key, encoded as unpadded Base64URL |
| `ONCF_DATABASE_URL` | Defaults to `jdbc:h2:file:./data/oncf;DB_CLOSE_ON_EXIT=FALSE` |
| `ONCF_DATABASE_USER`, `ONCF_DATABASE_PASSWORD` | Database credentials |
| `ONCF_AUTOMATIC_FEDERATION` | Accept new requests; never approves them automatically |
| `PORT` | Local HTTP port; defaults to 8080 |
| `oncf.requests-per-minute` | Limit per authenticated domain; defaults to 600 |
| `oncf.contact-emails`, `oncf.languages` | Contacts and an advisory list of supported languages |
| `oncf.capabilities.<name>` | Global capabilities; the two mandatory capabilities must remain true |

If no keys are supplied, the service generates a pair and stores it in the
database. Back up and protect that volume: it contains the private identity,
comment data, and local configuration. Do not use keys from TEST_VECTORS.json to
operate a node. Do not change domains on an existing database; create a separate
identity and database instead.

Images, videos, links, edits, and votes are enabled by default; profile links are
disabled. Any optional capability can be disabled. Unsupported resources are
omitted without rejecting the comment. Content is stored as plain text and is
not interpreted as HTML or Markdown.

`server.forward-headers-strategy` defaults to `none`, so forwarding headers cannot
spoof the source IP. When using a proxy with IP allowlists, configure Tomcat with
the specific trusted proxy addresses (`server.tomcat.remoteip.*`) and change the
strategy to `native`. Do not trust all proxies.

## Manual bilateral agreement

All calls below use `Authorization: Bearer <ONCF_ADMIN_TOKEN>` and
`Content-Type: application/json`. They belong to the local integration API,
which is outside the ONCF wire protocol. Domains are path parameters. Example
UUIDs use version 4 format; real relationships require fresh identifiers agreed
by both parties.

1. Both administrators verify discovery and agree on the rules for each
   direction. They register the same `agreement_id` on each node:

```http
POST /admin/oncf/peers/other-site.example/rules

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

`links` describes what **this site** will display for that peer. All three values
are required and cannot exceed the global offers. The other site records its own
display rules. An empty `source_ips` list imposes no IP restriction. A list of
addresses or CIDR networks applies to creates, updates, deletions, skips, and
batches. `ip_scope` can additionally include `health`, `control`, or
`federation-requests`. Remote messages never install these rules.

2. They also register the same `relationship_id` and enable incoming federation
   on both nodes:

```http
POST /admin/oncf/peers/other-site.example/activate

{
  "relationship_id": "550e8400-e29b-41d4-a716-446655440071",
  "agreement_id": "550e8400-e29b-41d4-a716-446655440070"
}
```

3. On each site, call
   `POST /admin/oncf/peers/other-site.example/enable-outgoing` with `{}`. The service
   obtains signed health and enables sending only when authorization and both IDs
   match. The peer's outgoing pause does not stop our outgoing traffic. A peer
   that stops accepting incoming operations blocks new transmissions, except
   deletions.

Changing an active relationship's rules requires revocation and renewal with new
IDs. `POST .../revoke` with `{}` withdraws local consent immediately. It preserves
history and any outgoing negotiation that still needs reconciliation. Manual
activation rejects provisional incoming negotiations and requires outgoing ones
to be resolved before replacing a relationship. It does not reset sequences.

## Negotiation through ONCF

1. A's administrator calls `POST /admin/oncf/requests/b.example/start`. The intent
   and original message are stored before the first transmission.
2. B checks `GET /admin/oncf/negotiations`. Both administrators agree on and
   register the rules described above using the same UUID.
3. B approves through
   `POST /admin/oncf/negotiations/a.example/<request-id>/accept`, with body
   `{"agreement_id":"<agreed-UUID>"}`. To reject, use `/reject` with `{}`.
   Approval remains provisional.
4. A checks `GET /admin/oncf/outgoing_intents` until verified acceptance arrives.
   Its administrator confirms through
   `POST /admin/oncf/requests/b.example/confirm`. A durably prepares incoming
   authorization before queuing the confirmation and keeps outgoing traffic paused.
5. After confirmation is verified, A calls `enable-outgoing`, which also requires
   matching signed health. B checks health before transmitting as well.

Polling reuses the original body and ID and respects the signed `retry_after`.
A lost confirmation is retried using its original ID. Historical results never
restore revoked permissions. Preparation expires at the original deadline unless
confirmation has been verified. After uncertain delivery, reconcile the signed
result with current health and still-valid local consent.

To withdraw a request without a confirmation in progress, call
`POST /admin/oncf/requests/<peer>/cancel`. Confirmation and cancellation are not
issued concurrently. If confirmation has already been transmitted, revoke
locally and coordinate with the remote administrator to determine whether
confirmation won. `/requests/<peer>/resolve` removes a local intent only when a
signed terminal state is known. Changing `automatic-federation` does not interrupt
requests that have already been admitted.

## Integrate local comments

Queue a create for each receiver through `POST /admin/oncf/outbox/<peer>`:

```json
{
  "operation": "create",
  "comment_id": "comment-1@my-site.example",
  "comment": {
    "id": "comment-1@my-site.example",
    "original_domain": "my-site.example",
    "news_url": "https://news.example/article?utm_source=web",
    "author_id": "opaque-identifier",
    "author_name": "Author",
    "content": "A comment.\nLine breaks are preserved.",
    "published_at": "2026-12-15T10:00:00Z",
    "language": "en"
  }
}
```

Do not supply `sequence`: it is assigned atomically immediately before the first
transmission. You can provide a UUID v4 `operation_id` or let the server generate
one. Keep the returned ID to inspect the queue. The version is added automatically.
For edits, use `operation: update`, `update_type: content`, and a `comment` object
with `id`, `updated_at`, and the mutable fields to change. For votes, use
`update_type: votes` with `upvotes` and/or `downvotes`. To delete or recover a gap,
use `operation: delete` or `skip`, without `comment`.

The worker validates health before each ordinary attempt, exceeding the
recommended minimum frequency of fifteen minutes while traffic is flowing.
Transmitted IDs and data never change; each transport attempt uses fresh
authentication. The queue respects pauses, capabilities, 202/429 responses, and
backoff. It stops later changes to a comment while a sequence gap remains pending.
A health failure preserves queued changes.

After seven days, `recovery_required` stops routine retries.
`POST /admin/oncf/outbox/<peer>/<operation-id>/recover` explicitly retries the
original message. You can also queue skip or delete; success finalizes and removes
the abandoned payloads they cover. A skip requires the receiver to have consumed
the create. Transmitted operations are never renumbered.

If an operation received a permanent rejection **before admission**, correct it
at its unreserved sequence through `POST /admin/oncf/outbox/<peer>/<id>/replace`.
The body contains `pre_admission_rejection: true` and an `operation` object with
the corrected operation, without `sequence`. The service creates a new ID and
preserves that sequence. The flag confirms that the administrator checked that
rejection occurred before admission. Do not use it for a rejection while processing
an already admitted update; use skip or continue at the next sequence instead.
Existing reservations are never reassigned.

## Administration and data

| Action | Route and body |
| --- | --- |
| Inspect state | `GET /admin/oncf/{peers,negotiations,outgoing_intents,outbox,operations,comments}` |
| Pause outgoing traffic | `POST /admin/oncf/peers/<peer>/pause`, `{}` |
| Resume outgoing traffic | `POST /admin/oncf/peers/<peer>/enable-outgoing`, `{}` |
| Change incoming acceptance | `POST /admin/oncf/peers/<peer>/acceptance`, `{"accepting":false}` |
| Block/unblock an author | `POST /admin/oncf/blocks`, `{"domain":"peer.example","author_id":"opaque","blocked":true}` |
| Withdraw consent | `POST /admin/oncf/peers/<peer>/revoke`, `{}` |

Blocking is scoped to domain and author. A suppressed create and its updates
return the same accepted/success result as visible content. No remote API reveals
moderation decisions. Blocking does not intercept delete or skip.

Received comments are available to the host application through the administrative
API or `Store`. That application is responsible for presentation: escaped plain
text, attribution including the origin domain, agreed links when destinations are
available, and a deleted-parent marker. Profile links require a manually agreed
resolver; never infer them from author_id. ONCF does not define a frontend, local
user accounts, or administrative email delivery.

## Persistence and architecture

`Store` uses a JDBC transaction and row lock to serialize comment, negotiation,
and administrative transitions. The file-based H2 database preserves state across
restarts. Separate sections store visible content, pending payloads, tombstones,
reservations, fingerprints, technical results, rules, nonces, and the outgoing
queue. Permanent result records exclude content, attribution, contacts, and
presentation URLs. Deletion removes current content and all affected pending
payloads while preserving the required minimal reservations and results.

Storage uses a single transactional document to provide an executable, auditable
reference. Its cost grows with permanent history, and it serializes writes across
all peers. For high-volume deployments, replace `Store` with per-comment and
per-operation tables and indexes while preserving the transaction boundaries.
The worker is designed for one active instance; do not run multiple workers
against the same database without distributed leases. Logical deletion does not
securely erase old database pages, backups, or logs. Physical retention and
maintenance policies remain the operator's responsibility.

`PublicHttp` validates DNS addresses when establishing a connection and preserves
TLS hostname validation. It rejects private and special-use destinations,
redirects, query strings/fragments, and responses larger than 1 MiB. It does not
implicitly use an HTTP proxy. A destination that requires redirects must correct
its discovery document or endpoint.

## Keys and rotation

Configure external key material through `ONCF_PRIVATE_KEY` and `ONCF_PUBLIC_KEY`;
they must belong to the same pair. Publish previous keys through
`oncf.additional-public-keys`, a list of maps containing `key_id`, `algorithm`,
`public_key`, `status`, and `created_at`. These field names use underscores, as in
ONCF. During rotation, publish both keys, keep the old key `rotating` for seven
days, then publish it as `revoked`. Set `ONCF_KEY_ID` when activating the new key.
Receivers refresh discovery every fifteen minutes and when encountering an
unknown key_id. They reject changed key material under an existing ID and never
rehabilitate revoked keys.

`org.oncf.KeyTool` generates key pairs offline. With arguments
`<domain> <old-key-id> <new-key-id>` and `ONCF_PRIVATE_KEY`, it also generates a
transition declaration signed by the old key. Run it from an IDE or using the
compiled classpath. Its output contains the new secret; store it securely.
The specification does not define the declaration's container or serialization.
This utility uses `ONCF-KEY-TRANSITION-V1`, LF, and canonical ONCF JSON excluding
the `signature` field. Coordinate this format with the peer through the
administrative channel; it does not assume a standard transition endpoint.
If a key is lost or compromised, stop sending and revalidate the domain with each
administrator before trusting a replacement. Secret configuration and this
revalidation process are administrative responsibilities.

## Verification

`mvn verify` tests fingerprints and all official signatures, the sixteen scenarios
in FEDERATION_SCENARIOS.json, sequences, expiry, deletions, moderation,
capabilities, batches, authorization, IP restrictions, nonces, signed responses,
transport tampering, and the outgoing queue. Fixture tests use a frozen clock.
`mvn fmt:format` formats Java sources; `mvn fmt:check` checks their formatting.

The JAR includes the application and its dependencies. This implementation is not
an interoperability certification: test it against an independent peer before
claiming production interoperability. Docker requires validation on a host with
Docker available. The documentation checker,
`node ../../scripts/verify-docs.mjs`, is independent of the Java suite. In this
checkout, it fails because the historical `versions/0.2.0/README.md` file and its
directory were already missing.
