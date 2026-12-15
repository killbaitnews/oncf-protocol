"""Token-protected local integration API, separate from the ONCF wire protocol."""

from __future__ import annotations

import copy
import hmac
import logging

from . import VERSION
from .negotiations import open_request
from .outbox import UNRESOLVED, matching_health
from .protocol import (
    Outcome,
    ProtocolError,
    comment_id,
    domain,
    encode_json,
    fields,
    new_uuid,
    object_value,
    parse_json,
    text,
    timestamp,
    uuid_value,
    validate_comment,
)
from .store import entry, section
from .transport import Request, Response


def base(operation: str) -> dict:
    return {"protocol_version": VERSION, "operation": operation, "operation_id": new_uuid()}


def endpoint(operation: str) -> str:
    result = {
        "create": "federation",
        "update": "updates",
        "delete": "deletions",
        "skip": "skips",
    }.get(operation)
    if result is None:
        raise ProtocolError()
    return result


class Admin:
    def __init__(self, config, store, peers, negotiations, outbox, client, discovery, clock):
        self.config, self.store, self.peers, self.negotiations = config, store, peers, negotiations
        self.outbox, self.client, self.discovery, self.clock = outbox, client, discovery, clock

    def handle(self, request: Request) -> Response:
        try:
            if not self.config.admin_token:
                raise ProtocolError(404, "not_found")
            try:
                token = request.header("Authorization")
            except ProtocolError as error:
                raise ProtocolError(403, "unauthorized") from error
            if not hmac.compare_digest(
                token.encode(), ("Bearer " + self.config.admin_token).encode()
            ):
                raise ProtocolError(403, "unauthorized")
            if any(char in request.target for char in "?#%") or len(request.body) > 1_048_576:
                raise ProtocolError()
            route = request.path.strip("/").split("/")[2:]
            if (
                request.method == "GET"
                and len(route) == 1
                and route[0]
                in (
                    "peers",
                    "rules",
                    "negotiations",
                    "outgoing_intents",
                    "outbox",
                    "operations",
                    "comments",
                )
            ):
                body = self.store.transaction(lambda state: copy.deepcopy(section(state, route[0])))
            elif request.method == "POST":
                body = self.post(route, object_value(parse_json(request.body or b"{}")))
            else:
                raise ProtocolError(404, "not_found")
            return Response(
                200,
                {"Content-Type": "application/json", "Cache-Control": "no-store"},
                encode_json(body),
            )
        except ProtocolError as error:
            return Response(
                error.http,
                {"Content-Type": "application/json", "Cache-Control": "no-store"},
                encode_json(Outcome.error(error.http, error.code).body),
            )
        except Exception as error:
            logging.getLogger(__name__).error(
                "ONCF administration failed: %s", type(error).__name__
            )
            return Response(
                500,
                {"Content-Type": "application/json"},
                encode_json(Outcome.error(500, "internal_error").body),
            )

    def post(self, route: list[str], value: dict):
        if route == ["blocks"]:
            origin, author = domain(text(value, "domain")), text(value, "author_id")
            if type(value.get("blocked")) is not bool:
                raise ProtocolError()

            def block(state):
                section(state, "blocks")[origin + "|" + author] = value["blocked"]
                return {"saved": True}

            return self.store.transaction(block)
        if len(route) < 2:
            raise ProtocolError(404, "not_found")
        origin = domain(route[1])
        if len(route) == 3 and route[0] == "peers":
            action = route[2]
            health = self.client.health(origin) if action == "enable-outgoing" else None

            def configure(state):
                peer = entry(state, "peers", origin)
                if action == "rules":
                    self.peers.rules(state, origin, value)
                elif action == "activate":
                    if origin in section(state, "outgoing_intents"):
                        raise ProtocolError(409, "federation_request_conflict")
                    for request in section(state, "negotiations").values():
                        self.negotiations.expire(request)
                        if request["requesting_domain"] == origin and open_request(request):
                            self.negotiations.decide(
                                state, origin, request["request_id"], False, None
                            )
                    self.peers.activate(
                        state,
                        origin,
                        uuid_value(value, "relationship_id"),
                        uuid_value(value, "agreement_id"),
                        False,
                    )
                elif action == "revoke":
                    self.peers.revoke(state, origin)
                elif action == "pause":
                    peer["outgoing"] = False
                    self._control(state, origin, peer, True)
                elif action == "enable-outgoing":
                    if (
                        not self.peers.authorized(peer)
                        or "prepared_until" in peer
                        or not matching_health(peer, health)
                    ):
                        raise ProtocolError(409, "agreement_mismatch")
                    peer["outgoing"] = True
                    self._control(state, origin, peer, False)
                    if (
                        section(state, "outgoing_intents").get(origin, {}).get("request_state")
                        == "confirmed"
                    ):
                        del state["outgoing_intents"][origin]
                elif action == "acceptance":
                    if type(value.get("accepting")) is not bool:
                        raise ProtocolError()
                    peer["accepting"] = value["accepting"]
                else:
                    raise ProtocolError(404, "not_found")
                return self.peers.health(state, origin)

            return self.store.transaction(configure)
        if len(route) == 4 and route[0] == "negotiations" and route[3] in ("accept", "reject"):

            def decide(state):
                try:
                    self.negotiations.decide(
                        state,
                        origin,
                        route[2],
                        route[3] == "accept",
                        uuid_value(value, "agreement_id") if route[3] == "accept" else None,
                    )
                    return {"saved": True}
                except ProtocolError as error:
                    # Preserve a deadline transition even if the attempted approval is rejected.
                    return error

            result = self.store.transaction(decide)
            if isinstance(result, ProtocolError):
                raise result
            return result
        if len(route) == 3 and route[0] == "requests":
            return self.request(origin, route[2])
        if len(route) == 2 and route[0] == "outbox":
            body = self.outgoing_body(value)

            def queue(state):
                if not self.peers.authorized(entry(state, "peers", origin)):
                    raise ProtocolError(403, "unauthorized")
                return {
                    "operation_id": self.outbox.enqueue(
                        state, origin, body, endpoint(body["operation"])
                    )
                }

            return self.store.transaction(queue)
        if len(route) == 4 and route[0] == "outbox":

            def recover(state):
                item = section(state, "outbox").get(origin + "|" + route[2])
                if item is None:
                    raise ProtocolError(404, "not_found")
                if route[3] == "recover":
                    if "body" not in item or item["state"] not in UNRESOLVED:
                        raise ProtocolError(409, "federation_request_closed")
                    item.update(
                        explicit_recovery=True,
                        state="queued",
                        next_at=max(item["next_at"], self.clock.now()),
                    )
                    return {"saved": True}
                if (
                    route[3] != "replace"
                    or value.get("pre_admission_rejection") is not True
                    or item["state"] != "failed"
                    or "sequence" not in item
                    or item.get("result", {}).get("body", {}).get("code")
                    not in (
                        "invalid_request",
                        "payload_too_large",
                        "unsupported_capability",
                        "recovery_requires_create",
                    )
                ):
                    raise ProtocolError(409, "sequence_conflict")
                body = self.outgoing_body(object_value(value.get("operation")))
                if body["comment_id"] != item["comment_id"]:
                    raise ProtocolError()
                body.update(sequence=item["sequence"], operation_id=new_uuid())
                operation_id = self.outbox.enqueue(state, origin, body, endpoint(body["operation"]))
                item["state"] = "replaced"
                return {"operation_id": operation_id}

            return self.store.transaction(recover)
        raise ProtocolError(404, "not_found")

    def outgoing_body(self, value: dict) -> dict:
        fields(
            value,
            {
                "operation",
                "operation_id",
                "protocol_version",
                "comment_id",
                "comment",
                "update_type",
            },
        )
        body = copy.deepcopy(value)
        body["protocol_version"] = VERSION
        body.setdefault("operation_id", new_uuid())
        uuid_value(body, "operation_id")
        kind = text(body, "operation")
        endpoint(kind)
        comment_id(text(body, "comment_id"), self.config.domain)
        if kind in ("create", "update"):
            comment = object_value(body.get("comment"))
            if (
                text(comment, "id") != body["comment_id"]
                or (kind == "create" and "update_type" in body)
                or (kind == "update" and text(body, "update_type") not in ("content", "votes"))
            ):
                raise ProtocolError()
            validate_comment(
                comment, kind == "create", body.get("update_type", ""), self.config.domain
            )
        elif "comment" in body or "update_type" in body:
            raise ProtocolError()
        return body

    def _control(self, state: dict, origin: str, peer: dict, pause: bool) -> None:
        if not self.peers.authorized(peer):
            raise ProtocolError(403, "unauthorized")
        peer["outbound_control_sequence"] = peer.get("outbound_control_sequence", 0) + 1
        body = base("federation.pause" if pause else "federation.resume")
        body.update(
            control_sequence=peer["outbound_control_sequence"],
            reason="Administrator action",
            timestamp=self.clock.timestamp(),
        )
        self.outbox.enqueue(state, origin, body, "control")

    def request(self, origin: str, action: str) -> dict:
        if (
            action == "start"
            and not self.discovery.remote(origin, True)["supports_automatic_federation"]
        ):
            raise ProtocolError(503, "federation_requests_disabled")

        def transition(state):
            intents = section(state, "outgoing_intents")
            intent, peer = intents.get(origin), entry(state, "peers", origin)
            if action == "start":
                if intent is not None:
                    raise ProtocolError(409, "federation_request_conflict")
                if self.peers.authorized(peer):
                    raise ProtocolError(409, "federation_request_closed")
                for request in section(state, "negotiations").values():
                    self.negotiations.expire(request)
                    if request["requesting_domain"] == origin and open_request(request):
                        raise ProtocolError(409, "federation_request_conflict")
                body = self._administrative_body("federation.request", origin)
                body["contact_emails"] = self.config.contact_emails.copy()
                intents[origin] = {"request_id": body["operation_id"], "request_state": "pending"}
            else:
                if intent is None:
                    raise ProtocolError(404, "not_found")
                if action == "resolve":
                    if intent["request_state"] not in (
                        "confirmed",
                        "rejected",
                        "expired",
                        "cancelled",
                    ):
                        raise ProtocolError(409, "federation_request_conflict")
                    del intents[origin]
                    return {"saved": True}
                if action == "confirm":
                    if "confirmation_id" in intent:
                        return {"operation_id": intent["confirmation_id"]}
                    if intent["request_state"] != "accepted" or intent.get("withdrawn", False):
                        raise ProtocolError(409, "federation_not_accepted")
                    if timestamp(intent["expires_at"], True)[0] <= self.clock.now():
                        raise ProtocolError(409, "federation_request_closed")
                    self.peers.activate(
                        state, origin, intent["request_id"], intent["agreement_id"], False
                    )
                    peer["prepared_until"] = intent["expires_at"]
                    body = self._administrative_body("federation.confirm", origin)
                    body.update(
                        request_operation_id=intent["request_id"],
                        agreement_id=intent["agreement_id"],
                    )
                    intent["confirmation_id"] = body["operation_id"]
                elif action == "cancel":
                    if "confirmation_id" in intent:
                        raise ProtocolError(409, "federation_request_conflict")
                    if "cancellation_id" in intent:
                        return {"operation_id": intent["cancellation_id"]}
                    body = self._administrative_body("federation.cancel", origin)
                    body["request_operation_id"] = intent["request_id"]
                    intent.update(cancellation_id=body["operation_id"], withdrawn=True)
                    peer["outgoing"] = False
                    if "prepared_until" in peer:
                        peer["authorized"] = False
                    initial = section(state, "outbox").get(origin + "|" + intent["request_id"])
                    if initial and initial["state"] != "complete":
                        initial["state"] = "withdrawn"
                else:
                    raise ProtocolError(404, "not_found")
            return {"operation_id": self.outbox.enqueue(state, origin, body, "federation_requests")}

        return self.store.transaction(transition)

    def _administrative_body(self, kind: str, origin: str) -> dict:
        return {**base(kind), "requesting_domain": self.config.domain, "target_domain": origin}
