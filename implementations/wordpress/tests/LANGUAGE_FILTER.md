# Imported comment language filtering and directory submission

Verified locally on 2026-12-16 with plugin 1.0.4.

## Configuration and matching

The initial filter selects the base WordPress site language. The regression
checks a Spanish site (`es_ES`) both for new defaults and legacy settings that
lack the new options. `es` matches Spanish comments from Spain, Mexico and other
regions; `zh` likewise groups script and regional variants. The UI lists only
base languages. **All languages** includes unknown and private-use tags; selected
mode provides a separate unknown-language option.

The filter is independent of origin export defaults and advisory protocol
languages. Signed operations in an excluded language are accepted and retained
normally. Fresh excluded comments have no native WordPress projection. Existing
imports are held and restored with the same ID when selected again. Remote
language edits can change visibility. Local moderation is preserved, including
an explicit native edit retaining a hold without a status transition. Local
origin comments are still exported regardless of the incoming display filter.

Visible replies to filtered parents appear at the root until their parent is
eligible again. Tests verify restoration of native threading without duplicates.
Deleting a hidden comment clears its payload and attribution; enabling all
languages does not resurrect deleted origin content.

## Participating website directory

The WordPress button sends the saved display policy in the GitHub form's
`supported_languages` field: `es` for Spanish, a comma-separated code list for
multiple languages, `und` when unknown languages are included, or `*` alone for
all languages. The public README table has a **Supported languages** column and
retains its discovery endpoint hyperlink.

The directory validator normalizes/deduplicates base codes, rejects regional
variants and mixed wildcard lists, and binds this declaration to the domain
verification challenge. Changing the declaration requires a new proof. The
languages are an owner declaration for maintainer review, not inferred from the
discovery document or certified through linguistic detection.

## Completed checks

| Check                                                                             | Environment                                                               | Result    |
| --------------------------------------------------------------------------------- | ------------------------------------------------------------------------- | --------- |
| WordPress integration and protocol regressions                                    | WordPress 6.6 / PHP 8.2.36 / MySQL 8.4.13, native mysqli                  | 76 passed |
| WordPress integration and protocol regressions                                    | WordPress 7.2 / PHP 8.2.36 / MySQL 8.4.13, native mysqli                  | 76 passed |
| Real signed HTTP federation between two WordPress installations                   | Separate WordPress 6.6/7.2 roots and databases, PHP 8.2.36 / MySQL 8.4.13 | 31 passed |
| Directory parser, proof binding, data, rendering and simulated GitHub PR workflow | Python 3.13                                                               | 40 passed |

The two-node run covers Spanish selection hiding an existing English projection,
acceptance/display of `es-MX`, a signed language edit hiding that same native ID,
deletion while hidden and restoration through **All languages**. Five final
worker rounds leave state unchanged, both queues drained and no additional HTTP
requests. Development HTTP servers route HTTPS protocol identities over loopback;
this test does not certify public DNS or TLS deployment.

The directory tests run offline and do not post live GitHub issues, comments or
PRs. The backoffice prefill test verifies selected, multiple, unknown and all
language settings while retaining safe query encoding and omitting private keys.
