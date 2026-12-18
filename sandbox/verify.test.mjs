import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import { verifyExchange } from "./public/verify.mjs";

const vectors = JSON.parse(await readFile(new URL("../TEST_VECTORS.json", import.meta.url), "utf8"));
const samples = [{ ...vectors, description: "create a comment" }, ...vectors.federation_exchanges];
const clock = (sample) => Date.parse(sample.response.headers["ONCF-Timestamp"]);

for (const sample of samples) {
  test(`replays ${sample.description}`, async () => {
    const result = await verifyExchange({ ...sample, keys: vectors.keys }, clock(sample));
    for (const kind of ["request", "response"]) {
      assert.equal(result[kind].valid, true, result[kind].error);
      assert.equal(result[kind].canonical, sample[kind].canonical_utf8);
      assert.equal(result[kind].bodyHash, sample[kind].headers["ONCF-Content-Hash"]);
    }
  });
}

test("supports a request-only capture and lowercase HTTP headers", async () => {
  const { keys, request } = structuredClone(vectors);
  request.headers = Object.fromEntries(Object.entries(request.headers).map(([name, value]) => [name.toLowerCase(), value]));
  const result = await verifyExchange({ keys, request }, clock(vectors));
  assert.equal(result.request.valid, true);
  assert.equal(result.response, undefined);
});

test("rejects semantically equivalent body bytes", async () => {
  const sample = structuredClone(vectors);
  sample.request.body_utf8 += " ";
  const result = await verifyExchange(sample, clock(sample));
  assert.match(result.request.error, /body hash differs/);
  assert.equal(result.response.valid, false);
});

test("rejects a response with an altered HTTP status", async () => {
  const sample = structuredClone(vectors);
  sample.response.http_status = 201;
  const result = await verifyExchange(sample, clock(sample));
  assert.equal(result.request.valid, true);
  assert.match(result.response.error, /signature does not match/);
});

test("rejects a response carrying a different request ID", async () => {
  const sample = structuredClone(vectors);
  sample.response.headers["ONCF-Request-Id"] = "550e8400-e29b-41d4-a716-446655440011";
  const result = await verifyExchange(sample, clock(sample));
  assert.match(result.response.error, /request ID differs/);
});

test("rejects a stale request", async () => {
  const result = await verifyExchange(vectors, clock(vectors) + 600_000);
  assert.match(result.request.error, /outside the allowed window/);
});
