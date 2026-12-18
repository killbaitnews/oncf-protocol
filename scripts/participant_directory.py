"""Directory data, domain verification, safe HTTPS validation and Markdown rendering."""

from __future__ import annotations

import argparse
import base64
import datetime as dt
import hashlib
import http.client
import ipaddress
import json
import re
import socket
import ssl
from contextlib import closing
from pathlib import Path
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[1]
VERSION = "1.0.0-draft.3"
START = "<!-- ONCF-DIRECTORY:START -->"
END = "<!-- ONCF-DIRECTORY:END -->"
FIELDS = (
    "Request type",
    "Website name",
    "Domain",
    "Website URL",
    "Supported languages",
    "Consent",
)
CAPABILITIES = (
    "supports_new_comments",
    "supports_deletions",
    "supports_edits",
    "supports_vote_updates",
    "supports_images",
    "supports_videos",
    "supports_links",
    "links_to_original_comment",
    "links_to_original_website",
    "links_to_original_author_profile",
)
ENDPOINTS = (
    "federation",
    "health",
    "updates",
    "deletions",
    "skips",
    "control",
    "batch",
)
ENTRY_FIELDS = {
    "domain",
    "name",
    "url",
    "discovery_url",
    "protocol_versions",
    "supported_languages",
    "verified_at",
    "verification_issue",
}


class ValidationError(ValueError):
    """An applicant can correct this validation error and retry."""


def require(condition: bool, message: str) -> None:
    if not condition:
        raise ValidationError(message)


def domain_name(value: str) -> str:
    require(isinstance(value, str), "Domain must be text.")
    domain = value.strip().lower()
    labels = domain.split(".")
    require(
        len(domain) <= 253
        and len(labels) >= 2
        and all(
            re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", label)
            for label in labels
        )
        and not labels[-1].isdigit(),
        "Enter a public DNS domain without scheme, path, port or trailing dot; use ASCII/Punycode.",
    )
    return domain


def https_url(value: str) -> tuple[str, str]:
    require(
        isinstance(value, str)
        and 0 < len(value) <= 2048
        and value.isascii()
        and not re.search(r"[\s\x00-\x1f\x7f\\<>\[\]()\"'|]", value),
        "Invalid HTTPS URL.",
    )
    try:
        parts = urlsplit(value)
        require(
            parts.scheme == "https"
            and parts.hostname is not None
            and parts.username is None
            and parts.password is None
            and parts.port in (None, 443)
            and not parts.fragment,
            "Directory URLs must use HTTPS on port 443, without credentials or fragments.",
        )
        host = domain_name(parts.hostname)
        require(
            parts.netloc.lower() in (host, host + ":443"), "Invalid HTTPS authority."
        )
    except ValueError as error:
        raise ValidationError("Invalid HTTPS URL.") from error
    return host, (parts.path or "/") + (("?" + parts.query) if parts.query else "")


def plain_name(value: str) -> str:
    require(
        isinstance(value, str)
        and 1 <= len(value.strip()) <= 120
        and not any(ord(char) < 32 or ord(char) == 127 for char in value),
        "Website name must contain 1–120 printable characters on one line.",
    )
    return value.strip()


def validate_languages(codes: list) -> None:
    require(
        isinstance(codes, list)
        and 0 < len(codes) <= 100
        and all(
            isinstance(code, str) and (code == "*" or re.fullmatch(r"[a-z]{2,8}", code))
            for code in codes
        )
        and codes == sorted(set(codes))
        and ("*" not in codes or codes == ["*"]),
        "Supported languages must be unique base language codes such as es, en or und; use * alone for all languages, without regional or script variants.",
    )


def parse_languages(value: str) -> list[str]:
    require(
        isinstance(value, str) and len(value) <= 1000,
        "Enter supported language codes separated by commas.",
    )
    codes = sorted({code.strip().lower() for code in value.split(",")})
    validate_languages(codes)
    return codes


def parse_request(body: str) -> dict:
    require(
        isinstance(body, str) and len(body) <= 16000,
        "The registration form is missing or too large.",
    )
    sections = re.split(r"(?m)^### ([^\r\n]+)\r?$", body)
    values = {}
    for index in range(1, len(sections), 2):
        field, value = sections[index].strip(), sections[index + 1].strip()
        require(field not in values, "Duplicate form field: " + field)
        values[field] = value
    require(
        set(values) == set(FIELDS),
        "Use the directory registration form with all required fields.",
    )
    action = values["Request type"]
    require(
        action in ("Add or update website", "Remove website"),
        "Invalid directory request type.",
    )
    require(
        re.fullmatch(
            r"- \[[xX]\] I control this domain and consent to publishing this website in the directory\.",
            values["Consent"],
        )
        is not None,
        "Domain control and publication consent are required.",
    )
    domain = domain_name(values["Domain"])
    name = plain_name(values["Website name"])
    url = values["Website URL"]
    host, _ = https_url(url)
    require(host == domain, "Website URL must use the exact federation domain.")
    return {
        "action": action,
        "name": name,
        "domain": domain,
        "url": url,
        "supported_languages": parse_languages(values["Supported languages"]),
    }


