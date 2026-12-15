/** Durable delivery with per-peer cooldown, sequence allocation and explicit recovery. */
import { Client } from "./client.js";
import { Peers } from "./peers.js";
import {
  Clock,
  JsonObject,
  Outcome,
  ProtocolError,
  copy,
  text,
  uuidValue,
} from "./protocol.js";
import { Peer, QueueItem, RequestState, State, Store, peer } from "./state.js";
import { Operations } from "./operations.js";

export const ACTIVE = ["queued", "pending"],
  UNRESOLVED = [...ACTIVE, "recovery_required"];
export const matchingHealth = (value: Peer, health?: JsonObject): boolean =>
  !!health?.authorized &&
  value.relationship_id === health.relationship_id &&
  value.agreement_id === health.agreement_id;
export class Outbox {
  private running = false;
  constructor(
    private store: Store,
    private peers: Peers,
    private client: Client,
    private clock: Clock,
    private operations: Operations,
  ) {}
  enqueue(
    state: State,
    domain: string,
    body: JsonObject,
    endpoint: string,
  ): string {
    const id = uuidValue(body, "operation_id"),
      key = domain + "|" + id;
    if (state.outbox[key])
      throw new ProtocolError(409, "duplicate_operation_conflict");
    state.outbox[key] = {
      domain,
      endpoint,
      body: copy(body),
      state: "queued",
      created_at: this.clock.timestamp(),
      attempts: 0,
      next_at: 0,
    };
    return id;
  }
  async tick(ensureLease: () => void = () => {}): Promise<void> {
    if (this.running) return;
    this.running = true;
    try {
      ensureLease();
      this.store.transaction((state) => this.operations.expire(state));
      const keys = this.store.transaction((state) =>
        Object.entries(state.outbox)
          .filter(
            ([, item]) =>
              ACTIVE.includes(item.state) && item.next_at <= this.clock.now(),
          )
          .map(([key]) => key),
      );
      for (const key of keys) {
        ensureLease();
        await this.attempt(key, ensureLease);
      }
      const domains = this.store.transaction((state) =>
        Object.entries(state.peers)
          .filter(
            ([, value]) =>
              this.peers.authorized(value) &&
              value.outgoing &&
              (value.last_health_at ?? 0) + 900 <= this.clock.now(),
          )
          .map(([name]) => name),
      );
      for (const domain of domains) {
        try {
          const health = await this.client.health(domain, ensureLease);
          ensureLease();
          this.rememberHealth(domain, health);
        } catch {
          ensureLease();
          this.rememberHealth(domain);
        }
      }
    } finally {
      this.running = false;
    }
  }
  private rememberHealth(domain: string, health?: JsonObject): void {
    this.store.transaction((state) => {
      const value = peer(state, domain);
      value.last_health_at = this.clock.now();
      value.health_ok = matchingHealth(value, health);
    });
  }
  private backoff(item: QueueItem): number {
    return Math.min(3600, 60 * 2 ** Math.min(6, item.attempts));
  }
  private defer(item: QueueItem, code: string, delay = 60): void {
    item.last_error = code;
    item.next_at = this.retryAt(delay);
  }
  private retryAt(delay: number): number {
    return Math.min(Number.MAX_SAFE_INTEGER, this.clock.now() + delay);
  }
  private async attempt(key: string, ensureLease: () => void): Promise<void> {
    let item: QueueItem | undefined = this.store.transaction((state) =>
      copy(state.outbox[key]),
    );
    if (!item?.body) return;
    const domain = item.domain,
      ordinary = !["control", "federation_requests"].includes(item.endpoint);
    try {
      const health = ordinary
        ? await this.client.health(domain, ensureLease)
        : undefined;
      ensureLease();
      if (ordinary) this.rememberHealth(domain, health);
      item = this.store.transaction((state) => {
        const current = state.outbox[key];
        if (
          !current?.body ||
          !ACTIVE.includes(current.state) ||
          current.next_at > this.clock.now()
        )
          return undefined;
        const body = current.body,
          value = peer(state, domain);
        if (
          ordinary &&
          body.operation === "skip" &&
          Object.values(state.outbox).some(
            (other) =>
              other.domain === domain &&
              other.body?.comment_id === body.comment_id &&
              other.body?.operation === "delete" &&
              other.first_sent !== undefined &&
              UNRESOLVED.includes(other.state),
          )
        ) {
          this.defer(current, "delete_requires_recovery");
          return undefined;
        }
        if (ordinary) {
          if (
            !this.peers.authorized(value) ||
            !matchingHealth(value, health) ||
            (body.operation !== "delete" &&
              (!value.outgoing || !health!.accepting_operations))
          ) {
            this.defer(current, "federation_paused");
            return undefined;
          }
          if (
            body.sequence === undefined &&
            !["delete", "skip"].includes(String(body.operation)) &&
            Object.entries(state.outbox).some(
              ([otherKey, other]) =>
                otherKey !== key &&
                other.domain === domain &&
                other.body?.comment_id === body.comment_id &&
                other.first_sent !== undefined &&
                UNRESOLVED.includes(other.state),
            )
          ) {
            this.defer(current, "sequence_gap");
            return undefined;
          }
          if (
            body.operation === "update" &&
            current.first_sent === undefined &&
            !(health!.capabilities as JsonObject)[
              body.update_type === "votes"
                ? "supports_vote_updates"
                : "supports_edits"
            ]
          ) {
            this.defer(current, "unsupported_capability", 900);
            return undefined;
          }
        } else if (
          current.endpoint === "control" &&
          !this.peers.authorized(value)
        ) {
          this.defer(current, "unauthorized");
          return undefined;
        }
        if (
          current.endpoint !== "federation_requests" &&
          current.first_sent !== undefined &&
          current.first_sent + 604800 <= this.clock.now() &&
          !current.explicit_recovery
        ) {
          current.state = "recovery_required";
          return undefined;
        }
        if (ordinary && body.sequence === undefined) {
          const stream = domain + "|" + text(body, "comment_id"),
            next = (state.outbound_sequences[stream] ?? 0) + 1;
          if (!Number.isSafeInteger(next))
            throw new ProtocolError(409, "sequence_conflict");
          if (
            (body.operation === "create" && next !== 1) ||
            (["update", "skip"].includes(String(body.operation)) && next === 1)
          )
            throw new ProtocolError(409, "recovery_requires_create");
          body.sequence = state.outbound_sequences[stream] = next;
        }
        if (ordinary) {
          current.comment_id = text(body, "comment_id");
          current.sequence = body.sequence as number;
        }
        current.first_sent ??= this.clock.now();
        current.attempts++;
        return copy(current);
      });
      if (!item?.body) return;
      const sent = item,
        request = sent.body!,
        response = await this.client.send(
          domain,
          sent.endpoint,
          request,
          ensureLease,
        );
      const confirmationHealth =
        sent.endpoint === "federation_requests" &&
        response.http === 200 &&
        response.body.code === "federation_confirmed"
          ? await this.client.health(domain, ensureLease)
          : undefined;
      ensureLease();
      this.store.transaction((state) => {
        const current = state.outbox[key];
        if (!ACTIVE.includes(current.state)) return;
        if (response.http === 202) {
          current.state = "pending";
          current.next_at = this.retryAt(response.body.retry_after as number);
        } else if (
          response.http >= 500 ||
          [401, 403, 429].includes(response.http)
        ) {
          current.state = "pending";
          current.next_at = this.retryAt(
            response.http === 429
              ? (response.body.retry_after as number)
              : this.backoff(current),
          );
        } else {
          current.state = response.http < 300 ? "complete" : "failed";
          delete current.body;
        }
        current.result = response.record();
        if (sent.endpoint === "federation_requests")
          this.administrativeResult(
            state,
            domain,
            request,
            response,
            confirmationHealth,
          );
        if (
          ordinary &&
          response.http === 200 &&
          ["success", "comment_deleted"].includes(String(response.body.code)) &&
          ["delete", "skip"].includes(String(request.operation))
        ) {
          for (const other of Object.values(state.outbox))
            if (
              other.domain === domain &&
              other.body?.comment_id === request.comment_id &&
              (request.operation === "delete" ||
                (typeof other.body.sequence === "number" &&
                  other.body.sequence < (request.sequence as number)))
            ) {
              delete other.body;
              other.state = "superseded";
            }
        }
      });
    } catch (error) {
      ensureLease();
      const code =
          error instanceof ProtocolError ? error.code : "service_unavailable",
        delay = error instanceof ProtocolError ? error.retryAfter : undefined;
      this.store.transaction((state) => {
        const current = state.outbox[key];
        if (current && ACTIVE.includes(current.state))
          this.defer(current, code, delay ?? (item ? this.backoff(item) : 60));
      });
    }
  }
  private administrativeResult(
    state: State,
    domain: string,
    request: JsonObject,
    response: Outcome,
    health?: JsonObject,
  ): void {
    const intent = state.outgoing_intents[domain],
      reference =
        request.operation === "federation.request"
          ? request.operation_id
          : request.request_operation_id;
    if (!intent || intent.request_id !== reference) return;
    const body = response.body;
    if (response.http === 202) {
      intent.request_state = body.request_state as RequestState;
      if (typeof body.agreement_id === "string")
        intent.agreement_id = body.agreement_id;
      if (typeof body.approved_at === "string")
        intent.approved_at = body.approved_at;
      if (typeof body.expires_at === "string")
        intent.expires_at = body.expires_at;
    } else if (response.http === 200) {
      intent.request_state = body.request_state as RequestState;
      const value = peer(state, domain),
        rules = state.rules[domain];
      if (body.request_state === "confirmed") {
        if (
          value.authorized &&
          !intent.withdrawn &&
          value.relationship_id === reference &&
          value.agreement_id === body.agreement_id &&
          rules?.valid &&
          rules.agreement_id === value.agreement_id &&
          matchingHealth(value, health)
        ) {
          delete value.prepared_until;
          value.confirmation_verified = true;
        }
      } else if (
        ["rejected", "expired", "cancelled"].includes(
          String(body.request_state),
        )
      ) {
        if (value.relationship_id === reference && value.prepared_until) {
          value.authorized = false;
          value.outgoing = false;
        }
        delete state.outgoing_intents[domain];
      }
    }
  }
}
