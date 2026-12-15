"""Test-only routing that retains real discovery and signature verification."""

from __future__ import annotations

import copy
from urllib.parse import urlsplit

from oncf.admin import base
from oncf.application import Application
from oncf.config import Config
from oncf.protocol import LINKS, Clock, ProtocolError, encode_json, new_uuid, parse_json
from oncf.store import section
from oncf.transport import Request


class TestClock(Clock):
    def __init__(self):
        self.time = 1797328801

    def now(self):
        return self.time


class Network:
    def __init__(self):
        self.apps, self.calls, self.intercept = {}, [], None

    def exchange(self, method, url, headers, body):
        parts = urlsplit(url)
        if parts.hostname not in self.apps:
            raise ProtocolError(503, "service_unavailable")
        target = parts.path or "/"
        if parts.query:
            target += "?" + parts.query
        request = Request(method, target, headers, body or b"", "198.51.100.10")
        self.calls.append((parts.hostname, copy.deepcopy(request)))
        response = self.apps[parts.hostname].handle(request)
        if self.intercept is not None:
            response = self.intercept(parts.hostname, request, response)
        return response


def make_app(case, domain="receiver.example", network=None, clock=None, database=":memory:"):
    config = Config(domain=domain, database=database, admin_token="test-secret")
    app = Application(config, clock or TestClock(), network or Network())
    case.addCleanup(app.close)
    if network is not None:
        network.apps[domain] = app
    return app


def rules(agreement):
    return {
        "agreement_id": agreement,
        "links": dict.fromkeys(LINKS, False),
        "source_ips": [],
        "ip_scope": [],
    }


def authorize(app, domain="origin.example", agreement=None, relationship=None):
    def activate(state):
        chosen = agreement or new_uuid()
        app.peers.rules(state, domain, rules(chosen))
        app.peers.activate(state, domain, relationship or new_uuid(), chosen, True)

    app.store.transaction(activate)


def operation(kind, sequence, comment="c@origin.example"):
    return {**base(kind), "comment_id": comment, "sequence": sequence}


def create(domain="origin.example", local="c"):
    comment = local + "@" + domain
    return {
        **operation("create", 1, comment),
        "comment": {
            "id": comment,
            "original_domain": domain,
            "news_url": "https://NEWS.example/a/?utm_source=test&x=1#fragment",
            "author_id": "opaque",
            "author_name": "Author",
            "content": "Hello\nworld",
            "published_at": "2026-12-15T09:00:00Z",
            "language": "en",
        },
    }


def update(sequence, domain="origin.example"):
    comment = "c@" + domain
    return {
        **operation("update", sequence, comment),
        "update_type": "content",
        "comment": {
            "id": comment,
            "content": "edit-" + str(sequence),
            "updated_at": "2026-12-15T10:00:00Z",
        },
    }


def process(app, body):
    return app.store.transaction(
        lambda state: app.operations.process(state, "origin.example", body)
    )


def inspect(app, name):
    return app.store.transaction(lambda state: copy.deepcopy(section(state, name)))


def admin(app, route, body=None, method="POST"):
    response = app.handle(
        Request(
            method,
            "/admin/oncf/" + route,
            {"Authorization": "Bearer test-secret", "Content-Type": "application/json"},
            encode_json({} if body is None else body),
        )
    )
    if response.status != 200:
        raise AssertionError(f"Admin {route} failed: {response.body!r}")
    return parse_json(response.body)


def administrative(kind, origin="origin.example"):
    return {**base(kind), "requesting_domain": origin, "target_domain": "receiver.example"}


def negotiate(app, body):
    return app.store.transaction(
        lambda state: app.negotiations.handle(state, "origin.example", body)
    )


def connect(case, clock=None):
    network, clock = Network(), clock or TestClock()
    a = make_app(case, "a.example", network, clock)
    b = make_app(case, "b.example", network, clock)
    agreement, relationship = new_uuid(), new_uuid()
    authorize(a, "b.example", agreement, relationship)
    authorize(b, "a.example", agreement, relationship)
    return a, b, network, clock
