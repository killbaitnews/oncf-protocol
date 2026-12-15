"""Shared vectors, ordering, moderation, strict JSON, and negotiation boundaries."""

from __future__ import annotations

import copy
import json
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from tempfile import TemporaryDirectory

from oncf import VERSION
from oncf.crypto import request_input, response_input, verify
from oncf.protocol import (
    Outcome,
    ProtocolError,
    canonical,
    encode_json,
    fingerprint,
    new_uuid,
    parse_json,
)
from oncf.store import entry, section

from .support import (
    TestClock,
    admin,
    administrative,
    authorize,
    create,
    inspect,
    make_app,
    negotiate,
    operation,
    process,
    rules,
    update,
)

ROOT = Path(__file__).resolve().parents[3]
VECTORS = json.loads((ROOT / "TEST_VECTORS.json").read_text(encoding="utf-8"))
SCENARIOS = json.loads((ROOT / "FEDERATION_SCENARIOS.json").read_text(encoding="utf-8"))


class FixtureTests(unittest.TestCase):
    pass


def fingerprint_test(fixture):
    def run(self):
        for raw in fixture["bodies_utf8"]:
            value = parse_json(raw)
            self.assertEqual(fixture["canonical_utf8"], canonical(value))
            self.assertEqual(fixture["sha256"], fingerprint(value))

    return run


for index, fixture in enumerate(VECTORS["fingerprints"]):
    setattr(FixtureTests, f"test_fingerprint_{index}", fingerprint_test(fixture))


def signature_test(exchange):
    def run(self):
        keys = {key["domain"]: key["public_key"] for key in VECTORS["keys"]}
        for side in ("request", "response"):
            message = exchange[side]
            headers = message["headers"]
            import hashlib

            self.assertEqual(
                headers["ONCF-Content-Hash"],
                hashlib.sha256(message["body_utf8"].encode()).hexdigest(),
            )
            if side == "request":
                value = request_input(
                    VERSION,
                    message["method"],
                    message["path"],
                    headers["ONCF-Domain"],
                    message["receiver_domain"],
                    headers["ONCF-Key-Id"],
                    headers["ONCF-Timestamp"],
                    headers["ONCF-Nonce"],
                    headers["ONCF-Content-Hash"],
                    headers["ONCF-Request-Id"],
                )
            else:
                value = response_input(
                    VERSION,
                    message["http_status"],
                    exchange["request"]["method"],
                    exchange["request"]["path"],
                    headers["ONCF-Domain"],
                    exchange["request"]["headers"]["ONCF-Domain"],
                    headers["ONCF-Key-Id"],
                    headers["ONCF-Timestamp"],
                    headers["ONCF-Request-Id"],
                    headers["ONCF-Content-Hash"],
                )
            self.assertEqual(message["canonical_utf8"], value)
            self.assertTrue(verify(value, headers["ONCF-Signature"], keys[headers["ONCF-Domain"]]))
            self.assertFalse(
                verify(value + "x", headers["ONCF-Signature"], keys[headers["ONCF-Domain"]])
            )

    return run


for index, exchange in enumerate(
    [
        {"request": VECTORS["request"], "response": VECTORS["response"]},
        *VECTORS["federation_exchanges"],
    ]
):
    setattr(FixtureTests, f"test_signed_exchange_{index}", signature_test(exchange))


class JsonTests(unittest.TestCase):
    def test_url_normalization_preserves_nontracking_semantics(self):
        from oncf.protocol import news_url

        self.assertEqual("https://news.example/a/?", news_url("HTTPS://NEWS.example/a/?#fragment"))
        self.assertEqual(
            "https://news.example/a/", news_url("https://news.example/a/?utm_source=x")
        )
        self.assertEqual(
            "https://[2606:4700:4700::1111]/a?x=1",
            news_url("https://[2606:4700:4700::1111]/a?utm_source=x&x=1#f"),
        )
        self.assertEqual("https://xn--bcher-kva.example/a", news_url("https://BÜCHER.example/a"))

    def test_canonical_unicode_controls_and_object_identity(self):
        value = parse_json('{"\\ud800\\udc00":1,"\\ue000":2,"x":"\\n\\t","0":{},"a":[],"zero":-0}')
        self.assertEqual(
            '{"0":{},"a":[],"x":"\\u000a\\u0009","zero":0,"\ue000":2,"\U00010000":1}',
            canonical(value),
        )
        self.assertEqual("225c5c5c2222", canonical('\\"').encode().hex())
        self.assertEqual('{"\\u0000":1}', canonical(parse_json('{"\\u0000":1}')))

    def test_booleans_cannot_be_sequences(self):
        app = make_app(self)
        authorize(app)
        body = create()
        body["sequence"] = True
        self.assertEqual("invalid_request", process(app, body).body["code"])


