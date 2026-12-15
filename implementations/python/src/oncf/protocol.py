"""Strict JSON, canonical fingerprints, validation, and technical outcomes."""

from __future__ import annotations

import copy
import hashlib
import ipaddress
import json
import re
import time
import uuid
from dataclasses import dataclass
from datetime import UTC, datetime
from typing import Any
from urllib.parse import unquote_plus, urlsplit, urlunsplit

import idna

from . import VERSION

MAX_INTEGER = 9_007_199_254_740_991
BODY_LIMIT = 1_048_576
LINKS = (
    "links_to_original_comment",
    "links_to_original_website",
    "links_to_original_author_profile",
)


class ProtocolError(Exception):
    def __init__(
        self, http: int = 400, code: str = "invalid_request", retry_after: int | None = None
    ) -> None:
        super().__init__(code)
        self.http = http
        self.code = code
        self.retry_after = retry_after


class Clock:
    def now(self) -> int:
        return int(time.time())

    def timestamp(self, value: int | None = None) -> str:
        return datetime.fromtimestamp(self.now() if value is None else value, UTC).strftime(
            "%Y-%m-%dT%H:%M:%SZ"
        )


def _pairs(pairs: list[tuple[str, Any]]) -> dict:
    result = {}
    for key, value in pairs:
        if key in result:
            raise ProtocolError()
        result[key] = value
    return result


def _invalid_number(_: str) -> None:
    raise ProtocolError()


def parse_json(raw: bytes | str) -> Any:
    try:
        if isinstance(raw, bytes):
            raw = raw.decode("utf-8", errors="strict")
        value = json.loads(
            raw,
            object_pairs_hook=_pairs,
            parse_float=_invalid_number,
            parse_constant=_invalid_number,
        )
        _validate_json(value)
        return value
    except (ValueError, UnicodeError, RecursionError, TypeError) as error:
        raise ProtocolError() from error


def _validate_json(value: Any, depth: int = 0) -> None:
    if depth > 96:
        raise ProtocolError()
    if isinstance(value, dict):
        for key, child in value.items():
            if not isinstance(key, str):
                raise ProtocolError()
            _validate_json(key, depth + 1)
            _validate_json(child, depth + 1)
    elif isinstance(value, list):
        for child in value:
            _validate_json(child, depth + 1)
    elif isinstance(value, str):
        value.encode("utf-8", errors="strict")
    elif type(value) is int:
        if not 0 <= value <= MAX_INTEGER:
            raise ProtocolError()
    elif value is not None and type(value) is not bool:
        raise ProtocolError()


def encode_json(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), allow_nan=False).encode(
        "utf-8"
    )


def canonical(value: Any) -> str:
    _validate_json(value)

    def quote(text: str) -> str:
        escaped = []
        for char in text:
            if char == '"':
                escaped.append('\\"')
            elif char == "\\":
                escaped.append("\\\\")
            elif ord(char) < 32:
                escaped.append(f"\\u{ord(char):04x}")
            else:
                escaped.append(char)
        return '"' + "".join(escaped) + '"'

    def write(item: Any) -> str:
        if isinstance(item, dict):
            return "{" + ",".join(quote(key) + ":" + write(item[key]) for key in sorted(item)) + "}"
        if isinstance(item, list):
            return "[" + ",".join(write(child) for child in item) + "]"
        if isinstance(item, str):
            return quote(item)
        if item is None:
            return "null"
        if type(item) is bool:
            return "true" if item else "false"
        return str(item)

    return write(value)


def fingerprint(value: Any) -> str:
    return hashlib.sha256(canonical(value).encode("utf-8")).hexdigest()


def object_value(value: Any) -> dict:
    if not isinstance(value, dict):
        raise ProtocolError()
    return value


def text(value: dict, key: str) -> str:
    item = value.get(key)
    if not isinstance(item, str):
        raise ProtocolError()
    return item


def positive(value: dict, key: str) -> int:
    item = value.get(key)
    if type(item) is not int or not 1 <= item <= MAX_INTEGER:
        raise ProtocolError()
    return item


def is_uuid(value: Any) -> bool:
    return (
        isinstance(value, str)
        and re.fullmatch(
            r"[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}", value
        )
        is not None
    )


def uuid_value(value: dict, key: str) -> str:
    item = value.get(key)
    if not is_uuid(item):
        raise ProtocolError()
    return item


