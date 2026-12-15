import assert from "node:assert/strict";
import { spawn, spawnSync } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import test from "node:test";
import { b64encode, loadSecret, publicBytes, verify } from "../src/crypto.js";
import {
  JsonObject,
  canonical,
  objectValue,
  parseJson,
  text,
} from "../src/protocol.js";
import { Application } from "../src/application.js";
import { Config } from "../src/config.js";

const cli = fileURLToPath(new URL("../src/cli.js", import.meta.url));
test("Offline key utilities accept PKCS#8, seed and Sodium formats", () => {
  const generated = spawnSync(process.execPath, [cli, "keygen"], {
    timeout: 10000,
  });
  assert.equal(generated.status, 0, generated.stderr.toString());
  const pair = objectValue(parseJson(generated.stdout)),
    secret = text(pair, "secret_key"),
    key = loadSecret(secret),
    seed = key.export({ type: "pkcs8", format: "der" }).subarray(-32),
    pub = publicBytes(key);
  for (const encoded of [
    secret,
    b64encode(seed),
    b64encode(Buffer.concat([seed, pub])),
  ])
    assert.equal(b64encode(publicBytes(loadSecret(encoded))), pair.public_key);
  assert.throws(() =>
    loadSecret(b64encode(Buffer.concat([seed, Buffer.alloc(32)]))),
  );
  const signed = spawnSync(
    process.execPath,
    [
      cli,
      "key-transition",
      "cli.example",
      "old-key",
      "new-key",
      text(pair, "public_key"),
    ],
    { env: { ...process.env, ONCF_SECRET_KEY: secret }, timeout: 10000 },
  );
  assert.equal(signed.status, 0, signed.stderr.toString());
  const declaration = objectValue(parseJson(signed.stdout)),
    signature = text(declaration, "signature");
  delete declaration.signature;
  assert.ok(
    verify(
      "ONCF-KEY-TRANSITION-V1\n" + canonical(declaration),
      signature,
      text(pair, "public_key"),
    ),
  );
});
test("CLI server, maintenance and restart share their persistent identity", async () => {
  const directory = mkdtempSync(join(tmpdir(), "oncf-ts-cli-")),
    database = join(directory, "state.sqlite"),
    env = {
      ...process.env,
      ONCF_DOMAIN: "cli.example",
      ONCF_DATABASE: database,
      ONCF_ADMIN_TOKEN: "test-secret",
      ONCF_SECRET_KEY: "",
      ONCF_PUBLIC_KEY: "",
      ONCF_ADDITIONAL_KEYS: "[]",
    };
  try {
    const maintenance = spawnSync(process.execPath, [cli, "worker-once"], {
      env,
      timeout: 10000,
    });
    assert.equal(maintenance.status, 0, maintenance.stderr.toString());
    const config = Object.assign(new Config(), {
      domain: "cli.example",
      database,
    });
    let app = new Application(config);
    const publicKey = app.identity.public;
    app.close();
    const child = spawn(
      process.execPath,
      [cli, "serve", "--host", "127.0.0.1", "--port", "0"],
      { env, windowsHide: true, stdio: ["ignore", "pipe", "pipe"] },
    );
    try {
      const port = await new Promise<number>((resolve, reject) => {
        let output = "";
        const timer = setTimeout(
          () => reject(new Error("CLI server startup timed out.")),
          10000,
        );
        child.stdout.on("data", (chunk: Buffer) => {
          output += chunk.toString();
          const match = /http:\/\/127\.0\.0\.1:(\d+)/.exec(output);
          if (match) {
            clearTimeout(timer);
            resolve(Number(match[1]));
          }
        });
        child.once("error", (error) => {
          clearTimeout(timer);
          reject(error);
        });
        child.once("exit", (code) => {
          clearTimeout(timer);
          reject(new Error(`CLI server exited with ${code}.`));
        });
      });
      const response = await fetch(
        `http://127.0.0.1:${port}/.well-known/oncf.json`,
      );
      assert.equal(response.status, 200);
      const document = (await response.json()) as JsonObject;
      assert.equal(
        (document.public_keys as JsonObject[])[0].public_key,
        publicKey,
      );
    } finally {
      if (child.exitCode === null && child.signalCode === null) {
        child.kill("SIGTERM");
        await new Promise<void>((resolve) =>
          child.once("exit", () => resolve()),
        );
      }
    }
    const expiry = spawnSync(process.execPath, [cli, "expire"], {
      env,
      timeout: 10000,
    });
    assert.equal(expiry.status, 0, expiry.stderr.toString());
    app = new Application(config);
    try {
      assert.equal(app.identity.public, publicKey);
      assert.equal(
        app.store.transaction((s) => s.worker_lease),
        undefined,
      );
    } finally {
      app.close();
    }
  } finally {
    rmSync(directory, { recursive: true });
  }
});
