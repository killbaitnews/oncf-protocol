import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import test from "node:test";
import { Application } from "../src/application.js";
import {
  JsonObject,
  ProtocolError,
  encodeJson,
  newUuid,
  objectValue,
  parseJson,
} from "../src/protocol.js";
import { Request, Response, Transport } from "../src/transport.js";
import {
  TestClock,
  authorize,
  create,
  makeApp,
  operation,
  rules,
  update,
} from "./support.js";

class PHPPeer implements Transport {
  app!: Application;
  constructor(
    private executable: string,
    private directory: string,
    private clock: TestClock,
  ) {}
  call(packet: JsonObject): JsonObject {
    const result = spawnSync(
      this.executable,
      [fileURLToPath(new URL("../../tests/php_peer.php", import.meta.url))],
      {
        input: encodeJson({
          ...packet,
          database: join(this.directory, "php.sqlite"),
          time: this.clock.now(),
          discovery: this.app.discovery.local(),
        }),
        timeout: 20000,
        maxBuffer: 4194304,
      },
    );
    assert.equal(result.error, undefined);
    assert.equal(result.status, 0, result.stderr.toString());
    return objectValue(parseJson(result.stdout));
  }
  async exchange(
    method: string,
    address: string,
    headers: Record<string, string>,
    body?: Buffer,
  ): Promise<Response> {
    const url = new URL(address);
    if (url.hostname !== "php.example")
      throw new ProtocolError(503, "service_unavailable");
    const result = this.call({
      action: "receive",
      method,
      path: url.pathname,
      headers,
      body: (body ?? Buffer.alloc(0)).toString("base64"),
    });
    return new Response(
      result.status as number,
      result.headers as Record<string, string>,
      Buffer.from(result.body as string, "base64"),
    );
  }
}
test(
  "TypeScript-to-PHP operations and PHP-to-TypeScript signatures",
  {
    skip:
      !process.env.ONCF_TEST_PHP &&
      "Set ONCF_TEST_PHP to a PHP 8.6 executable to enable interoperability checks.",
  },
  async (t) => {
    const directory = mkdtempSync(join(tmpdir(), "oncf-ts-php-"));
    t.after(() => rmSync(directory, { recursive: true }));
    const clock = new TestClock(),
      transport = new PHPPeer(process.env.ONCF_TEST_PHP!, directory, clock),
      app = makeApp(t, "typescript.example", transport, clock);
    transport.app = app;
    const agreement = newUuid(),
      relationship = newUuid();
    transport.call({
      action: "configure",
      rules: rules(agreement),
      relationship,
    });
    authorize(app, "php.example", agreement, relationship);
    const first = create("typescript.example"),
      third = update(3, "typescript.example");
    assert.equal(
      (await app.client.send("php.example", "federation", first)).body.code,
      "success",
    );
    assert.equal(
      (await app.client.send("php.example", "updates", third)).http,
      202,
    );
    assert.equal(
      (
        await app.client.send(
          "php.example",
          "skips",
          operation("skip", 2, "c@typescript.example"),
        )
      ).body.code,
      "success",
    );
    assert.equal(
      (await app.client.send("php.example", "updates", third)).body.code,
      "success",
    );
    assert.equal(
      (
        await app.client.send(
          "php.example",
          "deletions",
          operation("delete", 8, "c@typescript.example"),
        )
      ).body.code,
      "success",
    );
    assert.equal(
      (await app.client.send("php.example", "federation", first)).body.code,
      "success",
    );
    assert.equal(
      (
        await app.client.send(
          "php.example",
          "updates",
          update(9, "typescript.example"),
        )
      ).body.code,
      "comment_deleted",
    );
    const packet = transport.call({
      action: "sign",
      operation: create("php.example"),
      path: "/oncf/v1/comments",
    });
    const response = await app.handle(
      new Request(
        "POST",
        "/oncf/v1/comments",
        packet.headers as Record<string, string>,
        Buffer.from(packet.body as string, "base64"),
        "198.51.100.10",
      ),
    );
    assert.equal(response.status, 200);
    assert.equal(objectValue(parseJson(response.body)).code, "success");
  },
);
