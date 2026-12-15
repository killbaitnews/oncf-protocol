"""Server, worker, maintenance, and offline key-management commands."""

from __future__ import annotations

import argparse
import json
import os
import sys
import time
from contextlib import contextmanager

from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

from .application import Application
from .asgi import ASGIApplication
from .crypto import b64decode, b64encode, load_secret, sign
from .protocol import Clock, canonical, domain
from .store import section


@contextmanager
def worker_lock(path: str):
    handle = open(path, "a+b")
    try:
        if os.name == "nt":
            import msvcrt

            handle.seek(0, 2)
            if handle.tell() == 0:
                handle.write(b"\0")
                handle.flush()
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl

            fcntl.flock(handle.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError as error:
        handle.close()
        raise RuntimeError("Another ONCF worker is already running for this database.") from error
    try:
        yield
    finally:
        handle.close()


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="ONCF federation server and delivery worker")
    commands = parser.add_subparsers(dest="command", required=True)
    server = commands.add_parser("serve", help="Run the ASGI HTTP server")
    server.add_argument("--host", default="127.0.0.1")
    server.add_argument("--port", type=int, default=8080)
    for name in ("worker", "worker-once", "expire", "keygen"):
        commands.add_parser(name)
    transition = commands.add_parser("key-transition", help="Sign an administrative key transition")
    for name in ("domain", "old_key_id", "new_key_id", "new_public_key"):
        transition.add_argument(name)
    args = parser.parse_args(argv)
    try:
        if args.command == "keygen":
            key = Ed25519PrivateKey.generate()
            print(
                json.dumps(
                    {
                        "secret_key": b64encode(key.private_bytes_raw()),
                        "public_key": b64encode(key.public_key().public_bytes_raw()),
                    }
                )
            )
            return 0
        if args.command == "key-transition":
            clock = Clock()
            b64decode(args.new_public_key, 32)
            record = {
                "domain": domain(args.domain),
                "old_key_id": args.old_key_id,
                "new_key_id": args.new_key_id,
                "new_public_key": args.new_public_key,
                "issued_at": clock.timestamp(),
                "activation_at": clock.timestamp(),
                "expires_at": clock.timestamp(clock.now() + 604_800),
            }
            record["signature"] = sign(
                "ONCF-KEY-TRANSITION-V1\n" + canonical(record),
                load_secret(os.environ["ONCF_SECRET_KEY"]),
            )
            print(json.dumps(record))
            return 0
        app = Application()
        if args.command == "serve":
            import uvicorn

            # Source-IP trust is handled by the application, never by an implicit server default.
            uvicorn.run(ASGIApplication(app), host=args.host, port=args.port, proxy_headers=False)
            return 0
        try:
            if args.command == "expire":

                def expire(state):
                    app.operations.expire(state)
                    for request in section(state, "negotiations").values():
                        app.negotiations.expire(request)

                app.store.transaction(expire)
            else:
                with worker_lock(app.config.database + ".worker.lock"):
                    while True:
                        app.outbox.tick()
                        if args.command == "worker-once":
                            break
                        time.sleep(5)
        finally:
            app.close()
        return 0
    except KeyboardInterrupt:
        return 0
    except Exception as error:
        print(f"ONCF: {error}", file=sys.stderr)
        return 1