def challenge(repository: str, issue: dict, request: dict) -> dict:
    # Public proof, not a credential. Bind it to the issue's immutable creator ID
    # and complete request so edits cannot reuse approval for different metadata.
    binding = {
        "repository": repository,
        "issue_id": issue["id"],
        "creator_id": issue["user"]["id"],
        "request": request,
    }
    token = hashlib.sha256(
        json.dumps(
            binding, sort_keys=True, separators=(",", ":"), ensure_ascii=True
        ).encode()
    ).hexdigest()
    return {
        "repository": repository,
        "issue": issue["number"],
        "domain": request["domain"],
        "token": token,
    }


def timestamp(value: str, *, allow_fraction: bool = False) -> None:
    pattern = r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}"
    if allow_fraction:
        pattern += r"(?:\.[0-9]+)?"
    require(
        isinstance(value, str) and re.fullmatch(pattern + "Z", value) is not None,
        "Invalid UTC timestamp.",
    )
    try:
        # Validate the calendar and clock without imposing Python's microsecond limit
        # on discovery timestamps. Verification records still require whole seconds.
        dt.datetime.strptime(value[:19] + "Z", "%Y-%m-%dT%H:%M:%SZ")
    except ValueError as error:
        raise ValidationError("Invalid UTC timestamp.") from error


def json_document(raw: bytes) -> dict:
    def unique(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, "JSON contains a duplicate property.")
            result[key] = value
        return result

    try:
        value = json.loads(
            raw.decode("utf-8"),
            object_pairs_hook=unique,
            parse_constant=lambda _: require(
                False, "Non-finite JSON numbers are not allowed."
            ),
        )
    except (UnicodeError, ValueError, RecursionError) as error:
        raise ValidationError(
            "The endpoint must return valid UTF-8 JSON with unique properties."
        ) from error
    require(isinstance(value, dict), "A JSON object is required.")
    return value


def validate_discovery(document: dict, domain: str) -> list[str]:
    require(
        document.get("protocol") == "ONCF" and document.get("domain") == domain,
        "Discovery protocol or domain does not match the request.",
    )
    versions = document.get("protocol_versions")
    require(
        isinstance(versions, list)
        and 0 < len(versions) <= 20
        and all(
            isinstance(v, str) and re.fullmatch(r"[0-9A-Za-z.+-]{1,64}", v)
            for v in versions
        )
        and len(set(versions)) == len(versions)
        and VERSION in versions,
        "Discovery must advertise the supported ONCF version " + VERSION + ".",
    )
    timestamp(document.get("updated_at"), allow_fraction=True)
    capabilities = document.get("capabilities")
    require(
        isinstance(capabilities, dict)
        and all(type(capabilities.get(key)) is bool for key in CAPABILITIES)
        and capabilities["supports_new_comments"]
        and capabilities["supports_deletions"],
        "Discovery must advertise valid capabilities, including comments and deletions.",
    )
    require(
        type(document.get("supports_automatic_federation")) is bool,
        "Discovery must declare supports_automatic_federation as a boolean.",
    )
    contacts = document.get("contact_emails", [])
    require(
        isinstance(contacts, list)
        and len(contacts) <= 5
        and all(
            isinstance(v, str) and re.fullmatch(r"[^\s@]+@[^\s@]+\.[^\s@]+", v)
            for v in contacts
        ),
        "Invalid discovery contact emails.",
    )
    keys = document.get("public_keys")
    require(
        isinstance(keys, list) and 0 < len(keys) <= 100,
        "Discovery must publish Ed25519 keys.",
    )
    seen = set()
    for key in keys:
        require(isinstance(key, dict), "Invalid public key record.")
        key_id = key.get("key_id")
        require(
            isinstance(key_id, str)
            and re.fullmatch(r"[\x21-\x2b\x2d-\x7e]{1,128}", key_id) is not None
            and key_id not in seen,
            "Key IDs must be unique header-safe ASCII identifiers.",
        )
        seen.add(key_id)
        require(
            key.get("algorithm") == "Ed25519"
            and key.get("status") in ("active", "rotating", "revoked"),
            "Invalid Ed25519 key algorithm or status.",
        )
        encoded = key.get("public_key")
        require(
            isinstance(encoded, str)
            and re.fullmatch(r"[A-Za-z0-9_-]{43}", encoded) is not None,
            "An Ed25519 public key must be canonical unpadded Base64URL for 32 bytes.",
        )
        decoded = base64.urlsafe_b64decode(encoded + "=")
        require(
            len(decoded) == 32
            and base64.urlsafe_b64encode(decoded).decode().rstrip("=") == encoded,
            "Noncanonical Ed25519 public key.",
        )
        timestamp(key.get("created_at"), allow_fraction=True)
    require(
        any(key["status"] == "active" for key in keys),
        "At least one active signing key is required for directory inclusion.",
    )
    endpoints = document.get("endpoints")
    required = ENDPOINTS + (
        ("federation_requests",) if document["supports_automatic_federation"] else ()
    )
    require(isinstance(endpoints, dict), "Discovery endpoints are required.")
    for endpoint in required:
        https_url(endpoints.get(endpoint))
    return sorted(versions)


