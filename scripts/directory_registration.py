"""Process a directory issue using trusted default-branch code and the GitHub API."""

from __future__ import annotations

import base64
import json
import os
import re
import sys
from urllib.error import HTTPError
from urllib.parse import quote, urlencode
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

from participant_directory import (
    ValidationError,
    challenge,
    json_document,
    parse_request,
    render,
    require,
    update_directory,
    verify_request,
)

MARKER = "<!-- oncf-directory-registration -->"
COMMAND = "/oncf-directory verify"


class APIError(RuntimeError):
    def __init__(self, status: int):
        self.status = status
        super().__init__(
            f"GitHub API returned HTTP {status}. Check Actions permissions and repository settings; no publication was approved."
        )


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class GitHub:
    def __init__(self, repository: str, token: str):
        require(
            re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repository) is not None,
            "Invalid repository name.",
        )
        require(bool(token), "GITHUB_TOKEN is required.")
        self.repository = repository
        self.token = token
        self.opener = build_opener(ProxyHandler({}), NoRedirect())

    def call(self, method: str, path: str, data=None):
        require(
            path == "" or (path.startswith("/") and not path.startswith("//")),
            "Invalid API path.",
        )
        body = json.dumps(data).encode() if data is not None else None
        request = Request(
            "https://api.github.com/repos/" + self.repository + path,
            data=body,
            method=method,
            headers={
                "Authorization": "Bearer " + self.token,
                "Accept": "application/vnd.github+json",
                "Content-Type": "application/json",
                "User-Agent": "ONCF-Directory-Registration/1.0",
                "X-GitHub-Api-Version": "2022-11-28",
            },
        )
        try:
            with self.opener.open(request, timeout=20) as response:
                raw = response.read(4 * 1024 * 1024 + 1)
                require(
                    len(raw) <= 4 * 1024 * 1024,
                    "GitHub response exceeds the processing limit.",
                )
                return json.loads(raw) if raw else None
        except HTTPError as error:
            raise APIError(error.code) from None

    def comment(self, number: int, body: str):
        comments = self.call("GET", f"/issues/{number}/comments?per_page=100")
        own = next(
            (
                comment
                for comment in comments
                if comment.get("user", {}).get("login") == "github-actions[bot]"
                and comment.get("body", "").startswith(MARKER)
            ),
            None,
        )
        if own:
            return self.call(
                "PATCH", "/issues/comments/" + str(own["id"]), {"body": body}
            )
        return self.call("POST", f"/issues/{number}/comments", {"body": body})

    def read(self, path: str, ref: str) -> str:
        result = self.call("GET", "/contents/" + path + "?" + urlencode({"ref": ref}))
        require(
            result.get("encoding") == "base64", "Unexpected repository file encoding."
        )
        return base64.b64decode(result["content"]).decode("utf-8")


def instructions(repository: str, issue: dict, request: dict) -> str:
    proof = challenge(repository, issue, request)
    return (
        MARKER + "\n## Domain verification\n\n"
        "Publish the following exact JSON at:\n\n"
        "`https://"
        + request["domain"]
        + "/.well-known/oncf-directory-verification.json`\n\n"
        "```json\n" + json.dumps(proof, indent=2) + "\n```\n\n"
        "Return HTTP 200 with `Content-Type: application/json`, a valid public TLS certificate and no redirects. "
        "This public challenge is bound to this issue, its creator and the complete current form. "
        "Editing any field changes the required proof. It is not a private key or GitHub credential.\n\n"
        "After publishing, the issue author or a repository maintainer can comment `"
        + COMMAND
        + "` to retry. "
        "Keep the file available until review is complete. All submitted information is public. "
        "Successful validation creates a **draft pull request**; a maintainer must review and merge it. "
        "Directory inclusion does not authorize federation or certify protocol conformance.\n\n"
    )


