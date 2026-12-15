"""ASGI adapter preserving raw paths and repeated headers without framework coercion."""

from __future__ import annotations

import asyncio

from .application import Application
from .protocol import BODY_LIMIT, Outcome, ProtocolError
from .transport import Request


class ASGIApplication:
    def __init__(self, app: Application):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope["type"] == "lifespan":
            while True:
                event = await receive()
                if event["type"] == "lifespan.startup":
                    await send({"type": "lifespan.startup.complete"})
                elif event["type"] == "lifespan.shutdown":
                    await asyncio.to_thread(self.app.close)
                    await send({"type": "lifespan.shutdown.complete"})
                    return
        if scope["type"] != "http":
            return
        raw_path = scope.get("raw_path")
        if raw_path is None:
            raise RuntimeError("The ASGI server must provide raw_path for exact ONCF signatures.")
        path = raw_path.decode("ascii")
        query = scope.get("query_string", b"")
        if query:
            path += "?" + query.decode("latin-1")
        body = bytearray()
        while True:
            event = await receive()
            if event["type"] == "http.disconnect":
                return
            chunk = event.get("body", b"")
            body.extend(chunk[: BODY_LIMIT + 1 - len(body)])
            if len(body) > BODY_LIMIT or not event.get("more_body", False):
                break
        headers = [
            (key.decode("latin-1"), value.decode("latin-1")) for key, value in scope["headers"]
        ]
        request = Request(
            scope["method"],
            path,
            headers,
            bytes(body),
            (scope.get("client") or ("127.0.0.1", 0))[0],
        )
        try:
            if request.has_header("X-Forwarded-For"):
                values = [value for key, value in request.headers if key == "x-forwarded-for"]
                forwarded = ",".join(values)
            else:
                forwarded = None
            request.source = self.app.source(request.source, forwarded)
            response = await asyncio.to_thread(self.app.handle, request)
        except ProtocolError as error:
            response = self.app.gateway.signed(
                request, "unknown", Outcome.error(error.http, error.code)
            )
        response_headers = [
            (name.lower().encode("ascii"), value.encode("latin-1"))
            for name, value in response.headers
        ]
        response_headers.append((b"content-length", str(len(response.body)).encode("ascii")))
        await send(
            {"type": "http.response.start", "status": response.status, "headers": response_headers}
        )
        await send({"type": "http.response.body", "body": response.body})


def create_app():
    return ASGIApplication(Application())
