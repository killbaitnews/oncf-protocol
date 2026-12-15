"""Signed multi-node delivery, negotiation, ASGI, transport security, and recovery."""

from __future__ import annotations

import asyncio
import hashlib
import unittest
from unittest.mock import patch

from oncf import VERSION
from oncf.asgi import ASGIApplication
from oncf.crypto import fresh, response_input, sign, verify
from oncf.peers import in_network
from oncf.protocol import LINKS, ProtocolError, encode_json, new_uuid, parse_json
from oncf.store import entry, section
from oncf.transport import PublicHTTP, Request, public_address

from .support import (
    Network,
    TestClock,
    admin,
    administrative,
    authorize,
    connect,
    create,
    inspect,
    make_app,
    negotiate,
    operation,
    rules,
    update,
)


def header(response, name, value):
    response.headers = [
        (key, item) for key, item in response.headers if key.lower() != name.lower()
    ]
    response.headers.append((name.lower(), value))


class IntegrationTests(unittest.TestCase):
    def test_signed_rate_limit_defers_all_request_types_for_the_peer(self):
        a, b, network, clock = connect(self)
        b.config.requests_per_minute = 0
        first = a.client.send("b.example", "federation", create("a.example"))
        self.assertEqual(429, first.http)
        count = len(network.calls)
        with self.assertRaises(ProtocolError) as raised:
            a.client.health("b.example")
        self.assertEqual(first.body["retry_after"], raised.exception.retry_after)
        self.assertEqual(count, len(network.calls))
        clock.time += first.body["retry_after"]
        b.config.requests_per_minute = 600
        self.assertTrue(a.client.health("b.example")["authorized"])

    def test_explicit_recovery_preserves_polling_and_rate_deadlines(self):
        a, _, _, clock = connect(self)
        body = create("a.example")
        del body["sequence"]
        operation_id = admin(a, "outbox/b.example", body)["operation_id"]
        a.store.transaction(
            lambda state: section(state, "outbox")["b.example|" + operation_id].update(
                state="pending", next_at=clock.now() + 300
            )
        )
        admin(a, f"outbox/b.example/{operation_id}/recover")
        self.assertEqual(
            clock.now() + 300, inspect(a, "outbox")["b.example|" + operation_id]["next_at"]
        )

    def test_worker_lock_prevents_concurrent_local_workers(self):
        import tempfile
        from pathlib import Path

        from oncf.cli import worker_lock

        with tempfile.TemporaryDirectory() as directory:
            path = str(Path(directory) / "worker.lock")
            with worker_lock(path), self.assertRaises(RuntimeError):
                with worker_lock(path):
                    self.fail("A second worker must not acquire the same lock.")
            with worker_lock(path):
                pass

    def network(self):
        network = Network()
        a = make_app(self, "origin.example", network)
        b = make_app(self, "receiver.example", network)
        return a, b, network

    def test_signed_transport_and_replay_rejection(self):
        a, b, network = self.network()
        authorize(b)
        self.assertEqual(
            "success", a.client.send("receiver.example", "federation", create()).body["code"]
        )
        request = next(
            call
            for domain, call in network.calls
            if domain == "receiver.example" and call.path == "/oncf/v1/comments"
        )
        response = b.handle(request)
        self.assertEqual(401, response.status)
        self.assertEqual("replay_detected", parse_json(response.body)["code"])

    def test_health_before_authorization_grants_no_comment_access(self):
        a, _, _ = self.network()
        result = a.client.send(
            "receiver.example",
            "health",
            {"protocol_version": VERSION, "requesting_domain": "origin.example"},
        )
        self.assertFalse(result.body["authorized"])
        self.assertIsNone(result.body["relationship_id"])
        self.assertEqual("paused", result.body["federation_status"])
        self.assertTrue(all(result.body["capabilities"][name] is False for name in LINKS))
        self.assertEqual(
            "unauthorized", a.client.send("receiver.example", "federation", create()).body["code"]
        )

    def test_health_requesting_domain_must_match_signature(self):
        a, _, _ = self.network()
        result = a.client.send(
            "receiver.example",
            "health",
            {"protocol_version": VERSION, "requesting_domain": "third.example"},
        )
        self.assertEqual("invalid_request", result.body["code"])

    def test_batch_isolation_and_current_pending_snapshots(self):
        a, b, _ = self.network()
        authorize(b)
        large = create()
        large["comment"]["content"] = "x" * 20001
        batch = {"protocol_version": VERSION, "operations": [large, create(), {}]}
        result = a.client.send("receiver.example", "batch", batch)
        self.assertEqual([413, 200, 400], [row["http_status"] for row in result.body["results"]])
        result = a.client.send(
            "receiver.example",
            "batch",
            {"protocol_version": VERSION, "operations": [update(3), update(2)]},
        )
        self.assertEqual([200, 200], [row["http_status"] for row in result.body["results"]])

    def test_malformed_batch_rejects_all_operations(self):
        a, b, _ = self.network()
        authorize(b)
        body = {
            "protocol_version": VERSION,
            "operations": [create(), {"operation": "federation.confirm"}],
        }
        self.assertEqual(400, a.client.send("receiver.example", "batch", body).http)
        self.assertEqual({}, inspect(b, "operations"))

    def test_duplicate_batch_operation_ids_reject_wrapper(self):
        a, b, _ = self.network()
        authorize(b)
        body = create()
        result = a.client.send(
            "receiver.example", "batch", {"protocol_version": VERSION, "operations": [body, body]}
        )
        self.assertEqual(400, result.http)
        self.assertEqual({}, inspect(b, "operations"))

    def test_signed_rate_advice_matches_header(self):
        a, b, _ = self.network()
        authorize(b)
        b.config.requests_per_minute = 0
        result = a.client.send("receiver.example", "federation", create())
        self.assertEqual(429, result.http)
        self.assertEqual(59, result.body["retry_after"])

    def test_source_ip_denial_reserves_nothing(self):
        a, b, _ = self.network()
        authorize(b)
        b.store.transaction(
            lambda state: entry(state, "peers", "origin.example").update(
                source_ips=["192.0.2.0/24"]
            )
        )
        self.assertEqual(
            "source_ip_not_allowed",
            a.client.send("receiver.example", "federation", create()).body["code"],
        )
        self.assertEqual({}, inspect(b, "operations"))
        self.assertTrue(in_network("::ffff:192.0.2.1", "192.0.2.0/24"))
        self.assertTrue(in_network("2001:db8::1", "2001:db8::/32"))

    def test_review_ip_scopes_apply_before_authorization(self):
        a, b, _ = self.network()
        value = rules(new_uuid())
        value.update(source_ips=["192.0.2.0/24"], ip_scope=["federation-requests"])
        admin(b, "peers/origin.example/rules", value)
        result = a.client.send(
            "receiver.example", "federation_requests", administrative("federation.request")
        )
        self.assertEqual("source_ip_not_allowed", result.body["code"])
        self.assertEqual({}, inspect(b, "negotiations"))

    def test_application_errors_are_signed_with_invalid_correlation(self):
        app = make_app(self)
        request = Request("POST", "/oncf/v1/comments", {"Content-Type": "application/json"}, b"{")
        response = app.handle(request)
        self.assertEqual(400, response.status)
        self.assertEqual("invalid", response.header("ONCF-Request-Id"))
        value = response_input(
            VERSION,
            400,
            "POST",
            request.path,
            app.config.domain,
            "unknown",
            app.config.key_id,
            response.header("ONCF-Timestamp"),
            "invalid",
            hashlib.sha256(response.body).hexdigest(),
        )
        self.assertTrue(verify(value, response.header("ONCF-Signature"), app.identity.public))

    def test_freshness_boundary_conditions(self):
        clock = TestClock()
        for offset in (-300, 60):
            fresh(clock.timestamp(clock.now() + offset), clock)
        for offset in (-301, 61):
            with self.assertRaises(ProtocolError):
                fresh(clock.timestamp(clock.now() + offset), clock)

    def test_retry_uses_fresh_transport_but_unchanged_operation(self):
        a, b, network = self.network()
        authorize(b)
        body = create()
        a.client.send("receiver.example", "federation", body)
        a.client.send("receiver.example", "federation", body)
        calls = [
            call
            for domain, call in network.calls
            if domain == "receiver.example" and call.path == "/oncf/v1/comments"
        ]
        self.assertEqual(2, len(calls))
        self.assertNotEqual(calls[0].header("ONCF-Request-Id"), calls[1].header("ONCF-Request-Id"))
        self.assertNotEqual(calls[0].header("ONCF-Nonce"), calls[1].header("ONCF-Nonce"))
        self.assertEqual(calls[0].body, calls[1].body)

    def test_duplicate_required_header_is_rejected(self):
        a, b, network = self.network()
        authorize(b)
        a.client.send("receiver.example", "federation", create())
        call = next(
            call
            for domain, call in network.calls
            if domain == "receiver.example" and call.path == "/oncf/v1/comments"
        )
        call.headers.append(("oncf-domain", "origin.example"))
        self.assertEqual(401, b.handle(call).status)

    def test_proxy_headers_require_explicit_trust(self):
        app = make_app(self)
        self.assertEqual("198.51.100.1", app.source("198.51.100.1", "203.0.113.1"))
        app.config.trusted_proxies = ["10.0.0.0/8"]
        self.assertEqual("203.0.113.5", app.source("10.0.0.1", "192.0.2.3, 203.0.113.5, 10.1.1.1"))

    def test_complete_signed_negotiation_prepares_incoming_before_confirmation(self):
        clock, network = TestClock(), Network()
        a = make_app(self, "a.example", network, clock)
        b = make_app(self, "b.example", network, clock)
        reference = admin(a, "requests/b.example/start")["operation_id"]
        a.outbox.tick()
        agreement = new_uuid()
        admin(a, "peers/b.example/rules", rules(agreement))
        admin(b, "peers/a.example/rules", rules(agreement))
        admin(b, f"negotiations/a.example/{reference}/accept", {"agreement_id": agreement})
        clock.time += 60
        a.outbox.tick()
        self.assertEqual("accepted", inspect(a, "outgoing_intents")["b.example"]["request_state"])
        admin(a, "requests/b.example/confirm")
        peer = inspect(a, "peers")["b.example"]
        self.assertTrue(peer["authorized"])
        self.assertFalse(peer["outgoing"])
        a.outbox.tick()
        self.assertEqual("confirmed", inspect(b, "negotiations")["a.example|" + reference]["state"])
        self.assertTrue(inspect(a, "peers")["b.example"]["confirmation_verified"])
        admin(a, "peers/b.example/enable-outgoing")
        body = create("a.example")
        del body["sequence"]
        admin(a, "outbox/b.example", body)
        a.outbox.tick()
        self.assertEqual("Hello\nworld", inspect(b, "comments")["c@a.example"]["content"])

    def test_lost_response_retains_identity_and_recovers_final_result(self):
        a, b, network, clock = connect(self)
        body = create("a.example")
        del body["sequence"]
        operation_id = admin(a, "outbox/b.example", body)["operation_id"]
        dropped = False

        def drop(domain, request, response):
            nonlocal dropped
            if request.path == "/oncf/v1/comments" and not dropped:
                dropped = True
                raise ProtocolError(503, "service_unavailable")
            return response

        network.intercept = drop
        a.outbox.tick()
        self.assertIn("c@a.example", inspect(b, "comments"))
        self.assertEqual(1, inspect(a, "outbox")["b.example|" + operation_id]["body"]["sequence"])
        clock.time += 120
        a.outbox.tick()
        self.assertEqual("complete", inspect(a, "outbox")["b.example|" + operation_id]["state"])
        calls = [call.body for _, call in network.calls if call.path == "/oncf/v1/comments"]
        self.assertEqual(2, len(calls))
        self.assertEqual(calls[0], calls[1])

    def test_outgoing_pause_keeps_changes_unsequenced_but_delete_delivers(self):
        a, b, _, _ = connect(self)
        a.store.transaction(lambda state: entry(state, "peers", "b.example").update(outgoing=False))
        body = create("a.example")
        del body["sequence"]
        operation_id = admin(a, "outbox/b.example", body)["operation_id"]
        a.outbox.tick()
        self.assertNotIn("sequence", inspect(a, "outbox")["b.example|" + operation_id]["body"])
        delete = operation("delete", 1, "c@a.example")
        del delete["sequence"]
        delete_id = admin(a, "outbox/b.example", delete)["operation_id"]
        a.outbox.tick()
        self.assertEqual("complete", inspect(a, "outbox")["b.example|" + delete_id]["state"])
        self.assertEqual("superseded", inspect(a, "outbox")["b.example|" + operation_id]["state"])

    def test_seven_day_limit_requires_explicit_recovery(self):
        a, _, network, clock = connect(self)
        body = create("a.example")
        del body["sequence"]
        operation_id = admin(a, "outbox/b.example", body)["operation_id"]

        def drop(domain, request, response):
            if request.path == "/oncf/v1/comments":
                raise ProtocolError(503, "service_unavailable")
            return response

        network.intercept = drop
        a.outbox.tick()
        clock.time += 604800
        a.outbox.tick()
        self.assertEqual(
            "recovery_required", inspect(a, "outbox")["b.example|" + operation_id]["state"]
        )
        network.intercept = None
        admin(a, f"outbox/b.example/{operation_id}/recover")
        a.outbox.tick()
        self.assertEqual("complete", inspect(a, "outbox")["b.example|" + operation_id]["state"])

    def test_transmitted_delete_cannot_be_abandoned_by_skip(self):
        a, _, network, _ = connect(self)
        body = create("a.example")
        del body["sequence"]
        admin(a, "outbox/b.example", body)
        a.outbox.tick()

        def drop(domain, request, response):
            if request.path == "/oncf/v1/deletions":
                raise ProtocolError(503, "service_unavailable")
            return response

        network.intercept = drop
        delete = operation("delete", 2, "c@a.example")
        del delete["sequence"]
        admin(a, "outbox/b.example", delete)
        a.outbox.tick()
        skip = operation("skip", 3, "c@a.example")
        del skip["sequence"]
        skip_id = admin(a, "outbox/b.example", skip)["operation_id"]
        a.outbox.tick()
        item = inspect(a, "outbox")["b.example|" + skip_id]
        self.assertEqual("delete_requires_recovery", item["last_error"])
        self.assertNotIn("sequence", item["body"])

    def test_manual_replacement_reuses_unreserved_sequence_with_new_id(self):
        app = make_app(self)
        old = new_uuid()
        app.store.transaction(
            lambda state: section(state, "outbox").update(
                {
                    "origin.example|" + old: {
                        "domain": "origin.example",
                        "state": "failed",
                        "sequence": 1,
                        "comment_id": "c@receiver.example",
                        "result": {"http": 413, "body": {"code": "payload_too_large"}},
                    }
                }
            )
        )
        body = create("receiver.example")
        del body["sequence"]
        result = admin(
            app,
            f"outbox/origin.example/{old}/replace",
            {"pre_admission_rejection": True, "operation": body},
        )
        self.assertNotEqual(old, result["operation_id"])
        self.assertEqual(
            1,
            inspect(app, "outbox")["origin.example|" + result["operation_id"]]["body"]["sequence"],
        )

    def test_revoked_key_cannot_be_reactivated_in_later_discovery(self):
        a, b, network, _ = connect(self)
        self.assertEqual(b.identity.public, a.discovery.key("b.example", "ed25519-1"))

        def revoke(domain, request, response):
            if domain == "b.example" and request.method == "GET":
                value = parse_json(response.body)
                value["public_keys"][0]["status"] = "revoked"
                response.body = encode_json(value)
            return response

        network.intercept = revoke
        a.discovery.remote("b.example", True)
        with self.assertRaises(ProtocolError):
            a.discovery.key("b.example", "ed25519-1")
        network.intercept = None
        a.discovery.remote("b.example", True)
        with self.assertRaises(ProtocolError):
            a.discovery.key("b.example", "ed25519-1")

    def test_unknown_key_refreshes_discovery_once(self):
        a, _, network, _ = connect(self)
        a.discovery.remote("b.example")
        count = len(network.calls)
        with self.assertRaises(ProtocolError):
            a.discovery.key("b.example", "unknown")
        self.assertEqual(count + 1, len(network.calls))

    def test_key_id_cannot_be_reused_for_another_public_key(self):
        a, _, network, _ = connect(self)
        a.discovery.remote("b.example")
        replacement = make_app(self).identity.public

        def change(domain, request, response):
            if domain == "b.example" and request.method == "GET":
                value = parse_json(response.body)
                value["public_keys"][0]["public_key"] = replacement
                response.body = encode_json(value)
            return response

        network.intercept = change
        with self.assertRaises(ProtocolError):
            a.discovery.remote("b.example", True)

    def test_deadline_precedes_manual_approval_and_remains_durable(self):
        clock = TestClock()
        app = make_app(self, clock=clock)
        agreement = new_uuid()
        admin(app, "peers/origin.example/rules", rules(agreement))
        body = administrative("federation.request")
        negotiate(app, body)
        clock.time += 2592000
        response = app.handle(
            Request(
                "POST",
                f"/admin/oncf/negotiations/origin.example/{body['operation_id']}/accept",
                {"Authorization": "Bearer test-secret"},
                encode_json({"agreement_id": agreement}),
            )
        )
        self.assertEqual(409, response.status)
        self.assertEqual(
            "expired",
            inspect(app, "negotiations")["origin.example|" + body["operation_id"]]["state"],
        )

    def test_administration_requires_token_and_is_disabled_without_one(self):
        app = make_app(self)
        self.assertEqual(403, app.handle(Request("GET", "/admin/oncf/peers", {}, b"")).status)
        app.config.admin_token = ""
        self.assertEqual(404, app.handle(Request("GET", "/admin/oncf/peers", {}, b"")).status)

    def test_private_dns_destination_is_refused_before_connect(self):
        with (
            patch(
                "oncf.transport.socket.getaddrinfo",
                return_value=[(2, 1, 6, "", ("127.0.0.1", 443))],
            ),
            patch("oncf.transport._PinnedHTTPSConnection") as connection,
        ):
            with self.assertRaises(ProtocolError):
                PublicHTTP().exchange("GET", "https://public.example/doc", {}, None)
            connection.assert_not_called()


