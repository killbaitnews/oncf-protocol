/** Composition root for embedded usage and the native HTTP adapter. */
import { isIP } from "node:net";
import { Admin } from "./admin.js";
import { Client } from "./client.js";
import { Config } from "./config.js";
import { Identity } from "./crypto.js";
import { Discovery } from "./discovery.js";
import { Gateway } from "./gateway.js";
import { Negotiations } from "./negotiations.js";
import { inNetwork } from "./network.js";
import { Operations } from "./operations.js";
import { Outbox } from "./outbox.js";
import { Peers } from "./peers.js";
import { Clock, ProtocolError } from "./protocol.js";
import { Store } from "./state.js";
import {
  PublicHttpsTransport,
  Request,
  Response,
  Transport,
} from "./transport.js";

export class Application {
  readonly store: Store;
  readonly identity: Identity;
  readonly discovery: Discovery;
  readonly client: Client;
  readonly peers: Peers;
  readonly operations: Operations;
  readonly negotiations: Negotiations;
  readonly outbox: Outbox;
  readonly admin: Admin;
  readonly gateway: Gateway;
  constructor(
    public readonly config = Config.environment(),
    public readonly clock = new Clock(),
    transport: Transport = new PublicHttpsTransport(),
  ) {
    config.validate();
    this.store = new Store(config.database);
    try {
      this.identity = new Identity(config, this.store, clock);
      this.discovery = new Discovery(
        config,
        this.store,
        this.identity,
        clock,
        transport,
      );
      this.discovery.local();
      this.peers = new Peers(config, clock);
      this.operations = new Operations(config, this.peers, clock);
      this.negotiations = new Negotiations(config, this.peers, clock);
      this.client = new Client(
        config,
        this.identity,
        this.discovery,
        clock,
        transport,
      );
      this.outbox = new Outbox(
        this.store,
        this.peers,
        this.client,
        clock,
        this.operations,
      );
      this.gateway = new Gateway(
        config,
        this.store,
        this.identity,
        clock,
        this.discovery,
        this.peers,
        this.operations,
        this.negotiations,
      );
      this.admin = new Admin(
        config,
        this.store,
        this.peers,
        this.negotiations,
        this.outbox,
        this.client,
        this.discovery,
        clock,
      );
    } catch (error) {
      this.store.close();
      throw error;
    }
  }
  handle(request: Request): Promise<Response> {
    return request.path.startsWith("/admin/oncf/")
      ? this.admin.handle(request)
      : this.gateway.handle(request);
  }
  source(remote: string, forwarded?: string): string {
    const trusted = (address: string): boolean =>
      this.config.trustedProxies.some((range) => inNetwork(address, range));
    if (!forwarded || !trusted(remote)) return remote;
    const chain = forwarded.split(",").map((item) => item.trim());
    if (chain.some((item) => !isIP(item))) throw new ProtocolError();
    chain.push(remote);
    let i = chain.length - 1;
    while (i > 0 && trusted(chain[i])) i--;
    return chain[i];
  }
  close(): void {
    this.store.close();
  }
}
