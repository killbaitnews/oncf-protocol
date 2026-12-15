"""Authenticated protocol endpoints and fresh response signatures, including errors."""

from __future__ import annotations

import copy
import hashlib
import logging
import re

from . import VERSION
from .crypto import b64decode, fresh, request_input, response_input, sign, verify
from .protocol import (
    BODY_LIMIT,
    Clock,
    Outcome,
    ProtocolError,
    domain,
    encode_json,
    fields,
    is_uuid,
    object_value,
    parse_json,
    text,
)
from .store import entry, section
from .transport import Request, Response


def json_content_type(value: str) -> bool:
    return (
        re.fullmatch(
            r'application/json(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?', value, re.IGNORECASE
        )
        is not None
    )


class Gateway:
    def __init__(
        self, config, store, identity, clock: Clock, discovery, peers, operations, negotiations
    ):
        self.config, self.store, self.identity, self.clock = config, store, identity, clock
        self.discovery, self.peers, self.operations, self.negotiations = (
            discovery,
            peers,
            operations,
            negotiations,
        )

    def handle(self, request: Request) -> Response:
        if request.method == "GET" and request.target == "/.well-known/oncf.json":
            return Response(
                200, {"Content-Type": "application/json"}, encode_json(self.discovery.local())
            )
        sender, operation_id = "unknown", None
        try:
            if request.method != "POST" or any(char in request.target for char in "?#%"):
                raise ProtocolError()
            try:
                content_type = request.header("Content-Type")
            except ProtocolError as error:
                raise ProtocolError() from error
            if not json_content_type(content_type) or request.has_header("Content-Encoding"):
                raise ProtocolError()
            if len(request.body) > BODY_LIMIT:
                raise ProtocolError(413, "payload_too_large")
            body = object_value(parse_json(request.body))
            if text(body, "protocol_version") != VERSION:
                raise ProtocolError(400, "unsupported_version")
            sender = self.authenticate(request, body)
            operation_id = body.get("operation_id")
            result = self.store.transaction(
                lambda state: self.dispatch(state, sender, request, body)
            )
        except ProtocolError as error:
            result = Outcome.error(error.http, error.code, operation_id)
        except Exception as error:
            logging.getLogger(__name__).error("ONCF request failed: %s", type(error).__name__)
            result = Outcome.error(500, "internal_error", operation_id)
        return self.signed(request, sender, result)

    def authenticate(self, request: Request, body: dict) -> str:
        origin, key, request_id = (
            request.header("ONCF-Domain"),
            request.header("ONCF-Key-Id"),
            request.header("ONCF-Request-Id"),
        )
        time, nonce, digest, signature = (
            request.header("ONCF-Timestamp"),
            request.header("ONCF-Nonce"),
            request.header("ONCF-Content-Hash"),
            request.header("ONCF-Signature"),
        )
        try:
            domain(origin)
        except ProtocolError as error:
            raise ProtocolError(401, "invalid_signature") from error
        if (
            not is_uuid(request_id)
            or len(b64decode(nonce)) < 16
            or digest != hashlib.sha256(request.body).hexdigest()
        ):
            raise ProtocolError(401, "invalid_signature")
        fresh(time, self.clock)
        if not verify(
            request_input(
                body["protocol_version"],
                request.method,
                request.path,
                origin,
                self.config.domain,
                key,
                time,
                nonce,
                digest,
                request_id,
            ),
            signature,
            self.discovery.key(origin, key),
        ):
            raise ProtocolError(401, "invalid_signature")

        def reserve(state):
            nonces = section(state, "nonces")
            for name in list(nonces):
                if nonces[name] <= self.clock.now():
                    del nonces[name]
            name = origin + "|" + nonce
            if name in nonces:
                return False
            nonces[name] = self.clock.now() + 600
            return True

        if not self.store.transaction(reserve):
            raise ProtocolError(401, "replay_detected")
        return origin

    def dispatch(self, state: dict, sender: str, request: Request, body: dict) -> Outcome:
        endpoint = request.path.rsplit("/", 1)[-1]
        peer = entry(state, "peers", sender)
        self.peers.source(peer, endpoint, request.source)
        rate = entry(state, "rates", sender)
        bucket = self.clock.now() // 60
        if rate.get("bucket") != bucket:
            rate.update(bucket=bucket, count=0)
        if rate["count"] >= self.config.requests_per_minute:
            result = Outcome.error(429, "rate_limited", body.get("operation_id"))
            result.body["retry_after"] = 60 - self.clock.now() % 60
            return result
        rate["count"] += 1
        if request.path != "/oncf/v1/" + endpoint:
            raise ProtocolError(404, "not_found")
        if endpoint == "health":
            fields(body, {"protocol_version", "requesting_domain"})
            if text(body, "requesting_domain") != sender:
                raise ProtocolError()
            return Outcome(200, self.peers.health(state, sender))
        if endpoint == "federation-requests":
            return self.negotiations.handle(state, sender, body)
        if not self.peers.authorized(peer):
            raise ProtocolError(403, "unauthorized")
        if endpoint == "control":
            return self.operations.control(state, sender, body)
        if endpoint == "batch":
            return self.batch(state, sender, body)
        expected = {
            "comments": "create",
            "updates": "update",
            "deletions": "delete",
            "skips": "skip",
        }.get(endpoint)
        if expected is None:
            raise ProtocolError(404, "not_found")
        if body.get("operation") != expected:
            raise ProtocolError()
        return self.operations.process(state, sender, body)

    def batch(self, state: dict, sender: str, body: dict) -> Outcome:
        fields(body, {"protocol_version", "operations"})
        operations = body.get("operations")
        if not isinstance(operations, list) or not operations:
            raise ProtocolError()
        if len(operations) > 100:
            raise ProtocolError(413, "payload_too_large")
        ids = set()
        for operation in operations:
            object_value(operation)
            if operation.get("operation") in (
                "federation.pause",
                "federation.resume",
                "federation.request",
                "federation.confirm",
                "federation.cancel",
            ):
                raise ProtocolError()
            operation_id = operation.get("operation_id")
            if is_uuid(operation_id):
                if operation_id in ids:
                    raise ProtocolError()
                ids.add(operation_id)
        outcomes = [
            self.operations.process(state, sender, operation)
            if operation.get("protocol_version") == VERSION
            else Outcome.error(400, "invalid_request", operation.get("operation_id"))
            for operation in operations
        ]
        result = Outcome.make(200, "processed", "batch_processed")
        result.body["results"] = []
        for index, outcome in enumerate(outcomes):
            record = section(state, "operations").get(
                sender + "|" + outcome.body.get("operation_id", "")
            )
            if outcome.http == 202 and record is not None and "result" in record:
                outcome = Outcome.from_record(record["result"])
            row = copy.deepcopy(outcome.body)
            row.pop("protocol_version", None)
            row.update(index=index, http_status=outcome.http)
            result.body["results"].append(row)
        return result

    def signed(self, request: Request, sender: str, outcome: Outcome) -> Response:
        request_id = "invalid"
        try:
            candidate = request.header("ONCF-Request-Id")
            if is_uuid(candidate):
                request_id = candidate
        except ProtocolError:
            pass
        raw, time = encode_json(outcome.body), self.clock.timestamp()
        digest = hashlib.sha256(raw).hexdigest()
        headers = {
            "Content-Type": "application/json",
            "Cache-Control": "no-store",
            "ONCF-Domain": self.config.domain,
            "ONCF-Key-Id": self.config.key_id,
            "ONCF-Timestamp": time,
            "ONCF-Request-Id": request_id,
            "ONCF-Content-Hash": digest,
            "ONCF-Signature": sign(
                response_input(
                    VERSION,
                    outcome.http,
                    request.method,
                    request.path,
                    self.config.domain,
                    sender,
                    self.config.key_id,
                    time,
                    request_id,
                    digest,
                ),
                self.identity.secret,
            ),
        }
        if outcome.http in (202, 429):
            headers["Retry-After"] = str(outcome.body["retry_after"])
        return Response(outcome.http, headers, raw)
