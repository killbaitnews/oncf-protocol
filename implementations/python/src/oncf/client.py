"""Signed federation delivery with response validation before any outcome is recorded."""

from __future__ import annotations

import hashlib
import secrets
from urllib.parse import urlsplit

from . import VERSION
from .crypto import b64encode, fresh, request_input, response_input, sign, verify
from .discovery import endpoint
from .protocol import (
    LINKS,
    Clock,
    Outcome,
    ProtocolError,
    encode_json,
    new_uuid,
    object_value,
    parse_json,
    positive,
    text,
    timestamp,
    uuid_value,
)
from .store import section


def validate_outcome(status: int, body: dict, operation: str) -> None:
    code = text(body, "code")
    groups = {
        200: (
            "success",
            "stale_operation",
            "comment_deleted",
            "reply_target_unknown",
            "sequence_skipped",
            "batch_processed",
            "federation_confirmed",
            "federation_rejected",
            "federation_expired",
            "federation_cancelled",
        ),
        202: ("sequence_gap", "federation_pending", "federation_accepted"),
        400: ("invalid_request", "unsupported_version", "unsupported_capability"),
        401: ("invalid_signature", "replay_detected"),
        403: ("unauthorized", "source_ip_not_allowed"),
        404: ("not_found",),
        409: (
            "duplicate_operation_conflict",
            "sequence_conflict",
            "recovery_requires_create",
            "federation_not_accepted",
            "agreement_mismatch",
            "federation_request_closed",
            "federation_request_conflict",
        ),
        413: ("payload_too_large",),
        429: ("rate_limited",),
        500: ("internal_error",),
        503: (
            "federation_paused",
            "service_unavailable",
            "pending_expired",
            "federation_requests_disabled",
        ),
    }
    if code not in groups.get(status, ()):
        raise ProtocolError()
    expected = "rejected"
    if code == "success":
        expected = "accepted" if operation in ("create", "update") else "processed"
    elif code in ("stale_operation", "comment_deleted", "reply_target_unknown", "sequence_skipped"):
        expected = "ignored"
    elif code in ("sequence_gap", "pending_expired", "federation_pending", "federation_accepted"):
        expected = "pending"
    elif code in ("batch_processed", "federation_confirmed") or (
        code == "federation_cancelled" and operation == "federation.cancel"
    ):
        expected = "processed"
    if body.get("status") != expected:
        raise ProtocolError()


