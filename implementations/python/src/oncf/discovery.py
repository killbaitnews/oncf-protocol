"""Domain discovery, persistent key continuity, revocation, and endpoint resolution."""

from __future__ import annotations

import copy
import re

from . import VERSION
from .config import default_capabilities
from .crypto import b64decode
from .protocol import (
    Clock,
    ProtocolError,
    contacts,
    domain,
    https_url,
    object_value,
    parse_json,
    text,
    timestamp,
)
from .store import Store, entry, section


def endpoint(document: dict, name: str) -> str:
    url = text(object_value(document.get("endpoints")), name)
    https_url(url, endpoint=True)
    return url


def validate_discovery(document: dict, origin: str) -> None:
    if (
        document.get("protocol") != "ONCF"
        or document.get("domain") != origin
        or not isinstance(document.get("protocol_versions"), list)
        or not document["protocol_versions"]
        or not all(isinstance(item, str) for item in document["protocol_versions"])
        or type(document.get("supports_automatic_federation")) is not bool
        or not isinstance(document.get("public_keys"), list)
        or not document["public_keys"]
    ):
        raise ProtocolError()
    timestamp(text(document, "updated_at"))
    contacts(document.get("contact_emails", []))
    capabilities = object_value(document.get("capabilities"))
    if (
        any(type(capabilities.get(name)) is not bool for name in default_capabilities())
        or not capabilities["supports_new_comments"]
        or not capabilities["supports_deletions"]
    ):
        raise ProtocolError()
    keys = set()
    for key in document["public_keys"]:
        key = object_value(key)
        key_id = text(key, "key_id")
        if (
            not key_id
            or key_id in keys
            or key.get("algorithm") != "Ed25519"
            or key.get("status") not in ("active", "rotating", "revoked")
        ):
            raise ProtocolError()
        keys.add(key_id)
        b64decode(text(key, "public_key"), 32)
        timestamp(text(key, "created_at"))
    for name in ("federation", "health", "updates", "deletions", "skips", "control", "batch"):
        endpoint(document, name)
    if document["supports_automatic_federation"]:
        endpoint(document, "federation_requests")


class Discovery:
    def __init__(self, config, store: Store, identity, clock: Clock, transport):
        self.config, self.store, self.identity, self.clock, self.transport = (
            config,
            store,
            identity,
            clock,
            transport,
        )

    def local(self) -> dict:
        paths = {
            "federation": "comments",
            "health": "health",
            "updates": "updates",
            "deletions": "deletions",
            "skips": "skips",
            "control": "control",
            "batch": "batch",
            "federation_requests": "federation-requests",
        }
        document = {
            "protocol": "ONCF",
            "protocol_versions": [VERSION],
            "domain": self.config.domain,
            "updated_at": self.clock.timestamp(),
            "supports_automatic_federation": self.config.automatic_federation,
            "endpoints": {
                name: f"https://{self.config.domain}/oncf/v1/{path}" for name, path in paths.items()
            },
            "public_keys": [
                {
                    "key_id": self.config.key_id,
                    "algorithm": "Ed25519",
                    "public_key": self.identity.public,
                    "status": "active",
                    "created_at": self.identity.created_at,
                },
                *copy.deepcopy(self.config.additional_keys),
            ],
            "capabilities": self.config.capabilities.copy(),
            "contact_emails": self.config.contact_emails.copy(),
        }
        validate_discovery(document, self.config.domain)
        return document

    def remote(self, origin: str, refresh: bool = False) -> dict:
        domain(origin)
        cached = self.store.transaction(
            lambda state: copy.deepcopy(section(state, "discovery_cache").get(origin))
        )
        if not refresh and cached and cached["fetched_at"] + 900 > self.clock.now():
            return cached["document"]
        response = self.transport.exchange(
            "GET", f"https://{origin}/.well-known/oncf.json", {"Accept": "application/json"}, None
        )
        if response.status != 200 or not re.match(
            r"application/json(?:\s*;|$)", response.header("Content-Type"), re.IGNORECASE
        ):
            raise ProtocolError(503, "service_unavailable")
        document = object_value(parse_json(response.body))
        validate_discovery(document, origin)

        def remember(state):
            known = entry(state, "known_keys", origin)
            for key in document["public_keys"]:
                if key["key_id"] in known and known[key["key_id"]] != key["public_key"]:
                    raise ProtocolError(401, "invalid_signature")
                known[key["key_id"]] = key["public_key"]
                if key["status"] == "revoked":
                    entry(state, "revoked_keys", origin)[key["key_id"]] = True
            section(state, "discovery_cache")[origin] = {
                "fetched_at": self.clock.now(),
                "document": document,
            }

        self.store.transaction(remember)
        return document

    def key(self, origin: str, key_id: str) -> str:
        def find(document):
            return next((key for key in document["public_keys"] if key["key_id"] == key_id), None)

        key = find(self.remote(origin))
        if key is None:
            key = find(self.remote(origin, True))
        revoked = self.store.transaction(
            lambda state: entry(state, "revoked_keys", origin).get(key_id, False)
        )
        if key is None or key["status"] == "revoked" or revoked:
            raise ProtocolError(401, "invalid_signature")
        return key["public_key"]