def tampering_test(kind):
    def run(self):
        clock, network = TestClock(), Network()
        a = make_app(self, "origin.example", network, clock)
        b = make_app(self, "receiver.example", network, clock)
        authorize(b)

        def tamper(domain, request, response):
            if domain != "receiver.example" or request.method != "POST":
                return response
            if kind == "status":
                response.status = 409
            elif kind == "body":
                response.body += b" "
            elif kind == "request-id":
                header(response, "ONCF-Request-Id", new_uuid())
            elif kind == "domain":
                header(response, "ONCF-Domain", "other.example")
            elif kind == "duplicate-header":
                response.headers.append(("oncf-key-id", "ed25519-1"))
            elif kind == "timestamp":
                clock.time += 301
            elif kind == "path":
                header(
                    response,
                    "ONCF-Signature",
                    sign(
                        response_input(
                            VERSION,
                            200,
                            "POST",
                            "/wrong",
                            "receiver.example",
                            "origin.example",
                            "ed25519-1",
                            response.header("ONCF-Timestamp"),
                            response.header("ONCF-Request-Id"),
                            response.header("ONCF-Content-Hash"),
                        ),
                        b.identity.secret,
                    ),
                )
            return response

        network.intercept = tamper
        with self.assertRaises(ProtocolError) as raised:
            a.client.send("receiver.example", "federation", create())
        self.assertEqual("invalid_signature", raised.exception.code)

    return run