def public_address(value: str) -> bool:
    address = ipaddress.ip_address(value)
    denied = (
        "192.0.0.0/24",
        "192.88.99.0/24",
        "64:ff9b::/96",
        "64:ff9b:1::/48",
        "2001::/23",
        "2002::/16",
    )
    return (
        address.is_global
        and not address.is_multicast
        and not address.is_reserved
        and not any(address in ipaddress.ip_network(net) for net in denied)
        and (address.version == 4 or address in ipaddress.ip_network("2000::/3"))
    )


class PinnedHTTPS(http.client.HTTPSConnection):
    def __init__(self, host: str, address: str):
        super().__init__(host, 443, timeout=8, context=ssl.create_default_context())
        self.address = address

    def connect(self):
        raw = socket.create_connection((self.address, 443), self.timeout)
        try:
            self.sock = self._context.wrap_socket(raw, server_hostname=self.host)
        except BaseException:
            raw.close()
            raise


class PublicHTTPS:
    """No redirects, proxies, private addresses or DNS re-resolution at connect time."""

    def get(self, url: str, limit: int = 1024 * 1024) -> tuple[int, str, bytes]:
        host, path = https_url(url)
        try:
            addresses = sorted(
                {
                    item[4][0]
                    for item in socket.getaddrinfo(host, 443, type=socket.SOCK_STREAM)
                }
            )
            require(
                bool(addresses)
                and all(public_address(address) for address in addresses),
                "The domain must resolve exclusively to public Internet addresses.",
            )
            with closing(PinnedHTTPS(host, addresses[0])) as connection:
                connection.request(
                    "GET",
                    path,
                    headers={
                        "Accept": "application/json",
                        "Accept-Encoding": "identity",
                        "User-Agent": "ONCF-Directory-Validator/1.0",
                    },
                )
                response = connection.getresponse()
                require(
                    response.getheader("Content-Encoding", "identity").lower()
                    == "identity",
                    "Compressed responses are not accepted by directory validation.",
                )
                raw = response.read(limit + 1)
                require(
                    len(raw) <= limit,
                    "The endpoint response exceeds the directory validation limit.",
                )
                return (
                    response.status,
                    response.getheader("Content-Type", "")
                    .split(";", 1)[0]
                    .strip()
                    .lower(),
                    raw,
                )
        except (OSError, http.client.HTTPException) as error:
            raise ValidationError(
                "HTTPS connection failed; check public DNS, TLS certificates and endpoint availability."
            ) from error

    def json(self, url: str, limit: int = 1024 * 1024) -> dict:
        status, content_type, raw = self.get(url, limit)
        require(
            status == 200 and content_type == "application/json",
            "The verification and discovery documents must return HTTP 200 with application/json, without redirects.",
        )
        return json_document(raw)


