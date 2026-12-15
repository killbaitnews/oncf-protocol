/** Typed durable state. Permanent operation records never contain comment payloads. */
import { mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { DatabaseSync } from "node:sqlite";
import { JsonObject, ResultRecord, parseJson } from "./protocol.js";

export interface Peer {
  authorized: boolean;
  outgoing: boolean;
  accepting: boolean;
  revoked?: boolean;
  relationship_id?: string;
  agreement_id?: string;
  prepared_until?: string;
  links: Record<string, boolean>;
  source_ips: string[];
  ip_scope: string[];
  control_sequence?: number;
  outbound_control_sequence?: number;
  remote_outgoing?: boolean;
  confirmation_verified?: boolean;
  last_health_at?: number;
  health_ok?: boolean;
}
export interface Rules {
  agreement_id: string;
  valid: boolean;
  links: Record<string, boolean>;
  source_ips: string[];
  ip_scope: string[];
}
export interface OperationRecord {
  fingerprint: string;
  final?: boolean;
  kind?: "request";
  comment_id?: string;
  sequence?: number;
  admitted_at?: number;
  buffered_at?: number;
  processed_at: string;
  result?: ResultRecord;
}
export interface Stream {
  watermark: number;
  initialized?: boolean;
  suppressed?: boolean;
  deleted?: boolean;
  delete_sequence?: number;
}
export type RequestState =
  "pending" | "accepted" | "confirmed" | "rejected" | "expired" | "cancelled";
export interface Negotiation {
  requesting_domain: string;
  request_id: string;
  state: RequestState;
  expires_at: string;
  agreement_id?: string;
  approved_at?: string;
  decided_at?: string;
}
export interface Intent {
  request_id: string;
  request_state: RequestState;
  withdrawn?: boolean;
  expires_at?: string;
  agreement_id?: string;
  approved_at?: string;
  confirmation_id?: string;
  cancellation_id?: string;
}
export interface QueueItem {
  domain: string;
  endpoint: string;
  body?: JsonObject;
  state:
    | "queued"
    | "pending"
    | "recovery_required"
    | "complete"
    | "failed"
    | "superseded"
    | "withdrawn"
    | "replaced";
  created_at: string;
  attempts: number;
  next_at: number;
  first_sent?: number;
  explicit_recovery?: boolean;
  comment_id?: string;
  sequence?: number;
  result?: ResultRecord;
  last_error?: string;
}
export interface State {
  identity: {
    domain?: string;
    secret?: string;
    public?: string;
    created_at?: string;
  };
  peers: Record<string, Peer>;
  rules: Record<string, Rules>;
  operations: Record<string, OperationRecord>;
  streams: Record<string, Stream>;
  reservations: Record<string, Record<string, string>>;
  comments: Record<string, JsonObject>;
  payloads: Record<string, JsonObject>;
  blocks: Record<string, boolean>;
  negotiations: Record<string, Negotiation>;
  negotiation_contacts: Record<string, string[]>;
  outgoing_intents: Record<string, Intent>;
  outbox: Record<string, QueueItem>;
  outbound_sequences: Record<string, number>;
  nonces: Record<string, number>;
  rates: Record<string, { bucket: number; count: number }>;
  discovery_cache: Record<string, { fetched_at: number; document: JsonObject }>;
  known_keys: Record<string, Record<string, string>>;
  revoked_keys: Record<string, Record<string, boolean>>;
  peer_cooldowns: Record<string, number>;
  worker_lease?: { owner: string; expires_at: number };
}

export function emptyState(): State {
  const map = <T>(): Record<string, T> =>
    Object.create(null) as Record<string, T>;
  return {
    identity: {},
    peers: map(),
    rules: map(),
    operations: map(),
    streams: map(),
    reservations: map(),
    comments: map(),
    payloads: map(),
    blocks: map(),
    negotiations: map(),
    negotiation_contacts: map(),
    outgoing_intents: map(),
    outbox: map(),
    outbound_sequences: map(),
    nonces: map(),
    rates: map(),
    discovery_cache: map(),
    known_keys: map(),
    revoked_keys: map(),
    peer_cooldowns: map(),
  };
}
export function peer(state: State, domain: string): Peer {
  return (state.peers[domain] ??= {
    authorized: false,
    outgoing: false,
    accepting: true,
    links: {},
    source_ips: [],
    ip_scope: [],
  });
}
export function stream(state: State, comment: string): Stream {
  return (state.streams[comment] ??= { watermark: 0 });
}

export class Store {
  private readonly db: DatabaseSync;
  constructor(public readonly filename: string) {
    if (filename !== ":memory:")
      mkdirSync(dirname(resolve(filename)), { recursive: true, mode: 0o700 });
    this.db = new DatabaseSync(filename, { timeout: 10000 });
    this.db.exec(
      "PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA secure_delete=ON; CREATE TABLE IF NOT EXISTS state (id INTEGER PRIMARY KEY, document TEXT NOT NULL); INSERT OR IGNORE INTO state VALUES(1, '{}')",
    );
  }
  transaction<T>(action: (state: State) => T): T {
    this.db.exec("BEGIN IMMEDIATE");
    try {
      const row = this.db
        .prepare("SELECT document FROM state WHERE id=1")
        .get()!;
      const decoded = parseJson(
        String(row.document),
        128,
      ) as unknown as Partial<State>;
      const state = Object.assign(emptyState(), decoded);
      const result = action(state);
      if (result instanceof Promise)
        throw new TypeError(
          "State transactions must be synchronous; perform network calls outside the transaction.",
        );
      this.db
        .prepare("UPDATE state SET document=? WHERE id=1")
        .run(JSON.stringify(state));
      this.db.exec("COMMIT");
      return result;
    } catch (error) {
      this.db.exec("ROLLBACK");
      throw error;
    }
  }
  close(): void {
    this.db.close();
  }
}
