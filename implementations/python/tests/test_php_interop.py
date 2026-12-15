"""Optional cross-language checks against the repository's independent PHP receiver."""

from __future__ import annotations

import base64
import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from urllib.parse import urlsplit

from oncf.protocol import ProtocolError, encode_json, new_uuid, parse_json
from oncf.transport import Request, Response

from .support import TestClock, authorize, create, make_app, operation, rules, update

PHP = os.environ.get("ONCF_TEST_PHP")


class PHPPeer:
    def __init__(self, executable, directory, clock):
        self.executable, self.clock = executable, clock
        self.apps = {}
        self.database = str(Path(directory) / "php.sqlite")
        self.python = None

    def call(self, **packet):
        packet.update(
            database=self.database, time=self.clock.now(), discovery=self.python.discovery.local()
        )
        result = subprocess.run(
            [self.executable, str(Path(__file__).with_name("php_peer.php"))],
            input=encode_json(packet),
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            check=True,
            timeout=20,
        )
        return json.loads(result.stdout)

    def exchange(self, method, url, headers, body):
        parts = urlsplit(url)
        if parts.hostname != "php.example":
            raise ProtocolError(503, "service_unavailable")
        result = self.call(
            action="receive",
            method=method,
            path=parts.path,
            headers=headers,
            body=base64.b64encode(body or b"").decode(),
        )
        return Response(result["status"], result["headers"], base64.b64decode(result["body"]))


@unittest.skipUnless(PHP, "Set ONCF_TEST_PHP to a PHP 8.6 executable to run cross-language checks.")
class PHPInteropTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.clock = TestClock()
        self.peer = PHPPeer(PHP, self.directory.name, self.clock)
        self.app = make_app(self, "python.example", self.peer, self.clock)
        self.peer.python = self.app
        agreement, relationship = new_uuid(), new_uuid()
        self.peer.call(action="configure", rules=rules(agreement), relationship=relationship)
        authorize(self.app, "php.example", agreement, relationship)

    def test_python_operations_and_response_verification_against_php(self):
        first = create("python.example")
        self.assertEqual(
            "success", self.app.client.send("php.example", "federation", first).body["code"]
        )
        third = update(3, "python.example")
        self.assertEqual(202, self.app.client.send("php.example", "updates", third).http)
        self.assertEqual(
            "success",
            self.app.client.send(
                "php.example", "skips", operation("skip", 2, "c@python.example")
            ).body["code"],
        )
        self.assertEqual(
            "success", self.app.client.send("php.example", "updates", third).body["code"]
        )
        self.assertEqual(
            "success",
            self.app.client.send(
                "php.example", "deletions", operation("delete", 8, "c@python.example")
            ).body["code"],
        )
        self.assertEqual(
            "success", self.app.client.send("php.example", "federation", first).body["code"]
        )
        self.assertEqual(
            "comment_deleted",
            self.app.client.send("php.example", "updates", update(9, "python.example")).body[
                "code"
            ],
        )

    def test_php_signatures_are_accepted_by_python(self):
        result = self.peer.call(
            action="sign", operation=create("php.example"), path="/oncf/v1/comments"
        )
        response = self.app.handle(
            Request(
                "POST",
                "/oncf/v1/comments",
                result["headers"],
                base64.b64decode(result["body"]),
                "198.51.100.10",
            )
        )
        self.assertEqual(200, response.status)
        self.assertEqual("success", parse_json(response.body)["code"])