for name in ("status", "body", "request-id", "domain", "duplicate-header", "timestamp", "path"):
    setattr(
        IntegrationTests, "test_reject_tampered_" + name.replace("-", "_"), tampering_test(name)
    )


def address_test(address):
    def run(self):
        self.assertFalse(public_address(address))

    return run


for index, address in enumerate(
    (
        "127.0.0.1",
        "10.1.1.1",
        "169.254.169.254",
        "100.64.1.1",
        "::1",
        "fc00::1",
        "fe80::1",
        "2001:db8::1",
        "::ffff:127.0.0.1",
    )
):
    setattr(IntegrationTests, f"test_reject_special_address_{index}", address_test(address))


class ASGITests(unittest.TestCase):
    def request(self, app, path=b"/oncf/v1/comments", headers=None, body=b"{", query=b""):
        events = [{"type": "http.request", "body": body}]
        output = []

        async def receive():
            return events.pop(0)

        async def send(value):
            output.append(value)

        scope = {
            "type": "http",
            "method": "POST",
            "raw_path": path,
            "query_string": query,
            "headers": headers or [(b"content-type", b"application/json")],
            "client": ("198.51.100.1", 1000),
        }
        asyncio.run(ASGIApplication(app)(scope, receive, send))
        return output

    def test_raw_percent_encoded_path_is_bound_to_error_signature(self):
        app = make_app(self)
        output = self.request(app, path=b"/oncf/v1/%63omments")
        start, body = output
        headers = dict(start["headers"])
        self.assertEqual(400, start["status"])
        value = response_input(
            VERSION,
            400,
            "POST",
            "/oncf/v1/%63omments",
            "receiver.example",
            "unknown",
            app.config.key_id,
            headers[b"oncf-timestamp"].decode(),
            "invalid",
            hashlib.sha256(body["body"]).hexdigest(),
        )
        self.assertTrue(verify(value, headers[b"oncf-signature"].decode(), app.identity.public))

    def test_body_limit_is_enforced_before_parsing(self):
        app = make_app(self)
        output = self.request(app, body=b" " * 1048577)
        self.assertEqual(413, output[0]["status"])

    def test_query_is_rejected(self):
        app = make_app(self)
        self.assertEqual(400, self.request(app, query=b"x=1")[0]["status"])
