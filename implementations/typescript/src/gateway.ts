/** Signed protocol endpoints, including authenticated application errors. */
import { Config } from "./config.js";
import {
  Identity,
  b64decode,
  fresh,
  requestInput,
  responseInput,
  sign,
  verify,
} from "./crypto.js";
import { Discovery } from "./discovery.js";
import { jsonContentType } from "./client.js";
import { Negotiations } from "./negotiations.js";
import { Operations } from "./operations.js";
import { Peers } from "./peers.js";
import {
  BODY_LIMIT,
  Clock,
  JsonObject,
  Outcome,
  ProtocolError,
  VERSION,
  copy,
  domain,
  encodeJson,
  fields,
  hash,
  isUuid,
  objectValue,
  parseJson,
  text,
} from "./protocol.js";
import { State, Store, peer } from "./state.js";
import { Request, Response } from "./transport.js";

export class Gateway {
  constructor(
    private config: Config,
    private store: Store,
    private identity: Identity,
    private clock: Clock,
    private discovery: Discovery,
    private peers: Peers,
    private operations: Operations,
    private negotiations: Negotiations,
  ) {}
  async handle(request: Request): Promise<Response> {
    if (request.method === "GET" && request.target === "/.well-known/oncf.json")
      return new Response(
        200,
        { "Content-Type": "application/json" },
        encodeJson(this.discovery.local()),
      );
    let sender = "unknown",
      id: unknown,
      result: Outcome;
    try {
      if (request.method !== "POST" || /[?#%]/.test(request.target))
        throw new ProtocolError();
      let type: string;
      try {
        type = request.header("Content-Type");
      } catch {
        throw new ProtocolError();
      }
      if (!jsonContentType(type) || request.hasHeader("Content-Encoding"))
        throw new ProtocolError();
      if (request.body.length > BODY_LIMIT)
        throw new ProtocolError(413, "payload_too_large");
      const body = objectValue(parseJson(request.body));
      if (text(body, "protocol_version") !== VERSION)
        throw new ProtocolError(400, "unsupported_version");
      sender = await this.authenticate(request, body);
      id = body.operation_id;
      result = this.store.transaction((state) =>
        this.dispatch(state, sender, request, body),
      );
    } catch (error) {
      result =
        error instanceof ProtocolError
          ? Outcome.error(error.http, error.code, id)
          : Outcome.error(500, "internal_error", id);
    }
    return this.signed(request, sender, result);
  }
  async authenticate(request: Request, body: JsonObject): Promise<string> {
    const origin = request.header("ONCF-Domain"),
      key = request.header("ONCF-Key-Id"),
      id = request.header("ONCF-Request-Id"),
      time = request.header("ONCF-Timestamp"),
      nonce = request.header("ONCF-Nonce"),
      digest = request.header("ONCF-Content-Hash"),
      signature = request.header("ONCF-Signature");
    try {
      domain(origin);
    } catch {
      throw new ProtocolError(401, "invalid_signature");
    }
    if (
      !isUuid(id) ||
      b64decode(nonce).length < 16 ||
      digest !== hash(request.body)
    )
      throw new ProtocolError(401, "invalid_signature");
    fresh(time, this.clock);
    if (
      !verify(
        requestInput(
          text(body, "protocol_version"),
          request.method,
          request.path,
          origin,
          this.config.domain,
          key,
          time,
          nonce,
          digest,
          id,
        ),
        signature,
        await this.discovery.key(origin, key),
      )
    )
      throw new ProtocolError(401, "invalid_signature");
    const reserved = this.store.transaction((state) => {
      for (const [name, until] of Object.entries(state.nonces))
        if (until <= this.clock.now()) delete state.nonces[name];
      const name = origin + "|" + nonce;
      if (state.nonces[name]) return false;
      state.nonces[name] = this.clock.now() + 600;
      return true;
    });
    if (!reserved) throw new ProtocolError(401, "replay_detected");
    return origin;
  }
  dispatch(
    state: State,
    sender: string,
    request: Request,
    body: JsonObject,
  ): Outcome {
    const endpoint = request.path.split("/").at(-1)!,
      value = peer(state, sender);
    this.peers.source(value, endpoint, request.source);
    const bucket = Math.floor(this.clock.now() / 60);
    let rate = state.rates[sender];
    if (!rate || rate.bucket !== bucket)
      rate = state.rates[sender] = { bucket, count: 0 };
    if (rate.count >= this.config.requestsPerMinute) {
      const result = Outcome.error(429, "rate_limited", body.operation_id);
      result.body.retry_after = 60 - (this.clock.now() % 60);
      return result;
    }
    rate.count++;
    if (request.path !== "/oncf/v1/" + endpoint)
      throw new ProtocolError(404, "not_found");
    if (endpoint === "health") {
      fields(body, ["protocol_version", "requesting_domain"]);
      if (text(body, "requesting_domain") !== sender) throw new ProtocolError();
      return new Outcome(200, this.peers.health(state, sender));
    }
    if (endpoint === "federation-requests")
      return this.negotiations.handle(state, sender, body);
    if (!this.peers.authorized(value))
      throw new ProtocolError(403, "unauthorized");
    if (endpoint === "control")
      return this.operations.control(state, sender, body);
    if (endpoint === "batch") return this.batch(state, sender, body);
    const expected: Record<string, string> = {
      comments: "create",
      updates: "update",
      deletions: "delete",
      skips: "skip",
    };
    if (!expected[endpoint]) throw new ProtocolError(404, "not_found");
    if (body.operation !== expected[endpoint]) throw new ProtocolError();
    return this.operations.process(state, sender, body);
  }
  batch(state: State, sender: string, body: JsonObject): Outcome {
    fields(body, ["protocol_version", "operations"]);
    if (!Array.isArray(body.operations) || !body.operations.length)
      throw new ProtocolError();
    if (body.operations.length > 100)
      throw new ProtocolError(413, "payload_too_large");
    const ids = new Set<string>(),
      operations = body.operations.map(objectValue);
    for (const operation of operations) {
      if (
        [
          "federation.pause",
          "federation.resume",
          "federation.request",
          "federation.confirm",
          "federation.cancel",
        ].includes(String(operation.operation))
      )
        throw new ProtocolError();
      if (isUuid(operation.operation_id)) {
        if (ids.has(operation.operation_id)) throw new ProtocolError();
        ids.add(operation.operation_id);
      }
    }
    const outcomes = operations.map((operation) =>
      operation.protocol_version === VERSION
        ? this.operations.process(state, sender, operation)
        : Outcome.error(400, "invalid_request", operation.operation_id),
    );
    const result = Outcome.make(200, "processed", "batch_processed");
    result.body.results = outcomes.map((outcome, index) => {
      const record =
        state.operations[
          sender + "|" + String(outcome.body.operation_id ?? "")
        ];
      if (outcome.http === 202 && record?.result)
        outcome = Outcome.from(record.result);
      const row = copy(outcome.body);
      delete row.protocol_version;
      return { ...row, index, http_status: outcome.http };
    });
    return result;
  }
  signed(request: Request, sender: string, outcome: Outcome): Response {
    let id = "invalid";
    try {
      const candidate = request.header("ONCF-Request-Id");
      if (isUuid(candidate)) id = candidate;
    } catch {
      /* Invalid transport IDs use the literal marker. */
    }
    const raw = encodeJson(outcome.body),
      time = this.clock.timestamp(),
      digest = hash(raw),
      headers: Record<string, string> = {
        "Content-Type": "application/json",
        "Cache-Control": "no-store",
        "ONCF-Domain": this.config.domain,
        "ONCF-Key-Id": this.config.keyId,
        "ONCF-Timestamp": time,
        "ONCF-Request-Id": id,
        "ONCF-Content-Hash": digest,
        "ONCF-Signature": sign(
          responseInput(
            VERSION,
            outcome.http,
            request.method,
            request.path,
            this.config.domain,
            sender,
            this.config.keyId,
            time,
            id,
            digest,
          ),
          this.identity.secret,
        ),
      };
    if ([202, 429].includes(outcome.http))
      headers["Retry-After"] = String(outcome.body.retry_after);
    return new Response(outcome.http, headers, raw);
  }
}
