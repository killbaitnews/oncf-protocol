import assert from "node:assert/strict";
import { request as httpRequest } from "node:http";
import test from "node:test";
import { fresh, responseInput, verify } from "../src/crypto.js";
import { inNetwork, publicAddress } from "../src/network.js";
import {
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
  text,
} from "../src/protocol.js";
import { createHttpServer } from "../src/server.js";
import { Request, Response, PublicHttpsTransport } from "../src/transport.js";
import { WorkerLease } from "../src/worker.js";
import {
  Network,
  TestClock,
  admin,
  comment,
  connect,
  create,
  makeApp,
  operation,
  rules,
  update,
} from "./support.js";

const changeHeader = (
  response: Response,
  name: string,
  value: string,
): void => {
  response.headers = Object.fromEntries([
    ...Object.entries(response.headers).filter(
      ([key]) => key.toLowerCase() !== name.toLowerCase(),
    ),
    [name, value],
  ]);
};
test("Signed delivery and nonce replay detection", async (t) => {
  const { a, b, network } = connect(t);
  assert.equal(
    (await a.client.send("b.example", "federation", create("a.example"))).body
      .code,
    "success",
  );
  const request = network.calls.find(
    (call) => call.request.path === "/oncf/v1/comments",
  )!.request;
  const replay = await b.handle(request);
  assert.equal(replay.status, 401);
  assert.equal(objectValue(parseJson(replay.body)).code, "replay_detected");
});
test("Unaffiliated signed health grants no comment permission", async (t) => {
  const network = new Network(),
    a = makeApp(t, "a.example", network);
  makeApp(t, "b.example", network);
  const body = await a.client.health("b.example");
  assert.equal(body.authorized, false);
  assert.equal(body.relationship_id, null);
  assert.equal(body.agreement_id, null);
  for (const name of LINKS)
    assert.equal((body.capabilities as JsonObject)[name], false);
  assert.equal(
    (await a.client.send("b.example", "federation", create("a.example"))).http,
    403,
  );
});
test("Health binds the requesting domain to the authenticated sender", async (t) => {
  const { a } = connect(t);
  assert.equal(
    (
      await a.client.send("b.example", "health", {
        protocol_version: VERSION,
        requesting_domain: "third.example",
      })
    ).http,
    400,
  );
});
test("Batch isolates errors and returns final snapshots after ordered drain", async (t) => {
  const { a } = connect(t),
    large = create("a.example", "large");
  comment(large).content = "x".repeat(20001);
  const result = await a.client.send("b.example", "batch", {
    protocol_version: VERSION,
    operations: [large, create("a.example"), {}],
  });
  assert.deepEqual(
    (result.body.results as JsonObject[]).map((row) => row.http_status),
    [413, 200, 400],
  );
  const drain = await a.client.send("b.example", "batch", {
    protocol_version: VERSION,
    operations: [update(3, "a.example"), update(2, "a.example")],
  });
  assert.deepEqual(
    (drain.body.results as JsonObject[]).map((row) => row.http_status),
    [200, 200],
  );
});
test("Forbidden administrative batch items and duplicate UUIDs reject atomically", async (t) => {
  const { a, b } = connect(t);
  const body = create("a.example");
  for (const operations of [
    [body, { operation: "federation.confirm" }],
    [body, body],
  ]) {
    assert.equal(
      (
        await a.client.send("b.example", "batch", {
          protocol_version: VERSION,
          operations,
        })
      ).http,
      400,
    );
    assert.equal(
      b.store.transaction((s) => Object.keys(s.operations).length),
      0,
    );
  }
});
test("Unsigned and tampered responses never complete the outbox", async (t) => {
  const { a, network } = connect(t);
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  network.intercept = (_domain, request, response) => {
    if (request.path.endsWith("comments")) response.body = Buffer.from("{}");
    return response;
  };
  await a.outbox.tick();
  const item = a.store.transaction((s) => s.outbox["b.example|" + id]);
  assert.equal(item.state, "queued");
  assert.ok(item.body);
  assert.equal(item.last_error, "invalid_signature");
});
for (const name of [
  "ONCF-Domain",
  "ONCF-Request-Id",
  "ONCF-Content-Hash",
  "ONCF-Signature",
  "ONCF-Timestamp",
])
  test("Reject altered response header " + name, async (t) => {
    const { a, network } = connect(t);
    network.intercept = (_domain, request, response) => {
      if (request.method === "POST") changeHeader(response, name, "invalid");
      return response;
    };
    await assert.rejects(a.client.health("b.example"), ProtocolError);
  });
