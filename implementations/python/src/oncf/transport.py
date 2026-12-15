"""Exact HTTP messages and DNS-pinned HTTPS with hostname certificate verification."""

from __future__ import annotations

import http.client
import ipaddress
import socket
import ssl
import time
from dataclasses import dataclass, field
from typing import Protocol
from urllib.parse import urlunsplit

import idna

from .protocol import BODY_LIMIT, ProtocolError, https_url


@dataclass
class Request:
    method: str
    target: str
    headers: list[tuple[str, str]] | dict[str, str | list[str]]
    body: bytes
    source: str = "127.0.0.1"

    def __post_init__(self):
        if isinstance(self.headers, dict):
            self.headers = [
                (key, child)
                for key, value in self.headers.items()
                for child in (value if isinstance(value, list) else [value])
            ]
        self.headers = [(key.lower(), value) for key, value in self.headers]

    @property
    def path(self) -> str:
        return self.target.split("?", 1)[0]

    def has_header(self, name: str) -> bool:
        return any(key == name.lower() for key, _ in self.headers)

    def header(self, name: str) -> str:
        values = [value for key, value in self.headers if key == name.lower()]
        if (
            len(values) != 1
            or not values[0]
            or values[0].strip() != values[0]
            or "\r" in values[0]
            or "\n" in values[0]
            or (name.lower().startswith("oncf-") and "," in values[0])
        ):
            raise ProtocolError(401, "invalid_signature")
        return values[0]


@dataclass
class Response:
    status: int
    headers: list[tuple[str, str]] | dict[str, str | list[str]]
    body: bytes
    _request: Request = field(init=False, repr=False)

    def __post_init__(self):
        self._request = Request("POST", "/", self.headers, b"")
        self.headers = self._request.headers

    def header(self, name: str) -> str:
        # Inspect the current list, including any test/integration middleware changes.
        return Request("POST", "/", self.headers, b"").header(name)

    def has_header(self, name: str) -> bool:
        return any(key.lower() == name.lower() for key, _ in self.headers)


class Transport(Protocol):
    def exchange(
        self, method: str, url: str, headers: dict[str, str], body: bytes | None
    ) -> Response: ...


_SPECIAL = tuple(
    ipaddress.ip_network(value)
    for value in (
        "0.0.0.0/8",
        "100.64.0.0/10",
        "127.0.0.0/8",
        "169.254.0.0/16",
        "192.0.0.0/24",
        "192.0.2.0/24",
        "192.88.99.0/24",
        "198.18.0.0/15",
        "198.51.100.0/24",
        "203.0.113.0/24",
        "224.0.0.0/4",
        "240.0.0.0/4",
        "::/96",
        "::ffff:0:0/96",
        "64:ff9b::/96",
        "64:ff9b:1::/48",
        "100::/64",
        "2001::/23",
        "2001:db8::/32",
        "2002::/16",
        "fc00::/7",
        "fe80::/10",
        "ff00::/8",
    )
)


def public_address(address: str) -> bool:
    try:
        ip = ipaddress.ip_address(address)
        return (
            ip.is_global
            and not ip.is_multicast
            and not any(ip in network for network in _SPECIAL if ip.version == network.version)
            and (ip.version == 4 or ip in ipaddress.ip_network("2000::/3"))
        )
    except ValueError:
        return False


class _PinnedHTTPSConnection(http.client.HTTPSConnection):
    def __init__(self, host: str, port: int, addresses: list, timeout: float):
        super().__init__(host, port, timeout=timeout, context=ssl.create_default_context())
        self._addresses = addresses

    def connect(self):
        last_error = None
        deadline = time.monotonic() + self.timeout
        for family, kind, protocol, _, address in self._addresses:
            raw = socket.socket(family, kind, protocol)
            try:
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    raise TimeoutError("HTTPS connection deadline reached.")
                raw.settimeout(remaining)
                raw.connect(
                    address
                )  # Address already resolved and validated; no second DNS lookup.
                self.sock = self._context.wrap_socket(raw, server_hostname=self.host)
                return
            except OSError as error:
                last_error = error
                raw.close()
        raise last_error or OSError("No usable public address.")


class PublicHTTP:
    def exchange(
        self, method: str, url: str, headers: dict[str, str], body: bytes | None
    ) -> Response:
        parts = https_url(url, endpoint=True)
        try:
            host = idna.encode(parts.hostname, uts46=True).decode("ascii")
        except idna.IDNAError:
            host = parts.hostname
        connection = None
        try:
            addresses = socket.getaddrinfo(host, parts.port or 443, type=socket.SOCK_STREAM)
            if not addresses or any(not public_address(address[4][0]) for address in addresses):
                raise ProtocolError(503, "service_unavailable")
            connection = _PinnedHTTPSConnection(host, parts.port or 443, addresses, 15)
            connection.request(
                method, urlunsplit(("", "", parts.path or "/", "", "")), body=body, headers=headers
            )
            response = connection.getresponse()
            if 300 <= response.status < 400:
                raise ProtocolError(503, "service_unavailable")
            chunks, length, deadline = [], 0, time.monotonic() + 20
            while True:
                if time.monotonic() > deadline:
                    raise TimeoutError("HTTPS response deadline reached.")
                chunk = response.read1(min(65536, BODY_LIMIT + 1 - length))
                if not chunk:
                    break
                chunks.append(chunk)
                length += len(chunk)
                if length > BODY_LIMIT:
                    raise ProtocolError(503, "service_unavailable")
            return Response(response.status, response.getheaders(), b"".join(chunks))
        except (OSError, http.client.HTTPException, UnicodeError) as error:
            raise ProtocolError(503, "service_unavailable") from error
        finally:
            if connection is not None:
                connection.close()
