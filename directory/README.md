# Participating websites directory

The directory is voluntary and informational. Inclusion does not grant
authorization to federate, establish a bilateral agreement or certify security,
reliability or protocol conformance. All form fields, verification instructions
and pull requests are public. Never submit private keys or credentials.

## Register, update or remove a website

1. Open [Submit your website](https://github.com/rafapedroche/oncf-protocol/issues/new?template=directory-registration.yml).
   A GitHub account is required. Select **Add or update website** or **Remove
   website**, enter the public website name, exact federation domain and HTTPS
   website URL and **Supported languages**, and confirm domain control and publication consent.
   Enter comma-separated base language codes such as `es, en`, or `*` alone for
   **All languages**. Use `und` for unknown/private-use languages. Do not list
   regional or script variants: `es` covers both Spain and Mexico.
2. Read the automation's **Domain verification** comment on the issue. Publish
   its exact JSON at
   `https://YOUR-DOMAIN/.well-known/oncf-directory-verification.json`.
   The file must return HTTP 200 and `Content-Type: application/json`, use a valid
   public TLS certificate, and be available without redirects or login.
3. Comment `/oncf-directory verify` on the issue. Only the issue author or a
   maintainer with repository write access can request this retry. Editing the
   form also triggers validation, but changes the required verification token.
4. The validator verifies the domain file, downloads
   `https://YOUR-DOMAIN/.well-known/oncf.json`, validates discovery and checks the
   advertised endpoints. Supported protocol versions come from discovery rather
   than an unchecked form field. Removal requires the same domain proof but does
   not require a working federation service.
5. Successful validation creates a **draft pull request** containing the directory
   data and generated README table. A maintainer reviews the request, marks the
   draft ready and merges it manually. Only merging publishes the directory
   changes. Keep the verification file available until review is complete; it can
   then be removed.

Verification is bound to the repository, immutable issue ID, issue creator and
the complete request. It cannot be reused for a different issue, domain, name,
URL, supported-language selection or request type. The token is public proof, not a password. Do not copy a
verification file from another applicant or another issue.

Updates replace the entry for that exact domain. Invalid or closed requests close
their pending PR. Retries update the reserved `codex/directory/issue-N` branch and
existing unmerged PR; retries preserve any readiness state a maintainer already
selected. A merged issue is complete: open a new issue for subsequent changes.
Closing an unmerged issue rejects/withdraws its request. Reopening it permits
verification again. The workflow never approves or merges a PR and never writes
directly to the default branch.

For a domain that has been retired and cannot publish a verification file,
contact the maintainers through an issue. A maintainer can assess removal and
prepare a separate manual PR; the automated path does not bypass domain proof.

## WordPress

Open **ONCF Federation → General → Participating websites directory** and select
**Submit to the ONCF directory**. The GitHub form opens with the saved federation
domain, public website URL, site name and saved imported-comment language filter prefilled.
Selected languages are sent as base codes, for example `es` or `en, es`; enabling
unknown languages adds `und`, and **All languages** sends `*`. Save settings before
opening the form. The plugin sends no private
keys, passwords or WordPress login credentials and stores no GitHub credentials.
Opening the form does not submit it.

Enable federation and make discovery publicly accessible first. Publish the
verification JSON through your hosting file manager or web-server configuration
at the exact domain-root path shown in the issue, including for WordPress installed
in a subdirectory. This directory verification file is independent of the ONCF
protocol and its signed federation requests.

## Automated validation policy

Directory submissions currently require `1.0.0-draft.3` among the discovery
document's supported versions. Discovery must identify the exact requested
domain, publish canonical Ed25519 public keys with at least one active key,
declare valid capabilities and advertise all mandatory endpoints. Automatic
federation requires its request endpoint as well.

The directory accepts ASCII/Punycode DNS names and HTTPS on port 443. The website
URL must use the exact federation domain. Endpoints may use other public domains
as allowed by discovery, but all fetched addresses must be public. The validator
pins validated DNS addresses while retaining TLS hostname/certificate checks.
Redirects, private/link-local/reserved addresses, mixed public/private DNS,
credentials in URLs, compressed responses and oversized bodies are rejected.
GitHub API credentials are used only with `api.github.com`, never with submitted
websites. Requests ignore proxy environment variables.

Endpoint availability uses unsigned **GET**, accepting HTTP 200, 400, 401, 403 or 405. Authentication-required or POST-only endpoints may therefore pass without
exchanging comments. HTTP 404, redirects, rate limiting and server errors fail.
This verifies availability and discovery structure; it does not establish a
federation relationship or replace signed interoperability testing. All endpoint
checks use bounded responses and connection timeouts; the workflow has an
overall eight-minute limit.

## Maintainer setup in GitHub

Merge/push these files into the repository's **default branch**. Enable Issues
and GitHub Actions for the repository. In **Settings → Actions → General →
Workflow permissions**, enable **Allow GitHub Actions to create and approve pull
requests**. The workflow only uses the create capability; it never submits a PR
review or approval. Organization policies may also need to permit this setting.
See [GitHub's Actions permission documentation](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/enabling-features-for-your-repository/managing-github-actions-settings-for-a-repository).

The built-in `GITHUB_TOKEN` is sufficient. No personal access token or shared
verification secret is required. The registration job requests `contents: write`,
`issues: write` and `pull-requests: write`; validation CI is read-only. Registration
runs trusted default-branch code, never code from the applicant's branch. Issue
text is parsed as data and is never interpolated into shell commands.

Bot-created PRs may require a maintainer to select **Approve workflows to run**
before their checks execute. See [GitHub's workflow triggering documentation](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/trigger-a-workflow).
Require **Directory checks / verify** through branch protection or a ruleset, and
require a human PR review if the repository has multiple maintainers. Do not
enable automatic merging for directory registration branches. The workflow uses
the prefix `codex/directory/` exclusively for generated registration branches.

Before merging, review the applicant and exact domain, website identity, current
proof and discovery, expected versions, endpoint responses and generated table.
Re-run **Directory registration** using its **Run workflow** issue-number input
if verification is old, the form changed, or the PR conflicts with newer directory
entries. Regeneration reads both files from one current default-branch commit,
preserving other accepted entries. A concurrent issue edit invalidates the run.
The verification timestamp and source issue remain in the JSON record for review.

## Data and development

`websites.json` is the canonical source. Each entry contains `domain`, `name`,
`url`, `discovery_url`, `protocol_versions`, `supported_languages`, `verified_at` and `verification_issue`.
Entries are unique and sorted by domain. The README table includes a clickable
**Discovery endpoint** column pointing to the canonical discovery JSON URL.
The **Supported languages** column displays the declared base language codes or
**All languages (\*)**. Languages describe the integration's configured public
comment display; they are supplied by the domain owner, bound to domain proof,
and reviewed manually. They are not inferred from the website URL or discovery,
and do not change the protocol's advisory `supported_comment_languages` field or
allow a receiver to reject a signed operation solely because of its language.
Changing supported languages requires an updated directory request and proof.

The table is generated only between `ONCF-DIRECTORY` markers in the root README:

```sh
python scripts/participant_directory.py
python scripts/participant_directory.py --check
python -m unittest discover -s scripts/tests -v
```

Python 3.13 and its standard library are sufficient. Offline tests cover form
parsing, proof binding, discovery validation, SSRF protections, generated links,
updates/removals, stale requests, retry authorization and draft PR creation using
a simulated GitHub API. They never post issues, comments or PRs to a live repository.
Live Actions execution requires the default-branch deployment and repository
settings above.

See the [local verification report](VERIFICATION.md) for completed test results
and the distinction between local tests and live GitHub deployment.
