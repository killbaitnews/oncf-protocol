# PHP 8.2 and MySQL compatibility verification

The subsequent [two WordPress federation verification](FEDERATION.md) records
plugin 1.0.2: 26 HTTP federation checks, 64 regression checks per WordPress version
and installed ZIP activation on both versions. The 1.0.1 results below retain the
original compatibility investigation.

Verified locally on 2026-12-16 using the actual PHP 8.2 CLI and MySQL Community
Server, with separate disposable WordPress databases and the native mysqli driver.
No SQLite replacement was used for these runs.

| WordPress | PHP            | MySQL  | Integration checks | Installed ZIP activation |
| --------- | -------------- | ------ | ------------------ | ------------------------ |
| 6.6       | 8.2.36, 64-bit | 8.4.13 | 62 passed          | Version 1.0.1 passed     |
| 7.2       | 8.2.36, 64-bit | 8.4.13 | 62 passed          | Version 1.0.1 passed     |

PHP 8.2 syntax validation passed for all 34 PHP files in the implementation,
including the package and test scripts. Both test runs completed without PHP or
database warnings. Package activation loaded the files extracted from the ZIP,
rather than the repository's development autoloader.

## Reproduced failures and corrections

### Native comment field byte limits

Before the fix, a valid 200-scalar Unicode author caused projection to fail because
WordPress stores its native author field as MySQL `TINYTEXT`, limited to 255 bytes.
Likewise, valid 20,000-scalar Unicode content or HTML escaping can exceed the
65,535-byte native `TEXT` content field. These limits are smaller than the maximum
encoded byte lengths permitted by ONCF.

Native fields now contain escaped, UTF-8-safe bounded previews. Complete original
values remain in protocol state and comment payload metadata and are used by the
public renderer. Regressions exercise both multibyte Unicode and HTML-escaped
ASCII, verifying native byte bounds and exact preservation of the full values.

### Repeated table activation

On WordPress 7.2, reactivation incorrectly changed the projection table's
`remote_hash` default from `NULL` to an empty string. The one-line table definitions
caused `dbDelta` to associate a later column's default with the first column.

The definitions now put every column and index on its own line. A regression
compares native MySQL column definitions before and after reactivation and passes
on both supported WordPress versions.

## Reproduce

Use a disposable WordPress installation with an empty MySQL database and configured
`wp-config.php`. Provide its PHP 8.2 runtime with curl, intl, mbstring, mysqli,
pdo_sqlite and sodium. PDO SQLite is only needed by the independent PHP test peer,
not by the WordPress plugin itself.

```sh
ONCF_WP_ROOT=/path/to/disposable/wordpress \
ONCF_WP_TEST_ALLOW_INSTALL=1 \
ONCF_WP_TEST_REQUIRE_MYSQL=1 php tests/run.php

php scripts/build.php

ONCF_WP_ROOT=/path/to/disposable/wordpress \
ONCF_WP_TEST_ALLOW_INSTALL=1 \
ONCF_WP_TEST_REQUIRE_MYSQL=1 php tests/package.php
```

The package check expects an installed test site without an already active ONCF
plugin. It extracts the generated ZIP into that disposable site's plugin directory
and activates it through WordPress. Integration tests modify site data and must
never be run against production. Test mail is intercepted.

`ONCF_WP_TEST_FILTER` optionally selects checks by name when reproducing a specific
failure. The MySQL requirement flag rejects a substitute database driver, and the
suite prints the actual WordPress, PHP and database versions.

CI additionally covers MySQL 8.0 with the minimum WordPress version and PHP 8.3/8.6
with current WordPress on MySQL 8.4. Those GitHub Actions matrix executions are
distinct from the completed local runs above.
