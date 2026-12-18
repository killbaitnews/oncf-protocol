"""Offline regression tests for untrusted submissions and the complete PR flow."""

import base64
import copy
import json
import socket
import ssl
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import directory_registration as registration
import participant_directory as directory

REPOSITORY = "rafapedroche/oncf-protocol"
EMPTY = {"schema_version": 1, "websites": []}
README = "Before\n" + directory.START + "\n" + directory.END + "\nAfter\n"


def form(
    action="Add or update website",
    name="Example News",
    domain="news.example.com",
    url="https://news.example.com/",
    languages="en",
):
    values = [
        action,
        name,
        domain,
        url,
        languages,
        "- [X] I control this domain and consent to publishing this website in the directory.",
    ]
    return "\n\n".join(
        "### " + key + "\n\n" + value for key, value in zip(directory.FIELDS, values)
    )


def issue():
    return {
        "id": 12345,
        "number": 17,
        "title": "[Directory] Website registration",
        "body": form(),
        "state": "open",
        "updated_at": "2026-12-16T12:00:00Z",
        "user": {"id": 123, "login": "website-owner"},
    }


def document():
    return {
        "protocol": "ONCF",
        "domain": "news.example.com",
        "protocol_versions": [directory.VERSION],
        "updated_at": "2026-12-16T12:00:00Z",
        "supports_automatic_federation": True,
        "capabilities": {
            key: key != "links_to_original_author_profile"
            for key in directory.CAPABILITIES
        },
        "public_keys": [
            {
                "key_id": "active-1",
                "algorithm": "Ed25519",
                "status": "active",
                "public_key": base64.urlsafe_b64encode(bytes(range(32)))
                .decode()
                .rstrip("="),
                "created_at": "2026-12-16T12:00:00Z",
            }
        ],
        "endpoints": {
            key: "https://news.example.com/oncf/v1/" + key
            for key in directory.ENDPOINTS + ("federation_requests",)
        },
    }


class Transport:
    def __init__(self, source=None):
        self.issue = source or issue()
        self.proof = directory.challenge(
            REPOSITORY, self.issue, directory.parse_request(self.issue["body"])
        )
        self.document = document()
        self.urls = []
        self.status = 405

    def json(self, url, limit=1024 * 1024):
        self.urls.append(url)
        return copy.deepcopy(
            self.proof if "verification.json" in url else self.document
        )

    def get(self, url, limit):
        self.urls.append(url)
        return self.status, "application/json", b"{}"


class FakeGitHub:
    repository = REPOSITORY

    def __init__(self):
        self.issue = issue()
        self.data = copy.deepcopy(EMPTY)
        self.readme = README
        self.pull = None
        self.calls = []
        self.comments = []
        self.blobs = {}
        self.branch = False
        self.permission = "read"
        self.fail_pr = False
        self.change_during_read = False
        self.touch_during_read = False

    def call(self, method, path, data=None):
        self.calls.append((method, path, copy.deepcopy(data)))
        if method == "GET" and path == "/issues/17":
            return copy.deepcopy(self.issue)
        if method == "GET" and path.startswith("/collaborators/"):
            return {"permission": self.permission}
        if method == "GET" and path.startswith("/pulls?"):
            return [copy.deepcopy(self.pull)] if self.pull else []
        if method == "GET" and path == "":
            return {"default_branch": "main"}
        if method == "GET" and path.startswith("/git/ref/heads/"):
            if "codex/" in path and not self.branch:
                raise registration.APIError(404)
            return {"object": {"sha": "base-commit"}}
        if method == "GET" and path == "/git/commits/base-commit":
            return {"tree": {"sha": "base-tree"}}
        if method == "POST" and path == "/git/blobs":
            sha = "blob-" + str(len(self.blobs))
            self.blobs[sha] = data["content"]
            return {"sha": sha}
        if method == "POST" and path == "/git/trees":
            return {"sha": "new-tree"}
        if method == "POST" and path == "/git/commits":
            return {"sha": "new-commit"}
        if method == "POST" and path == "/git/refs":
            self.branch = True
            return {}
        if method == "PATCH" and path.startswith("/git/refs/heads/codex/"):
            return {}
        if path == "/pulls" and method == "POST":
            if self.fail_pr:
                raise registration.APIError(403)
            self.pull = {
                "number": 27,
                "state": "open",
                "draft": data["draft"],
                "html_url": "https://github.com/" + REPOSITORY + "/pull/27",
                "merged_at": None,
            }
            return copy.deepcopy(self.pull)
        if method == "PATCH" and path == "/pulls/27":
            self.pull.update(data)
            return copy.deepcopy(self.pull)
        raise AssertionError((method, path, data))

    def read(self, path, ref):
        if self.change_during_read:
            self.issue["body"] = form(name="Changed during validation")
        if self.touch_during_read:
            self.issue["updated_at"] = "2026-12-16T12:00:59Z"
        return (
            json.dumps(self.data) if path == "directory/websites.json" else self.readme
        )

    def comment(self, number, body):
        self.comments.append(body)
        # GitHub comments can advance updated_at independently of form edits.
        self.issue["updated_at"] = f"2026-12-16T12:00:{len(self.comments):02d}Z"