def invalid_json_test(raw):
    def run(self):
        with self.assertRaises(ProtocolError):
            parse_json(raw)

    return run


for index, raw in enumerate(
    [
        '{"a":1,"a":2}',
        '{"a":1,"\\u0061":2}',
        '{"x":-1}',
        '{"x":1.0}',
        '{"x":1e3}',
        '{"x":9007199254740992}',
        '{"x":"\\ud800"}',
        "{} {}",
        "[1,]",
        '{"a":}',
        '{"x":01}',
        b'{"x":"\xff"}',
        '{"x":NaN}',
        '{"x":Infinity}',
    ]
):
    setattr(JsonTests, f"test_reject_invalid_json_{index}", invalid_json_test(raw))


class OperationTests(unittest.TestCase):
    def setUp(self):
        self.clock = TestClock()
        self.app = make_app(self, clock=self.clock)
        authorize(self.app)

    def test_ordered_drain_and_live_pending_retry(self):
        process(self.app, create())
        third = update(3)
        self.assertEqual(202, process(self.app, third).http)
        self.assertEqual(2, process(self.app, third).body["details"]["expected_sequence"])
        process(self.app, update(2))
        self.assertEqual(200, process(self.app, third).http)
        self.assertEqual("edit-3", inspect(self.app, "comments")["c@origin.example"]["content"])

    def test_delete_crosses_gaps_and_preserves_history(self):
        first, pending = create(), update(9)
        process(self.app, first)
        process(self.app, pending)
        self.assertEqual("success", process(self.app, operation("delete", 5)).body["code"])
        self.assertEqual({}, inspect(self.app, "comments"))
        self.assertEqual({}, inspect(self.app, "payloads"))
        self.assertEqual("comment_deleted", process(self.app, pending).body["code"])
        self.assertEqual("success", process(self.app, first).body["code"])
        self.assertEqual("comment_deleted", process(self.app, update(2)).body["code"])
        first["comment"]["content"] = "changed"
        self.assertEqual("duplicate_operation_conflict", process(self.app, first).body["code"])
        self.assertNotIn("Author", json.dumps(inspect(self.app, "operations")))

    def test_unknown_delete_is_permanent(self):
        process(self.app, operation("delete", 20))
        self.assertEqual("comment_deleted", process(self.app, create()).body["code"])

    def test_skip_preserves_content_and_finalizes_only_covered_pending(self):
        process(self.app, create())
        fourth, seventh = update(4), update(7)
        process(self.app, fourth)
        process(self.app, seventh)
        self.assertEqual("success", process(self.app, operation("skip", 5)).body["code"])
        self.assertEqual("sequence_skipped", process(self.app, fourth).body["code"])
        self.assertEqual(202, process(self.app, seventh).http)
        self.assertEqual(
            "Hello\nworld", inspect(self.app, "comments")["c@origin.example"]["content"]
        )
        self.assertEqual("stale_operation", process(self.app, update(3)).body["code"])
        process(self.app, update(6))
        self.assertEqual("success", process(self.app, seventh).body["code"])

    def test_skip_requires_create_and_rejection_is_final(self):
        body = operation("skip", 5)
        self.assertEqual("recovery_requires_create", process(self.app, body).body["code"])
        process(self.app, create())
        self.assertEqual("recovery_requires_create", process(self.app, body).body["code"])
        self.assertEqual("success", process(self.app, operation("skip", 5)).body["code"])

    def test_expired_payload_preserves_reservation_and_accepts_resupply(self):
        process(self.app, create())
        third = update(3)
        process(self.app, third)
        self.clock.time += 604800
        self.app.store.transaction(self.app.operations.expire)
        self.assertEqual(
            "pending_expired",
            inspect(self.app, "operations")["origin.example|" + third["operation_id"]]["result"][
                "body"
            ]["code"],
        )
        self.assertEqual("sequence_conflict", process(self.app, update(3)).body["code"])
        process(self.app, update(2))
        self.assertEqual("success", process(self.app, third).body["code"])

    def test_pending_retries_do_not_extend_expiry(self):
        process(self.app, create())
        third = update(3)
        process(self.app, third)
        self.clock.time += 518400
        process(self.app, third)
        self.clock.time += 86400
        self.app.store.transaction(self.app.operations.expire)
        self.assertEqual({}, inspect(self.app, "payloads"))

    def test_capability_rejection_does_not_reserve_and_remains_final(self):
        process(self.app, create())
        self.app.config.capabilities["supports_edits"] = False
        second = update(2)
        self.assertEqual("unsupported_capability", process(self.app, second).body["code"])
        self.app.config.capabilities["supports_edits"] = True
        self.assertEqual("success", process(self.app, update(2)).body["code"])
        self.assertEqual("unsupported_capability", process(self.app, second).body["code"])

    def test_buffered_capability_decision_survives_change(self):
        process(self.app, create())
        third = update(3)
        process(self.app, third)
        self.app.config.capabilities["supports_edits"] = False
        process(self.app, operation("skip", 2))
        self.assertEqual("success", process(self.app, third).body["code"])

    def test_state_dependent_rejection_consumes_sequence(self):
        process(self.app, create())
        bad = update(2)
        bad["comment"]["updated_at"] = "2026-12-15T08:00:00Z"
        self.assertEqual("invalid_request", process(self.app, bad).body["code"])
        self.assertEqual("success", process(self.app, update(3)).body["code"])

    def test_silent_suppression_survives_unblock(self):
        admin(
            self.app, "blocks", {"domain": "origin.example", "author_id": "opaque", "blocked": True}
        )
        self.assertEqual("success", process(self.app, create()).body["code"])
        admin(
            self.app,
            "blocks",
            {"domain": "origin.example", "author_id": "opaque", "blocked": False},
        )
        self.assertEqual("success", process(self.app, update(2)).body["code"])
        self.assertEqual({}, inspect(self.app, "comments"))
        self.assertEqual("success", process(self.app, operation("delete", 5)).body["code"])

    def test_unknown_parent_suppresses_reply_stream(self):
        body = create()
        body["comment"]["in_reply_to"] = "parent@origin.example"
        self.assertEqual("reply_target_unknown", process(self.app, body).body["code"])
        self.assertEqual("success", process(self.app, update(2)).body["code"])
        self.assertEqual({}, inspect(self.app, "comments"))

    def test_deleted_parent_accepts_reply_and_reply_survives(self):
        parent = operation("delete", 1, "parent@origin.example")
        process(self.app, parent)
        body = create()
        body["comment"]["in_reply_to"] = "parent@origin.example"
        self.assertEqual("success", process(self.app, body).body["code"])
        process(self.app, parent)
        self.assertIn("c@origin.example", inspect(self.app, "comments"))

    def test_pauses_still_allow_delete_and_final_retries(self):
        first = create()
        process(self.app, first)
        self.app.store.transaction(
            lambda state: entry(state, "peers", "origin.example").update(
                outgoing=False, accepting=False
            )
        )
        self.assertEqual("success", process(self.app, first).body["code"])
        self.assertEqual("federation_paused", process(self.app, update(2)).body["code"])
        self.assertEqual("federation_paused", process(self.app, operation("skip", 3)).body["code"])
        self.assertEqual("success", process(self.app, operation("delete", 8)).body["code"])

    def test_outgoing_pause_does_not_change_incoming_acceptance(self):
        self.app.store.transaction(
            lambda state: entry(state, "peers", "origin.example").update(outgoing=False)
        )
        self.assertEqual("success", process(self.app, create()).body["code"])

    def test_optional_removal_and_omission_preservation(self):
        body = create()
        body["comment"].update(
            comment_url="https://origin.example/c",
            upvotes=3,
            images=[{"url": "https://media.example/i", "mime_type": "image/png"}],
        )
        process(self.app, body)
        patch = update(2)
        patch["comment"].update(comment_url=None, images=[])
        process(self.app, patch)
        visible = inspect(self.app, "comments")["c@origin.example"]
        self.assertNotIn("comment_url", visible)
        self.assertEqual([], visible["images"])
        self.assertEqual(3, visible["upvotes"])
        self.assertEqual("https://news.example/a/?x=1", visible["news_url"])

    def test_immutable_field_rejected_before_admission(self):
        process(self.app, create())
        bad = update(2)
        bad["comment"]["author_name"] = "Author"
        self.assertEqual("invalid_request", process(self.app, bad).body["code"])
        self.assertEqual("success", process(self.app, update(2)).body["code"])

    def test_fractional_time_ordering_beyond_microseconds(self):
        body = create()
        body["comment"]["published_at"] = "2026-12-15T09:00:00.123456789Z"
        process(self.app, body)
        bad = update(2)
        bad["comment"]["updated_at"] = "2026-12-15T09:00:00.123456788Z"
        self.assertEqual("invalid_request", process(self.app, bad).body["code"])

    def test_media_omission_does_not_reject_core_comment(self):
        body = create()
        body["comment"]["images"] = [{"url": "https://media.example/i", "mime_type": "image/png"}]
        self.app.config.capabilities["supports_images"] = False
        self.assertEqual("success", process(self.app, body).body["code"])
        self.assertNotIn("images", inspect(self.app, "comments")["c@origin.example"])

    def test_language_list_is_advisory(self):
        body = create()
        body["comment"]["language"] = "de-CH-1901"
        self.assertEqual("success", process(self.app, body).body["code"])

    def test_control_sequence_is_monotonic_and_shares_id_scope(self):
        first = create()
        process(self.app, first)

        def control(sequence, pause):
            return {
                "protocol_version": VERSION,
                "operation": "federation.pause" if pause else "federation.resume",
                "operation_id": new_uuid(),
                "control_sequence": sequence,
                "reason": "maintenance",
                "timestamp": self.clock.timestamp(),
            }

        resume, pause = control(3, False), control(2, True)

        def run(body):
            return self.app.store.transaction(
                lambda state: self.app.operations.control(state, "origin.example", body)
            )

        self.assertEqual("success", run(resume).body["code"])
        self.assertEqual("stale_operation", run(pause).body["code"])
        pause["operation_id"] = first["operation_id"]
        self.assertEqual("duplicate_operation_conflict", run(pause).body["code"])
        self.assertTrue(inspect(self.app, "peers")["origin.example"]["remote_outgoing"])

    def test_concurrent_sequence_claims_have_one_owner(self):
        process(self.app, create())
        with ThreadPoolExecutor(max_workers=4) as executor:
            results = list(
                executor.map(lambda _: process(self.app, update(2)).body["code"], range(12))
            )
        self.assertEqual(1, results.count("success"))
        self.assertEqual(11, results.count("sequence_conflict"))

    def test_unknown_extension_keys_survive_pending_persistence(self):
        process(self.app, create())
        body = update(3)
        body["x_opaque"] = {"\0": 1, "0": {}, "a": []}
        self.assertEqual(202, process(self.app, body).http)
        process(self.app, update(2))
        self.assertEqual("success", process(self.app, body).body["code"])

    def test_minimal_results_exclude_content_and_response_metadata(self):
        result = Outcome.make(200, "accepted", "success", new_uuid())
        result.body.update(
            content="private",
            local_comment_url="https://local.example/c",
            contact_emails=["admin@example.com"],
        )
        raw = encode_json(result.record())
        for secret in (b"private", b"local.example", b"admin@example.com"):
            self.assertNotIn(secret, raw)

    def test_identity_and_outcomes_survive_reopening_database(self):
        with TemporaryDirectory() as directory:
            path = str(Path(directory) / "state.sqlite")
            # Explicitly close before deleting files on Windows.
            from oncf.application import Application
            from oncf.config import Config

            first = Application(Config(database=path), self.clock)
            try:
                authorize(first)
                body = create()
                process(first, body)
                public = first.identity.public
            finally:
                first.close()
            second = Application(Config(database=path), self.clock)
            try:
                self.assertEqual(public, second.identity.public)
                self.assertEqual("success", process(second, body).body["code"])
            finally:
                second.close()


