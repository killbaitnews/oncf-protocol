/** Manual approval with thirty-day expiry and immutable command outcomes. */
import { Config } from "./config.js";
import { Peers } from "./peers.js";
import {
  Clock,
  JsonObject,
  Outcome,
  ProtocolError,
  contacts,
  fields,
  fingerprint,
  isUuid,
  text,
  timestamp,
  uuidValue,
} from "./protocol.js";
import { Negotiation, RequestState, State, peer } from "./state.js";

const open = (request: Negotiation): boolean =>
  ["pending", "accepted"].includes(request.state);
export class Negotiations {
  constructor(
    private config: Config,
    private peers: Peers,
    private clock: Clock,
  ) {}
  expire(request: Negotiation): void {
    if (
      open(request) &&
      timestamp(request.expires_at, true)[0] <= this.clock.now()
    )
      this.terminal(request, "expired");
  }
  handle(state: State, sender: string, operation: JsonObject): Outcome {
    const id = uuidValue(operation, "operation_id");
    if (
      text(operation, "requesting_domain") !== sender ||
      text(operation, "target_domain") !== this.config.domain
    )
      throw new ProtocolError();
    const key = sender + "|" + id,
      digest = fingerprint(operation),
      old = state.operations[key];
    if (old) {
      if (old.fingerprint !== digest)
        return Outcome.error(409, "duplicate_operation_conflict", id);
      if (old.kind === "request") {
        const request = state.negotiations[key];
        this.expire(request);
        return this.response(request, id);
      }
      return Outcome.from(old.result!);
    }
    let result: Outcome;
    try {
      const kind = text(operation, "operation"),
        extra: Record<string, string[]> = {
          "federation.request": ["contact_emails"],
          "federation.confirm": ["request_operation_id", "agreement_id"],
          "federation.cancel": ["request_operation_id"],
        };
      if (!extra[kind]) throw new ProtocolError();
      fields(operation, [
        "protocol_version",
        "operation",
        "operation_id",
        "requesting_domain",
        "target_domain",
        ...extra[kind],
      ]);
      if (kind === "federation.request") {
        contacts(operation.contact_emails ?? []);
        if (!this.config.automaticFederation)
          return Outcome.error(503, "federation_requests_disabled", id);
        if (this.peers.authorized(peer(state, sender)))
          throw new ProtocolError(409, "federation_request_closed");
        for (const request of Object.values(state.negotiations)) {
          this.expire(request);
          if (request.requesting_domain === sender && open(request))
            throw new ProtocolError(409, "federation_request_conflict");
        }
        if (state.outgoing_intents[sender])
          throw new ProtocolError(409, "federation_request_conflict");
        const request: Negotiation = {
          requesting_domain: sender,
          request_id: id,
          state: "pending",
          expires_at: this.clock.timestamp(this.clock.now() + 2592000),
        };
        state.negotiations[key] = request;
        state.operations[key] = {
          kind: "request",
          fingerprint: digest,
          processed_at: this.clock.timestamp(),
        };
        if (operation.contact_emails)
          state.negotiation_contacts[key] = (
            operation.contact_emails as string[]
          ).slice();
        return this.response(request, id);
      }
      const reference = uuidValue(operation, "request_operation_id"),
        agreement =
          kind === "federation.confirm"
            ? uuidValue(operation, "agreement_id")
            : undefined;
      const request = state.negotiations[sender + "|" + reference];
      if (!request)
        throw new ProtocolError(
          Object.values(state.negotiations).some(
            (item) => item.request_id === reference,
          )
            ? 403
            : 404,
          Object.values(state.negotiations).some(
            (item) => item.request_id === reference,
          )
            ? "unauthorized"
            : "not_found",
        );
      this.expire(request);
      if (!open(request))
        throw new ProtocolError(409, "federation_request_closed");
      if (kind === "federation.confirm") {
        if (request.state !== "accepted")
          throw new ProtocolError(409, "federation_not_accepted");
        if (request.agreement_id !== agreement)
          throw new ProtocolError(409, "agreement_mismatch");
        const rules = state.rules[sender];
        if (!rules?.valid || rules.agreement_id !== agreement) {
          this.terminal(request, "rejected");
          throw new ProtocolError(409, "federation_request_closed");
        }
        this.peers.activate(state, sender, reference, agreement!, true);
        this.terminal(request, "confirmed");
      } else this.terminal(request, "cancelled");
      result = this.response(request, id, reference, true);
    } catch (error) {
      if (!(error instanceof ProtocolError)) throw error;
      result = Outcome.error(error.http, error.code, id);
      if (isUuid(operation.request_operation_id))
        result.body.request_operation_id = operation.request_operation_id;
    }
    if (result.terminal)
      state.operations[key] = {
        fingerprint: digest,
        final: true,
        processed_at: this.clock.timestamp(),
        result: result.record(),
      };
    return result;
  }
  decide(
    state: State,
    sender: string,
    reference: string,
    approve: boolean,
    agreement?: string,
  ): void {
    const request = state.negotiations[sender + "|" + reference];
    if (!request) throw new ProtocolError(404, "not_found");
    this.expire(request);
    if (!open(request))
      throw new ProtocolError(409, "federation_request_closed");
    if (!approve) {
      this.terminal(request, "rejected");
      return;
    }
    const rules = state.rules[sender];
    if (
      !rules?.valid ||
      rules.agreement_id !== agreement ||
      (request.agreement_id && request.agreement_id !== agreement)
    )
      throw new ProtocolError(409, "agreement_mismatch");
    if (request.state === "accepted") return;
    if (this.peers.authorized(peer(state, sender)))
      throw new ProtocolError(409, "federation_request_closed");
    Object.assign(request, {
      state: "accepted",
      agreement_id: agreement,
      approved_at: this.clock.timestamp(),
    });
  }
  private terminal(request: Negotiation, state: RequestState): void {
    request.state = state;
    request.decided_at = this.clock.timestamp();
  }
  private response(
    request: Negotiation,
    id: string,
    reference?: string,
    command = false,
  ): Outcome {
    const pending = open(request),
      result = Outcome.make(
        pending ? 202 : 200,
        pending
          ? "pending"
          : command || request.state === "confirmed"
            ? "processed"
            : "rejected",
        "federation_" + request.state,
        id,
      );
    for (const name of [
      "requesting_domain",
      "expires_at",
      "agreement_id",
      "approved_at",
      "decided_at",
    ] as const)
      if (request[name] !== undefined) result.body[name] = request[name]!;
    Object.assign(result.body, {
      responding_domain: this.config.domain,
      request_state: request.state,
    });
    if (reference) result.body.request_operation_id = reference;
    if (pending) result.body.retry_after = 60;
    if (request.state === "confirmed")
      result.body.relationship_id = request.request_id;
    return result;
  }
}