class SubmissionTests(unittest.TestCase):
    def test_supported_languages_are_normalized_and_all_has_a_single_marker(self):
        self.assertEqual(
            directory.parse_request(form(languages="es, EN, es"))[
                "supported_languages"
            ],
            ["en", "es"],
        )
        self.assertEqual(
            directory.parse_request(form(languages="*"))["supported_languages"], ["*"]
        )
        self.assertEqual(
            directory.parse_request(form(languages="und"))["supported_languages"],
            ["und"],
        )

    def test_supported_languages_reject_regions_scripts_empty_values_and_injection(
        self,
    ):
        for value in [
            "",
            "es-ES",
            "es_MX",
            "zh-Hant",
            "*, es",
            "en,",
            "<script>",
            "en | bad",
            "a",
            "123",
        ]:
            with (
                self.subTest(value=value),
                self.assertRaises(directory.ValidationError),
            ):
                directory.parse_request(form(languages=value))

    def test_language_changes_invalidate_the_domain_proof(self):
        source = issue()
        transport = Transport(source)
        source["body"] = form(languages="es")
        with self.assertRaises(directory.ValidationError):
            directory.verify_request(
                REPOSITORY, source, directory.parse_request(source["body"]), transport
            )

    def test_valid_form_normalizes_domain_and_keeps_public_fields(self):
        request = directory.parse_request(form(domain="NEWS.EXAMPLE.COM"))
        self.assertEqual(request["domain"], "news.example.com")
        self.assertEqual(
            set(request), {"action", "name", "domain", "url", "supported_languages"}
        )

    def test_duplicate_missing_or_injected_fields_are_rejected(self):
        for body in [
            form() + "\n### Domain\nother.example.com",
            form().replace("### Consent", "### Other"),
            form(name="Name\n### Injected\nbad"),
        ]:
            with self.subTest(body=body), self.assertRaises(directory.ValidationError):
                directory.parse_request(body)

    def test_consent_is_required(self):
        with self.assertRaises(directory.ValidationError):
            directory.parse_request(form().replace("[X]", "[ ]"))

    def test_urls_cannot_inject_markdown_or_credentials(self):
        for url in [
            "http://news.example.com",
            "https://evil.example/",
            "https://user:pass@news.example.com",
            "https://news.example.com:8443",
            "https://news.example.com/#fragment",
            "https://news.example.com/) [click](https://evil.example)",
            "https://news.example.com/\r\nInjected: yes",
            "https://127.0.0.1/",
            "https://[::1]/",
            "https://news.example.com\\@evil.example/",
        ]:
            with self.subTest(url=url), self.assertRaises(directory.ValidationError):
                directory.parse_request(form(url=url))

    def test_domains_require_dns_names(self):
        for domain in [
            "localhost",
            "127.0.0.1",
            "example.com.",
            "https://example.com",
            "example.com:443",
            "*.example.com",
            "-bad.example.com",
            "example..com",
            "éxample.com",
        ]:
            with (
                self.subTest(domain=domain),
                self.assertRaises(directory.ValidationError),
            ):
                directory.domain_name(domain)

    def test_challenge_is_bound_to_issue_creator_domain_and_every_form_field(self):
        original = issue()
        request = directory.parse_request(original["body"])
        token = directory.challenge(REPOSITORY, original, request)["token"]
        for candidate in [
            dict(request, name="Different"),
            dict(request, action="Remove website"),
            dict(request, domain="other.example.com"),
            dict(request, url=request["url"] + "news"),
            dict(request, supported_languages=["es"]),
        ]:
            self.assertNotEqual(
                token, directory.challenge(REPOSITORY, original, candidate)["token"]
            )
        modified = copy.deepcopy(original)
        modified["user"]["id"] += 1
        self.assertNotEqual(
            token, directory.challenge(REPOSITORY, modified, request)["token"]
        )
        modified = copy.deepcopy(original)
        modified["id"] += 1
        self.assertNotEqual(
            token, directory.challenge(REPOSITORY, modified, request)["token"]
        )

    def test_successful_validation_checks_all_endpoints(self):
        source = issue()
        transport = Transport(source)
        entry = directory.verify_request(
            REPOSITORY, source, directory.parse_request(source["body"]), transport
        )
        self.assertEqual(
            entry["discovery_url"], "https://news.example.com/.well-known/oncf.json"
        )
        self.assertEqual(len(transport.urls), 10)

    def test_wrong_proof_prevents_discovery_and_endpoint_requests(self):
        source = issue()
        transport = Transport(source)
        transport.proof["token"] = "wrong"
        with self.assertRaises(directory.ValidationError):
            directory.verify_request(
                REPOSITORY, source, directory.parse_request(source["body"]), transport
            )
        self.assertEqual(len(transport.urls), 1)

    def test_removal_requires_control_but_not_working_federation(self):
        source = issue()
        source["body"] = form(action="Remove website")
        transport = Transport(source)
        self.assertIsNone(
            directory.verify_request(
                REPOSITORY, source, directory.parse_request(source["body"]), transport
            )
        )
        self.assertEqual(len(transport.urls), 1)

    def test_discovery_accepts_fractional_utc_timestamps(self):
        discovery = document()
        discovery["updated_at"] = "2026-12-18T10:47:10.299487644Z"
        discovery["public_keys"][0]["created_at"] = "2026-12-18T08:40:00.064895361Z"
        self.assertEqual(
            directory.validate_discovery(discovery, "news.example.com"),
            [directory.VERSION],
        )
        with self.assertRaises(directory.ValidationError):
            directory.timestamp(discovery["updated_at"])
        for invalid in ("2026-02-29T10:47:10.1Z", "2026-12-18T10:47:10.1+00:00"):
            discovery["updated_at"] = invalid
            with self.subTest(value=invalid), self.assertRaises(directory.ValidationError):
                directory.validate_discovery(discovery, "news.example.com")

    def test_invalid_discovery_fields_are_rejected(self):
        mutations = [
            lambda d: d.update(domain="other.example.com"),
            lambda d: d.update(protocol_versions=["old"]),
            lambda d: d.update(updated_at="yesterday"),
            lambda d: d.update(supports_automatic_federation="true"),
            lambda d: d["capabilities"].update(supports_deletions=False),
            lambda d: d["capabilities"].update(supports_edits=1),
            lambda d: d["public_keys"][0].update(public_key="bad"),
            lambda d: d["public_keys"][0].update(status="revoked"),
            lambda d: d["public_keys"].append(copy.deepcopy(d["public_keys"][0])),
            lambda d: d["endpoints"].pop("updates"),
            lambda d: d["endpoints"].update(updates="http://news.example.com/update"),
        ]
        for mutate in mutations:
            invalid = document()
            mutate(invalid)
            with (
                self.subTest(document=invalid),
                self.assertRaises(directory.ValidationError),
            ):
                directory.validate_discovery(invalid, "news.example.com")

    def test_unavailable_or_redirected_endpoints_fail(self):
        for status in [301, 302, 404, 429, 500, 503]:
            transport = Transport()
            transport.status = status
            with (
                self.subTest(status=status),
                self.assertRaises(directory.ValidationError),
            ):
                directory.verify_request(
                    REPOSITORY, issue(), directory.parse_request(form()), transport
                )

    def test_json_duplicate_keys_invalid_encoding_and_nonfinite_numbers_fail(self):
        for raw in [b'{"a":1,"a":2}', b'{"a":NaN}', b"[]", b"\xff", b"not json"]:
            with self.subTest(raw=raw), self.assertRaises(directory.ValidationError):
                directory.json_document(raw)


