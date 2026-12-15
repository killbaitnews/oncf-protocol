/** Fresh transport signatures and authenticated response validation. */
import { randomBytes } from "node:crypto";
import { Config } from "./config.js";
import {
  Identity,
  b64encode,
  fresh,
  requestInput,
  responseInput,
  sign,
  verify,
} from "./crypto.js";
import { Discovery, endpoint } from "./discovery.js";
import {
  Clock,
  JsonObject,
  LINKS,
  Outcome,
  ProtocolError,
  VERSION,
  encodeJson,
  hash,
  newUuid,
  objectValue,
  parseJson,
  positive,
  text,
  timestamp,
  uuidValue,
} from "./protocol.js";
import { Response, Transport } from "./transport.js";

export const jsonContentType = (value: string): boolean =>
  /^application\/json(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?$/i.test(value);
export function validateOutcome(
  http: number,
  body: JsonObject,
  operation: string,
): void {
  const groups: Record<number, string[]> = {
    200: [
      "success",
      "stale_operation",
      "comment_deleted",
      "reply_target_unknown",
      "sequence_skipped",
      "batch_processed",
      "federation_confirmed",
      "federation_rejected",
      "federation_expired",
      "federation_cancelled",
    ],
    202: ["sequence_gap", "federation_pending", "federation_accepted"],
    400: ["invalid_request", "unsupported_version", "unsupported_capability"],
    401: ["invalid_signature", "replay_detected"],
    403: ["unauthorized", "source_ip_not_allowed"],
    404: ["not_found"],
    409: [
      "duplicate_operation_conflict",
      "sequence_conflict",
      "recovery_requires_create",
      "federation_not_accepted",
      "agreement_mismatch",
      "federation_request_closed",
      "federation_request_conflict",
    ],
    413: ["payload_too_large"],
    429: ["rate_limited"],
    500: ["internal_error"],
    503: [
      "federation_paused",
      "service_unavailable",
      "pending_expired",
      "federation_requests_disabled",
    ],
  };
  const code = text(body, "code");
  if (!groups[http]?.includes(code)) throw new ProtocolError();
  let expected = "rejected";
  if (code === "success")
    expected = ["create", "update"].includes(operation)
      ? "accepted"
      : "processed";
  else if (
    [
      "stale_operation",
      "comment_deleted",
      "reply_target_unknown",
      "sequence_skipped",
    ].includes(code)
  )
    expected = "ignored";
  else if (
    [
      "sequence_gap",
      "pending_expired",
      "federation_pending",
      "federation_accepted",
    ].includes(code)
  )
    expected = "pending";
  else if (
    ["batch_processed", "federation_confirmed"].includes(code) ||
    (code === "federation_cancelled" && operation === "federation.cancel")
  )
    expected = "processed";
  if (body.status !== expected) throw new ProtocolError();
}
export class Client {
  constructor(
    private config: Config,
    private identity: Identity,
    public discovery: Discovery,
    private clock: Clock,
    private transport: Transport,
  ) {}
  async send(
    origin: string,
    name: string,
    body: JsonObject,
    ensureLease: () => void = () => {},
  ): Promise<Outcome> {
    const resume = this.discovery.store.transaction(
      (state) => state.peer_cooldowns[origin] ?? 0,
    );
    if (resume > this.clock.now())
      throw new ProtocolError(429, "rate_limited", resume - this.clock.now());
    const document = await this.discovery.remote(origin);
    if (!(document.protocol_versions as string[]).includes(VERSION))
      throw new ProtocolError(400, "unsupported_version");
    const url = endpoint(document, name),
      path = new URL(url).pathname || "/",
      raw = encodeJson(body),
      id = newUuid(),
      nonce = b64encode(randomBytes(24)),
      time = this.clock.timestamp(),
      digest = hash(raw);
    const headers = {
      "Content-Type": "application/json",
      Accept: "application/json",
      "ONCF-Domain": this.config.domain,
      "ONCF-Key-Id": this.config.keyId,
      "ONCF-Request-Id": id,
      "ONCF-Timestamp": time,
      "ONCF-Nonce": nonce,
      "ONCF-Content-Hash": digest,
      "ONCF-Signature": sign(
        requestInput(
          VERSION,
          "POST",
          path,
          this.config.domain,
          origin,
          this.config.keyId,
          time,
          nonce,
          digest,
          id,
        ),
        this.identity.secret,
      ),
    };
    ensureLease();
    const result = await this.verifyResponse(
      await this.transport.exchange("POST", url, headers, raw),
      origin,
      path,
      id,
      body,
    );
    if (result.http === 429)
      this.discovery.store.transaction((state) => {
        state.peer_cooldowns[origin] = Math.max(
          state.peer_cooldowns[origin] ?? 0,
          Math.min(
            Number.MAX_SAFE_INTEGER,
            this.clock.now() + positive(result.body, "retry_after"),
          ),
        );
      });
    return result;
  }
  async verifyResponse(
    response: Response,
    origin: string,
    path: string,
    id: string,
    request: JsonObject,
  ): Promise<Outcome> {
    const key = response.header("ONCF-Key-Id"),
      time = response.header("ONCF-Timestamp"),
      digest = response.header("ONCF-Content-Hash");
    if (
      response.body.length > 1048576 ||
      response.header("ONCF-Domain") !== origin ||
      response.header("ONCF-Request-Id") !== id ||
      digest !== hash(response.body)
    )
      throw new ProtocolError(401, "invalid_signature");
    fresh(time, this.clock);
    const body = objectValue(parseJson(response.body));
    if (body.protocol_version !== VERSION)
      throw new ProtocolError(400, "unsupported_version");
    if (
      !verify(
        responseInput(
          VERSION,
          response.status,
          "POST",
          path,
          origin,
          this.config.domain,
          key,
          time,
          id,
          digest,
        ),
        response.header("ONCF-Signature"),
        await this.discovery.key(origin, key),
      )
    )
      throw new ProtocolError(401, "invalid_signature");
    if (
      !jsonContentType(response.header("Content-Type")) ||
      response.hasHeader("Content-Encoding") ||
      (request.operation_id && body.operation_id !== request.operation_id)
    )
      throw new ProtocolError();
    const operation =
      typeof request.operation === "string" ? request.operation : "";
    validateOutcome(response.status, body, operation);
    if ([202, 429].includes(response.status)) {
      const retry = positive(body, "retry_after");
      if (
        (response.status === 202 && retry < 60) ||
        response.header("Retry-After") !== String(retry)
      )
        throw new ProtocolError();
    }
    if (
      [
        "federation.request",
        "federation.confirm",
        "federation.cancel",
      ].includes(operation) &&
      body.request_state !== undefined
    ) {
      if (
        body.requesting_domain !== this.config.domain ||
        body.responding_domain !== origin ||
        ![
          "pending",
          "accepted",
          "confirmed",
          "rejected",
          "expired",
          "cancelled",
        ].includes(text(body, "request_state")) ||
        body.code !== "federation_" + body.request_state
      )
        throw new ProtocolError();
      timestamp(text(body, "expires_at"), true);
      if (["accepted", "confirmed"].includes(text(body, "request_state"))) {
        uuidValue(body, "agreement_id");
        timestamp(text(body, "approved_at"), true);
      }
      if (
        ["confirmed", "rejected", "expired", "cancelled"].includes(
          text(body, "request_state"),
        )
      )
        timestamp(text(body, "decided_at"), true);
      if (
        (request.request_operation_id &&
          body.request_operation_id !== request.request_operation_id) ||
        (body.request_state === "confirmed" &&
          body.relationship_id !==
            (request.request_operation_id ?? request.operation_id)) ||
        (request.agreement_id &&
          body.agreement_id &&
          body.agreement_id !== request.agreement_id)
      )
        throw new ProtocolError();
    }
    return new Outcome(response.status, body);
  }
  async health(
    origin: string,
    ensureLease: () => void = () => {},
  ): Promise<JsonObject> {
    const result = await this.send(
        origin,
        "health",
        {
          protocol_version: VERSION,
          requesting_domain: this.config.domain,
        },
        ensureLease,
      ),
      body = result.body;
    if (result.http !== 200)
      throw new ProtocolError(
        result.http,
        text(body, "code"),
        typeof body.retry_after === "number" ? body.retry_after : undefined,
      );
    if (
      body.authenticated !== true ||
      body.requesting_domain !== this.config.domain ||
      body.responding_domain !== origin ||
      typeof body.authorized !== "boolean" ||
      typeof body.accepting_operations !== "boolean" ||
      !["active", "paused"].includes(text(body, "federation_status"))
    )
      throw new ProtocolError(503, "service_unavailable");
    const caps = objectValue(body.capabilities);
    if (
      Object.keys(this.config.capabilities).some(
        (name) => typeof caps[name] !== "boolean",
      ) ||
      !caps.supports_new_comments ||
      !caps.supports_deletions ||
      !Array.isArray(body.supported_comment_languages) ||
      !body.supported_comment_languages.every(
        (item) => typeof item === "string",
      )
    )
      throw new ProtocolError();
    if (body.authorized) {
      uuidValue(body, "relationship_id");
      uuidValue(body, "agreement_id");
    } else if (
      body.relationship_id !== null ||
      body.agreement_id !== null ||
      body.accepting_operations ||
      body.federation_status !== "paused" ||
      LINKS.some((name) => caps[name])
    )
      throw new ProtocolError();
    return body;
  }
}
