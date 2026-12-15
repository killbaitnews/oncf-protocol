"""Durable per-peer delivery, explicit recovery, and confirmation reconciliation."""

from __future__ import annotations

import copy
import threading

from .protocol import Clock, ProtocolError, uuid_value
from .store import entry, section

ACTIVE = ("queued", "pending")
UNRESOLVED = (*ACTIVE, "recovery_required")


def matching_health(peer: dict, health: dict) -> bool:
    return (
        health.get("authorized", False)
        and peer.get("relationship_id") == health.get("relationship_id")
        and peer.get("agreement_id") == health.get("agreement_id")
    )


class Outbox:
    def __init__(self, config, store, peers, client, clock: Clock, operations):
        self.config, self.store, self.peers, self.client, self.clock, self.operations = (
            config,
            store,
            peers,
            client,
            clock,
            operations,
        )
        self._running = threading.Lock()

    def enqueue(self, state: dict, domain: str, body: dict, endpoint: str) -> str:
        operation_id = uuid_value(body, "operation_id")
        key = domain + "|" + operation_id
        queue = section(state, "outbox")
        if key in queue:
            raise ProtocolError(409, "duplicate_operation_conflict")
        queue[key] = {
            "domain": domain,
            "endpoint": endpoint,
            "body": copy.deepcopy(body),
            "state": "queued",
            "created_at": self.clock.timestamp(),
            "attempts": 0,
            "next_at": 0,
        }
        return operation_id

    def tick(self) -> None:
        if not self._running.acquire(blocking=False):
            return
        try:
            self.store.transaction(self.operations.expire)
            keys = self.store.transaction(
                lambda state: [
                    key
                    for key, item in section(state, "outbox").items()
                    if item["state"] in ACTIVE and item["next_at"] <= self.clock.now()
                ]
            )
            for key in keys:
                self._attempt(key)
            domains = self.store.transaction(
                lambda state: [
                    name
                    for name, peer in section(state, "peers").items()
                    if self.peers.authorized(peer)
                    and peer.get("outgoing", False)
                    and peer.get("last_health_at", 0) + 900 <= self.clock.now()
                ]
            )
            for domain in domains:
                try:
                    health = self.client.health(domain)
                    self._remember_health(domain, health)
                except Exception:
                    self._remember_health(domain, None)
        finally:
            self._running.release()

    def _remember_health(self, domain: str, health: dict | None) -> None:
        def remember(state):
            peer = entry(state, "peers", domain)
            peer.update(
                last_health_at=self.clock.now(),
                health_ok=health is not None and matching_health(peer, health),
            )

        self.store.transaction(remember)

    @staticmethod
    def _backoff(item: dict) -> int:
        return min(3600, 60 << min(6, item["attempts"]))

    def _defer(self, item: dict, code: str, delay: int = 60) -> None:
        item.update(last_error=code, next_at=self.clock.now() + delay)

    def _attempt(self, key: str) -> None:
        item = self.store.transaction(
            lambda state: copy.deepcopy(section(state, "outbox").get(key))
        )
        if item is None or "body" not in item:
            return
        domain, ordinary = (
            item["domain"],
            item["endpoint"] not in ("control", "federation_requests"),
        )
        try:
            health = self.client.health(domain) if ordinary else None
            if ordinary:
                self._remember_health(domain, health)

            def prepare(state):
                current = section(state, "outbox").get(key)
                if current is None or current["state"] not in ACTIVE:
                    return None
                body, peer = current["body"], entry(state, "peers", domain)
                if ordinary and body["operation"] == "skip":
                    if any(
                        other["domain"] == domain
                        and other.get("body", {}).get("comment_id") == body["comment_id"]
                        and other.get("body", {}).get("operation") == "delete"
                        and "first_sent" in other
                        and other["state"] in UNRESOLVED
                        for other in section(state, "outbox").values()
                    ):
                        self._defer(current, "delete_requires_recovery")
                        return None
                if ordinary:
                    if (
                        not self.peers.authorized(peer)
                        or not matching_health(peer, health)
                        or (
                            body["operation"] != "delete"
                            and (
                                not peer.get("outgoing", False)
                                or not health["accepting_operations"]
                            )
                        )
                    ):
                        self._defer(current, "federation_paused")
                        return None
                    if "sequence" not in body and body["operation"] not in ("delete", "skip"):
                        if any(
                            other_key != key
                            and other["domain"] == domain
                            and other.get("body", {}).get("comment_id") == body["comment_id"]
                            and "first_sent" in other
                            and other["state"] in UNRESOLVED
                            for other_key, other in section(state, "outbox").items()
                        ):
                            self._defer(current, "sequence_gap")
                            return None
                    if (
                        body["operation"] == "update"
                        and "first_sent" not in current
                        and not health["capabilities"][
                            "supports_vote_updates"
                            if body["update_type"] == "votes"
                            else "supports_edits"
                        ]
                    ):
                        self._defer(current, "unsupported_capability", 900)
                        return None
                elif current["endpoint"] == "control" and not self.peers.authorized(peer):
                    self._defer(current, "unauthorized")
                    return None
                if (
                    current["endpoint"] != "federation_requests"
                    and "first_sent" in current
                    and current["first_sent"] + 604_800 <= self.clock.now()
                    and not current.get("explicit_recovery", False)
                ):
                    current["state"] = "recovery_required"
                    return None
                if ordinary and "sequence" not in body:
                    stream = domain + "|" + body["comment_id"]
                    sequences = section(state, "outbound_sequences")
                    next_sequence = sequences.get(stream, 0) + 1
                    if (body["operation"] == "create" and next_sequence != 1) or (
                        body["operation"] in ("update", "skip") and next_sequence == 1
                    ):
                        raise ProtocolError(409, "recovery_requires_create")
                    body["sequence"] = sequences[stream] = next_sequence
                if ordinary:
                    current.update(comment_id=body["comment_id"], sequence=body["sequence"])
                current.setdefault("first_sent", self.clock.now())
                current["attempts"] += 1
                return copy.deepcopy(current)

            item = self.store.transaction(prepare)
            if item is None:
                return
            response = self.client.send(domain, item["endpoint"], item["body"])
            confirmation_health = None
            if (
                item["endpoint"] == "federation_requests"
                and response.http == 200
                and response.body["code"] == "federation_confirmed"
            ):
                confirmation_health = self.client.health(domain)

            def finish(state):
                current = section(state, "outbox")[key]
                if current["state"] not in ACTIVE:
                    return
                if response.http == 202:
                    current.update(
                        state="pending", next_at=self.clock.now() + response.body["retry_after"]
                    )
                elif response.http >= 500 or response.http in (401, 403, 429):
                    current.update(
                        state="pending",
                        next_at=self.clock.now()
                        + (
                            response.body["retry_after"]
                            if response.http == 429
                            else self._backoff(current)
                        ),
                    )
                else:
                    current["state"] = "complete" if response.http < 300 else "failed"
                    current.pop("body", None)
                current["result"] = response.record()
                if item["endpoint"] == "federation_requests":
                    self._administrative_result(
                        state, domain, item["body"], response, confirmation_health
                    )
                if (
                    ordinary
                    and response.http == 200
                    and response.body["code"] in ("success", "comment_deleted")
                    and item["body"]["operation"] in ("delete", "skip")
                ):
                    self._finalize_covered(state, domain, item["body"])

            self.store.transaction(finish)
        except Exception as error:
            code = error.code if isinstance(error, ProtocolError) else "service_unavailable"
            retry_after = error.retry_after if isinstance(error, ProtocolError) else None

            def defer(state):
                current = section(state, "outbox").get(key)
                if current is not None and current["state"] in ACTIVE:
                    self._defer(
                        current,
                        code,
                        retry_after
                        if retry_after is not None
                        else self._backoff(item)
                        if item
                        else 60,
                    )

            self.store.transaction(defer)

    def _administrative_result(self, state, domain, request, response, health):
        intents = section(state, "outgoing_intents")
        intent = intents.get(domain)
        reference = (
            request["operation_id"]
            if request["operation"] == "federation.request"
            else request["request_operation_id"]
        )
        if intent is None or intent["request_id"] != reference:
            return
        body = response.body
        if response.http == 202:
            for name in ("request_state", "agreement_id", "approved_at", "expires_at"):
                if name in body:
                    intent[name] = body[name]
        elif response.http == 200:
            intent["request_state"] = body["request_state"]
            peer = entry(state, "peers", domain)
            if body["request_state"] == "confirmed":
                rules = entry(state, "rules", domain)
                if (
                    peer.get("authorized", False)
                    and not intent.get("withdrawn", False)
                    and peer.get("relationship_id") == reference
                    and peer.get("agreement_id") == body.get("agreement_id")
                    and rules.get("valid", False)
                    and rules.get("agreement_id") == peer.get("agreement_id")
                    and health is not None
                    and matching_health(peer, health)
                ):
                    peer.pop("prepared_until", None)
                    peer["confirmation_verified"] = True
            elif body["request_state"] in ("rejected", "expired", "cancelled"):
                if peer.get("relationship_id") == reference and "prepared_until" in peer:
                    peer.update(authorized=False, outgoing=False)
                del intents[domain]

    @staticmethod
    def _finalize_covered(state, domain, sent):
        for item in section(state, "outbox").values():
            body = item.get("body", {})
            if (
                item["domain"] == domain
                and body.get("comment_id") == sent["comment_id"]
                and (
                    sent["operation"] == "delete"
                    or ("sequence" in body and body["sequence"] < sent["sequence"])
                )
            ):
                item.pop("body", None)
                item["state"] = "superseded"
