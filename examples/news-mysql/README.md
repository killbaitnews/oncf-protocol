# News and comments · PHP and MySQL

A small installable site for testing **ONCF 1.0.0-draft.3** with another node.
Visitors can submit news links, comment without registering, reply to comments
from the local domain, and edit or delete comments from their current session.
A random name and identifier are assigned on the first visit.
No Composer, framework, external service, or JavaScript is required.

**Deliberate deviation:** this site automatically approves valid federation
requests and automates outgoing confirmations. ONCF requires manual approval.
The site preserves protocol messages and verification, but does not claim full
authorization conformance. Approval alone does not authorize comments: signed
confirmation must complete first. Invalid signatures, expired requests, and
state conflicts are still rejected.

## Hosting requirements

- **64-bit PHP 8.2 or newer**, for both web requests and the cron worker.
- Extensions: `curl`, `intl`, `mbstring`, `pdo_mysql`, `sodium`, `session`, and JSON.
- MySQL 8.0+ with InnoDB. Tested with MySQL 8.4; MariaDB has not been verified.
- A domain or subdomain with **valid HTTPS**, inbound and outbound HTTPS, and DNS.
  ONCF identifies a site by domain, rather than a path or local port.
- Cron with PHP CLI access, preferably running every minute. A delivery can take
  time; overlapping workers are excluded by a MySQL lock, including across hosts.
- A web root pointing to `public/`, with URL rewriting. Do not expose the whole
  project directory: it contains private configuration and maintenance tools.

This project is self-contained. It includes an adapted engine in `protocol/`,
test helpers in `tests/`, and documentation in `docs/`. It does not load, modify,
or require the repository's standard PHP implementation. MySQL support, PHP 8.2
compatibility, and automatic approval changes exist only in this local copy.
The project has its own tests for PHP 8.2 and 8.6. Production does not need SQLite;
the in-memory tests use `pdo_sqlite` unless a MySQL test DSN is supplied.
Upstream engine changes must be reviewed and copied here explicitly.

All project-authored interface text, messages, documentation, and examples use
English. The page and locally submitted comments default to English; this does
not restrict the languages accepted from federation peers or translate user text.

## Installation

1. Use this directory or the standalone ZIP produced by `php bin/build.php`.
   The ZIP contains the engine and can be installed without the repository.
2. Create a UTF-8 database and a dedicated database user with permission to
   create tables and read/write data in that database. Do not use root.
3. Copy `config.example.php` to `config.php`, outside `public/`. Set the lowercase
   domain without a scheme, port, or path, plus the DSN, username, and password.
   Generate the administrative secret with
   `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
4. Point the web root at `public/`. Apache needs `mod_rewrite` and permission to
   use the supplied `.htaccess`. For Nginx, configure
   `try_files $uri /index.php?$query_string` and your usual PHP handling, including
   `/index.php`. Serve `style.css` as a static file.
5. Run `php bin/site.php check`. This creates `oncf_state` and a persistent node
   identity. Do not change the domain of an existing database; each node needs
   its own database.
6. Open `https://your-domain/.well-known/oncf.json` and the home page.
7. Configure cron using absolute paths, for example:

   ```cron
   * * * * * /usr/bin/php /home/account/oncf-news-mysql/bin/site.php worker-once >> /home/account/oncf-worker.log 2>&1
   ```

`check` verifies local configuration and database connectivity, rather than public
reachability or TLS. Keep `config.php`, backups, and logs outside the web root.
Preserve the database to retain keys, sequences, queues, and tombstones.
Configure request size and rate limits at the web server for unauthenticated
traffic too. The site does not download articles, images, or link destinations.

## Testing two nodes

Install two copies with separate domains and databases. Keep cron running on
both nodes. Start the relationship from **one side only**:

```sh
php bin/site.php link peer.example
php bin/site.php worker-once
php bin/site.php status
```

The receiver immediately approves a valid signed request. The initiator records
its local policy, confirms the same `agreement_id`, and verifies signed health
before enabling outgoing traffic. Several cron passes may be needed. If the peer
uses a standard implementation, its administrator must still approve and agree
to its rules; this site cannot bypass the peer's authorization policy.

Submit the same original URL on both sites, or comment on one first. The first
received comment opens a discussion on the other site, using its URL as a
provisional headline. Headlines are not federated: ONCF exchanges comments.
URLs are normalized according to the protocol; redirects and external canonical
URLs are not resolved. Different URLs can therefore create separate discussions.

