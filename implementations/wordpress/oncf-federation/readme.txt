=== ONCF Federation ===
Contributors: oncfprotocol
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.4
Tags: comments, federation, interoperability, news

Federate WordPress comments using ONCF 1.0.0-draft.3.

== Description ==

Approved comments on public posts and pages can be shared with manually authorized
peers. The exact custom field ONFC_news_url identifies the original news article.
When it is empty, the post or page permalink is used. Each origin comment keeps
its original article URL after first export.

The ONCF Federation menu controls configuration, peer agreements, requests,
incoming acceptance, outgoing pauses, queue recovery, author blocking and diagnostics.
Every administration action requires manage_options and a valid security nonce.

Imported comments retain origin attribution, never become local origin comments,
and are safely escaped. Media attachments are explicit links, not automatic downloads.
Local moderation of imported comments never modifies their remote origin.

== Installation ==

1. Upload and activate the oncf-federation folder or its installable ZIP.
2. Ensure 64-bit PHP 8.2+ with curl, intl, mbstring and sodium is available.
3. Configure an HTTPS public WordPress home URL.
4. Open ONCF Federation, review configuration, and enable federation.
5. Coordinate rule records and UUIDs with each peer before enabling outgoing traffic.
6. Configure a system scheduler to run wp oncf worker every minute for reliable delivery.

The plugin stores state in its own WordPress database tables. It needs no
standalone PHP service or SQLite PHP extension in production.
Reverse proxies must route /.well-known/oncf.json and /oncf/v1/* to WordPress
without changing request paths, headers or body bytes.

== Frequently Asked Questions ==

= Why ONFC_news_url rather than ONCF_news_url? =
ONFC_news_url is the exact integration field name. ONCF remains the protocol name.

= Are unapproved, private or password-protected comments shared? =
No. Outbound comments must be approved and belong to public, password-free posts
or pages enabled in configuration.

= What happens on deletion? =
The origin queues an irreversible protocol delete. Imported deleted comments
lose content and attribution, leaving a neutral placeholder for threading.
Permanent fingerprints and technical tombstones remain.

= Is the protocol stable? =
This implementation targets the working draft ONCF 1.0.0-draft.3.

= Does uninstall erase history? =
No. Keys, protocol history and comment mappings are retained. Operators must
coordinate any intentional permanent retirement separately.

== Changelog ==

= 1.0.4 =
Filter imported comment display by base language, initially using the WordPress
site language, with an All languages option and optional unknown-language display.
Keep signed protocol processing, deletion, local moderation and replay intact.
Prefill directory registration with the saved base language codes, or * when all
languages are selected, for publication in the directory's language column.

= 1.0.3 =
Add a backoffice link to the ONCF directory registration form with the public
website name, federation domain and website URL prefilled. Domain verification
and manual pull request review remain required before directory publication.

= 1.0.2 =
Prevent metadata deletion hooks from recreating an origin export during permanent
comment deletion. Accept successful native updates that affect zero rows so
vote-only changes refresh projection metadata. Add signed HTTP federation tests
between two separate WordPress installations with real MySQL databases.

= 1.0.1 =
Preserve full protocol author names and content when escaped UTF-8 data exceeds
MySQL's native comment field byte limits. Native fields use safe bounded previews;
payload metadata and frontend rendering retain the complete original values.
Add MySQL/PHP 8.2 regression coverage for Unicode and escaped text boundaries.
Use dbDelta-compatible table definitions to keep repeated activation schema-stable
on both the minimum and current WordPress versions.

= 1.0.0 =
Initial WordPress integration, backoffice, signed federation, comment projection,
durable delivery and shared protocol conformance checks.
