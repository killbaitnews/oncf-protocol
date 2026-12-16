# Two WordPress federation verification

Verified locally on 2026-12-16 with the installed plugin ZIP **1.0.2**:

| Node | WordPress | PHP            | Database                              | Public protocol identity |
| ---- | --------- | -------------- | ------------------------------------- | ------------------------ |
| A    | 6.6       | 8.2.36, 64-bit | MySQL Community 8.4.13, native mysqli | `node-a.example`         |
| B    | 7.2       | 8.2.36, 64-bit | MySQL Community 8.4.13, native mysqli | `node-b.example`         |

Each node had its own WordPress root, MySQL database, signing key and protocol
state. The tests activated the packaged plugin through WordPress, configured
matching manual peer agreements and enabled both outgoing directions using
signed health checks. Node A's post and node B's page shared `ONFC_news_url`;
tracking parameters and fragments on A normalized to the same news URL.

## Comment creation

Both directions passed using `wp_new_comment`, including WordPress's insert and
post hooks. Each origin comment produced one projection on the matching article.
An unrelated article received none. Imported comments contained neither the
origin author's email nor IP. Same-origin replies retained native parent IDs;
local replies under foreign-origin comments remained local.

## Edits and votes

Edits propagated in both directions while preserving the receiver's native
comment ID. Unicode and apostrophes survived the protocol payload and escaped
native rendering. Vote metadata changes reached the update endpoint and refreshed
the existing projection's full payload.

## Deletions

A permanent deletion on A removed B's full payload and attribution, leaving the
same neutral tombstone ID for existing replies. B's trash operation removed its
projection on A; subsequent permanent deletion remained idempotent. Withdrawing
approval also deleted the remote payload. Reapproval used a fresh origin ID and
left the old stream permanently deleted.

Deletion of vote metadata did not recreate an origin ID, restore an export
snapshot or leak an extra comment to the receiver.

## Loop prevention and delivery

Manual replay of capture hooks on imported comments and tombstones did not
export them. After delivery, five more worker rounds left native comments,
origin exports, inbound streams, operation records and delivery records unchanged.
Both queues had zero queued/pending deliveries. These final rounds made **zero
additional HTTP requests**.

The completed run made 29 real loopback HTTP requests, all returning HTTP 200:
2 discovery GETs and signed POSTs comprising 14 health checks, 2 controls,
5 creates, 3 updates and 3 deletions. The installed plugins' public routes handled
the requests and their engines verified signed requests and responses. No engine
was substituted with an in-process fake peer.

The test-only transport maps advertised HTTPS domains to separate PHP development
HTTP servers on loopback. It preserves methods, paths, headers and body bytes.
TLS certificates, public DNS and production reverse-proxy behavior are outside
this test. The production HTTPS transport remains unchanged. Workers run in
separate CLI processes so reciprocal discovery can use either HTTP server.
Core update/cron HTTP calls and mail are intercepted in the disposable sites.

## Reproduced failures and fixes

### Successful native updates affecting zero rows

A vote-only update changes protocol metadata without changing native WordPress
comment fields. MySQL therefore reports zero affected rows, and WordPress returns
`0` from `wp_update_comment`. The previous truthiness check treated that successful
result as a failure and prevented metadata refresh.

Projection now distinguishes `false`/`WP_Error` from zero affected rows, verifies
that the native comment still exists and completes metadata/fingerprint updates.
A focused MySQL regression covers unchanged native text with updated votes.

### Origin recreation during permanent deletion

WordPress fires `delete_comment`, removes comment metadata and only then deletes
the native row. The initial hook queued a protocol deletion, but removing
`ONCF_upvotes` triggered capture while the native row still appeared approved.
Capture assigned a new origin ID and queued another create, leaking a replacement
comment and retaining attribution in its export snapshot.

A request-local deletion guard now blocks both safe and direct capture for
comments undergoing permanent deletion. The regression exercises vote and
language metadata removal and verifies the original ID, deleted export state
and absence of replacement creates. The two-node test additionally verifies
the receiver's comment count, erased payload and preserved threading.

## Results and reproduction

- **26 federation checks passed** between the two installed WordPress plugins.
- **64 integration/protocol checks passed per WordPress version**, including both
  new regressions and the official fingerprint, signed exchange and negotiation
  fixtures.
- All **38 PHP files** passed PHP 8.2 syntax validation.
- ZIP **1.0.2** activation passed independently on WordPress 6.6 and 7.2.
- Successful runs completed without PHP/database warnings or stderr output.

Follow the [README test instructions](../README.md#two-wordpress-federation-test).
The harness requires fresh disposable databases and prints its HTTP trace and
server log directory. It stops both development servers on exit. Local MySQL was
also shut down after verification. CI runs the same harness on the PHP 8.2 matrix
with MySQL 8.0/minimum WordPress and MySQL 8.4/current WordPress; those remote CI
runs are separate from the completed local cross-version test documented here.