Check a comment A → B, another B → A, an edit, a reply to a local comment, and a
deletion. Existing local comments are queued when a new relationship is created.
Comments received from third parties are not forwarded: each node signs only
comments it originates.

`status` shows relationships, outgoing intents, and technical queue results
without dumping signing keys or comment text. To pause, resume, or revoke:

```sh
php bin/site.php pause peer.example
php bin/site.php resume peer.example
php bin/site.php revoke peer.example
```

Test mode can accept a **new** request after revocation; revocation is not a
permanent blocklist. Pausing outgoing traffic does not pause reception. Use the
engine's administrative API to change incoming acceptance. The API is available
under `/admin/oncf/`, protected by `admin_token` as a bearer token. Also restrict
its access at the hosting layer where possible. The browser never receives this
secret. Use the pause commands above to keep outgoing traffic paused despite
worker automation.

The rest of the local engine API remains available: rules, author blocks, incoming
acceptance, revocation, explicit delivery recovery, and `skip` operations.
Deliveries older than seven days may require administrative recovery; `status`
shows `recovery_required`. The complete API reference is in `docs/PHP-ENGINE.md`,
also included in the ZIP. Its standalone SQLite server commands describe the
original engine; use `bin/site.php` and this guide's MySQL setup for this site.

When verified remote health explicitly reports `authorized: false` for an
established relationship, the demo revokes its local agreement and stops
deliveries, automatic outgoing activation, and periodic health requests to that
node. Idle outgoing nodes are checked every fifteen minutes; queued deliveries
check health before sending. Network failures, invalid responses, and temporary
pauses do not revoke consent. Linking again requires a new agreement. Pending
comment deliveries retain their stream history and can resume after renewed
consent; obsolete negotiation and control requests are withdrawn.
Health responses for a previous relationship are ignored if a new agreement
was established while the request was in flight.

## Limitations

- **Replies:** ONCF requires a parent from the same origin domain. The UI offers
  replies to local comments and links to the origin website for remote comments.
- **No registration does not mean network anonymity:** a random name and opaque
  ID persist in the session. Losing the session loses edit/delete access. There
  are no shared accounts between nodes or identity recovery.
- The form explains sharing and lists currently authorized nodes. The recipient
  list may grow. Deletions are transmitted but cannot guarantee removal of copies,
  screenshots, or backups held by other sites.
- Local submissions are limited to 30 writes per address per ten minutes. An
  HMAC of the address is stored during that window. Visitors on the same network
  share the limit. Proxies are trusted only when explicitly configured.
- The site renders escaped text, attribution, agreed origin links, and missing
  parent indicators. HTML, file uploads, and link previews are unavailable. The
  optional voting and media capabilities are advertised as disabled; editing,
  deletion, and replies are supported. Not every optional feature is offered.
- One transactional MySQL document holds the state. This is a low-traffic
  reference design, not a large public service. There is no moderation dashboard;
  administrators use the engine API and hosting tools.
- Crossed simultaneous requests are not merged. Start linking from one side;
  conflicts require administrative cancellation or resolution.
- No public node has been deployed here, and interoperability with an independent
  implementation has not been verified. A hosting account and domain are needed.

## Tests and distribution

```sh
php tests/run.php
php bin/build.php
```

The default test uses two in-memory nodes with real signatures and SQLite.
To verify InnoDB, create **two empty test databases** with suffixes `a` and `b`.
Set `DEMO_TEST_MYSQL_DSN`, for example to
`mysql:host=127.0.0.1;dbname=oncf_test_{node};charset=utf8mb4`, along with
`DEMO_TEST_MYSQL_USER` and `DEMO_TEST_MYSQL_PASSWORD`, then run `php tests/run.php`.
The suite refuses to reuse nonempty state. Do not point it at site databases.

Tests cover automatic negotiation and confirmation, signed messages in both
directions, existing comments, valid replies, cross-origin reply rejection,
editing, deletion, session ownership, rollback, and address-based rate limiting.
MySQL tests also check persistence after reconnecting and worker lock exclusion.
They verify changes made during revocation are synchronized after a new
relationship is established without resetting sequences.

The archive at `dist/oncf-news-mysql.zip` includes `.htaccess`, code, sample
configuration, tests, and normative documentation. It excludes `config.php`,
private keys, databases, and logs. Building requires the standard `phar` extension.
The build uses only files in this directory and also works from an extracted ZIP,
without the rest of the repository.

Protocol by Rafael Pastor. See [NOTICE.md](NOTICE.md).