def close_pending(api: GitHub, pull: dict | None) -> None:
    if pull and pull["state"] == "open" and not pull.get("merged_at"):
        api.call("PATCH", "/pulls/" + str(pull["number"]), {"state": "closed"})
        pull["state"] = "closed"


def create_pull(
    api: GitHub, issue: dict, request: dict, entry: dict | None, pull: dict | None
) -> dict:
    number = issue["number"]
    branch = f"codex/directory/issue-{number}"
    repository = api.call("GET", "")
    base = repository["default_branch"]
    head = api.call("GET", "/git/ref/heads/" + quote(base, safe=""))["object"]["sha"]
    data = json_document(api.read("directory/websites.json", head).encode())
    updated = update_directory(data, request, entry)
    readme = api.read("README.md", head)
    files = {
        "directory/websites.json": json.dumps(updated, indent=2, ensure_ascii=False)
        + "\n",
        "README.md": render(readme, updated),
    }
    commit = api.call("GET", "/git/commits/" + head)
    tree = []
    for path, content in files.items():
        blob = api.call("POST", "/git/blobs", {"content": content, "encoding": "utf-8"})
        tree.append(
            {"path": path, "mode": "100644", "type": "blob", "sha": blob["sha"]}
        )
    tree_sha = api.call(
        "POST", "/git/trees", {"base_tree": commit["tree"]["sha"], "tree": tree}
    )["sha"]
    action = "Remove" if entry is None else "Register or update"
    new_commit = api.call(
        "POST",
        "/git/commits",
        {
            "message": action + " directory website " + request["domain"],
            "tree": tree_sha,
            "parents": [head],
        },
    )["sha"]
    # Re-read current issue immediately before any branch write. Never publish
    # validation results for an edited or closed request.
    current = api.call("GET", f"/issues/{number}")
    require(
        current["state"] == "open"
        and current["body"] == issue["body"]
        and current["updated_at"] == issue["updated_at"],
        "The issue changed during validation. Retry using the current form.",
    )
    try:
        api.call("GET", "/git/ref/heads/" + branch)
    except APIError as error:
        if error.status != 404:
            raise
        api.call(
            "POST", "/git/refs", {"ref": "refs/heads/" + branch, "sha": new_commit}
        )
    else:
        # This namespace is reserved for this workflow. No default branch write.
        api.call(
            "PATCH", "/git/refs/heads/" + branch, {"sha": new_commit, "force": True}
        )
    title = action + " directory website: " + request["domain"]
    body = (
        "Closes #" + str(number) + "\n\n"
        "Domain control was verified through the issue-bound HTTPS challenge. "
        + (
            "Discovery structure, supported ONCF version and public HTTPS endpoint availability were checked.\n\n"
            if entry
            else "The domain owner requested removal.\n\n"
        )
        + "A maintainer must review the website, request and generated directory changes, mark this draft ready, and merge manually. "
        "No automatic approval or merge is performed. Directory inclusion grants no federation authorization or conformance certification.\n\n"
        "Re-run verification after the form or default branch changes. Bot-created workflow runs may require approval in GitHub before checks execute."
    )
    if pull:
        result = api.call(
            "PATCH",
            "/pulls/" + str(pull["number"]),
            {"title": title, "body": body, "state": "open", "base": base},
        )
    else:
        result = api.call(
            "POST",
            "/pulls",
            {
                "title": title,
                "body": body,
                "head": branch,
                "base": base,
                "draft": True,
                "maintainer_can_modify": True,
            },
        )
    # An edit racing with branch/PR creation must invalidate the pending PR.
    current = api.call("GET", f"/issues/{number}")
    if current["state"] != "open" or current["body"] != issue["body"]:
        close_pending(api, result)
        raise ValidationError(
            "The issue changed during publication. The pending PR was closed; retry verification."
        )
    return result


