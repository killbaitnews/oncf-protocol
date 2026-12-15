"""Embeddable protocol application and explicit trusted-proxy source handling."""

from __future__ import annotations

import ipaddress

from .admin import Admin
from .client import Client
from .config import Config
from .crypto import Identity
from .discovery import Discovery
from .gateway import Gateway
from .negotiations import Negotiations
from .operations import Operations
from .outbox import Outbox
from .peers import Peers, in_network
from .protocol import Clock, ProtocolError
from .store import Store
from .transport import PublicHTTP, Request, Response


class Application:
    def __init__(self, config: Config | None = None, clock: Clock | None = None, transport=None):
        self.config = config if config is not None else Config.environment()
        self.clock = clock if clock is not None else Clock()
        self.transport = transport if transport is not None else PublicHTTP()
        self.store = Store(self.config.database)
        self.identity = Identity(self.config, self.store, self.clock)
        self.peers = Peers(self.config, self.clock)
        self.operations = Operations(self.config, self.peers, self.clock)
        self.negotiations = Negotiations(self.config, self.peers, self.clock)
        self.discovery = Discovery(
            self.config, self.store, self.identity, self.clock, self.transport
        )
        self.client = Client(self.config, self.identity, self.discovery, self.clock, self.transport)
        self.outbox = Outbox(
            self.config, self.store, self.peers, self.client, self.clock, self.operations
        )
        self.gateway = Gateway(
            self.config,
            self.store,
            self.identity,
            self.clock,
            self.discovery,
            self.peers,
            self.operations,
            self.negotiations,
        )
        self.admin = Admin(
            self.config,
            self.store,
            self.peers,
            self.negotiations,
            self.outbox,
            self.client,
            self.discovery,
            self.clock,
        )

    def handle(self, request: Request) -> Response:
        if request.path.startswith("/admin/oncf/"):
            return self.admin.handle(request)
        return self.gateway.handle(request)

    def source(self, remote: str, forwarded: str | None) -> str:
        def trusted(ip):
            return any(in_network(ip, network) for network in self.config.trusted_proxies)

        if not trusted(remote) or forwarded is None:
            return remote
        chain = [part.strip() for part in forwarded.split(",")]
        if len(chain) > 32:
            raise ProtocolError()
        source = remote
        for hop in reversed(chain):
            try:
                ipaddress.ip_address(hop)
            except ValueError as error:
                raise ProtocolError() from error
            if not trusted(source):
                break
            source = hop
        return source

    def close(self) -> None:
        self.store.close()
