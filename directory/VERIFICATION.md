# Directory registration verification

Verified locally on 2026-12-16.

## Directory automation

All 34 offline regression tests passed on Python 3.13. They cover form parsing,
consent, domain/URL validation, issue-bound proof, discovery schema and keys,
endpoint availability, DNS pinning, TLS hostname/certificate verification,
nonpublic address rejection, bounded responses and Markdown escaping.

The simulated GitHub API tests exercise the complete registration flow:
verification instructions, draft PR creation, generated README and JSON files,
updates, domain-owner removals, preservation of previously accepted entries,
authorized retries, stale form rejection, merged-request completion and pending
PR invalidation before network work. No live issues, comments or pull requests
were created during local tests.

Directory data and the generated README table pass the synchronization check.
The table generator test verifies the clickable discovery endpoint link.
Python Ruff checks/formatting and YAML/Markdown formatting checks pass.

Live registration is ready for deployment but has not been run on GitHub Actions
in this local verification. It requires the files on the default branch and the
[documented repository settings](README.md#maintainer-setup-in-github). Public
website DNS/TLS availability is checked when an actual application is processed.

## WordPress button

| WordPress | PHP            | MySQL                 | Integration checks | Installed ZIP activation |
| --------- | -------------- | --------------------- | ------------------ | ------------------------ |
| 6.6       | 8.2.36, 64-bit | 8.4.13, native mysqli | 65 passed          | 1.0.3 passed             |
| 7.2       | 8.2.36, 64-bit | 8.4.13, native mysqli | 65 passed          | 1.0.3 passed             |

Both runs used independent disposable databases and completed without stderr
output. The new button test verifies the GitHub target, exact public prefill
fields, escaping, Unicode and punctuation, safe new-window attributes and absence
of private keys. An initially reproduced ampersand/query-encoding failure was
fixed using RFC 3986 query encoding. The generated ZIP was extracted and activated
through WordPress independently of the source autoloader.

## Existing repository documentation check

`node scripts/verify-docs.mjs` still fails on the pre-existing missing historical
file `versions/0.2.0/README.md`. This directory change does not recreate or modify
historical protocol documents. The dedicated directory checks pass independently.