class HTTPTests(unittest.TestCase):
    @patch.object(directory.socket, "create_connection")
    def test_pinned_connection_keeps_tls_certificate_and_hostname_verification(
        self, connect
    ):
        connection = directory.PinnedHTTPS("news.example.com", "8.8.8.8")
        self.assertEqual(connection._context.verify_mode, ssl.CERT_REQUIRED)
        self.assertTrue(connection._context.check_hostname)
        with patch.object(connection._context, "wrap_socket") as wrap:
            connection.connect()
            connect.assert_called_once_with(("8.8.8.8", 443), 8)
            wrap.assert_called_once_with(
                connect.return_value, server_hostname="news.example.com"
            )

    def test_nonpublic_transition_and_multicast_addresses_are_rejected(self):
        for address in [
            "127.0.0.1",
            "10.0.0.1",
            "172.16.0.1",
            "192.168.1.1",
            "169.254.169.254",
            "100.64.0.1",
            "192.0.0.1",
            "192.0.2.1",
            "224.0.0.1",
            "::1",
            "::ffff:8.8.8.8",
            "fc00::1",
            "fe80::1",
            "2001:db8::1",
            "2002:808:808::1",
            "64:ff9b::808:808",
            "ff02::1",
        ]:
            with self.subTest(address=address):
                self.assertFalse(directory.public_address(address))
        for address in ["8.8.8.8", "2606:4700:4700::1111"]:
            self.assertTrue(directory.public_address(address))

    @patch.object(directory, "PinnedHTTPS", autospec=True)
    @patch.object(directory.socket, "getaddrinfo")
    def test_mixed_public_private_dns_fails_before_connect(self, resolve, connection):
        resolve.return_value = [
            (socket.AF_INET, socket.SOCK_STREAM, 6, "", (ip, 443))
            for ip in ["8.8.8.8", "127.0.0.1"]
        ]
        with self.assertRaises(directory.ValidationError):
            directory.PublicHTTPS().get("https://news.example.com/")
        connection.assert_not_called()

    @patch.object(directory, "PinnedHTTPS", autospec=True)
    @patch.object(directory.socket, "getaddrinfo")
    def test_public_dns_is_pinned_and_request_has_no_secrets(self, resolve, connection):
        resolve.return_value = [
            (socket.AF_INET, socket.SOCK_STREAM, 6, "", ("8.8.8.8", 443))
        ]
        instance = connection.return_value
        response = instance.getresponse.return_value
        response.status = 200
        response.getheader.side_effect = lambda name, default="": {
            "Content-Type": "application/json",
            "Content-Encoding": "identity",
        }.get(name, default)
        response.read.return_value = b"{}"
        self.assertEqual(
            directory.PublicHTTPS().json(
                "https://news.example.com/.well-known/oncf.json"
            ),
            {},
        )
        connection.assert_called_once_with("news.example.com", "8.8.8.8")
        method, path = instance.request.call_args.args
        self.assertEqual((method, path), ("GET", "/.well-known/oncf.json"))
        self.assertNotIn("Authorization", instance.request.call_args.kwargs["headers"])
        instance.close.assert_called_once_with()

    @patch.object(directory, "PinnedHTTPS", autospec=True)
    @patch.object(directory.socket, "getaddrinfo")
    def test_redirects_content_types_compression_and_limits(self, resolve, connection):
        resolve.return_value = [
            (socket.AF_INET, socket.SOCK_STREAM, 6, "", ("8.8.8.8", 443))
        ]
        response = connection.return_value.getresponse.return_value
        for status, content_type, encoding, raw in [
            (302, "application/json", "identity", b"{}"),
            (200, "text/html", "identity", b"{}"),
            (200, "application/json", "gzip", b"{}"),
            (200, "application/json", "identity", b"x" * 101),
        ]:
            response.status = status
            response.read.return_value = raw
            response.getheader.side_effect = (
                lambda name, default="", content_type=content_type, encoding=encoding: {
                    "Content-Type": content_type,
                    "Content-Encoding": encoding,
                }.get(name, default)
            )
            with (
                self.subTest(status=status, encoding=encoding),
                self.assertRaises(directory.ValidationError),
            ):
                directory.PublicHTTPS().json("https://news.example.com/", 100)
        self.assertEqual(connection.return_value.close.call_count, 4)


