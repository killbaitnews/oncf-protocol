"""Thirty-day manual-approval negotiation with immutable terminal outcomes."""

from __future__ import annotations

from .protocol import (
    Clock,
    Outcome,
    ProtocolError,
    contacts,
    fields,
    fingerprint,
    text,
    timestamp,
    uuid_value,
)
from .store import entry, section


def open_request(request: dict) -> bool:
    return request["state"] in ("pending", "accepted")


class Negotiations:
    def __init__(self, config, peers, clock: Clock):
        self.config, self.peers, self.clock = config, peers, clock

    def expire(self, request: dict) -> None:
        if open_request(request) and timestamp(request["expires_at"], True)[0] <= self.clock.now():
            self._terminal(request, "expired")

    def handle(self, state: dict, sender: str, operation: dict) -> Outcome:
        operation_id = uuid_value(operation, "operation_id")
        if (
            text(operation, "requesting_domain") != sender
            or text(operation, "target_domain") != self.config.domain
        ):
            raise ProtocolError()
        key, digest = sender + "|" + operation_id, fingerprint(operation)
        records, requests = section(state, "operations"), section(state, "negotiations")
        if key in records:
            record = records[key]
            if record["fingerprint"] != digest:
                return Outcome.error(409, "duplicate_operation_conflict", operation_id)
            if record.get("kind") == "request":
                self.expire(requests[key])
                return self._response(requests[key], operation_id)
            return Outcome.from_record(record["result"])
        try:
            kind = text(operation, "operation")
            extra = {
                "federation.request": {"contact_emails"},
                "federation.confirm": {"request_operation_id", "agreement_id"},
                "federation.cancel": {"request_operation_id"},
            }.get(kind)
            if extra is None:
                raise ProtocolError()
            fields(
                operation,
                {
                    "protocol_version",
                    "operation",
                    "operation_id",
                    "requesting_domain",
                    "target_domain",
                }
                | extra,
            )
            if kind == "federation.request":
                contacts(operation.get("contact_emails", []))
                if not self.config.automatic_federation:
                    return Outcome.error(503, "federation_requests_disabled", operation_id)
                if self.peers.authorized(entry(state, "peers", sender)):
                    raise ProtocolError(409, "federation_request_closed")
                for existing in requests.values():
                    self.expire(existing)
                    if existing["requesting_domain"] == sender and open_request(existing):
                        raise ProtocolError(409, "federation_request_conflict")
                if sender in section(state, "outgoing_intents"):
                    raise ProtocolError(409, "federation_request_conflict")
                request = {
                    "requesting_domain": sender,
                    "request_id": operation_id,
                    "state": "pending",
                    "expires_at": self.clock.timestamp(self.clock.now() + 2_592_000),
                }
                requests[key] = request
                records[key] = {
                    "kind": "request",
                    "fingerprint": digest,
                    "processed_at": self.clock.timestamp(),
                }
                if "contact_emails" in operation:
                    section(state, "negotiation_contacts")[key] = operation["contact_emails"].copy()
                return self._response(request, operation_id)
            reference = uuid_value(operation, "request_operation_id")
            agreement = (
                uuid_value(operation, "agreement_id") if kind == "federation.confirm" else None
            )
            request = requests.get(sender + "|" + reference)
            if request is None:
                if any(other["request_id"] == reference for other in requests.values()):
                    raise ProtocolError(403, "unauthorized")
                raise ProtocolError(404, "not_found")
            self.expire(request)
            if not open_request(request):
                raise ProtocolError(409, "federation_request_closed")
            if kind == "federation.confirm":
                if request["state"] != "accepted":
                    raise ProtocolError(409, "federation_not_accepted")
                if request["agreement_id"] != agreement:
                    raise ProtocolError(409, "agreement_mismatch")
                rules = section(state, "rules").get(sender, {})
                if not rules.get("valid") or rules.get("agreement_id") != agreement:
                    self._terminal(request, "rejected")
                    raise ProtocolError(409, "federation_request_closed")
                self.peers.activate(state, sender, reference, agreement, True)
                self._terminal(request, "confirmed")
            else:
                self._terminal(request, "cancelled")
            result = self._response(request, operation_id, reference, True)
        except ProtocolError as error:
            result = Outcome.error(error.http, error.code, operation_id)
            from .protocol import is_uuid

            if is_uuid(operation.get("request_operation_id")):
                result.body["request_operation_id"] = operation["request_operation_id"]
        if result.terminal:
            records[key] = {
                "fingerprint": digest,
                "final": True,
                "processed_at": self.clock.timestamp(),
                "result": result.record(),
            }
        return result

    def decide(
        self, state: dict, sender: str, reference: str, approve: bool, agreement: str | None
    ) -> None:
        request = section(state, "negotiations").get(sender + "|" + reference)
        if request is None:
            raise ProtocolError(404, "not_found")
        self.expire(request)
        if not open_request(request):
            raise ProtocolError(409, "federation_request_closed")
        if not approve:
            self._terminal(request, "rejected")
            return
        rules = section(state, "rules").get(sender, {})
        if (
            not rules.get("valid")
            or rules.get("agreement_id") != agreement
            or ("agreement_id" in request and request["agreement_id"] != agreement)
        ):
            raise ProtocolError(409, "agreement_mismatch")
        if request["state"] == "accepted":
            return
        if self.peers.authorized(entry(state, "peers", sender)):
            raise ProtocolError(409, "federation_request_closed")
        request.update(state="accepted", agreement_id=agreement, approved_at=self.clock.timestamp())

    def _terminal(self, request: dict, state: str) -> None:
        request.update(state=state, decided_at=self.clock.timestamp())

    def _response(
        self, request: dict, operation_id: str, reference: str | None = None, command: bool = False
    ) -> Outcome:
        pending = open_request(request)
        status = (
            "pending"
            if pending
            else "processed"
            if command or request["state"] == "confirmed"
            else "rejected"
        )
        result = Outcome.make(
            202 if pending else 200, status, "federation_" + request["state"], operation_id
        )
        for name in (
            "requesting_domain",
            "expires_at",
            "agreement_id",
            "approved_at",
            "decided_at",
        ):
            if name in request:
                result.body[name] = request[name]
        result.body.update(responding_domain=self.config.domain, request_state=request["state"])
        if reference is not None:
            result.body["request_operation_id"] = reference
        if pending:
            result.body["retry_after"] = 60
        if request["state"] == "confirmed":
            result.body["relationship_id"] = request["request_id"]
        return result