class NegotiationTests(unittest.TestCase):
    def test_feature_withdrawal_preserves_existing_request(self):
        app = make_app(self)
        body = administrative("federation.request")
        body["contact_emails"] = ["admin@origin.example"]
        negotiate(app, body)
        app.config.automatic_federation = False
        self.assertEqual(202, negotiate(app, body).http)
        self.assertEqual(
            "federation_requests_disabled",
            negotiate(app, administrative("federation.request")).body["code"],
        )
        changed = copy.deepcopy(body)
        changed["contact_emails"] = ["other@origin.example"]
        self.assertEqual("duplicate_operation_conflict", negotiate(app, changed).body["code"])
        self.assertNotIn("admin@origin.example", json.dumps(inspect(app, "operations")))

    def test_crossed_and_duplicate_outstanding_requests_conflict(self):
        app = make_app(self)
        negotiate(app, administrative("federation.request"))
        self.assertEqual(
            "federation_request_conflict",
            negotiate(app, administrative("federation.request")).body["code"],
        )
        app = make_app(self)
        app.store.transaction(
            lambda state: section(state, "outgoing_intents").update(
                {"origin.example": {"request_id": new_uuid()}}
            )
        )
        self.assertEqual(
            "federation_request_conflict",
            negotiate(app, administrative("federation.request")).body["code"],
        )