class DirectoryTests(unittest.TestCase):
    def test_language_column_displays_codes_and_all_languages_without_losing_discovery(
        self,
    ):
        request = directory.parse_request(form())
        for codes, expected in [(["en", "es"], "en, es"), (["*"], "All languages (*)")]:
            entry = self.entry()
            entry["supported_languages"] = codes
            data = directory.update_directory(EMPTY, request, entry)
            table = directory.render(README, data)
            self.assertIn("| Supported languages | Discovery endpoint |", table)
            self.assertIn(
                "| "
                + expected
                + " | [Discovery JSON](https://news.example.com/.well-known/oncf.json)",
                table,
            )

    def test_language_data_is_required_and_cannot_mix_wildcards_or_variants(self):
        for codes in [[], ["*", "es"], ["es-ES"], ["es", "en"], ["es", "es"], "es"]:
            entry = self.entry()
            entry["supported_languages"] = codes
            with (
                self.subTest(codes=codes),
                self.assertRaises(directory.ValidationError),
            ):
                directory.validate_directory({"schema_version": 1, "websites": [entry]})
        entry = self.entry()
        del entry["supported_languages"]
        with self.assertRaises(directory.ValidationError):
            directory.validate_directory({"schema_version": 1, "websites": [entry]})

    def entry(self):
        return directory.verify_request(
            REPOSITORY, issue(), directory.parse_request(form()), Transport()
        )

    def test_rendered_table_contains_discovery_hyperlink_and_escapes_name(self):
        entry = self.entry()
        entry["name"] = "News | [fake](link) <img>"
        data = directory.update_directory(EMPTY, directory.parse_request(form()), entry)
        readme = directory.render(README, data)
        self.assertIn(
            "[Discovery JSON](https://news.example.com/.well-known/oncf.json)", readme
        )
        self.assertIn(r"News \| \[fake\]\(link\) \<img\>", readme)
        self.assertTrue(readme.startswith("Before\n") and readme.endswith("\nAfter\n"))
        self.assertEqual(readme, directory.render(readme, data))

    def test_update_does_not_duplicate_domain_and_removal_restores_empty_table(self):
        request = directory.parse_request(form())
        data = directory.update_directory(EMPTY, request, self.entry())
        entry = self.entry()
        entry["name"] = "New name"
        updated = directory.update_directory(data, request, entry)
        self.assertEqual(len(updated["websites"]), 1)
        self.assertEqual(updated["websites"][0]["name"], "New name")
        self.assertEqual(directory.update_directory(updated, request, None), EMPTY)
        with self.assertRaises(directory.ValidationError):
            directory.update_directory(EMPTY, request, None)

    def test_duplicate_domains_bad_discovery_link_and_markers_are_rejected(self):
        entry = self.entry()
        with self.assertRaises(directory.ValidationError):
            directory.validate_directory(
                {"schema_version": 1, "websites": [entry, entry]}
            )
        entry["discovery_url"] = "https://evil.example/.well-known/oncf.json"
        with self.assertRaises(directory.ValidationError):
            directory.validate_directory({"schema_version": 1, "websites": [entry]})
        for invalid in [
            "no markers",
            README + directory.START,
            directory.END + directory.START,
        ]:
            with (
                self.subTest(readme=invalid),
                self.assertRaises(directory.ValidationError),
            ):
                directory.render(invalid, EMPTY)