test("Signed rate limiting imposes a peer-wide durable cooldown", async (t) => {
  const { a, b, network, clock } = connect(t);
  b.config.requestsPerMinute = 0;
  const result = await a.client.send(
    "b.example",
    "federation",
    create("a.example"),
  );
  assert.equal(result.http, 429);
  const count = network.calls.length;
  await assert.rejects(
    a.client.health("b.example"),
    (error: unknown) =>
      error instanceof ProtocolError &&
      error.retryAfter === result.body.retry_after,
  );
  assert.equal(network.calls.length, count);
  assert.equal(
    a.store.transaction((s) => s.peer_cooldowns["b.example"]),
    clock.now() + (result.body.retry_after as number),
  );
  clock.time += result.body.retry_after as number;
  b.config.requestsPerMinute = 600;
  assert.equal((await a.client.health("b.example")).authorized, true);
});
test("Outbox allocates sequences on send and clears successful payloads", async (t) => {
  const { a, b } = connect(t);
  const first = create("a.example");
  delete first.sequence;
  const firstId = text(
    await admin(a, "outbox/b.example", first),
    "operation_id",
  );
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + firstId].body!.sequence),
    undefined,
  );
  await a.outbox.tick();
  const second = update(2, "a.example");
  delete second.sequence;
  const secondId = text(
    await admin(a, "outbox/b.example", second),
    "operation_id",
  );
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + secondId].sequence),
    2,
  );
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + secondId].body),
    undefined,
  );
  assert.equal(
    b.store.transaction((s) => s.comments["c@a.example"].content),
    "edit-2",
  );
});
test("Paused delivery assigns no sequence; deletion remains sendable", async (t) => {
  const { a, b } = connect(t);
  await admin(b, "peers/a.example/acceptance", { accepting: false });
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].body!.sequence),
    undefined,
  );
  const deletion = operation("delete", 2, "c@a.example");
  delete deletion.sequence;
  await admin(a, "outbox/b.example", deletion);
  await a.outbox.tick();
  assert.equal(
    b.store.transaction((s) => s.streams["c@a.example"].deleted),
    true,
  );
});
test("Health relationship mismatch prevents ordinary delivery", async (t) => {
  const { a, b } = connect(t);
  b.store.transaction((s) => {
    s.peers["a.example"].relationship_id = newUuid();
  });
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].last_error),
    "federation_paused",
  );
  assert.equal(
    b.store.transaction((s) => Object.keys(s.operations).length),
    0,
  );
});
test("Seven-day retry exhaustion requires explicit recovery with original body", async (t) => {
  const { a, network, clock } = connect(t);
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  network.intercept = (_domain, request, response) => {
    if (request.path.endsWith("comments")) response.body = Buffer.from("{}");
    return response;
  };
  await a.outbox.tick();
  const original = a.store.transaction((s) => s.outbox["b.example|" + id].body);
  clock.time += 604800;
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].state),
    "recovery_required",
  );
  await admin(a, `outbox/b.example/${id}/recover`);
  assert.deepEqual(
    a.store.transaction((s) => s.outbox["b.example|" + id].body),
    original,
  );
  network.intercept = undefined;
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].state),
    "complete",
  );
});
test("Explicit recovery preserves pending polling and rate deadlines", async (t) => {
  const { a, clock } = connect(t);
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  a.store.transaction((s) => {
    Object.assign(s.outbox["b.example|" + id], {
      state: "pending",
      next_at: clock.now() + 300,
    });
  });
  await admin(a, `outbox/b.example/${id}/recover`);
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].next_at),
    clock.now() + 300,
  );
});
test("A skip cannot abandon a transmitted unresolved delete", async (t) => {
  const { a, clock } = connect(t);
  a.store.transaction((s) => {
    s.outbound_sequences["b.example|c@a.example"] = 1;
  });
  const deletion = operation("delete", 2, "c@a.example");
  delete deletion.sequence;
  const id = text(await admin(a, "outbox/b.example", deletion), "operation_id");
  a.store.transaction((s) => {
    Object.assign(s.outbox["b.example|" + id], {
      first_sent: clock.now(),
      next_at: clock.now() + 300,
    });
  });
  const skip = operation("skip", 3, "c@a.example");
  delete skip.sequence;
  const skipId = text(await admin(a, "outbox/b.example", skip), "operation_id");
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + skipId].last_error),
    "delete_requires_recovery",
  );
});
test("Failed pre-admission payload can be replaced at the same sequence", async (t) => {
  const { a, b } = connect(t),
    body = create("a.example");
  delete body.sequence;
  b.config.capabilities.supports_edits = false;
  const firstId = text(
    await admin(a, "outbox/b.example", body),
    "operation_id",
  );
  a.store.transaction((s) => {
    Object.assign(s.outbox["b.example|" + firstId], {
      state: "failed",
      comment_id: body.comment_id,
      sequence: 1,
      result: { http: 400, body: { code: "invalid_request" } },
    });
    delete s.outbox["b.example|" + firstId].body;
  });
  const replacement = text(
    await admin(a, `outbox/b.example/${firstId}/replace`, {
      pre_admission_rejection: true,
      operation: body,
    }),
    "operation_id",
  );
  assert.notEqual(firstId, replacement);
  assert.equal(
    a.store.transaction(
      (s) => s.outbox["b.example|" + replacement].body!.sequence,
    ),
    1,
  );
  await a.outbox.tick();
  assert.equal(
    b.store.transaction((s) => s.streams["c@a.example"].watermark),
    1,
  );
});
test("Manual consent, confirm and health reconciliation finish automatic negotiation", async (t) => {
  const network = new Network(),
    clock = new TestClock(),
    a = makeApp(t, "a.example", network, clock),
    b = makeApp(t, "b.example", network, clock),
    agreement = newUuid();
  for (const [app, origin] of [
    [a, "b.example"],
    [b, "a.example"],
  ] as const)
    await admin(app, `peers/${origin}/rules`, rules(agreement));
  const initial = text(
    await admin(a, "requests/b.example/start"),
    "operation_id",
  );
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outgoing_intents["b.example"].request_state),
    "pending",
  );
  await admin(b, `negotiations/a.example/${initial}/accept`, {
    agreement_id: agreement,
  });
  assert.equal(
    b.store.transaction((s) => s.peers["a.example"]?.authorized ?? false),
    false,
  );
  clock.time += 60;
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.outgoing_intents["b.example"].request_state),
    "accepted",
  );
  await admin(a, "requests/b.example/confirm");
  assert.ok(a.store.transaction((s) => s.peers["b.example"].prepared_until));
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.peers["b.example"].confirmation_verified),
    true,
  );
  assert.equal(
    b.store.transaction((s) => s.peers["a.example"].authorized),
    true,
  );
  assert.equal(
    a.store.transaction((s) => s.peers["b.example"].outgoing),
    false,
  );
  await admin(a, "peers/b.example/enable-outgoing");
  assert.equal(
    a.store.transaction((s) => s.peers["b.example"].outgoing),
    true,
  );
});
test("Revocation closes provisional requests and prevents replay reauthorization", async (t) => {
  const { a, b } = connect(t);
  await admin(a, "peers/b.example/revoke");
  assert.equal(
    a.store.transaction((s) => s.rules["b.example"].valid),
    false,
  );
  assert.equal(
    (await b.client.send("a.example", "federation", create("b.example"))).http,
    403,
  );
});
test("Control direction is independent from local outgoing and incoming acceptance", async (t) => {
  const { a, b } = connect(t);
  await admin(a, "peers/b.example/pause");
  await a.outbox.tick();
  assert.equal(
    b.store.transaction((s) => s.peers["a.example"].remote_outgoing),
    false,
  );
  assert.equal(
    b.store.transaction((s) => s.peers["a.example"].outgoing),
    true,
  );
  assert.equal(
    b.store.transaction((s) => s.peers["a.example"].accepting),
    true,
  );
});
test("Key material changes and revoked key resurrection are rejected", async (t) => {
  const { a, b, network, clock } = connect(t);
  await a.discovery.remote("b.example");
  const original = b.identity.public;
  clock.time += 900;
  network.intercept = (domain, request, response) => {
    if (domain === "b.example" && request.method === "GET") {
      const document = objectValue(parseJson(response.body)),
        key = (document.public_keys as JsonObject[])[0];
      key.public_key = a.identity.public;
      response.body = encodeJson(document);
    }
    return response;
  };
  await assert.rejects(a.discovery.remote("b.example", true), ProtocolError);
  network.intercept = (domain, request, response) => {
    if (domain === "b.example" && request.method === "GET") {
      const document = objectValue(parseJson(response.body));
      (document.public_keys as JsonObject[])[0].status = "revoked";
      response.body = encodeJson(document);
    }
    return response;
  };
  await a.discovery.remote("b.example", true);
  network.intercept = undefined;
  await a.discovery.remote("b.example", true);
  assert.equal(b.identity.public, original);
  await assert.rejects(
    a.discovery.key("b.example", b.config.keyId),
    ProtocolError,
  );
});
test("Source policy applies after signatures; forwarded sources require explicit trust", async (t) => {
  const { a, b } = connect(t);
  b.store.transaction((s) => {
    s.peers["a.example"].source_ips = ["203.0.113.0/24"];
  });
  assert.equal(
    (await a.client.send("b.example", "federation", create("a.example"))).body
      .code,
    "source_ip_not_allowed",
  );
  assert.equal((await a.client.health("b.example")).authorized, true);
  b.config.trustedProxies = ["127.0.0.0/8", "10.0.0.0/8"];
  assert.equal(b.source("127.0.0.1", "198.51.100.1, 10.1.2.3"), "198.51.100.1");
  assert.equal(b.source("203.0.113.1", "198.51.100.1"), "203.0.113.1");
  assert.throws(() => b.source("127.0.0.1", "forged"), ProtocolError);
});
test("Duplicate security headers are rejected before authentication", async (t) => {
  const app = makeApp(t);
  const response = await app.handle(
    new Request(
      "POST",
      "/oncf/v1/health",
      [
        ["Content-Type", "application/json"],
        ["Content-Type", "application/json"],
      ],
      encodeJson({ protocol_version: VERSION }),
    ),
  );
  assert.equal(response.status, 400);
  assert.ok(response.header("ONCF-Signature"));
  assert.equal(response.header("ONCF-Request-Id"), "invalid");
});
test("Timestamp windows include exact limits", () => {
  const clock = new TestClock();
  fresh(clock.timestamp(clock.now() - 300), clock);
  fresh(clock.timestamp(clock.now() + 60), clock);
  for (const offset of [-301, 61])
    assert.throws(
      () => fresh(clock.timestamp(clock.now() + offset), clock),
      ProtocolError,
    );
});
test("Largest valid retry intervals cannot corrupt numeric state", async (t) => {
  const { a, b, network } = connect(t);
  b.config.requestsPerMinute = 0;
  network.intercept = (_domain, request, response) =>
    request.method === "POST"
      ? b.gateway.signed(
          request,
          "a.example",
          new Outcome(429, {
            protocol_version: VERSION,
            status: "rejected",
            code: "rate_limited",
            retry_after: Number.MAX_SAFE_INTEGER,
          }),
        )
      : response;
  const body = create("a.example");
  delete body.sequence;
  const id = text(await admin(a, "outbox/b.example", body), "operation_id");
  await a.outbox.tick();
  assert.equal(
    a.store.transaction((s) => s.peer_cooldowns["b.example"]),
    Number.MAX_SAFE_INTEGER,
  );
  assert.equal(
    a.store.transaction((s) => s.outbox["b.example|" + id].next_at),
    Number.MAX_SAFE_INTEGER,
  );
});
for (const address of [
  "127.0.0.1",
  "10.0.0.1",
  "172.16.0.1",
  "192.168.0.1",
  "169.254.169.254",
  "100.64.0.1",
  "198.51.100.1",
  "192.0.2.1",
  "::1",
  "fc00::1",
  "fe80::1",
  "2001:db8::1",
  "::ffff:8.8.8.8",
  "127.1",
  "2130706433",
])
  test("Public transport rejects special address " + address, () =>
    assert.equal(publicAddress(address), false),
  );
