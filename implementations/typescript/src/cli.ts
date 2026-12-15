#!/usr/bin/env node
/** Server, delivery, maintenance and offline key management. */
import { generateKeyPairSync } from "node:crypto";
import { pathToFileURL } from "node:url";
import { Application } from "./application.js";
import {
  b64decode,
  b64encode,
  loadSecret,
  publicBytes,
  sign,
} from "./crypto.js";
import { Clock, JsonObject, canonical, domain } from "./protocol.js";
import { createHttpServer } from "./server.js";
import { WorkerLease } from "./worker.js";

export async function main(args = process.argv.slice(2)): Promise<void> {
  const [command, ...options] = args;
  if (command === "keygen") {
    const { privateKey } = generateKeyPairSync("ed25519");
    process.stdout.write(
      JSON.stringify({
        secret_key: b64encode(
          privateKey.export({ type: "pkcs8", format: "der" }),
        ),
        public_key: b64encode(publicBytes(privateKey)),
      }) + "\n",
    );
    return;
  }
  if (command === "key-transition") {
    if (options.length !== 4 || !process.env.ONCF_SECRET_KEY)
      throw new Error(
        "Usage: oncf key-transition DOMAIN OLD_KEY_ID NEW_KEY_ID NEW_PUBLIC_KEY; ONCF_SECRET_KEY must be set.",
      );
    b64decode(options[3], 32);
    const clock = new Clock(),
      record: JsonObject = {
        domain: domain(options[0]),
        old_key_id: options[1],
        new_key_id: options[2],
        new_public_key: options[3],
        issued_at: clock.timestamp(),
        activation_at: clock.timestamp(),
        expires_at: clock.timestamp(clock.now() + 604800),
      };
    record.signature = sign(
      "ONCF-KEY-TRANSITION-V1\n" + canonical(record),
      loadSecret(process.env.ONCF_SECRET_KEY),
    );
    process.stdout.write(JSON.stringify(record) + "\n");
    return;
  }
  if (!["serve", "worker", "worker-once", "expire"].includes(command))
    throw new Error(
      "Usage: oncf serve [--host HOST] [--port PORT] | worker | worker-once | expire | keygen | key-transition",
    );
  let host = "127.0.0.1",
    port = 8080;
  for (let i = 0; i < options.length; i += 2) {
    if (command !== "serve" || !options[i + 1])
      throw new Error("Invalid command options.");
    if (options[i] === "--host") host = options[i + 1];
    else if (options[i] === "--port") port = Number(options[i + 1]);
    else throw new Error("Unknown command option.");
  }
  if (!Number.isInteger(port) || port < 0 || port > 65535)
    throw new Error("Port must be an integer between 0 and 65535.");
  const app = new Application();
  if (command === "serve") {
    const server = createHttpServer(app);
    server.once("error", (error) => {
      app.close();
      process.stderr.write(`ONCF: ${error.message}\n`);
      process.exitCode = 1;
    });
    server.listen(port, host, () =>
      process.stdout.write(
        `ONCF listening on http://${host}:${(server.address() as { port: number }).port}\n`,
      ),
    );
    const stop = (): void => {
      server.close(() => app.close());
      server.closeIdleConnections();
    };
    process.once("SIGINT", stop);
    process.once("SIGTERM", stop);
    return;
  }
  try {
    if (command === "expire")
      app.store.transaction((state) => {
        app.operations.expire(state);
        for (const request of Object.values(state.negotiations))
          app.negotiations.expire(request);
      });
    else {
      const lease = new WorkerLease(app.store, app.clock);
      lease.acquire();
      let stopping = false;
      const stop = (): void => {
        stopping = true;
      };
      process.once("SIGINT", stop);
      process.once("SIGTERM", stop);
      try {
        do {
          lease.assertOwned();
          await app.outbox.tick(() => lease.assertOwned());
          if (command === "worker-once" || stopping) break;
          await new Promise((resolve) => setTimeout(resolve, 5000));
        } while (!stopping);
      } finally {
        process.removeListener("SIGINT", stop);
        process.removeListener("SIGTERM", stop);
        lease.release();
      }
    }
  } finally {
    app.close();
  }
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href)
  main().catch((error) => {
    process.stderr.write(
      `ONCF: ${error instanceof Error ? error.message : "Command failed."}\n`,
    );
    process.exitCode = 1;
  });
