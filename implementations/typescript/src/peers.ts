/** Manual consent, relationship-specific capabilities, and source-IP policy. */
import { Config } from "./config.js";
import {
  Clock,
  JsonObject,
  LINKS,
  Outcome,
  ProtocolError,
  canonical,
  copy,
  fields,
  objectValue,
  timestamp,
  uuidValue,
} from "./protocol.js";
import { inNetwork, validateCidr } from "./network.js";
import { Negotiation, Peer, Rules, State, peer } from "./state.js";

export class Peers {
  constructor(
    private config: Config,
    private clock: Clock,
  ) {}
  authorized(value: Peer): boolean {
    return (
      value.authorized &&
      (!value.prepared_until ||
        timestamp(value.prepared_until, true)[0] > this.clock.now())
    );
  }
  accepting(value: Peer): boolean {
    return (
      this.authorized(value) &&
      value.accepting &&
      LINKS.every(
        (name) => !value.links[name] || this.config.capabilities[name],
      )
    );
  }
  health(state: State, domain: string): JsonObject {
    const value = peer(state, domain),
      authorized = this.authorized(value),
      capabilities = { ...this.config.capabilities };
    for (const name of LINKS)
      capabilities[name] =
        authorized && !!value.links[name] && capabilities[name];
    return {
      ...Outcome.make(200, "processed", "success").body,
      requesting_domain: domain,
      responding_domain: this.config.domain,
      authenticated: true,
      authorized,
      relationship_id: authorized ? value.relationship_id! : null,
      agreement_id: authorized ? value.agreement_id! : null,
      federation_status:
        authorized && value.outgoing && !value.prepared_until
          ? "active"
          : "paused",
      accepting_operations: this.accepting(value),
      supported_comment_languages: this.config.languages.slice(),
      capabilities,
    };
  }
  rules(state: State, domain: string, input: JsonObject): void {
    const agreement = uuidValue(input, "agreement_id"),
      links = objectValue(input.links);
    fields(links, LINKS);
    if (
      LINKS.some(
        (name) =>
          typeof links[name] !== "boolean" ||
          (links[name] && !this.config.capabilities[name]),
      )
    )
      throw new ProtocolError();
    const addresses = input.source_ips ?? [],
      scopes = input.ip_scope ?? [];
    if (
      !Array.isArray(addresses) ||
      !Array.isArray(scopes) ||
      !addresses.every((item) => typeof item === "string") ||
      !scopes.every(
        (item) =>
          typeof item === "string" &&
          ["health", "control", "federation-requests"].includes(item),
      )
    )
      throw new ProtocolError();
    for (const range of addresses) validateCidr(range as string);
    const rules: Rules = {
      agreement_id: agreement,
      valid: true,
      links: copy(links) as Record<string, boolean>,
      source_ips: addresses as string[],
      ip_scope: scopes as string[],
    };
    const old = state.rules[domain],
      value = peer(state, domain);
    if (
      old?.agreement_id === agreement &&
      (!old.valid ||
        canonical(old.links) !== canonical(rules.links) ||
        canonical(old.source_ips) !== canonical(rules.source_ips) ||
        canonical(old.ip_scope) !== canonical(rules.ip_scope))
    )
      throw new ProtocolError(409, "agreement_mismatch");
    if (old && old.agreement_id !== agreement) {
      if (this.authorized(value))
        throw new ProtocolError(409, "federation_request_closed");
      for (const request of Object.values(state.negotiations))
        if (
          request.requesting_domain === domain &&
          request.state === "accepted"
        )
          this.closeProvisional(request);
    }
    state.rules[domain] = rules;
    if (!this.authorized(value)) {
      value.source_ips = rules.source_ips.slice();
      value.ip_scope = rules.ip_scope.slice();
    }
  }
  activate(
    state: State,
    domain: string,
    relationship: string,
    agreement: string,
    outgoing: boolean,
  ): void {
    const rules = state.rules[domain],
      value = peer(state, domain);
    if (!rules?.valid || rules.agreement_id !== agreement)
      throw new ProtocolError(409, "agreement_mismatch");
    if (
      (this.authorized(value) && value.relationship_id !== relationship) ||
      (value.revoked && value.relationship_id === relationship)
    )
      throw new ProtocolError(409, "federation_request_closed");
    Object.assign(value, {
      authorized: true,
      revoked: false,
      relationship_id: relationship,
      agreement_id: agreement,
      outgoing,
      accepting: true,
      links: copy(rules.links),
      source_ips: rules.source_ips.slice(),
      ip_scope: rules.ip_scope.slice(),
    });
    delete value.prepared_until;
  }
  revoke(state: State, domain: string): void {
    const value = peer(state, domain);
    Object.assign(value, { authorized: false, outgoing: false, revoked: true });
    delete value.prepared_until;
    if (state.rules[domain]) state.rules[domain].valid = false;
    for (const request of Object.values(state.negotiations))
      if (
        request.requesting_domain === domain &&
        ["pending", "accepted"].includes(request.state)
      )
        this.closeProvisional(request);
    const intent = state.outgoing_intents[domain];
    if (intent) {
      intent.withdrawn = true;
      const item = state.outbox[domain + "|" + intent.request_id];
      if (item && item.state !== "complete") item.state = "withdrawn";
    }
  }
  private closeProvisional(request: Negotiation): void {
    request.state =
      timestamp(request.expires_at, true)[0] <= this.clock.now()
        ? "expired"
        : "rejected";
    request.decided_at = this.clock.timestamp();
  }
  source(value: Peer, endpoint: string, source: string): void {
    if (
      (["comments", "updates", "deletions", "skips", "batch"].includes(
        endpoint,
      ) ||
        value.ip_scope.includes(endpoint)) &&
      value.source_ips.length &&
      !value.source_ips.some((range) => inNetwork(source, range))
    )
      throw new ProtocolError(403, "source_ip_not_allowed");
  }
}