test("Public IP and IPv4-mapped source matching", () => {
  assert.ok(publicAddress("8.8.8.8"));
  assert.ok(publicAddress("2606:4700:4700::1111"));
  assert.ok(inNetwork("::ffff:192.0.2.1", "192.0.2.0/24"));
  assert.ok(!inNetwork("127.1", "127.0.0.0/8"));
});
test("Production transport rejects loopback and non-HTTPS destinations", async () => {
  const transport = new PublicHttpsTransport();
  await assert.rejects(
    transport.exchange("GET", "https://127.0.0.1/", {}),
    ProtocolError,
  );
  await assert.rejects(
    transport.exchange("GET", "http://example.com/", {}),
    ProtocolError,
  );
});
test("Worker lease prevents overlapping workers and releases on completion", (t) => {
  const app = makeApp(t),
    first = new WorkerLease(app.store, app.clock),
    second = new WorkerLease(app.store, app.clock);
  first.acquire();
  try {
    assert.throws(() => second.acquire(), /Another ONCF worker/);
    first.assertOwned();
  } finally {
    first.release();
  }
  second.acquire();
  second.release();
});
test("An expired worker lease fences delivery after an asynchronous health check", async (t) => {
  const { a, network, clock } = connect(t),
    lease = new WorkerLease(a.store, clock);
  lease.acquire();
  const body = create("a.example");
  delete body.sequence;
  await admin(a, "outbox/b.example", body);
  network.intercept = (_domain, request, response) => {
    if (request.path.endsWith("health")) clock.time += 180;
    return response;
  };
  try {
    await assert.rejects(
      a.outbox.tick(() => lease.assertOwned()),
      /worker lease was lost/,
    );
    assert.ok(
      !network.calls.some((call) => call.request.path.endsWith("comments")),
    );
  } finally {
    lease.release();
  }
});
test("Native HTTP server serves discovery, signed errors and authenticated admin", async (t) => {
  const app = makeApp(t),
    server = createHttpServer(app);
  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => new Promise<void>((resolve) => server.close(() => resolve())));
  const port = (server.address() as { port: number }).port;
  const exchange = (
    method: string,
    path: string,
    body = Buffer.alloc(0),
    headers: Record<string, string> = {},
  ): Promise<Response> =>
    new Promise((resolve, reject) => {
      const req = httpRequest(
        {
          hostname: "127.0.0.1",
          port,
          method,
          path,
          headers: { ...headers, "Content-Length": String(body.length) },
        },
        (res) => {
          const chunks: Buffer[] = [];
          res.on("data", (chunk: Buffer) => chunks.push(chunk));
          res.on("end", () =>
            resolve(
              new Response(
                res.statusCode!,
                Object.fromEntries(
                  Object.entries(res.headers).filter(
                    (entry): entry is [string, string] =>
                      typeof entry[1] === "string",
                  ),
                ),
                Buffer.concat(chunks),
              ),
            ),
          );
        },
      );
      req.on("error", reject);
      req.end(body);
    });
  assert.equal((await exchange("GET", "/.well-known/oncf.json")).status, 200);
  assert.equal((await exchange("GET", "/admin/oncf/peers")).status, 403);
  assert.equal(
    (
      await exchange("GET", "/admin/oncf/peers", Buffer.alloc(0), {
        Authorization: "Bearer test-secret",
      })
    ).status,
    200,
  );
  for (const [path, body, expected] of [
    ["/oncf/v1/health?x=1", Buffer.from("{}"), 400],
    ["/oncf/v1/health", Buffer.alloc(1048577, 0x20), 413],
  ] as const) {
    const result = await exchange("POST", path, body, {
      "Content-Type": "application/json",
    });
    assert.equal(result.status, expected);
    const h = (name: string): string => result.header(name);
    assert.ok(
      verify(
        responseInput(
          VERSION,
          result.status,
          "POST",
          path.split("?")[0],
          app.config.domain,
          "unknown",
          h("ONCF-Key-Id"),
          h("ONCF-Timestamp"),
          h("ONCF-Request-Id"),
          hash(result.body),
        ),
        h("ONCF-Signature"),
        app.identity.public,
      ),
    );
  }
});
