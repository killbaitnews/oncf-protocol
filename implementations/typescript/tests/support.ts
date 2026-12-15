import assert from "node:assert/strict";
import { TestContext } from "node:test";
import { Application } from "../src/application.js";
import { base } from "../src/admin.js";
import { Config } from "../src/config.js";
import {
  Clock,
  JsonObject,
  LINKS,
  Outcome,
  ProtocolError,
  copy,
  encodeJson,
  newUuid,
  objectValue,
  parseJson,
  text,
} from "../src/protocol.js";
import { Request, Response, Transport } from "../src/transport.js";

export class TestClock extends Clock {
  time = 1797328801;
  override now(): number {
    return this.time;
  }
}
export class Network implements Transport {
  apps: Record<string, Application> = {};
  calls: { domain: string; request: Request }[] = [];
  intercept?: (
    domain: string,
    request: Request,
    response: Response,
  ) => Response;
  async exchange(
    method: string,
    address: string,
    headers: Record<string, string>,
    body?: Buffer,
  ): Promise<Response> {
    const url = new URL(address),
      app = this.apps[url.hostname];
    if (!app) throw new ProtocolError(503, "service_unavailable");
    const request = new Request(
      method,
      url.pathname + url.search,
      headers,
      body ?? Buffer.alloc(0),
      "198.51.100.10",
    );
    this.calls.push({ domain: url.hostname, request });
    const response = await app.handle(request);
    return this.intercept
      ? this.intercept(url.hostname, request, response)
      : response;
  }
}
export function makeApp(
  t: TestContext,
  origin = "receiver.example",
  network: Transport = new Network(),
  clock = new TestClock(),
  database = ":memory:",
): Application {
  const config = Object.assign(new Config(), {
    domain: origin,
    database,
    adminToken: "test-secret",
  });
  const app = new Application(config, clock, network);
  t.after(() => app.close());
  if (network instanceof Network) network.apps[origin] = app;
  return app;
}
export const rules = (agreement: string): JsonObject => ({
  agreement_id: agreement,
  links: Object.fromEntries(LINKS.map((name) => [name, false])),
  source_ips: [],
  ip_scope: [],
});
export function authorize(
  app: Application,
  origin = "origin.example",
  agreement = newUuid(),
  relationship = newUuid(),
): void {
  app.store.transaction((state) => {
    app.peers.rules(state, origin, rules(agreement));
    app.peers.activate(state, origin, relationship, agreement, true);
  });
}
export const operation = (
  kind: string,
  sequence: number,
  comment = "c@origin.example",
): JsonObject => ({ ...base(kind), comment_id: comment, sequence });
export function create(origin = "origin.example", local = "c"): JsonObject {
  const id = local + "@" + origin;
  return {
    ...operation("create", 1, id),
    comment: {
      id,
      original_domain: origin,
      news_url: "https://NEWS.example/a/?utm_source=test&x=1#fragment",
      author_id: "opaque",
      author_name: "Author",
      content: "Hello\nworld",
      published_at: "2026-12-15T09:00:00Z",
      language: "en",
    },
  };
}
export function update(
  sequence: number,
  origin = "origin.example",
): JsonObject {
  const id = "c@" + origin;
  return {
    ...operation("update", sequence, id),
    update_type: "content",
    comment: {
      id,
      content: "edit-" + sequence,
      updated_at: "2026-12-15T10:00:00Z",
    },
  };
}
export const processOp = (app: Application, body: JsonObject): Outcome =>
  app.store.transaction((state) =>
    app.operations.process(state, "origin.example", body),
  );
export const administrative = (kind: string): JsonObject => ({
  ...base(kind),
  requesting_domain: "origin.example",
  target_domain: "receiver.example",
});
export const negotiate = (app: Application, body: JsonObject): Outcome =>
  app.store.transaction((state) =>
    app.negotiations.handle(state, "origin.example", body),
  );
export async function admin(
  app: Application,
  route: string,
  body: JsonObject = {},
  method = "POST",
): Promise<JsonObject> {
  const response = await app.handle(
    new Request(
      method,
      "/admin/oncf/" + route,
      {
        Authorization: "Bearer test-secret",
        "Content-Type": "application/json",
      },
      encodeJson(body),
    ),
  );
  assert.equal(response.status, 200, response.body.toString());
  return objectValue(parseJson(response.body));
}
export function connect(t: TestContext): {
  a: Application;
  b: Application;
  network: Network;
  clock: TestClock;
} {
  const network = new Network(),
    clock = new TestClock(),
    a = makeApp(t, "a.example", network, clock),
    b = makeApp(t, "b.example", network, clock),
    agreement = newUuid(),
    relationship = newUuid();
  authorize(a, "b.example", agreement, relationship);
  authorize(b, "a.example", agreement, relationship);
  return { a, b, network, clock };
}
export const comment = (body: JsonObject): JsonObject =>
  objectValue(body.comment);
export function queued(
  app: Application,
  id: JsonObject,
): ReturnType<Application["store"]["transaction"]> {
  return app.store.transaction((state) =>
    copy(state.outbox["b.example|" + text(id, "operation_id")]),
  );
}