def process(
    api: GitHub, number: int, event_name: str, event: dict, transport=None
) -> str:
    issue = api.call("GET", f"/issues/{number}")
    if "pull_request" in issue:
        return "Ignored pull request comment."
    if event_name == "issue_comment":
        comment = event["comment"]
        if comment.get("body", "").strip() != COMMAND:
            return "Ignored unrelated comment."
        user = comment["user"]
        if user["id"] != issue["user"]["id"]:
            permission = api.call(
                "GET", "/collaborators/" + quote(user["login"], safe="") + "/permission"
            )["permission"]
            if permission not in ("admin", "maintain", "write"):
                return "Only the issue author or a maintainer may retry verification."
    branch = f"codex/directory/issue-{number}"
    pulls = api.call(
        "GET",
        "/pulls?"
        + urlencode(
            {
                "state": "all",
                "head": api.repository.split("/")[0] + ":" + branch,
                "per_page": 100,
            }
        ),
    )
    pull = pulls[0] if pulls else None
    form_body = issue.get("body") or ""
    looks_like_form = all(
        "### " + field in form_body
        for field in (
            "Request type",
            "Website name",
            "Domain",
            "Website URL",
            "Supported languages",
            "Consent",
        )
    )
    if (
        not issue.get("title", "").startswith("[Directory]")
        and not looks_like_form
        and pull is None
    ):
        return "Ignored unrelated issue."
    if issue["state"] != "open":
        close_pending(api, pull)
        return "Closed any pending directory PR for the closed issue."
    if pull and pull.get("merged_at"):
        return "This request has already been merged. Open a new issue for subsequent changes."
    # Invalidate the previous proposal before network work. Even a process crash
    # or the job's overall timeout must not leave an old PR open for a changed form.
    close_pending(api, pull)
    instructions_body = MARKER + "\n"
    try:
        request = parse_request(issue["body"])
        instructions_body = instructions(api.repository, issue, request)
        api.comment(number, instructions_body + "Validation is running.\n")
        # Comments update issue.updated_at on GitHub. Capture the authoritative
        # version after our own comment, while still comparing the form body.
        current = api.call("GET", f"/issues/{number}")
        require(
            current["state"] == "open" and current["body"] == issue["body"],
            "The form changed. Retry verification.",
        )
        issue = current
        entry = verify_request(api.repository, issue, request, transport)
        pull = create_pull(api, issue, request, entry, pull)
        api.comment(
            number,
            instructions_body
            + "**Validation passed.** Review the pull request: "
            + pull["html_url"]
            + ". Publication requires a maintainer to merge it.\n",
        )
        return "Directory validation passed; a pull request awaits manual review."
    except ValidationError as error:
        close_pending(api, pull)
        api.comment(
            number,
            instructions_body
            + "**Validation has not passed.** "
            + str(error)
            + "\n\nNo website has been published. Any previous pending PR for this issue was closed. Correct the form or endpoint, then retry.\n",
        )
        return (
            "Directory validation did not pass; instructions were posted on the issue."
        )
    except APIError:
        close_pending(api, pull)
        api.comment(
            number,
            instructions_body
            + "**Repository automation could not prepare the PR.** A maintainer must check GitHub Actions permissions, including permission to create pull requests, then re-run verification. No website has been published.\n",
        )
        raise


def main():
    event_name = os.environ["GITHUB_EVENT_NAME"]
    with open(os.environ["GITHUB_EVENT_PATH"], encoding="utf-8") as handle:
        event = json.load(handle)
    value = (
        str(event.get("inputs", {}).get("issue_number", ""))
        if event_name == "workflow_dispatch"
        else str(event["issue"]["number"])
    )
    require(
        re.fullmatch(r"[1-9][0-9]{0,9}", value) is not None, "Invalid issue number."
    )
    api = GitHub(os.environ["GITHUB_REPOSITORY"], os.environ["GITHUB_TOKEN"])
    print(process(api, int(value), event_name, event))


if __name__ == "__main__":
    try:
        main()
    except (ValidationError, APIError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