def scenario_test(scenario):
    def run(self):
        clock = TestClock()
        app = make_app(self, clock=clock)
        agreement = new_uuid()
        admin(app, "peers/origin.example/rules", rules(agreement))
        original = administrative("federation.request")
        self.assertEqual(202, negotiate(app, original).http)
        last_confirm = None
        for index, event in enumerate(scenario["events"]):
            response = None
            if event == "manual_accept":
                app.store.transaction(
                    lambda state: app.negotiations.decide(
                        state, "origin.example", original["operation_id"], True, agreement
                    )
                )
                response = negotiate(app, original)
            elif event == "manual_reject":
                app.store.transaction(
                    lambda state: app.negotiations.decide(
                        state, "origin.example", original["operation_id"], False, None
                    )
                )
                response = negotiate(app, original)
            elif event == "deadline":
                clock.time += 2592000
                response = negotiate(app, original)
            elif event == "poll":
                response = negotiate(app, original)
            elif event == "revoke_local":
                app.store.transaction(lambda state: app.peers.revoke(state, "origin.example"))
            elif event == "retry_confirm":
                response = negotiate(app, last_confirm)
            elif event in ("confirm", "confirm_wrong_agreement", "confirm_at_deadline"):
                if event == "confirm_at_deadline":
                    clock.time += 2592000
                last_confirm = {
                    **administrative("federation.confirm"),
                    "request_operation_id": original["operation_id"],
                    "agreement_id": new_uuid() if event == "confirm_wrong_agreement" else agreement,
                }
                response = negotiate(app, last_confirm)
            elif event in ("cancel", "cancel_at_deadline"):
                if event == "cancel_at_deadline":
                    clock.time += 2592000
                response = negotiate(
                    app,
                    {
                        **administrative("federation.cancel"),
                        "request_operation_id": original["operation_id"],
                    },
                )
            else:
                raise AssertionError(event)
            if response is not None:
                self.assertEqual(scenario["codes"][index], response.body["code"], event)
                self.assertEqual(scenario["http"][index], response.http, event)
            self.assertEqual(
                scenario["states"][index],
                inspect(app, "negotiations")["origin.example|" + original["operation_id"]]["state"],
                event,
            )
            self.assertEqual(
                scenario["grants"][index],
                inspect(app, "peers").get("origin.example", {}).get("authorized", False),
                event,
            )

    return run


for index, scenario in enumerate(SCENARIOS["cases"]):
    setattr(NegotiationTests, f"test_official_scenario_{index}", scenario_test(scenario))