def new_uuid() -> str:
    return str(uuid.uuid4())


def fields(value: dict, allowed: set[str]) -> None:
    for key in value:
        if key not in allowed and not re.fullmatch(
            r"x_[A-Za-z0-9_]+|[a-z][a-z0-9.-]*:[A-Za-z0-9_]+", key
        ):
            raise ProtocolError()


def domain(value: str) -> str:
    try:
        valid = (
            len(value) <= 253
            and "." in value
            and value == value.lower()
            and idna.encode(value, uts46=True).decode("ascii") == value
            and all(
                re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", p) for p in value.split(".")
            )
        )
    except (idna.IDNAError, UnicodeError):
        valid = False
    if not valid:
        raise ProtocolError()
    return value


def comment_id(value: str, sender: str) -> str:
    local, separator, origin = value.rpartition("@")
    if not separator or not local or origin != sender:
        raise ProtocolError()
    return value


def timestamp(value: str, seconds: bool = False) -> tuple[int, str]:
    pattern = r"(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d+))?Z"
    match = re.fullmatch(pattern, value)
    if not match or (seconds and match[2] is not None):
        raise ProtocolError()
    try:
        date = datetime.strptime(match[1], "%Y-%m-%dT%H:%M:%S").replace(tzinfo=UTC)
        return int(date.timestamp()), (match[2] or "").rstrip("0")
    except (ValueError, OverflowError) as error:
        raise ProtocolError() from error


def earlier(left: str, right: str) -> bool:
    a, af = timestamp(left)
    b, bf = timestamp(right)
    size = max(len(af), len(bf))
    return (a, af.ljust(size, "0")) < (b, bf.ljust(size, "0"))


def https_url(value: str, endpoint: bool = False):
    try:
        parts = urlsplit(value)
        port = parts.port
        if (
            parts.scheme.lower() != "https"
            or not parts.hostname
            or parts.username is not None
            or parts.password is not None
            or len(value) > 2048
            or any(ord(char) <= 32 or ord(char) == 127 for char in value)
            or (port is not None and not 1 <= port <= 65535)
            or (endpoint and ("?" in value or "#" in value))
        ):
            raise ProtocolError()
        ascii_host(parts.hostname)
        return parts
    except ValueError as error:
        raise ProtocolError() from error


def ascii_host(host: str) -> str:
    try:
        return ipaddress.ip_address(host).compressed
    except ValueError:
        try:
            return idna.encode(host, uts46=True).decode("ascii").lower()
        except idna.IDNAError as error:
            raise ProtocolError() from error


def news_url(value: str) -> str:
    parts = https_url(value)
    host = ascii_host(parts.hostname)
    if ":" in host:
        host = "[" + host + "]"
    tracking = {
        "utm_source",
        "utm_medium",
        "utm_campaign",
        "utm_term",
        "utm_content",
        "utm_id",
        "fbclid",
        "gclid",
        "msclkid",
    }
    kept = [
        item
        for item in parts.query.split("&")
        if unquote_plus(item.split("=", 1)[0]).lower() not in tracking
    ]
    normalized = urlunsplit(
        ("https", host + (f":{parts.port}" if parts.port else ""), parts.path, "", "")
    )
    if "?" in value.split("#", 1)[0] and kept:
        normalized += "?" + "&".join(kept)
    return normalized


def contacts(value: Any) -> None:
    if not isinstance(value, list) or len(value) > 5:
        raise ProtocolError()
    for item in value:
        if (
            not isinstance(item, str)
            or len(item) > 254
            or not re.fullmatch(r"[^\s@]+@[^\s@]+", item)
        ):
            raise ProtocolError()


_LANGUAGE = re.compile(
    r"(?:(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})(?:-[a-z]{4})?"
    r"(?:-(?:[a-z]{2}|[0-9]{3}))?(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*"
    r"(?:-[0-9a-wy-z](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?|x(?:-[a-z0-9]{1,8})+)",
    re.IGNORECASE,
)
_GRANDFATHERED = set(
    "en-gb-oed i-ami i-bnn i-default i-enochian i-hak i-klingon i-lux i-mingo i-navajo "
    "i-pwn i-tao i-tay i-tsu sgn-be-fr sgn-be-nl sgn-ch-de art-lojban cel-gaulish no-bok "
    "no-nyn zh-guoyu zh-hakka zh-min zh-min-nan zh-xiang".split()
)


