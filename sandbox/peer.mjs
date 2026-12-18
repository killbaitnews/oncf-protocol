import { once } from "node:events";
import { Application, Config, createHttpServer, WorkerLease } from "../implementations/typescript/dist/src/index.js";

const port = Number(process.env.ONCF_SANDBOX_PORT ?? 8080);
if (!Number.isInteger(port) || port < 0 || port > 65535) {
  throw new Error("ONCF_SANDBOX_PORT must be a valid port number.");
}

const config = Config.environment();
config.database = process.env.ONCF_DATABASE ?? ":memory:";
const app = new Application(config);
const server = createHttpServer(app);
const lease = new WorkerLease(app.store, app.clock);
try {
  lease.acquire();
} catch (error) {
  app.close();
  throw error;
}
try {
  server.listen(port, "127.0.0.1");
  await once(server, "listening");
} catch (error) {
  lease.release();
  app.close();
  throw error;
}

let timer;
let delivery;
let stopping = false;
function tick() {
  delivery = app.outbox.tick(() => lease.assertOwned()).catch((error) => {
    console.error("ONCF delivery pass failed", error.message);
  }).finally(() => {
    if (!stopping) timer = setTimeout(tick, 5000);
  });
}

function stop() {
  if (stopping) return;
  stopping = true;
  clearTimeout(timer);
  server.close(async () => {
    await delivery;
    try {
      lease.release();
    } finally {
      app.close();
    }
  });
}

process.once("SIGINT", stop);
process.once("SIGTERM", stop);
console.log(`ONCF sandbox for ${config.domain} listening on http://127.0.0.1:${server.address().port}`);
tick();