class Client:
    def __init__(self, config, identity, discovery, clock: Clock, transport):
        self.config, self.identity, self.discovery, self.clock, self.transport = (
            config,
            identity,
            discovery,
            clock,
            transport,
        )

    def send(self, origin: str, name: str, body: dict) -> Outcome:
        resume_at = self.discovery.store.transaction(
            lambda state: section(state, "peer_cooldowns").get(origin, 0)
        )
        if resume_at > self.clock.now():
            raise ProtocolError(429, "rate_limited", resume_at - self.clock.now())
        document = self.discovery.remote(origin)
        if VERSION not in document["protocol_versions"]:
            raise ProtocolError(400, "unsupported_version")
        url = endpoint(document, name)
        path = urlsplit(url).path or "/"
        raw, request_id, nonce, time = (
            encode_json(body),
            new_uuid(),
            b64encode(secrets.token_bytes(24)),
            self.clock.timestamp(),
        )
        digest = hashlib.sha256(raw).hexdigest()
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/json",
            "ONCF-Domain": self.config.domain,
            "ONCF-Key-Id": self.config.key_id,
            "ONCF-Request-Id": request_id,
            "ONCF-Timestamp": time,
            "ONCF-Nonce": nonce,
            "ONCF-Content-Hash": digest,
            "ONCF-Signature": sign(
                request_input(
                    VERSION,
                    "POST",
                    path,
                    self.config.domain,
                    origin,
                    self.config.key_id,
                    time,
                    nonce,
                    digest,
                    request_id,
                ),
                self.identity.secret,
            ),
        }
        result = self.verify_response(
            self.transport.exchange("POST", url, headers, raw), origin, path, request_id, body
        )
        if result.http == 429:

            def remember_cooldown(state):
                cooldowns = section(state, "peer_cooldowns")
                cooldowns[origin] = max(
                    cooldowns.get(origin, 0), self.clock.now() + result.body["retry_after"]
                )

            self.discovery.store.transaction(remember_cooldown)
        return result

    def verify_response(
        self, response, origin: str, path: str, request_id: str, request: dict
    ) -> Outcome:
        key, time, digest = (
            response.header("ONCF-Key-Id"),
            response.header("ONCF-Timestamp"),
            response.header("ONCF-Content-Hash"),
        )
        if (
            response.header("ONCF-Domain") != origin
            or response.header("ONCF-Request-Id") != request_id
            or digest != hashlib.sha256(response.body).hexdigest()
        ):
            raise ProtocolError(401, "invalid_signature")
        fresh(time, self.clock)
        body = object_value(parse_json(response.body))
        if body.get("protocol_version") != VERSION:
            raise ProtocolError(400, "unsupported_version")
        if not verify(
            response_input(
                VERSION,
                response.status,
                "POST",
                path,
                origin,
                self.config.domain,
                key,
                time,
                request_id,
                digest,
            ),
            response.header("ONCF-Signature"),
            self.discovery.key(origin, key),
        ):
            raise ProtocolError(401, "invalid_signature")
        from .gateway import json_content_type

        if not json_content_type(response.header("Content-Type")) or response.has_header(
            "Content-Encoding"
        ):
            raise ProtocolError()
        if "operation_id" in request and body.get("operation_id") != request["operation_id"]:
            raise ProtocolError()
        operation = request.get("operation", "")
        validate_outcome(response.status, body, operation)
        if response.status in (202, 429):
            retry = positive(body, "retry_after")
            if (response.status == 202 and retry < 60) or response.header("Retry-After") != str(
                retry
            ):
                raise ProtocolError()
        if (
            operation in ("federation.request", "federation.confirm", "federation.cancel")
            and "request_state" in body
        ):
            if (
                body.get("requesting_domain") != self.config.domain
                or body.get("responding_domain") != origin
            ):
                raise ProtocolError()
            if (
                body["request_state"]
                not in ("pending", "accepted", "confirmed", "rejected", "expired", "cancelled")
                or body["code"] != "federation_" + body["request_state"]
            ):
                raise ProtocolError()
            timestamp(text(body, "expires_at"), True)
            if body["request_state"] in ("accepted", "confirmed"):
                uuid_value(body, "agreement_id")
                timestamp(text(body, "approved_at"), True)
            if body["request_state"] in ("confirmed", "rejected", "expired", "cancelled"):
                timestamp(text(body, "decided_at"), True)
            if (
                "request_operation_id" in request
                and body.get("request_operation_id") != request["request_operation_id"]
            ):
                raise ProtocolError()
            if body["request_state"] == "confirmed" and body.get("relationship_id") != request.get(
                "request_operation_id", request["operation_id"]
            ):
                raise ProtocolError()
            if (
                "agreement_id" in request
                and "agreement_id" in body
                and request["agreement_id"] != body["agreement_id"]
            ):
                raise ProtocolError()
        return Outcome(response.status, body)

    def health(self, origin: str) -> dict:
        result = self.send(
            origin, "health", {"protocol_version": VERSION, "requesting_domain": self.config.domain}
        )
        body = result.body
        if result.http != 200:
            raise ProtocolError(result.http, body["code"], body.get("retry_after"))
        if (
            result.http != 200
            or body.get("authenticated") is not True
            or body.get("requesting_domain") != self.config.domain
            or body.get("responding_domain") != origin
            or type(body.get("authorized")) is not bool
            or type(body.get("accepting_operations")) is not bool
            or body.get("federation_status") not in ("active", "paused")
        ):
            raise ProtocolError(503, "service_unavailable")
        caps = object_value(body.get("capabilities"))
        if (
            any(type(caps.get(name)) is not bool for name in self.config.capabilities)
            or not caps["supports_new_comments"]
            or not caps["supports_deletions"]
            or not isinstance(body.get("supported_comment_languages"), list)
        ):
            raise ProtocolError()
        if body["authorized"]:
            uuid_value(body, "relationship_id")
            uuid_value(body, "agreement_id")
        elif (
            "relationship_id" not in body
            or "agreement_id" not in body
            or body["relationship_id"] is not None
            or body["agreement_id"] is not None
            or body["accepting_operations"]
            or body["federation_status"] != "paused"
            or any(caps[name] for name in LINKS)
        ):
            raise ProtocolError()
        return body