def verify_request(
    repository: str, issue: dict, request: dict, transport=None
) -> dict | None:
    http = transport or PublicHTTPS()
    domain = request["domain"]
    expected = challenge(repository, issue, request)
    proof = http.json(
        "https://" + domain + "/.well-known/oncf-directory-verification.json", 16384
    )
    require(
        proof == expected,
        "Domain verification does not match this issue and its current form. Publish the exact JSON shown in the verification instructions.",
    )
    if request["action"] == "Remove website":
        return None
    discovery_url = "https://" + domain + "/.well-known/oncf.json"
    document = http.json(discovery_url)
    versions = validate_discovery(document, domain)
    names = ENDPOINTS + (
        ("federation_requests",) if document["supports_automatic_federation"] else ()
    )
    for url in dict.fromkeys(document["endpoints"][name] for name in names):
        status, _, _ = http.get(url, 65536)
        require(
            status in (200, 400, 401, 403, 405),
            "An advertised endpoint is unavailable or redirects. GET must return 200, 400, 401, 403 or 405; signed POST functionality is reviewed separately.",
        )
    return {
        "domain": domain,
        "name": request["name"],
        "url": request["url"],
        "discovery_url": discovery_url,
        "protocol_versions": versions,
        "supported_languages": request["supported_languages"],
        "verified_at": dt.datetime.now(dt.UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "verification_issue": "https://github.com/"
        + repository
        + "/issues/"
        + str(issue["number"]),
    }


def validate_directory(data: dict) -> None:
    require(
        isinstance(data, dict)
        and set(data) == {"schema_version", "websites"}
        and type(data["schema_version"]) is int
        and data["schema_version"] == 1
        and isinstance(data["websites"], list),
        "Invalid directory data format.",
    )
    domains = []
    for entry in data["websites"]:
        require(
            isinstance(entry, dict) and set(entry) == ENTRY_FIELDS,
            "Invalid directory entry fields.",
        )
        domain = domain_name(entry["domain"])
        require(
            domain == entry["domain"] and https_url(entry["url"])[0] == domain,
            "Directory domain or website URL is inconsistent.",
        )
        plain_name(entry["name"])
        require(
            entry["discovery_url"] == "https://" + domain + "/.well-known/oncf.json",
            "Discovery URL must be the canonical domain endpoint.",
        )
        versions = entry["protocol_versions"]
        require(
            isinstance(versions, list)
            and bool(versions)
            and all(
                isinstance(v, str) and re.fullmatch(r"[0-9A-Za-z.+-]{1,64}", v)
                for v in versions
            )
            and versions == sorted(set(versions)),
            "Directory versions must be unique and sorted.",
        )
        validate_languages(entry["supported_languages"])
        timestamp(entry["verified_at"])
        require(
            isinstance(entry["verification_issue"], str)
            and re.fullmatch(
                r"https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[1-9][0-9]*",
                entry["verification_issue"],
            )
            is not None,
            "Invalid verification issue URL.",
        )
        domains.append(domain)
    require(
        domains == sorted(set(domains)), "Directory domains must be unique and sorted."
    )


def update_directory(data: dict, request: dict, entry: dict | None) -> dict:
    validate_directory(data)
    entries = {item["domain"]: item for item in data["websites"]}
    if entry is None:
        require(
            request["domain"] in entries, "This domain is not listed in the directory."
        )
        del entries[request["domain"]]
    else:
        entries[request["domain"]] = entry
    result = {
        "schema_version": 1,
        "websites": [entries[key] for key in sorted(entries)],
    }
    validate_directory(result)
    return result


def escape_markdown(value: str) -> str:
    return re.sub(r"([\\`*_{}\[\]()#+.!|<>])", r"\\\1", value)


def render(readme: str, data: dict) -> str:
    validate_directory(data)
    require(
        readme.count(START) == 1
        and readme.count(END) == 1
        and readme.index(START) < readme.index(END),
        "README directory markers must occur exactly once and in order.",
    )
    lines = [
        START,
        "",
        "| Website | Domain | ONCF versions | Supported languages | Discovery endpoint |",
        "| --- | --- | --- | --- | --- |",
    ]
    for entry in data["websites"]:
        lines.append(
            "| ["
            + escape_markdown(entry["name"])
            + "]("
            + entry["url"]
            + ") | "
            + escape_markdown(entry["domain"])
            + " | "
            + ", ".join(entry["protocol_versions"])
            + " | "
            + (
                "All languages (*)"
                if entry["supported_languages"] == ["*"]
                else ", ".join(entry["supported_languages"])
            )
            + " | [Discovery JSON]("
            + entry["discovery_url"]
            + ") |"
        )
    if not data["websites"]:
        lines.extend(["", "No websites have been listed yet."])
    lines.extend(["", END])
    start = readme.index(START)
    end = readme.index(END) + len(END)
    return readme[:start] + "\n".join(lines) + readme[end:]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--check",
        action="store_true",
        help="Fail if the README directory table is out of date.",
    )
    args = parser.parse_args()
    readme = (ROOT / "README.md").read_text(encoding="utf-8")
    data = json_document((ROOT / "directory/websites.json").read_bytes())
    generated = render(readme, data)
    if args.check:
        require(
            generated == readme,
            "Run python scripts/participant_directory.py to regenerate the README table.",
        )
        print("Directory data and README table are valid and synchronized.")
    else:
        (ROOT / "README.md").write_text(generated, encoding="utf-8")
        print("Updated the README directory table.")


if __name__ == "__main__":
    main()