def validate_comment(value: Any, create: bool, update_type: str, sender: str) -> None:
    value = object_value(value)
    required = {
        "id",
        "original_domain",
        "news_url",
        "author_id",
        "author_name",
        "content",
        "published_at",
        "language",
    }
    content = {
        "id",
        "content",
        "language",
        "comment_url",
        "images",
        "videos",
        "links",
        "updated_at",
    }
    allowed = (
        required
        | {
            "comment_url",
            "in_reply_to",
            "bot",
            "updated_at",
            "upvotes",
            "downvotes",
            "images",
            "videos",
            "links",
        }
        if create
        else content
        if update_type == "content"
        else {"id", "upvotes", "downvotes"}
    )
    fields(value, allowed)
    text(value, "id")
    if create:
        for key in required:
            text(value, key)
        if (
            value["original_domain"] != sender
            or not value["author_id"]
            or "@" in value["author_id"]
        ):
            raise ProtocolError()
        comment_id(value["id"], sender)
    elif update_type == "content":
        text(value, "updated_at")
        if not (set(value) & (content - {"id", "updated_at"})):
            raise ProtocolError()
    elif not set(value) & {"upvotes", "downvotes"}:
        raise ProtocolError()
    for key, item in value.items():
        if key not in allowed:
            continue
        if item is None and not create and key == "comment_url":
            continue
        if key in {"upvotes", "downvotes"}:
            if type(item) is not int or not 0 <= item <= MAX_INTEGER:
                raise ProtocolError()
        elif key == "bot":
            if type(item) is not bool:
                raise ProtocolError()
        elif key in {"images", "videos", "links"}:
            _media(item, key)
        else:
            if not isinstance(item, str):
                raise ProtocolError()
            if key == "content" and len(item) > 20_000:
                raise ProtocolError(413, "payload_too_large")
            if key == "author_name" and len(item) > 200:
                raise ProtocolError()
            if key in {"published_at", "updated_at"}:
                timestamp(item)
            if key in {"news_url", "comment_url"}:
                https_url(item)
            if key == "in_reply_to":
                comment_id(item, sender)
            if key == "language" and not (
                _LANGUAGE.fullmatch(item) or item.lower() in _GRANDFATHERED
            ):
                raise ProtocolError()
    if create and "updated_at" in value and earlier(value["updated_at"], value["published_at"]):
        raise ProtocolError()


def _media(items: Any, kind: str) -> None:
    if not isinstance(items, list):
        raise ProtocolError()
    if len(items) > (5 if kind == "videos" else 10):
        raise ProtocolError(413, "payload_too_large")
    allowed = (
        {"url", "title", "description"}
        if kind == "links"
        else {"url", "mime_type", "title"} | ({"alt"} if kind == "images" else set())
    )
    for item in items:
        item = object_value(item)
        fields(item, allowed)
        https_url(text(item, "url"))
        if kind != "links" and not re.fullmatch(
            r"[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+", text(item, "mime_type")
        ):
            raise ProtocolError()
        if any(not isinstance(value, str) for key, value in item.items() if key in allowed):
            raise ProtocolError()


@dataclass
class Outcome:
    http: int
    body: dict

    @classmethod
    def make(cls, http: int, status: str, code: str, operation_id: str | None = None):
        body = {"protocol_version": VERSION, "status": status, "code": code}
        if is_uuid(operation_id):
            body["operation_id"] = operation_id
        return cls(http, body)

    @classmethod
    def error(cls, http: int, code: str, operation_id: str | None = None):
        return cls.make(http, "rejected", code, operation_id)

    @property
    def terminal(self) -> bool:
        return self.http not in {202, 429} and self.http < 500

    def record(self) -> dict:
        allowed = {
            "protocol_version",
            "status",
            "code",
            "operation_id",
            "request_operation_id",
            "requesting_domain",
            "responding_domain",
            "request_state",
            "expires_at",
            "approved_at",
            "decided_at",
            "agreement_id",
            "relationship_id",
            "retry_after",
        }
        body = {key: copy.deepcopy(value) for key, value in self.body.items() if key in allowed}
        expected = self.body.get("details", {}).get("expected_sequence")
        if type(expected) is int:
            body["details"] = {"expected_sequence": expected}
        return {"http": self.http, "body": body}

    @classmethod
    def from_record(cls, record: dict):
        return cls(record["http"], copy.deepcopy(record["body"]))
