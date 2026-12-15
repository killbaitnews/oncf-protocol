import assert from "node:assert/strict";
import { readFileSync, mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";
import { Application } from "../src/application.js";
import { Config } from "../src/config.js";
import { requestInput, responseInput, verify } from "../src/crypto.js";
import {
  JsonObject,
  Outcome,
  ProtocolError,
  VERSION,
  canonical,
  copy,
  fingerprint,
  hash,
  newUuid,
  newsUrl,
  parseJson,
  text,
} from "../src/protocol.js";
import { peer } from "../src/state.js";
import {
  TestClock,
  admin,
  administrative,
  authorize,
  comment,
  create,
  makeApp,
  negotiate,
  operation,
  processOp,
  rules,
  update,
} from "./support.js";

const root = new URL("../../../../", import.meta.url);
const vectors = JSON.parse(
  readFileSync(new URL("TEST_VECTORS.json", root), "utf8"),
) as {
  keys: { domain: string; public_key: string }[];
  fingerprints: {
    description: string;
    bodies_utf8: string[];
    canonical_utf8: string;
    sha256: string;
  }[];
  request: VectorRequest;
  response: VectorResponse;
  federation_exchanges: { request: VectorRequest; response: VectorResponse }[];
};
interface VectorMessage {
  body_utf8: string;
  headers: Record<string, string>;
  canonical_utf8: string;
  canonical_hex: string;
}
interface VectorRequest extends VectorMessage {
  method: string;
  path: string;
  receiver_domain: string;
}
interface VectorResponse extends VectorMessage {
  http_status: number;
}
for (const fixture of vectors.fingerprints)
  test("Official fingerprint: " + fixture.description, () => {
    for (const raw of fixture.bodies_utf8) {
      assert.equal(canonical(parseJson(raw)), fixture.canonical_utf8);
      assert.equal(fingerprint(parseJson(raw)), fixture.sha256);
    }
  });
for (const [index, exchange] of [
  { request: vectors.request, response: vectors.response },
  ...vectors.federation_exchanges,
].entries())
  test("Official signed exchange " + index, () => {
    const request = exchange.request,
      r = request.headers,
      response = exchange.response,
      s = response.headers;
    const inputs = [
      requestInput(
        VERSION,
        request.method,
        request.path,
        r["ONCF-Domain"],
        request.receiver_domain,
        r["ONCF-Key-Id"],
        r["ONCF-Timestamp"],
        r["ONCF-Nonce"],
        r["ONCF-Content-Hash"],
        r["ONCF-Request-Id"],
      ),
      responseInput(
        VERSION,
        response.http_status,
        request.method,
        request.path,
        s["ONCF-Domain"],
        r["ONCF-Domain"],
        s["ONCF-Key-Id"],
        s["ONCF-Timestamp"],
        s["ONCF-Request-Id"],
        s["ONCF-Content-Hash"],
      ),
    ];
    for (const [i, message] of [request, response].entries()) {
      const h = message.headers,
        key = vectors.keys.find(
          (key) => key.domain === h["ONCF-Domain"],
        )!.public_key;
      assert.equal(hash(message.body_utf8), h["ONCF-Content-Hash"]);
      assert.equal(inputs[i], message.canonical_utf8);
      assert.equal(
        Buffer.from(inputs[i]).toString("hex"),
        message.canonical_hex,
      );
      assert.ok(verify(inputs[i], h["ONCF-Signature"], key));
      assert.ok(!verify(inputs[i] + "x", h["ONCF-Signature"], key));
    }
  });
for (const raw of [
  '{"a":1,"a":2}',
  '{"a":1,"\\u0061":2}',
  '{"x":-1}',
  '{"x":1.0}',
  '{"x":1e3}',
  '{"x":9007199254740992}',
  '{"x":"\\ud800"}',
  "{} {}",
  "[1,]",
  '{"a":}',
  '{"x":01}',
  Buffer.from([0x22, 0xff, 0x22]),
  '{"x":NaN}',
  '{"x":Infinity}',
  "\ufeff{}",
  "[".repeat(98) + "]".repeat(98),
])
  test("Reject malformed JSON " + String(raw).slice(0, 60), () =>
    assert.throws(() => parseJson(raw), ProtocolError),
  );
test("Canonicalization sorts Unicode scalar values and preserves object identity", () => {
  assert.equal(
    canonical(
      parseJson(
        '{"\\ud800\\udc00":1,"\\ue000":2,"x":"\\n\\t","0":{},"a":[],"zero":-0}',
      ),
    ),
    '{"0":{},"a":[],"x":"\\u000a\\u0009","zero":0,"\ue000":2,"\u{10000}":1}',
  );
  assert.equal(canonical('\\"'), '"\\\\\\""');
  assert.equal(canonical(parseJson('{"__proto__":1}')), '{"__proto__":1}');
  assert.notEqual(fingerprint({ x: "é" }), fingerprint({ x: "e\u0301" }));
});
test("Article URL normalization preserves path, port and nontracking parameters", () => {
  for (const [input, expected] of [
    ["HTTPS://NEWS.example/a/?#fragment", "https://news.example/a/?"],
    ["https://news.example/a/?utm_source=x", "https://news.example/a/"],
    [
      "https://BÜCHER.example:443/a?x=1&utm_source=x",
      "https://xn--bcher-kva.example:443/a?x=1",
    ],
    [
      "https://[2606:4700:4700::1111]/a?utm_source=x&x=1#f",
      "https://[2606:4700:4700::1111]/a?x=1",
    ],
  ])
    assert.equal(newsUrl(input), expected);
});

test("Ordered drain, permanent reservations and immutable retries", (t) => {
  const app = makeApp(t);
  authorize(app);
  const first = create(),
    third = update(3);
  assert.equal(processOp(app, first).http, 200);
  assert.equal(processOp(app, third).http, 202);
  assert.equal(
    (processOp(app, third).body.details as JsonObject).expected_sequence,
    2,
  );
  processOp(app, update(2));
  assert.equal(processOp(app, third).http, 200);
  assert.equal(
    app.store.transaction((s) => s.comments["c@origin.example"].content),
    "edit-3",
  );
  assert.equal(processOp(app, update(3)).body.code, "sequence_conflict");
  assert.equal(processOp(app, first).body.code, "success");
  const changed = copy(first);
  comment(changed).content = "changed";
  assert.equal(
    processOp(app, changed).body.code,
    "duplicate_operation_conflict",
  );
});
test("Deletion crosses gaps, purges all payloads and preserves historical results", (t) => {
  const app = makeApp(t);
  authorize(app);
  const first = create(),
    pending = update(9);
  processOp(app, first);
  processOp(app, pending);
  assert.equal(processOp(app, operation("delete", 5)).body.code, "success");
  assert.equal(
    app.store.transaction(
      (s) => Object.keys(s.comments).length + Object.keys(s.payloads).length,
    ),
    0,
  );
  assert.equal(processOp(app, pending).body.code, "comment_deleted");
  assert.equal(processOp(app, first).body.code, "success");
  const malformed = update(10);
  malformed.comment = null;
  assert.equal(processOp(app, malformed).body.code, "comment_deleted");
});
test("Delete before create installs a permanent tombstone", (t) => {
  const app = makeApp(t);
  authorize(app);
  processOp(app, operation("delete", 5));
  assert.equal(processOp(app, create()).body.code, "comment_deleted");
});
test("Skip requires initialization and finalizes covered records", (t) => {
  const app = makeApp(t);
  authorize(app);
  assert.equal(
    processOp(app, operation("skip", 2)).body.code,
    "recovery_requires_create",
  );
  processOp(app, create());
  const pending = update(4);
  processOp(app, pending);
  processOp(app, update(6));
  processOp(app, operation("skip", 5));
  assert.equal(processOp(app, pending).body.code, "sequence_skipped");
  assert.equal(
    app.store.transaction((s) => s.comments["c@origin.example"].content),
    "edit-6",
  );
});
test("Pending expiry keeps reservations and supports exact resupply", (t) => {
  const clock = new TestClock(),
    app = makeApp(t, undefined, undefined, clock);
  authorize(app);
  processOp(app, create());
  const third = update(3);
  processOp(app, third);
  clock.time += 604800;
  app.store.transaction((s) => app.operations.expire(s));
  assert.equal(
    app.store.transaction((s) => Object.keys(s.payloads).length),
    0,
  );
  assert.equal(processOp(app, update(3)).body.code, "sequence_conflict");
  processOp(app, update(2));
  assert.equal(processOp(app, third).http, 200);
});
test("Pause is checked after permanent retry and deletion remains available", (t) => {
  const app = makeApp(t);
  authorize(app);
  const first = create();
  processOp(app, first);
  app.store.transaction((s) => {
    peer(s, "origin.example").accepting = false;
  });
  assert.equal(processOp(app, first).http, 200);
  const second = update(2);
  assert.equal(processOp(app, second).body.code, "federation_paused");
  assert.ok(
    !app.store.transaction(
      (s) => s.operations["origin.example|" + second.operation_id],
    ),
  );
  assert.equal(processOp(app, operation("delete", 3)).http, 200);
});
test("Blocked authors and unknown replies have silent durable streams", (t) => {
  const app = makeApp(t);
  authorize(app);
  app.store.transaction((s) => {
    s.blocks["origin.example|opaque"] = true;
  });
  assert.equal(processOp(app, create()).body.status, "accepted");
  assert.equal(processOp(app, update(2)).http, 200);
  assert.equal(
    app.store.transaction((s) => Object.keys(s.comments).length),
    0,
  );
  const reply = create("origin.example", "reply");
  comment(reply).in_reply_to = "unknown@origin.example";
  app.store.transaction((s) => {
    s.blocks["origin.example|opaque"] = false;
  });
  assert.equal(processOp(app, reply).body.code, "reply_target_unknown");
});
test("Deleted parents remain valid reply targets", (t) => {
  const app = makeApp(t);
  authorize(app);
  processOp(app, operation("delete", 4));
  const reply = create("origin.example", "reply");
  comment(reply).in_reply_to = "c@origin.example";
  assert.equal(processOp(app, reply).body.code, "success");
});
for (const [name, mutate, code] of [
  [
    "boolean sequence",
    (b: JsonObject) => {
      b.sequence = true;
    },
    "invalid_request",
  ],
  [
    "fraction sequence",
    (b: JsonObject) => {
      b.sequence = 1.5;
    },
    "invalid_request",
  ],
  [
    "oversized scalar content",
    (b: JsonObject) => {
      comment(b).content = "😀".repeat(20001);
    },
    "payload_too_large",
  ],
  [
    "oversized author",
    (b: JsonObject) => {
      comment(b).author_name = "😀".repeat(201);
    },
    "invalid_request",
  ],
  [
    "email author ID",
    (b: JsonObject) => {
      comment(b).author_id = "a@example.com";
    },
    "invalid_request",
  ],
  [
    "unknown field",
    (b: JsonObject) => {
      comment(b).invalid = true;
    },
    "invalid_request",
  ],
  [
    "foreign reply",
    (b: JsonObject) => {
      comment(b).in_reply_to = "c@foreign.example";
    },
    "invalid_request",
  ],
  [
    "invalid language",
    (b: JsonObject) => {
      comment(b).language = "invalid_tag";
    },
    "invalid_request",
  ],
  [
    "insecure URL",
    (b: JsonObject) => {
      comment(b).news_url = "http://news.example/a";
    },
    "invalid_request",
  ],
  [
    "invalid date",
    (b: JsonObject) => {
      comment(b).published_at = "2026-02-30T00:00:00Z";
    },
    "invalid_request",
  ],
] as const)
  test("Operation validation: " + name, (t) => {
    const app = makeApp(t);
    authorize(app);
    const body = create();
    mutate(body);
    assert.equal(processOp(app, body).body.code, code);
    assert.equal(
      app.store.transaction(
        (s) => Object.keys(s.reservations["c@origin.example"] ?? {}).length,
      ),
      0,
    );
  });
test("Unknown vote totals stay absent; zero is an explicit update", (t) => {
  const app = makeApp(t);
  authorize(app);
  processOp(app, create());
  assert.equal(
    app.store.transaction((s) => s.comments["c@origin.example"].upvotes),
    undefined,
  );
  const votes = {
    ...operation("update", 2),
    update_type: "votes",
    comment: { id: "c@origin.example", upvotes: 0 },
  };
  processOp(app, votes);
  assert.equal(
    app.store.transaction((s) => s.comments["c@origin.example"].upvotes),
    0,
  );
});
test("Stateful update failure consumes its admitted sequence", (t) => {
  const app = makeApp(t);
  authorize(app);
  processOp(app, create());
  const bad = update(2);
  comment(bad).updated_at = "2026-12-14T10:00:00Z";
  assert.equal(processOp(app, bad).http, 400);
  assert.equal(processOp(app, update(3)).http, 200);
  assert.equal(processOp(app, update(2)).body.code, "sequence_conflict");
});
test("Immutable update fields reject even when unchanged", (t) => {
  const app = makeApp(t);
  authorize(app);
  processOp(app, create());
  const bad = update(2);
  comment(bad).author_name = "Author";
  assert.equal(processOp(app, bad).body.code, "invalid_request");
  assert.equal(processOp(app, update(2)).http, 200);
});
test("Permanent operation records contain no comment or extension payload", (t) => {
  const app = makeApp(t);
  authorize(app);
  const body = create();
  comment(body).x_secret = "private payload";
  processOp(app, body);
  const records = app.store.transaction((s) => JSON.stringify(s.operations));
  assert.ok(
    !records.includes("Hello") &&
      !records.includes("private payload") &&
      !records.includes("Author"),
  );
});
test("State rollback, identity and idempotency survive reopening", () => {
  const directory = mkdtempSync(join(tmpdir(), "oncf-ts-"));
  const config = Object.assign(new Config(), {
    domain: "receiver.example",
    database: join(directory, "state.sqlite"),
  });
  let app = new Application(config, new TestClock());
  try {
    authorize(app);
    const body = create();
    processOp(app, body);
    const key = app.identity.public;
    assert.throws(() =>
      app.store.transaction((s) => {
        s.blocks.x = true;
        throw new Error("rollback");
      }),
    );
    assert.equal(
      app.store.transaction((s) => s.blocks.x),
      undefined,
    );
    app.close();
    app = new Application(config, new TestClock());
    assert.equal(app.identity.public, key);
    assert.equal(processOp(app, body).body.code, "success");
  } finally {
    app.close();
    rmSync(directory, { recursive: true });
  }
});

const scenarios = JSON.parse(
  readFileSync(new URL("FEDERATION_SCENARIOS.json", root), "utf8"),
) as {
  cases: {
    name: string;
    events: string[];
    states: string[];
    codes: string[];
    http: number[];
    grants: boolean[];
  }[];
};
for (const scenario of scenarios.cases)
  test("Official negotiation scenario: " + scenario.name, async (t) => {
    const clock = new TestClock(),
      app = makeApp(t, undefined, undefined, clock),
      agreement = newUuid();
    await admin(app, "peers/origin.example/rules", rules(agreement));
    const original = administrative("federation.request");
    assert.equal(negotiate(app, original).http, 202);
    let lastConfirm: JsonObject | undefined;
    for (const [index, event] of scenario.events.entries()) {
      let response: Outcome | undefined;
      if (event === "manual_accept" || event === "manual_reject") {
        app.store.transaction((s) =>
          app.negotiations.decide(
            s,
            "origin.example",
            text(original, "operation_id"),
            event === "manual_accept",
            event === "manual_accept" ? agreement : undefined,
          ),
        );
        response = negotiate(app, original);
      } else if (event === "deadline") {
        clock.time += 2592000;
        response = negotiate(app, original);
      } else if (event === "poll") response = negotiate(app, original);
      else if (event === "revoke_local")
        app.store.transaction((s) => app.peers.revoke(s, "origin.example"));
      else if (event === "retry_confirm")
        response = negotiate(app, lastConfirm!);
      else if (
        ["confirm", "confirm_wrong_agreement", "confirm_at_deadline"].includes(
          event,
        )
      ) {
        if (event === "confirm_at_deadline") clock.time += 2592000;
        lastConfirm = {
          ...administrative("federation.confirm"),
          request_operation_id: original.operation_id,
          agreement_id:
            event === "confirm_wrong_agreement" ? newUuid() : agreement,
        };
        response = negotiate(app, lastConfirm);
      } else if (["cancel", "cancel_at_deadline"].includes(event)) {
        if (event === "cancel_at_deadline") clock.time += 2592000;
        response = negotiate(app, {
          ...administrative("federation.cancel"),
          request_operation_id: original.operation_id,
        });
      } else assert.fail(event);
      if (response) {
        assert.equal(response.body.code, scenario.codes[index], event);
        assert.equal(response.http, scenario.http[index], event);
      }
      assert.equal(
        app.store.transaction(
          (s) =>
            s.negotiations["origin.example|" + original.operation_id].state,
        ),
        scenario.states[index],
        event,
      );
      assert.equal(
        app.store.transaction(
          (s) => s.peers["origin.example"]?.authorized ?? false,
        ),
        scenario.grants[index],
        event,
      );
    }
  });