class WorkflowTests(unittest.TestCase):
    def test_verified_request_carries_declared_language_codes_into_both_pr_files(self):
        api = FakeGitHub()
        api.issue["body"] = form(languages="es, en")
        registration.process(api, 17, "issues", {}, Transport(api.issue))
        generated = next(
            json.loads(value) for value in api.blobs.values() if value.startswith("{")
        )
        self.assertEqual(generated["websites"][0]["supported_languages"], ["en", "es"])
        generated_readme = next(
            value for value in api.blobs.values() if value.startswith("Before")
        )
        self.assertIn("| en, es | [Discovery JSON]", generated_readme)

    def test_registration_form_does_not_depend_on_an_unchanged_issue_title(self):
        api = FakeGitHub()
        api.issue["title"] = "Please register Example News"
        registration.process(api, 17, "issues", {}, Transport())
        self.assertIsNotNone(api.pull)

    def test_network_crash_invalidates_previous_pr_before_validation(self):
        api = FakeGitHub()
        api.pull = {"number": 27, "state": "open", "merged_at": None}
        transport = Transport()
        with (
            patch.object(
                transport, "json", side_effect=RuntimeError("Simulated process failure")
            ),
            self.assertRaises(RuntimeError),
        ):
            registration.process(api, 17, "issues", {}, transport)
        self.assertEqual(api.pull["state"], "closed")

    def test_refresh_preserves_other_previously_accepted_websites(self):
        api = FakeGitHub()
        prior = DirectoryTests().entry()
        prior.update(
            domain="already.example.com",
            url="https://already.example.com/",
            discovery_url="https://already.example.com/.well-known/oncf.json",
        )
        api.data = directory.update_directory(
            EMPTY, directory.parse_request(form()), prior
        )
        registration.process(api, 17, "issues", {}, Transport())
        generated = next(
            json.loads(value) for value in api.blobs.values() if value.startswith("{")
        )
        self.assertEqual(
            [entry["domain"] for entry in generated["websites"]],
            ["already.example.com", "news.example.com"],
        )

    def test_complete_registration_creates_draft_on_reserved_branch_only(self):
        api = FakeGitHub()
        result = registration.process(api, 17, "issues", {}, Transport(api.issue))
        self.assertIn("manual review", result)
        self.assertTrue(api.pull["draft"])
        tree = next(
            data
            for method, path, data in api.calls
            if method == "POST" and path == "/git/trees"
        )
        self.assertEqual(
            {item["path"] for item in tree["tree"]},
            {"README.md", "directory/websites.json"},
        )
        self.assertIn("Discovery JSON", api.blobs[tree["tree"][1]["sha"]])
        refs = [
            (path, data)
            for method, path, data in api.calls
            if method in ("POST", "PATCH") and "/git/ref" in path
        ]
        self.assertEqual(
            refs,
            [
                (
                    "/git/refs",
                    {"ref": "refs/heads/codex/directory/issue-17", "sha": "new-commit"},
                )
            ],
        )
        self.assertFalse(any("/merge" in path for _, path, _ in api.calls))
        self.assertIn("Validation passed", api.comments[-1])

    def test_failed_proof_closes_old_pr_and_never_writes_branch(self):
        api = FakeGitHub()
        api.pull = {"number": 27, "state": "open", "merged_at": None}
        transport = Transport()
        transport.proof["token"] = "wrong"
        registration.process(api, 17, "issues", {}, transport)
        self.assertEqual(api.pull["state"], "closed")
        self.assertFalse(any(path.startswith("/git/") for _, path, _ in api.calls))
        self.assertIn("Validation has not passed", api.comments[-1])

    def test_invalid_edited_form_invalidates_old_pr(self):
        api = FakeGitHub()
        api.pull = {"number": 27, "state": "open", "merged_at": None}
        api.issue["body"] = "invalid"
        registration.process(api, 17, "issues", {}, Transport())
        self.assertEqual(api.pull["state"], "closed")

    def test_retry_updates_existing_branch_and_pr_without_duplicate(self):
        api = FakeGitHub()
        registration.process(api, 17, "issues", {}, Transport())
        registration.process(api, 17, "issues", {}, Transport())
        self.assertEqual(
            sum(method == "POST" and path == "/pulls" for method, path, _ in api.calls),
            1,
        )
        self.assertTrue(
            any(
                method == "PATCH" and path == "/git/refs/heads/codex/directory/issue-17"
                for method, path, _ in api.calls
            )
        )

    def test_unrelated_issue_activity_during_validation_keeps_the_proposal(self):
        api = FakeGitHub()
        api.touch_during_read = True
        result = registration.process(api, 17, "issues", {}, Transport())

        self.assertIn("manual review", result)
        self.assertEqual(api.pull["state"], "open")
        self.assertTrue(api.pull["draft"])

    def test_issue_edits_during_validation_prevent_branch_write(self):
        api = FakeGitHub()
        api.change_during_read = True
        registration.process(api, 17, "issues", {}, Transport())
        self.assertFalse(
            any(
                path.startswith("/git/refs") and method in ("POST", "PATCH")
                for method, path, _ in api.calls
            )
        )

    def test_unrelated_users_cannot_trigger_retry(self):
        api = FakeGitHub()
        result = registration.process(
            api,
            17,
            "issue_comment",
            {
                "comment": {
                    "body": registration.COMMAND,
                    "user": {"id": 999, "login": "outsider"},
                }
            },
            Transport(),
        )
        self.assertIn("Only the issue author", result)
        self.assertFalse(api.comments)

    def test_author_and_maintainer_retry_are_allowed(self):
        for actor, permission in [
            (issue()["user"], "read"),
            ({"id": 999, "login": "maintainer"}, "write"),
        ]:
            api = FakeGitHub()
            api.permission = permission
            registration.process(
                api,
                17,
                "issue_comment",
                {"comment": {"body": registration.COMMAND, "user": actor}},
                Transport(),
            )
            self.assertIsNotNone(api.pull)

    def test_closed_issue_closes_pending_pr(self):
        api = FakeGitHub()
        api.issue["state"] = "closed"
        api.pull = {"number": 27, "state": "open", "merged_at": None}
        registration.process(api, 17, "issues", {}, Transport())
        self.assertEqual(api.pull["state"], "closed")
        self.assertFalse(api.comments)

    def test_merged_request_is_not_reused(self):
        api = FakeGitHub()
        api.pull = {
            "number": 27,
            "state": "closed",
            "merged_at": "2026-12-16T13:00:00Z",
        }
        self.assertIn(
            "already been merged",
            registration.process(api, 17, "issues", {}, Transport()),
        )
        self.assertFalse(api.comments)

    def test_repository_permission_failure_is_reported_without_publishing(self):
        api = FakeGitHub()
        api.fail_pr = True
        with self.assertRaises(registration.APIError):
            registration.process(api, 17, "issues", {}, Transport())
        self.assertIsNone(api.pull)
        self.assertIn("Actions permissions", api.comments[-1])

    def test_removal_creates_reviewable_pr_without_discovery(self):
        api = FakeGitHub()
        api.issue["body"] = form(action="Remove website")
        api.data = directory.update_directory(
            EMPTY, directory.parse_request(form()), DirectoryTests().entry()
        )
        transport = Transport(api.issue)
        registration.process(api, 17, "issues", {}, transport)
        self.assertEqual(len(transport.urls), 1)
        self.assertTrue(api.pull["draft"])
        data = next(
            json.loads(value) for value in api.blobs.values() if value.startswith("{")
        )
        self.assertEqual(data, EMPTY)


if __name__ == "__main__":
    unittest.main()
