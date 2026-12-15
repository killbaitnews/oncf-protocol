"""Manually approved relationship rules, authorization, health, and IP restrictions."""

from __future__ import annotations

import copy
import ipaddress

from .protocol import (
    LINKS,
    Clock,
    Outcome,
    ProtocolError,
    fields,
    object_value,
    timestamp,
    uuid_value,
)
from .store import entry, section


def in_network(address: str, network: str) -> bool:
    try:
        ip = ipaddress.ip_address(address)
        if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
            ip = ip.ipv4_mapped
        return ip in ipaddress.ip_network(network, strict=False)
    except ValueError:
        return False


class Peers:
    def __init__(self, config, clock: Clock):
        self.config = config
        self.clock = clock

    def authorized(self, peer: dict) -> bool:
        return peer.get("authorized", False) and (
            "prepared_until" not in peer
            or timestamp(peer["prepared_until"], True)[0] > self.clock.now()
        )

    def accepting(self, peer: dict) -> bool:
        return (
            self.authorized(peer)
            and peer.get("accepting", True)
            and all(
                not peer.get("links", {}).get(name, False) or self.config.capabilities[name]
                for name in LINKS
            )
        )

    def health(self, state: dict, domain: str) -> dict:
        peer = entry(state, "peers", domain)
        authorized = self.authorized(peer)
        capabilities = self.config.capabilities.copy()
        for name in LINKS:
            capabilities[name] = (
                authorized and peer.get("links", {}).get(name, False) and capabilities[name]
            )
        return {
            **Outcome.make(200, "processed", "success").body,
            "requesting_domain": domain,
            "responding_domain": self.config.domain,
            "authenticated": True,
            "authorized": authorized,
            "relationship_id": peer.get("relationship_id") if authorized else None,
            "agreement_id": peer.get("agreement_id") if authorized else None,
            "federation_status": "active"
            if authorized and peer.get("outgoing", False) and "prepared_until" not in peer
            else "paused",
            "accepting_operations": self.accepting(peer),
            "supported_comment_languages": self.config.languages.copy(),
            "capabilities": capabilities,
        }

    def rules(self, state: dict, domain: str, value: dict) -> None:
        agreement = uuid_value(value, "agreement_id")
        links = object_value(value.get("links"))
        fields(links, set(LINKS))
        if any(
            type(links.get(name)) is not bool
            or (links[name] and not self.config.capabilities[name])
            for name in LINKS
        ):
            raise ProtocolError()
        addresses, scopes = value.get("source_ips", []), value.get("ip_scope", [])
        if not isinstance(addresses, list) or not isinstance(scopes, list):
            raise ProtocolError()
        try:
            for address in addresses:
                if not isinstance(address, str):
                    raise ValueError()
                ipaddress.ip_network(address, strict=False)
        except ValueError as error:
            raise ProtocolError() from error
        if any(scope not in ("health", "control", "federation-requests") for scope in scopes):
            raise ProtocolError()
        rules = {
            "agreement_id": agreement,
            "valid": True,
            "links": copy.deepcopy(links),
            "source_ips": addresses.copy(),
            "ip_scope": scopes.copy(),
        }
        old = section(state, "rules").get(domain)
        peer = entry(state, "peers", domain)
        if old is not None and old.get("agreement_id") == agreement and old != rules:
            raise ProtocolError(409, "agreement_mismatch")
        if old is not None and old.get("agreement_id") != agreement:
            if self.authorized(peer):
                raise ProtocolError(409, "federation_request_closed")
            for request in section(state, "negotiations").values():
                if request["requesting_domain"] == domain and request["state"] == "accepted":
                    self._close(request)
        section(state, "rules")[domain] = rules
        if not self.authorized(peer):
            peer.update(source_ips=addresses.copy(), ip_scope=scopes.copy())

    def activate(
        self, state: dict, domain: str, relationship: str, agreement: str, outgoing: bool
    ) -> None:
        rules = section(state, "rules").get(domain, {})
        if not rules.get("valid") or rules.get("agreement_id") != agreement:
            raise ProtocolError(409, "agreement_mismatch")
        peer = entry(state, "peers", domain)
        if (self.authorized(peer) and peer.get("relationship_id") != relationship) or (
            peer.get("revoked", False) and peer.get("relationship_id") == relationship
        ):
            raise ProtocolError(409, "federation_request_closed")
        peer.update(
            authorized=True,
            revoked=False,
            relationship_id=relationship,
            agreement_id=agreement,
            outgoing=outgoing,
            accepting=True,
        )
        peer.pop("prepared_until", None)
        for name in ("links", "source_ips", "ip_scope"):
            peer[name] = copy.deepcopy(rules[name])

    def revoke(self, state: dict, domain: str) -> None:
        peer = entry(state, "peers", domain)
        peer.update(authorized=False, outgoing=False, revoked=True)
        peer.pop("prepared_until", None)
        entry(state, "rules", domain)["valid"] = False
        for request in section(state, "negotiations").values():
            if request["requesting_domain"] == domain and request["state"] in (
                "pending",
                "accepted",
            ):
                self._close(request)
        intent = section(state, "outgoing_intents").get(domain)
        if intent:
            intent["withdrawn"] = True
            item = section(state, "outbox").get(domain + "|" + intent["request_id"])
            if item and item["state"] != "complete":
                item["state"] = "withdrawn"

    def _close(self, request: dict) -> None:
        request.update(
            state="expired"
            if timestamp(request["expires_at"], True)[0] <= self.clock.now()
            else "rejected",
            decided_at=self.clock.timestamp(),
        )

    def source(self, peer: dict, endpoint: str, source: str) -> None:
        applies = endpoint in (
            "comments",
            "updates",
            "deletions",
            "skips",
            "batch",
        ) or endpoint in peer.get("ip_scope", [])
        addresses = peer.get("source_ips", [])
        if applies and addresses and not any(in_network(source, network) for network in addresses):
            raise ProtocolError(403, "source_ip_not_allowed")
