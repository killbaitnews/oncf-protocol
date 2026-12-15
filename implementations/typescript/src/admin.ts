/** Token-protected local integration API. */
import { timingSafeEqual } from "node:crypto";
import { Client } from "./client.js";
import { Config } from "./config.js";
import { Discovery } from "./discovery.js";
import { Negotiations } from "./negotiations.js";
import { Outbox, UNRESOLVED, matchingHealth } from "./outbox.js";
import { Peers } from "./peers.js";
import {
  Clock,
  JsonObject,
  Outcome,
  ProtocolError,
  VERSION,
  commentId,
  copy,
  domain,
  encodeJson,
  fields,
  newUuid,
  objectValue,
  parseJson,
  text,
  timestamp,
  uuidValue,
  validateComment,
} from "./protocol.js";
import { State, Store, peer } from "./state.js";
import { Request, Response } from "./transport.js";

export const base = (operation: string): JsonObject => ({
  protocol_version: VERSION,
  operation,
  operation_id: newUuid(),
});
export function operationEndpoint(operation: string): string {
  const result: Record<string, string> = {
    create: "federation",
    update: "updates",
    delete: "deletions",
    skip: "skips",
  };
  if (!result[operation]) throw new ProtocolError();
  return result[operation];
}
export class Admin {
  constructor(
    private config: Config,
    private store: Store,
    private peers: Peers,
    private negotiations: Negotiations,
    private outbox: Outbox,
    private client: Client,
    private discovery: Discovery,
    private clock: Clock,
  ) {}
  async handle(request: Request): Promise<Response> {
    try {
      if (!this.config.adminToken) throw new ProtocolError(404, "not_found");
      let token: Buffer;
      try {
        token = Buffer.from(request.header("Authorization"));
      } catch {
        throw new ProtocolError(403, "unauthorized");
      }
      const expected = Buffer.from("Bearer " + this.config.adminToken);
      if (token.length !== expected.length || !timingSafeEqual(token, expected))
        throw new ProtocolError(403, "unauthorized");
      if (/[?#%]/.test(request.target) || request.body.length > 1048576)
        throw new ProtocolError();
      const route = request.path
        .replace(/^\/|\/$/g, "")
        .split("/")
        .slice(2);
      let body: unknown;
      const sections = [
        "peers",
        "rules",
        "negotiations",
        "outgoing_intents",
        "outbox",
        "operations",
        "comments",
      ] as const;
      if (
        request.method === "GET" &&
        route.length === 1 &&
        sections.includes(route[0] as (typeof sections)[number])
      )
        body = this.store.transaction((state) =>
          copy(state[route[0] as (typeof sections)[number]]),
        );
      else if (request.method === "POST")
        body = await this.post(
          route,
          objectValue(parseJson(request.body.length ? request.body : "{}")),
        );
      else throw new ProtocolError(404, "not_found");
      return new Response(
        200,
        { "Content-Type": "application/json", "Cache-Control": "no-store" },
        encodeJson(body as JsonObject),
      );
    } catch (error) {
      const result =
        error instanceof ProtocolError
          ? Outcome.error(error.http, error.code)
          : Outcome.error(500, "internal_error");
      return new Response(
        result.http,
        { "Content-Type": "application/json", "Cache-Control": "no-store" },
        encodeJson(result.body),
      );
    }
  }
  async post(route: string[], value: JsonObject): Promise<JsonObject> {
    if (route.length === 1 && route[0] === "blocks") {
      const origin = domain(text(value, "domain")),
        author = text(value, "author_id");
      if (typeof value.blocked !== "boolean") throw new ProtocolError();
      return this.store.transaction((state) => {
        state.blocks[origin + "|" + author] = value.blocked as boolean;
        return { saved: true };
      });
    }
    if (route.length < 2) throw new ProtocolError(404, "not_found");
    const origin = domain(route[1]);
    if (route.length === 3 && route[0] === "peers") {
      const action = route[2],
        health =
          action === "enable-outgoing"
            ? await this.client.health(origin)
            : undefined;
      return this.store.transaction((state) => {
        const current = peer(state, origin);
        if (action === "rules") this.peers.rules(state, origin, value);
        else if (action === "activate") {
          if (state.outgoing_intents[origin])
            throw new ProtocolError(409, "federation_request_conflict");
          for (const request of Object.values(state.negotiations)) {
            this.negotiations.expire(request);
            if (
              request.requesting_domain === origin &&
              ["pending", "accepted"].includes(request.state)
            )
              this.negotiations.decide(
                state,
                origin,
                request.request_id,
                false,
              );
          }
          this.peers.activate(
            state,
            origin,
            uuidValue(value, "relationship_id"),
            uuidValue(value, "agreement_id"),
            false,
          );
        } else if (action === "revoke") this.peers.revoke(state, origin);
        else if (action === "pause") {
          current.outgoing = false;
          this.control(state, origin, true);
        } else if (action === "enable-outgoing") {
          if (
            !this.peers.authorized(current) ||
            current.prepared_until ||
            !matchingHealth(current, health)
          )
            throw new ProtocolError(409, "agreement_mismatch");
          current.outgoing = true;
          this.control(state, origin, false);
          if (state.outgoing_intents[origin]?.request_state === "confirmed")
            delete state.outgoing_intents[origin];
        } else if (action === "acceptance") {
          if (typeof value.accepting !== "boolean") throw new ProtocolError();
          current.accepting = value.accepting;
        } else throw new ProtocolError(404, "not_found");
        return this.peers.health(state, origin);
      });
    }
    if (
      route.length === 4 &&
      route[0] === "negotiations" &&
      ["accept", "reject"].includes(route[3])
    ) {
      const result = this.store.transaction((state) => {
        try {
          this.negotiations.decide(
            state,
            origin,
            route[2],
            route[3] === "accept",
            route[3] === "accept"
              ? uuidValue(value, "agreement_id")
              : undefined,
          );
          return { saved: true };
        } catch (error) {
          if (error instanceof ProtocolError) return error;
          throw error;
        }
      });
      if (result instanceof ProtocolError) throw result;
      return result;
    }
    if (route.length === 3 && route[0] === "requests")
      return this.request(origin, route[2]);
    if (route.length === 2 && route[0] === "outbox") {
      const body = this.outgoingBody(value);
      return this.store.transaction((state) => {
        if (!this.peers.authorized(peer(state, origin)))
          throw new ProtocolError(403, "unauthorized");
        return {
          operation_id: this.outbox.enqueue(
            state,
            origin,
            body,
            operationEndpoint(text(body, "operation")),
          ),
        };
      });
    }
    if (route.length === 4 && route[0] === "outbox")
      return this.store.transaction((state): JsonObject => {
        const item = state.outbox[origin + "|" + route[2]];
        if (!item) throw new ProtocolError(404, "not_found");
        if (route[3] === "recover") {
          if (!item.body || !UNRESOLVED.includes(item.state))
            throw new ProtocolError(409, "federation_request_closed");
          Object.assign(item, {
            explicit_recovery: true,
            state: "queued",
            next_at: Math.max(item.next_at, this.clock.now()),
          });
          return { saved: true };
        }
        if (
          route[3] !== "replace" ||
          value.pre_admission_rejection !== true ||
          item.state !== "failed" ||
          item.sequence === undefined ||
          ![
            "invalid_request",
            "payload_too_large",
            "unsupported_capability",
            "recovery_requires_create",
          ].includes(String(item.result?.body.code))
        )
          throw new ProtocolError(409, "sequence_conflict");
        const body = this.outgoingBody(objectValue(value.operation));
        if (body.comment_id !== item.comment_id) throw new ProtocolError();
        body.sequence = item.sequence;
        body.operation_id = newUuid();
        const id = this.outbox.enqueue(
          state,
          origin,
          body,
          operationEndpoint(text(body, "operation")),
        );
        item.state = "replaced";
        return { operation_id: id };
      });
    throw new ProtocolError(404, "not_found");
  }
  outgoingBody(value: JsonObject): JsonObject {
    fields(value, [
      "operation",
      "operation_id",
      "protocol_version",
      "comment_id",
      "comment",
      "update_type",
    ]);
    const body = copy(value);
    body.protocol_version = VERSION;
    body.operation_id ??= newUuid();
    uuidValue(body, "operation_id");
    const kind = text(body, "operation");
    operationEndpoint(kind);
    commentId(text(body, "comment_id"), this.config.domain);
    if (["create", "update"].includes(kind)) {
      const comment = objectValue(body.comment);
      if (
        text(comment, "id") !== body.comment_id ||
        (kind === "create" && body.update_type !== undefined) ||
        (kind === "update" &&
          !["content", "votes"].includes(text(body, "update_type")))
      )
        throw new ProtocolError();
      validateComment(
        comment,
        kind === "create",
        typeof body.update_type === "string" ? body.update_type : "",
        this.config.domain,
      );
    } else if (body.comment !== undefined || body.update_type !== undefined)
      throw new ProtocolError();
    return body;
  }
  private control(state: State, origin: string, pause: boolean): void {
    const current = peer(state, origin);
    if (!this.peers.authorized(current))
      throw new ProtocolError(403, "unauthorized");
    current.outbound_control_sequence =
      (current.outbound_control_sequence ?? 0) + 1;
    if (!Number.isSafeInteger(current.outbound_control_sequence))
      throw new ProtocolError(409, "sequence_conflict");
    this.outbox.enqueue(
      state,
      origin,
      {
        ...base(pause ? "federation.pause" : "federation.resume"),
        control_sequence: current.outbound_control_sequence,
        reason: "Administrator action",
        timestamp: this.clock.timestamp(),
      },
      "control",
    );
  }
  async request(origin: string, action: string): Promise<JsonObject> {
    if (
      action === "start" &&
      !(await this.discovery.remote(origin, true)).supports_automatic_federation
    )
      throw new ProtocolError(503, "federation_requests_disabled");
    return this.store.transaction((state): JsonObject => {
      const intent = state.outgoing_intents[origin],
        current = peer(state, origin);
      let body: JsonObject;
      const administrative = (kind: string): JsonObject => ({
        ...base(kind),
        requesting_domain: this.config.domain,
        target_domain: origin,
      });
      if (action === "start") {
        if (intent) throw new ProtocolError(409, "federation_request_conflict");
        if (this.peers.authorized(current))
          throw new ProtocolError(409, "federation_request_closed");
        for (const request of Object.values(state.negotiations)) {
          this.negotiations.expire(request);
          if (
            request.requesting_domain === origin &&
            ["pending", "accepted"].includes(request.state)
          )
            throw new ProtocolError(409, "federation_request_conflict");
        }
        body = administrative("federation.request");
        body.contact_emails = this.config.contactEmails.slice();
        state.outgoing_intents[origin] = {
          request_id: text(body, "operation_id"),
          request_state: "pending",
        };
      } else {
        if (!intent) throw new ProtocolError(404, "not_found");
        if (action === "resolve") {
          if (
            !["confirmed", "rejected", "expired", "cancelled"].includes(
              intent.request_state,
            )
          )
            throw new ProtocolError(409, "federation_request_conflict");
          delete state.outgoing_intents[origin];
          return { saved: true };
        }
        if (action === "confirm") {
          if (intent.confirmation_id)
            return { operation_id: intent.confirmation_id };
          if (intent.request_state !== "accepted" || intent.withdrawn)
            throw new ProtocolError(409, "federation_not_accepted");
          if (
            !intent.expires_at ||
            timestamp(intent.expires_at, true)[0] <= this.clock.now()
          )
            throw new ProtocolError(409, "federation_request_closed");
          this.peers.activate(
            state,
            origin,
            intent.request_id,
            intent.agreement_id!,
            false,
          );
          current.prepared_until = intent.expires_at;
          body = {
            ...administrative("federation.confirm"),
            request_operation_id: intent.request_id,
            agreement_id: intent.agreement_id!,
          };
          intent.confirmation_id = text(body, "operation_id");
        } else if (action === "cancel") {
          if (intent.confirmation_id)
            throw new ProtocolError(409, "federation_request_conflict");
          if (intent.cancellation_id)
            return { operation_id: intent.cancellation_id };
          body = {
            ...administrative("federation.cancel"),
            request_operation_id: intent.request_id,
          };
          intent.cancellation_id = text(body, "operation_id");
          intent.withdrawn = true;
          current.outgoing = false;
          if (current.prepared_until) current.authorized = false;
          const initial = state.outbox[origin + "|" + intent.request_id];
          if (initial && initial.state !== "complete")
            initial.state = "withdrawn";
        } else throw new ProtocolError(404, "not_found");
      }
      return {
        operation_id: this.outbox.enqueue(
          state,
          origin,
          body,
          "federation_requests",
        ),
      };
    });
  }
}
